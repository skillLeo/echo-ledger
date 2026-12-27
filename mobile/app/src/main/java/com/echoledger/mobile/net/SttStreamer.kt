package com.echoledger.mobile.net

import com.echoledger.mobile.data.Grant
import java.io.ByteArrayOutputStream
import java.util.concurrent.TimeUnit
import okhttp3.OkHttpClient
import okhttp3.Request
import okhttp3.Response
import okhttp3.WebSocket
import okhttp3.WebSocketListener
import okio.ByteString.Companion.toByteString

/**
 * One provider streaming session for one mono channel (16 kHz s16le). Connects with the server-minted token URL,
 * sends the grant's init messages after the session-start message, then audio frames of the grant's frame size.
 * The provider host is NOT pinned (third-party); only the EchoLedger server is. A recording's AssemblyAI captions stream
 * hears the Call Assistant session's names ([terms], V23-32): what it owes at Begin before any audio, then each frame.
 *
 * Soniox's real-time stream (`soniox_rt`, CA-A9: the server's fallback when AssemblyAI is busy) sends nothing first:
 * its configuration (the grant's one init message) is the first frame and the audio follows at once; it has started at
 * its first reply that is no error, or [SttCapacity.SONIOX_GRACE_MS] on with neither. A stream that ends without [stop]
 * says how ([onEnd]): a busy provider is never an [SttEvent.Error] for its users, only [SttCapacity.End.Busy]. One the
 * provider hasn't started [openTimeoutMs] after it was asked for (the desktop's `OPEN_TIMEOUT`) ends as dropped, so a
 * bubble never says "Connecting…" for ever.
 *
 * A Soniox or ElevenLabs stream ends at its grant's `max_session_seconds` (API 2.0.0-bf: what is left of the person's
 * minutes and the server's limit, plus 5 minutes), as AssemblyAI ends its own there: its last words come, and it ends as
 * dropped, so its user asks for a new token (which the server grants only while minutes are left).
 */
class SttStreamer(
    private val grant: Grant,
    private val onEvent: (SttEvent) -> Unit,
    client: OkHttpClient = client(),
    private val terms: AssistTerms.Listener? = null,
    private val onEnd: (SttCapacity.End) -> Unit = {},
    private val openTimeoutMs: Long = OPEN_TIMEOUT_MS,
    private val keepAliveAfterMs: Long = KEEPALIVE_AFTER_MS,
    /** Every message of the provider as it came, before [onEvent] says what captions make of it. Nobody asks: null. */
    private val onRaw: ((String) -> Unit)? = null,
    /**
     * Its sound may have waited long for an engine with room: up to [WAITING_MS] of it are kept, and leave so that the
     * engine has heard nearly all of it when the last piece goes. Else [KEEP_MS] are kept, and leave at once.
     */
    private val longWait: Boolean = grant.longWait
) {
    private val http = client
    private val elevenLabs = grant.protocol == "elevenlabs_realtime"

    /** AssemblyAI's Universal-Streaming: the only engine whose refusals the server counts (ADM-01, as the desktop). */
    private val assemblyAi = grant.protocol == "assemblyai_v3"

    /** Soniox's lines, for a Soniox stream (CA-A9). */
    private val soniox = if (SttCapacity.isSoniox(grant.protocol)) com.echoledger.mobile.translate.SonioxLines() else null

    /** Soniox's key, for the connection, and its first frames without it (MA-01). */
    private val sonioxOpening = if (soniox != null) SttCapacity.sonioxOpening(grant) else null
    private val frameBytes = 16_000 * 2 * (grant.audio?.frameMs ?: 50).coerceIn(50, 250) / 1000
    private val pending = ByteArrayOutputStream()

    private val keepFrames = ((if (longWait) WAITING_MS else KEEP_MS) * HeldSound.BYTES_PER_MS / frameBytes).toInt()

    /** What went to a Soniox that has not answered yet: it hears at once, and may still refuse. For the next stream. */
    private val unanswered = ByteArrayOutputStream()

    /**
     * After a long wait the sound leaves faster than it was said, but not all at once: [AT_ONCE_MS] of it, then [SPEED]
     * times as fast (AssemblyAI hears at about 1.25x, Soniox may drop a stream that is given much more). Sound as it is
     * said never waits. What may leave now, in ms, and when that was so.
     */
    private var mayLeaveMs = AT_ONCE_MS
    private var mayLeaveAt = nowMs()

    @Volatile private var goesOn: java.util.concurrent.ScheduledFuture<*>? = null

    /** No more sound comes ([stopOnceSent]): it stops once all of it has left. */
    @Volatile private var stopsOnceSent = false

    /** Bytes [capPending] let go: the provider's times don't count them. */
    @Volatile private var letGo = 0L
    private var socket: WebSocket? = null

    @Volatile private var started = false

    @Volatile private var closed = false

    /** Its audio went to the next stream ([handOver]): it takes no more and says nothing more, but [stop] still closes it. */
    @Volatile private var handedOver = false

    @Volatile private var openedAtMs: Long? = null

    @Volatile private var closedAtMs: Long? = null

    @Volatile private var providerSeconds: Long? = null

    /** The provider's last Error message, and whether this session's refusal was told already (once a session). */
    @Volatile private var providerError: String? = null

    @Volatile private var refusalTold = false

    /** How it ended was told ([onEnd], once); its start was told (Soniox's, once). */
    private val endTold = java.util.concurrent.atomic.AtomicBoolean(false)
    private val startTold = java.util.concurrent.atomic.AtomicBoolean(false)

    /** The check that it started within [openTimeoutMs] ([start]). */
    @Volatile private var openCheck: java.util.concurrent.ScheduledFuture<*>? = null

    /**
     * How long the stream may stay open: its grant's `max_session_seconds`, for an engine that cannot end a stream itself
     * (AssemblyAI ends its own there); null when the grant names none.
     */
    private val limitMs: Long? = grant.maxSessionSeconds?.takeIf { it > 0 && !assemblyAi }?.let { it * 1_000 }

    /** The end at [limitMs] from the socket's open ([limitReached]). */
    @Volatile private var limitCheck: java.util.concurrent.ScheduledFuture<*>? = null

    /**
     * What keeps the session open while no audio goes (a call still ringing with captions open, a paused recording):
     * AssemblyAI's KeepAlive and Soniox's keepalive, as the desktop's and Live Translate's; none for ElevenLabs.
     */
    private val keepAliveText: String? = when {
        assemblyAi -> SttProtocol.ASSEMBLYAI_KEEPALIVE
        soniox != null -> com.echoledger.mobile.translate.SonioxProtocol.KEEPALIVE
        else -> null
    }

    /** When anything last went to the provider (monotonic ms), and the check that sends [keepAliveText] after a quiet. */
    @Volatile private var lastSentAtMs = 0L

    @Volatile private var keepAliveCheck: java.util.concurrent.ScheduledFuture<*>? = null

    /**
     * How long the socket was open (the provider bills streaming by open time, idle included), or the provider's own
     * billed seconds when AssemblyAI reported them at the end; 0 when the socket never opened.
     */
    fun streamedMs(nowMs: Long = System.currentTimeMillis()): Long {
        providerSeconds?.let { return it * 1000 }
        val opened = openedAtMs ?: return 0
        return ((closedAtMs ?: nowMs) - opened).coerceAtLeast(0)
    }

    fun opened(): Boolean = openedAtMs != null

    /** So much of the audio it was given never went to the provider, in ms: its times count from behind that. */
    fun letGoMs(): Long = letGo / (16 * 2)

    fun start() {
        val url = grant.wsUrl ?: error("grant has no ws_url")
        val opening = Request.Builder().url(url).header("User-Agent", "EchoLedger-Android")
        // Soniox's key goes with the connection, never in a message (MA-01).
        sonioxOpening?.first?.let { opening.header("Authorization", "Bearer $it") }
        socket = http.newWebSocket(opening.build(), listener)
        openCheck = openChecks.schedule(::openTimedOut, openTimeoutMs, TimeUnit.MILLISECONDS)
    }

    /** The provider started it: Begin (AssemblyAI, ElevenLabs), or Soniox's first good reply or grace. */
    private fun providerStarted(): Boolean = if (soniox != null) startTold.get() else started

    /** Not started [openTimeoutMs] after it was asked for: a dropped connection, its socket let go. */
    private fun openTimedOut() {
        if (closed || handedOver || endTold.get() || providerStarted()) return
        onEvent(SttEvent.Error("the stream did not start within ${openTimeoutMs / 1_000} s"))
        ended(SttCapacity.End.Dropped)
        socket?.cancel()
    }

    private val listener = object : WebSocketListener() {
        override fun onOpen(webSocket: WebSocket, response: Response) {
            openedAtMs = System.currentTimeMillis()
            // The provider bills open time: the limit counts from here.
            limitMs?.let { limitCheck = openChecks.schedule(::limitReached, it, TimeUnit.MILLISECONDS) }
            lastSentAtMs = nowMs()
            if (keepAliveText != null) {
                val every = (keepAliveAfterMs / 2).coerceAtLeast(10)
                keepAliveCheck = openChecks.scheduleWithFixedDelay(::keepAlive, every, every, TimeUnit.MILLISECONDS)
            }
            if (soniox == null) return
            // Soniox sends nothing first: its configuration (without the key) goes now, the audio right after it.
            sonioxOpening?.second?.forEach { webSocket.send(it.toString()) }
            started = true
            flush(webSocket)
            Thread {
                Thread.sleep(SttCapacity.SONIOX_GRACE_MS)
                if (!endTold.get() && !closed) startedNow()
            }.apply { isDaemon = true }.start()
        }

        override fun onMessage(webSocket: WebSocket, text: String) {
            onRaw?.invoke(text)
            soniox?.let {
                heardSoniox(webSocket, it.take(text))
                return
            }
            if (!elevenLabs) SttProtocol.assemblyAiSessionSeconds(text)?.let { providerSeconds = it }
            val event = if (elevenLabs) SttProtocol.parseElevenLabs(text) else SttProtocol.parseAssemblyAi(text)
            if (event == SttEvent.Started && !started) {
                grant.initMessages.forEach { webSocket.send(it.toString()) }
                // The Call Assistant session's names, or the terms back, before any audio (AssemblyAI only), with this
                // stream's model's own turn silence.
                if (assemblyAi && !closed) terms?.begin(AssistTerms.modelOf(grant.wsUrl)) { webSocket.send(it) }
                started = true
                openCheck?.cancel(false)
                flush(webSocket)
            }
            // ADM-01: AssemblyAI refused the session (its Error message comes before the close); the admin console hears.
            if (assemblyAi && event is SttEvent.Error) {
                providerError = event.message
                if (!refusalTold && SttRefusals.kindOf(event.message) != null) {
                    refusalTold = true
                    SttRefusals.onProviderError(event.message)
                }
                // Busy is never an error for the stream's users: its close says so ([onEnd]).
                if (SttCapacity.endOf(null, event.message) == SttCapacity.End.Busy) return
            }
            event?.let(onEvent)
            if (event == SttEvent.Terminated) webSocket.close(1000, null)
        }

        override fun onFailure(webSocket: WebSocket, t: Throwable, response: Response?) {
            terms?.close()
            if (openedAtMs != null && closedAtMs == null) closedAtMs = System.currentTimeMillis()
            if (closed || endTold.get()) return
            // A provider that turns the connection away as busy (429, 503) is busy, as its close would be.
            val how = when (response?.code) {
                429, 503 -> SttCapacity.End.Busy
                else -> SttCapacity.endOf(null, t.message)
            }
            if (how != SttCapacity.End.Busy) onEvent(SttEvent.Error(t.message ?: "connection failed"))
            ended(how)
        }

        override fun onClosing(webSocket: WebSocket, code: Int, reason: String) {
            // A refusal closes with its code (1008): its Error's words, else the close reason, as the desktop reads it.
            if (assemblyAi && !refusalTold) {
                refusalTold = true
                SttRefusals.onProviderClosed(code, providerError ?: reason)
            }
            terms?.close()
            ended(SttCapacity.endOf(code, providerError ?: reason))
            webSocket.close(1000, null)
        }

        override fun onClosed(webSocket: WebSocket, code: Int, reason: String) {
            terms?.close()
            if (openedAtMs != null && closedAtMs == null) closedAtMs = System.currentTimeMillis()
        }
    }

    /** One Soniox reply: an error ends the stream (busy never as an error); else its lines, and its last ends it. */
    private fun heardSoniox(webSocket: WebSocket, read: com.echoledger.mobile.translate.SonioxLines.Read) {
        read.errorCode?.let { code ->
            val words = SttCapacity.sonioxError(code, read.errorMessage)
            val how = SttCapacity.endOf(null, words)
            if (how != SttCapacity.End.Busy && !closed) onEvent(SttEvent.Error(words))
            ended(how)
            webSocket.close(1000, null)
            return
        }
        // Its first reply that is no error: Soniox took the stream.
        startedNow()
        read.finals.forEach { onEvent(SttEvent.Final(it.text, it.startMs, it.endMs)) }
        read.partial?.let { onEvent(SttEvent.Partial(it)) }
        if (read.finished) {
            onEvent(SttEvent.Terminated)
            webSocket.close(1000, null)
        }
    }

    private fun startedNow() {
        if (!startTold.compareAndSet(false, true)) return
        synchronized(this) { unanswered.reset() }
        openCheck?.cancel(false)
        onEvent(SttEvent.Started)
    }

    /**
     * Open for its grant's whole `max_session_seconds`: it ends as dropped (its user asks for a new token, as after
     * AssemblyAI's own end there), and finishes as [stop] does, so its last words still come and its socket closes.
     */
    private fun limitReached() {
        if (closed || handedOver || endTold.get()) return
        ended(SttCapacity.End.Dropped)
        stop()
    }

    /**
     * Nothing went to a started session for [keepAliveAfterMs]: its keepalive goes, so the provider never ends it for
     * quiet (AssemblyAI's inactivity timeout, Soniox's 20 s). Never before it started, after its end, [stop] or [handOver].
     */
    private fun keepAlive() {
        val text = keepAliveText ?: return
        if (closed || handedOver || endTold.get() || !providerStarted()) return
        val ws = socket ?: return
        if (nowMs() - lastSentAtMs < keepAliveAfterMs) return
        if (ws.send(text)) lastSentAtMs = nowMs()
    }

    private fun nowMs(): Long = System.nanoTime() / 1_000_000

    /** The stream ended without [stop]: said once, and never after [stop] or [handOver]. */
    private fun ended(how: SttCapacity.End) {
        openCheck?.cancel(false)
        limitCheck?.cancel(false)
        keepAliveCheck?.cancel(false)
        if (closed || handedOver || !endTold.compareAndSet(false, true)) return
        onEnd(how)
    }

    /** Queue PCM; frames are sent once the provider has started the session. False: its sound goes to the next stream now. */
    @Synchronized
    fun sendPcm(bytes: ByteArray): Boolean {
        if (handedOver) return false
        if (closed) return true
        pending.write(bytes)
        capPending()
        socket?.let { if (started) flush(it) }
        return true
    }

    /** Buffered audio before the start is capped (at [keepFrames]): the newest stays. */
    private fun capPending() {
        if (pending.size() <= frameBytes * keepFrames) return
        val all = pending.toByteArray()
        pending.reset()
        pending.write(all, all.size - frameBytes * keepFrames, frameBytes * keepFrames)
        letGo += all.size - frameBytes * keepFrames
    }

    /** A frame may leave now; else [flush] comes again by itself. */
    private fun mayLeave(): Boolean {
        if (!longWait) return true
        val now = nowMs()
        mayLeaveMs = (mayLeaveMs + (now - mayLeaveAt) * SPEED).coerceAtMost(AT_ONCE_MS)
        mayLeaveAt = now
        val frameMs = frameBytes / HeldSound.BYTES_PER_MS
        if (mayLeaveMs >= frameMs) {
            mayLeaveMs -= frameMs
            return true
        }
        if (goesOn?.isDone != false) goesOn = openChecks.schedule(::goOn, frameMs.toLong(), TimeUnit.MILLISECONDS)
        return false
    }

    @Synchronized
    private fun goOn() {
        goesOn = null
        if (closed || handedOver || !started) return
        socket?.let { flush(it) }
    }

    @Synchronized
    private fun flush(ws: WebSocket) {
        val data = pending.toByteArray()
        var offset = 0
        while (data.size - offset >= frameBytes && mayLeave()) {
            val frame = data.copyOfRange(offset, offset + frameBytes)
            val ok = if (elevenLabs) ws.send(SttProtocol.elevenLabsAudio(frame)) else ws.send(frame.toByteString())
            if (!ok) break
            if (soniox != null && !startTold.get()) unanswered.write(frame)
            offset += frameBytes
            lastSentAtMs = nowMs()
        }
        pending.reset()
        if (offset < data.size) pending.write(data, offset, data.size - offset)
        if (stopsOnceSent && pending.size() < frameBytes) {
            // The last piece is shorter than a frame: silence makes it one, so no word's end is cut.
            if (pending.size() > 0) {
                val last = pending.toByteArray().copyOf(frameBytes)
                pending.reset()
                if (elevenLabs) ws.send(SttProtocol.elevenLabsAudio(last)) else ws.send(last.toByteString())
            }
            stop()
        }
    }

    /** All it was given has gone to a provider that has started: nothing waits any more. */
    @Synchronized
    fun allSent(): Boolean = providerStarted() && pending.size() < frameBytes

    /** No more sound comes: it stops as [stop] does, once it has started and all of its sound has left. */
    @Synchronized
    fun stopOnceSent() {
        if (closed || handedOver) return
        stopsOnceSent = true
        socket?.let { if (started) flush(it) }
    }

    /**
     * A stream that ended busy hands its audio not yet sent to the next one (CA-A9), and before it what went to a Soniox
     * that never answered: it takes no more after this and says nothing more of how it ended; [stop] still closes it.
     */
    @Synchronized
    fun handOver(): ByteArray {
        handedOver = true
        keepAliveCheck?.cancel(false)
        terms?.close()
        goesOn?.cancel(false)
        val waiting = unanswered.toByteArray() + pending.toByteArray()
        unanswered.reset()
        pending.reset()
        return waiting
    }

    /** The audio an earlier stream of this channel had not sent ([handOver]): it goes before this one's own. */
    @Synchronized
    fun carry(audio: ByteArray) {
        if (closed || handedOver || audio.isEmpty()) return
        val own = pending.toByteArray()
        pending.reset()
        pending.write(audio)
        pending.write(own)
        capPending()
        socket?.let { if (started) flush(it) }
    }

    /** Asks the provider to finish (final turn is still delivered), then closes; one not open yet is let go at once. */
    fun stop() {
        if (closed) return
        closed = true
        openCheck?.cancel(false)
        limitCheck?.cancel(false)
        keepAliveCheck?.cancel(false)
        goesOn?.cancel(false)
        // No names after Terminate.
        terms?.close()
        if (openedAtMs == null) {
            // Nothing to finish: the connection still being made goes now, never left to its timeout.
            socket?.cancel()
            return
        }
        socket?.let { ws ->
            when {
                // An empty frame: Soniox sends what it still has, then its last reply (`finished`).
                soniox != null -> ws.send(com.echoledger.mobile.translate.SonioxProtocol.END_OF_AUDIO)

                elevenLabs -> ws.send(SttProtocol.elevenLabsAudio(ByteArray(0), commit = true))

                else -> ws.send(SttProtocol.ASSEMBLYAI_TERMINATE)
            }
            Thread {
                Thread.sleep(2_500)
                ws.close(1000, null)
            }.start()
        }
    }

    companion object {
        /** So much sound waits for a stream's start, and so much for an engine with room (in memory only). */
        const val KEEP_MS = 10_000L
        const val WAITING_MS = 60_000L

        /** Of a long wait's sound so much leaves at once, and the rest so many times as fast as it was said. */
        private const val AT_ONCE_MS = 2_000.0
        private const val SPEED = 1.25

        /** How long a provider gets to take the connection, and to answer it (its upgrade); an open stream is pinged. */
        const val CONNECT_TIMEOUT_MS = 10_000L
        const val READ_TIMEOUT_MS = 15_000L
        private const val PING_MS = 20_000L

        /** A stream the provider hasn't started this long after it was asked for is a dropped one (the desktop's). */
        const val OPEN_TIMEOUT_MS = 20_000L

        /** A keepalive goes after this long with nothing sent (the desktop's KEEPALIVE_AFTER; Soniox ends at 20 s). */
        const val KEEPALIVE_AFTER_MS = 10_000L

        /**
         * One daemon thread for every stream's [openTimedOut], [limitReached] and [keepAlive] checks; a cancelled check
         * leaves its queue at once (a limit may be hours away), never holding its stream until then.
         */
        private val openChecks = java.util.concurrent.ScheduledThreadPoolExecutor(1) { run ->
            Thread(run, "el-stt-open").apply { isDaemon = true }
        }.apply { removeOnCancelPolicy = true }

        /**
         * A client for speech streams: a provider that takes the connection and never answers ends the stream as dropped
         * after [readTimeoutMs] (OkHttp's read timeout covers the upgrade only; an open stream has its pings).
         */
        fun client(connectTimeoutMs: Long = CONNECT_TIMEOUT_MS, readTimeoutMs: Long = READ_TIMEOUT_MS): OkHttpClient =
            OkHttpClient.Builder()
                .connectTimeout(connectTimeoutMs, TimeUnit.MILLISECONDS)
                .readTimeout(readTimeoutMs, TimeUnit.MILLISECONDS)
                .writeTimeout(CONNECT_TIMEOUT_MS, TimeUnit.MILLISECONDS)
                .pingInterval(PING_MS, TimeUnit.MILLISECONDS)
                .build()
    }
}
