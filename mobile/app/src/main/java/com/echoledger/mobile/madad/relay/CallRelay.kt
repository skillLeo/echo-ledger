package com.echoledger.mobile.madad.relay

import android.util.Log
import com.echoledger.mobile.assist.RelayClient
import com.echoledger.mobile.assist.RelayGrant
import java.net.InetAddress
import java.net.Socket
import java.time.Duration
import java.util.concurrent.LinkedBlockingQueue
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicBoolean
import java.util.concurrent.atomic.AtomicInteger
import javax.net.SocketFactory
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.launch
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import okhttp3.OkHttpClient
import okhttp3.Request
import okhttp3.Response
import okhttp3.WebSocket
import okhttp3.WebSocketListener
import okio.ByteString.Companion.toByteString

/** The pauses and limits of one call's connection: the computer's numbers (its `hearing/sender.rs`). */
data class CallPolicy(
    /** The pause before each new try; the last one repeats, for as long as the call runs. */
    val backoffMs: List<Long> = listOf(250, 500, 1_000, 2_000, 4_000, 8_000, 15_000, 30_000),
    /** How long a connection may take to open: once this, then twice, then three times as long. */
    val openMs: Long = 10_000,
    /** How long an open connection may take to say `ready`. */
    val readyMs: Long = 10_000,
    /**
     * A connection that held for this long after its `ready` was a good one: the pauses start from the first again. A relay
     * that says `ready` and closes at once would otherwise be asked without an end, each time with a new ticket, and the
     * server counts those together with what the recording itself needs.
     */
    val heldMs: Long = 10_000,
    /** The next ticket is fetched this long before the old one ends, and never sooner than [ticketRetryMs] after it. */
    val ticketEarlyMs: Long = 120_000,
    val ticketRetryMs: Long = 10_000,
    /** How long after [TicketAnswer.NotOpen] the server is asked again when nothing changed in the call. */
    val openAgainMs: Long = 600_000,
    /** How often a call that the server doesn't know yet is looked at again. That asks nobody but this app. */
    val notYetMs: Long = 1_000,
    /**
     * OkHttp ends a connection whose ping has no answer when the next one is due. So a line that died without a word is
     * noticed after 6 to 12 seconds, at the latest when the computer notices it. A message that can't be written for this
     * long ends it too: while sound stands in a full queue OkHttp sends no ping.
     */
    val pingMs: Long = 6_000,
    /** A phone that slept for this long has lost its connection, whatever the socket says. */
    val lostAfterMs: Long = 12_000,
    /** How long the last sound and the goodbye may take once the call is over. */
    val goodbyeMs: Long = 1_000,
    /** Caught up: less than this waits, and the checks are said to be back. */
    val caughtUpMs: Long = 1_000
) {
    fun pause(attempt: Int): Long = backoffMs[(attempt - 1).coerceIn(0, backoffMs.lastIndex)]

    fun openWithin(attempt: Int): Long = openMs * (attempt.coerceIn(0, 2) + 1)

    /** How long until a new ticket is fetched, when the old one has [leftMs]. */
    fun ticketIn(leftMs: Long): Long = (leftMs - ticketEarlyMs).coerceAtLeast(ticketRetryMs)
}

/** Why a call's connection is over for good. The recording and the captions go on. */
enum class CallEnd {
    /** The app ended it. */
    Stopped,

    /** The relay will not take this call any more (4410). */
    Over,

    /** A newer connection of this call took over (4409). */
    Replaced,

    /** The server or the relay says no: this call has no checks. */
    Refused,

    /** The relay's key is not one of the pinned ones, or there is none yet: never connected. */
    NotTrusted,

    /** A fault in this app. */
    Broken
}

/** What the person is told. */
sealed interface CallNews {
    /** The relay is away or too slow, and sound had to be thrown away. */
    data object Paused : CallNews

    /** The checks caught up. */
    data object Back : CallNews

    /** Always the last one. */
    data class Ended(val why: CallEnd) : CallNews
}

/**
 * One call's connection to the relay, for its sound and its text, on a thread of its own from [start] to the end.
 *
 * - It fetches its tickets itself: the first one, a new one before the old one ends, one whenever the relay wants another,
 *   and one when something else has to stand in it ([wantsAnother]). When the server says no, it is over; only a no to the
 *   last kind leaves the ticket that is still good. While only the language of the call is not open, nothing is sent and no
 *   sound is kept, until something else has to stand in the ticket or it may have been opened.
 * - Nothing goes out before the relay's `ready`. Then a message for each 100 ms of a side, the oldest sound first. Sound
 *   and text take turns, so neither waits for more than one message of the other. Of the whole call for a web page one
 *   part is on its way at a time ([Next.Part]).
 * - OkHttp would take 16 MB into a queue of its own without a word. The next message is handed over only when that queue
 *   is nearly empty, so what gets too old waits in [SoundOut] and is thrown away there.
 * - The person is told once when sound had to be thrown away, and once when the checks caught up. The connection comes
 *   back by itself for as long as the call runs, and at once when the phone changes to another network.
 *
 * Every time is counted with [clock], which goes on while the phone sleeps. A waiting thread stands still then, so it
 * never waits for longer than a second and looks at the clock again.
 *
 * Whoever records only calls [wake], which never waits. [onNews] comes on the connection's thread. No sound, no word, no
 * ticket and no address is ever logged.
 */
class CallRelay(
    private val tickets: Tickets,
    private val talk: Talk,
    private val sound: SoundOut,
    private val networks: Networks,
    private val policy: CallPolicy = CallPolicy(),
    private val clock: () -> Long = android.os.SystemClock::elapsedRealtime,
    /** Stands still while the phone sleeps. */
    private val awake: () -> Long = android.os.SystemClock::uptimeMillis,
    /** Tests: their own certificates. */
    private val http: OkHttpClient? = null,
    private val onNews: (CallNews) -> Unit
) {
    private sealed interface Event {
        data object Woken : Event
        data object NewNetwork : Event
        data object Wanted : Event
        data class Ticket(val answer: TicketAnswer) : Event
        data class Opened(val on: WebSocket) : Event
        class Said(val on: WebSocket, val text: String) : Event
        data class Down(val on: WebSocket, val code: Int?) : Event
    }

    private enum class End { NotYet, AfterTheRest, AtOnce }

    /** How a connection ended. */
    private sealed interface Served {
        data object Stopped : Served
        data object Refused : Served

        /** Its language is not open any more: the ticket that is there is not used up either. */
        data object NotOpen : Served
        data class Lost(val code: Int?) : Served
    }

    /** How a wait ended. */
    private enum class Waited { Done, Stopped, NewNetwork }

    private val events = LinkedBlockingQueue<Event>()
    private val woken = AtomicBoolean(false)
    private val started = AtomicBoolean(false)

    /** How often something else had to stand in the ticket. */
    private val wanted = AtomicInteger()

    @Volatile private var end = End.NotYet

    // Everything from here on belongs to the connection's thread.
    private val asking = CoroutineScope(SupervisorJob() + Dispatchers.IO)
    private var asked = false
    private var ticket: CallTicket? = null

    /** When the ticket has to be a newer one, and when the next is asked for: sooner when something else has to stand in it. */
    private var renewAt = 0L
    private var ticketAt = 0L

    /** [wanted] when the last ticket was asked for, and when the newest one was. */
    private var askedFor = 0
    private var has = 0
    private var client: Pair<CallTicket, OkHttpClient>? = null

    /** The person was told that the checks are paused. */
    private var paused = false
    private var thrown = 0L

    private var opened = false

    /** The relay said `ready` on this connection, and when. */
    private var ready = false
    private var readyAt = 0L

    /** The last message was a text: sound goes next. */
    private var textWent = false

    fun start() {
        if (started.compareAndSet(false, true)) Thread(null, ::run, THREAD, STACK_BYTES).start()
    }

    /** There is new sound or new text, or [Talk] answers something else. From any thread; never waits. */
    fun wake() {
        if (woken.compareAndSet(false, true)) events.offer(Event.Woken)
    }

    /**
     * Something else has to stand in the ticket from now on: the next one is fetched at once, for the connection that is
     * open. One that was asked for before this does not count. From any thread; never waits.
     */
    fun wantsAnother() {
        wanted.incrementAndGet()
        events.offer(Event.Wanted)
    }

    /** Sends what is still here and closes the connection: the call is over. */
    fun stop() {
        synchronized(this) { if (end == End.NotYet) end = End.AfterTheRest }
        wake()
    }

    /** Closes it at once: from here on nothing goes but the goodbye. */
    fun leave() {
        synchronized(this) { end = End.AtOnce }
        wake()
    }

    private fun run() {
        var why = CallEnd.Broken
        var watch: AutoCloseable? = null
        try {
            watch = networks.watch { events.offer(Event.NewNetwork) }
            why = carry()
        } catch (e: Throwable) {
            // Whatever happens here, the recording goes on. Only the kind of it: its words could hold an address.
            runCatching { Log.e("CallRelay", "the connection failed: ${e.javaClass.simpleName}") }
        } finally {
            runCatching { watch?.close() }
            asking.cancel()
            client?.second?.let(::release)
            client = null
            ticket = null
            runCatching { sound.forget() }
            if (why != CallEnd.Stopped && !paused) tell(CallNews.Paused)
            tell(CallNews.Ended(why))
        }
    }

    private fun carry(): CallEnd {
        // Tries in a row without a connection that held, and tickets refused in a row.
        var attempt = 0
        var refused = 0
        while (true) {
            if (end != End.NotYet) return CallEnd.Stopped
            val used = ticket
            var needsTicket = used == null
            if (used != null) {
                val served = serve(used, policy.openWithin(attempt))
                if (ready && clock() - readyAt >= policy.heldMs) {
                    attempt = 0
                    refused = 0
                }
                ready = false
                when (served) {
                    Served.Stopped -> return CallEnd.Stopped

                    Served.Refused -> return CallEnd.Refused

                    Served.NotOpen -> {
                        if (mayBeOpen() == Waited.Stopped) return CallEnd.Stopped
                        attempt = 0
                        refused = 0
                        continue
                    }

                    is Served.Lost -> when (served.code) {
                        NORMAL, CALL_OVER -> return CallEnd.Over

                        REPLACED -> return CallEnd.Replaced

                        NOT_ALLOWED, NOT_YOURS -> return CallEnd.Refused

                        NOT_TRUSTED -> return CallEnd.NotTrusted

                        TICKET_OVER -> needsTicket = true

                        NEW_NETWORK -> {
                            attempt = 0
                            continue
                        }
                    }
                }
            }
            // Fetched early, while the old one still worked: nothing to wait for.
            var fresh = needsTicket && used != null && ticket !== used
            if (needsTicket && !fresh) {
                when (val answer = askAndWait() ?: return CallEnd.Stopped) {
                    is TicketAnswer.Here -> {
                        if (used == null) continue
                        fresh = true
                    }

                    TicketAnswer.Never -> return CallEnd.Refused

                    TicketAnswer.NotOpen -> {
                        if (mayBeOpen() == Waited.Stopped) return CallEnd.Stopped
                        continue
                    }

                    TicketAnswer.NotYet -> if (used == null) {
                        if (pause(policy.notYetMs) == Waited.Stopped) return CallEnd.Stopped
                        continue
                    }

                    // Asked for again after the pause, for as long as the call runs.
                    TicketAnswer.Later -> Unit
                }
            }
            if (fresh && ++refused == 1) continue
            when (pause(policy.pause(++attempt))) {
                Waited.Stopped -> return CallEnd.Stopped
                Waited.NewNetwork -> attempt = 0
                Waited.Done -> Unit
            }
        }
    }

    /** One connection, from its first packet to its end. */
    private fun serve(with: CallTicket, openMs: Long): Served {
        val http = clientFor(with) ?: return Served.Lost(NOT_TRUSTED)
        val request = Request.Builder().url(with.url.replaceFirst("ws", "http")).header("Authorization", "Bearer ${with.token}").build()
        val socket = http.newWebSocket(request, Listener(events))
        opened = false
        try {
            val served = exchange(socket, with, openMs)
            // Over for good: a relay that only loses the connection would keep the sound for an app that may come back.
            if (served !is Served.Lost && opened) goodbye(socket, rest = served == Served.Stopped)
            return served
        } finally {
            // After a close alone, a dead network could hold the socket for a minute.
            socket.cancel()
            if (opened) talk.lost()
        }
    }

    private fun exchange(socket: WebSocket, with: CallTicket, openMs: Long): Served {
        var readyBy = clock() + openMs
        var asleep = clock() - awake()
        while (true) {
            if (end != End.NotYet) return Served.Stopped
            val now = clock()
            val slept = now - awake() - asleep
            if (slept >= policy.lostAfterMs) return Served.Lost(NEW_NETWORK)
            asleep += slept
            // A relay that never says `ready` is no better than one that never answers.
            if (!ready && now >= readyBy) return Served.Lost(null)
            if (ready && !asked && now >= ticketAt) ask()
            look()
            val sent = ready && socket.queueSize() <= NEARLY_EMPTY && sendNext(socket, all = false)
            val event = if (sent) events.poll() else events.poll(waitFor(socket, now, readyBy), TimeUnit.MILLISECONDS)
            when (event) {
                null -> Unit

                Event.Woken -> woken.set(false)

                // The old network may hold this connection for half a minute more, and nothing arrives.
                Event.NewNetwork -> return Served.Lost(NEW_NETWORK)

                Event.Wanted -> if (ready) hurries()

                is Event.Ticket -> when (val answer = take(event.answer)) {
                    is TicketAnswer.Here -> if (ready) talk.ticket(answer.ticket.token)

                    // The ticket that is there is still good. Before its end it is asked for once more, and at once when
                    // something else again was wanted meanwhile.
                    TicketAnswer.Never -> {
                        if (clock() >= renewAt) return Served.Refused
                        ticketAt = if (askedFor == wanted.get()) renewAt else clock()
                    }

                    // Not one word more of it goes to the relay.
                    TicketAnswer.NotOpen -> return Served.NotOpen

                    else -> ticketAt = clock() + policy.ticketRetryMs
                }

                is Event.Opened -> if (event.on === socket) {
                    opened = true
                    readyBy = clock() + policy.readyMs
                }

                is Event.Said -> if (event.on === socket) heard(event.text, with)

                is Event.Down -> if (event.on === socket) return Served.Lost(event.code)
            }
        }
    }

    private fun heard(text: String, with: CallTicket) {
        if (ready) {
            talk.heard(text)
        } else if (isReady(text)) {
            ready = true
            readyAt = clock()
            textWent = false
            talk.ready(text)
            // It came while this connection was being opened with the one before.
            ticket?.let { if (it !== with) talk.ticket(it.token) }
            hurries()
        }
    }

    /** The next ticket is asked for now when something else has to stand in it than in the newest one. */
    private fun hurries() {
        if (has != wanted.get()) ticketAt = clock()
    }

    /** How long nothing can happen but an event. */
    private fun waitFor(socket: WebSocket, now: Long, readyBy: Long): Long = when {
        !ready -> (readyBy - now).coerceIn(1, LOOK_MS)

        // OkHttp says nothing when its queue is empty again.
        socket.queueSize() > NEARLY_EMPTY || talk.next() == Next.Part -> BUSY_MS

        // The end of what somebody said: its last message is short and goes when the side has been quiet for a moment.
        sound.waitingMs() > 0 && talk.sound() == Sound.Goes -> QUIET_MS

        asked -> LOOK_MS

        else -> (ticketAt - now).coerceIn(1, LOOK_MS)
    }

    /** What nobody may have is gone when this returns, and the person knows when sound was thrown away. */
    private fun look(): Sound {
        val now = talk.sound()
        if (now == Sound.Unwanted) sound.forget()
        val before = thrown
        thrown = sound.thrownMs()
        if (thrown > before && !paused) {
            paused = true
            tell(CallNews.Paused)
        }
        return now
    }

    /** Sends what goes next, if anything can. With [all] nothing more comes, so a message need not be full. */
    private fun sendNext(socket: WebSocket, all: Boolean): Boolean {
        val next = talk.next()
        if ((next != Next.Text || textWent) && look() == Sound.Goes) {
            sound.take(flush = all || next == Next.AfterSound)?.let { return sendSound(socket, it) }
        }
        if (next == Next.Nothing) return false
        // The one before it is not on the wire yet, or the call is over and its pages with it.
        if (next == Next.Part && (all || socket.queueSize() > 0)) return false
        textWent = true
        return talk.take()?.let(socket::send) ?: false
    }

    private fun sendSound(socket: WebSocket, message: ByteArray): Boolean {
        textWent = false
        val sent = socket.send(message.toByteString())
        message.fill(0)
        if (sent && paused && sound.waitingMs() < policy.caughtUpMs) {
            paused = false
            tell(CallNews.Back)
        }
        return sent
    }

    /** The call is over: with [rest] everything that is still here goes first, sound and text. */
    private fun goodbye(socket: WebSocket, rest: Boolean) {
        val until = clock() + policy.goodbyeMs
        var closed = false
        while (true) {
            val left = until - clock()
            if (left <= 0) return
            val more = !closed && rest && ready && end != End.AtOnce
            val busy = more && socket.queueSize() > NEARLY_EMPTY
            val sent = more && !busy && sendNext(socket, all = true)
            if (!closed && !busy && !sent) {
                if (!socket.close(NORMAL, null)) return
                closed = true
            }
            val event = if (sent) events.poll() else events.poll(if (closed) left else BUSY_MS, TimeUnit.MILLISECONDS)
            if (event == Event.Woken) woken.set(false)
            if (event is Event.Down && event.on === socket) return
        }
    }

    /** Asks for a ticket; the answer comes as an event. */
    private fun ask() {
        asked = true
        askedFor = wanted.get()
        asking.launch {
            // An error too: nobody else would catch it here, and it would end the app with its recording.
            val answer = try {
                tickets.ask()
            } catch (e: Throwable) {
                TicketAnswer.of(e)
            }
            events.offer(Event.Ticket(answer))
        }
    }

    private fun take(answer: TicketAnswer): TicketAnswer {
        asked = false
        if (answer is TicketAnswer.Here) {
            ticket = answer.ticket
            has = askedFor
            renewAt = clock() + policy.ticketIn(answer.ticket.lastsMs)
            ticketAt = renewAt
            // One that was asked for too early is no loss: the relay takes the newest.
            hurries()
        }
        // Also between two connections: the one before would open the next with it.
        if (answer == TicketAnswer.NotOpen) ticket = null
        return answer
    }

    /** Null once the app ended it. */
    private fun askAndWait(): TicketAnswer? {
        if (!asked) ask()
        while (end == End.NotYet) {
            look()
            when (val event = events.poll(LOOK_MS, TimeUnit.MILLISECONDS)) {
                Event.Woken -> woken.set(false)
                is Event.Ticket -> return take(event.answer)
                else -> Unit
            }
        }
        return null
    }

    /**
     * The language of the call is not open. Waits until something else has to stand in the ticket than in the one that was
     * refused, or it may have been opened. What was said until then was in a closed language: no sound of it is kept, not
     * even the last seconds.
     */
    private fun mayBeOpen(): Waited {
        talk.notOpen()
        val until = clock() + policy.openAgainMs
        while (end == End.NotYet) {
            sound.forget()
            val left = until - clock()
            if (left <= 0 || wanted.get() != askedFor) return Waited.Done
            if (events.poll(left.coerceAtMost(LOOK_MS), TimeUnit.MILLISECONDS) == Event.Woken) woken.set(false)
        }
        return Waited.Stopped
    }

    /** Waits while the sound goes on coming in. */
    private fun pause(ms: Long): Waited {
        val until = clock() + ms
        while (true) {
            if (end != End.NotYet) return Waited.Stopped
            look()
            val left = until - clock()
            if (left <= 0) return Waited.Done
            when (val event = events.poll(left.coerceAtMost(LOOK_MS), TimeUnit.MILLISECONDS)) {
                Event.Woken -> woken.set(false)
                Event.NewNetwork -> return Waited.NewNetwork
                is Event.Ticket -> take(event.answer)
                else -> Unit
            }
        }
    }

    /** One client for all connections of a call: a thousand breaks leave no thread behind. */
    private fun clientFor(with: CallTicket): OkHttpClient? {
        client?.let { (before, made) -> if (before.url == with.url && before.pins == with.pins) return made }
        val base = (http?.newBuilder() ?: OkHttpClient.Builder())
            .connectTimeout(Duration.ofMillis(policy.openWithin(2)))
            .readTimeout(Duration.ofMillis(policy.openWithin(2)))
            .followRedirects(false)
            .followSslRedirects(false)
            .build()
        val made = RelayClient.clientFor(RelayGrant(with.url, with.token, null, with.pins), base) ?: return null
        val own = made.newBuilder()
            .pingInterval(Duration.ofMillis(policy.pingMs))
            .writeTimeout(Duration.ofMillis(policy.pingMs))
            .socketFactory(ShortQueue(made.socketFactory))
            .build()
        client?.second?.let(::release)
        client = with to own
        return own
    }

    private fun release(client: OkHttpClient) {
        if (http != null) return
        client.dispatcher.executorService.shutdown()
        client.connectionPool.evictAll()
    }

    private fun tell(news: CallNews) {
        runCatching { onNews(news) }
    }

    /** OkHttp's threads put what they hear into the queue, and nothing else. */
    private class Listener(private val events: LinkedBlockingQueue<Event>) : WebSocketListener() {
        override fun onOpen(webSocket: WebSocket, response: Response) {
            events.offer(Event.Opened(webSocket))
        }

        override fun onMessage(webSocket: WebSocket, text: String) {
            events.offer(Event.Said(webSocket, text))
        }

        override fun onClosing(webSocket: WebSocket, code: Int, reason: String) {
            events.offer(Event.Down(webSocket, code))
        }

        override fun onFailure(webSocket: WebSocket, t: Throwable, response: Response?) {
            val code = when {
                RelayClient.pinsRefused(t) -> NOT_TRUSTED

                response?.code == 401 -> TICKET_OVER

                response?.code == 403 -> NOT_ALLOWED

                // No close frame (the network), or 404, 429 and 503 before the upgrade: better in a moment.
                else -> null
            }
            events.offer(Event.Down(webSocket, code))
        }
    }

    /**
     * The system's own queue of a socket, kept to about 3 seconds of a call. Without a limit it takes in half a minute of
     * sound for a network that is gone, and all of that is lost with the connection.
     */
    private class ShortQueue(private val base: SocketFactory) : SocketFactory() {
        private fun Socket.short(): Socket = apply { runCatching { sendBufferSize = SEND_BUFFER } }

        override fun createSocket(): Socket = base.createSocket().short()

        override fun createSocket(host: String?, port: Int): Socket = base.createSocket(host, port).short()

        override fun createSocket(host: String?, port: Int, localHost: InetAddress?, localPort: Int): Socket =
            base.createSocket(host, port, localHost, localPort).short()

        override fun createSocket(host: InetAddress?, port: Int): Socket = base.createSocket(host, port).short()

        override fun createSocket(address: InetAddress?, port: Int, localAddress: InetAddress?, localPort: Int): Socket =
            base.createSocket(address, port, localAddress, localPort).short()
    }

    companion object {
        internal const val THREAD = "call-relay"

        /** The rules in Rust are called on this thread. */
        private const val STACK_BYTES = 2L shl 20
        private const val SEND_BUFFER = 16 * 1024

        /** One message of sound, the largest there is. */
        private const val NEARLY_EMPTY = 3_220L
        private const val LOOK_MS = 1_000L
        private const val QUIET_MS = 100L
        private const val BUSY_MS = 5L

        private const val NORMAL = 1000
        private const val TICKET_OVER = 4401
        private const val NOT_YOURS = 4403
        private const val REPLACED = 4409
        private const val CALL_OVER = 4410

        // Not close codes.
        private const val NOT_TRUSTED = -1
        private const val NOT_ALLOWED = -2
        private const val NEW_NETWORK = -3

        /** All that is read of the relay's messages here. */
        internal fun isReady(message: String): Boolean = runCatching {
            ((Json.parseToJsonElement(message) as? JsonObject)?.get("type") as? JsonPrimitive)?.content == "ready"
        }.getOrDefault(false)
    }
}
