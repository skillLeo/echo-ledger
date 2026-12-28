package com.echoledger.mobile.net

import com.echoledger.mobile.data.Grant
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive

/**
 * Speech starts on launch day (CA-A9, docs/API.md 2.0.0-ba), as the desktop's `one_stream`: the phone speaks Soniox's
 * real-time stream too, a busy provider is never an error, and after AssemblyAI refused a start as busy (close 1008,
 * "Too many concurrent sessions") and its two retries too, the next token asks for Soniox.
 */
object SttCapacity {
    /** Soniox's real-time stream: the server's fallback when AssemblyAI is busy (an older server's: the key in its first message). */
    const val SONIOX = "soniox_rt"

    /**
     * The phone sends Soniox's key with the connection (`Authorization: Bearer`), never in a message (API 2.0.0-ck,
     * MA-01): from 15 January 2027 Soniox refuses a key sent only in the first message. Said in `protocols` of both token
     * requests: captions' Soniox grants then carry their key as `api_key`, and Live Translate's key is still given after
     * the server's cutoff.
     */
    const val SONIOX_HEADER = "soniox_rt_header"

    /** What `POST /api/stt/token` is told the phone speaks besides AssemblyAI's and ElevenLabs' streams. */
    val PROTOCOLS = listOf(SONIOX_HEADER, SONIOX)

    /** Whether a grant streams from Soniox, either way it carries its key. */
    fun isSoniox(protocol: String?): Boolean = protocol == SONIOX_HEADER || protocol == SONIOX

    /**
     * A Soniox grant's key and the frames its socket sends first (pure, MA-01): the grant's own [Grant.apiKey] (API
     * 2.0.0-ck), else the one an older server put in its first message, which is taken out of every frame either way. The
     * key goes with the connection as `Authorization: Bearer`; null when the grant has neither (Soniox then refuses the
     * stream, as it would any stream without a key).
     */
    fun sonioxOpening(grant: Grant): Pair<String?, List<JsonElement>> {
        var key = grant.apiKey?.takeIf { it.isNotEmpty() }
        val frames = grant.initMessages.map { frame ->
            if (frame !is JsonObject || "api_key" !in frame) return@map frame
            val inside = (frame["api_key"] as? JsonPrimitive)?.takeIf { it.isString }?.content
            if (key == null && !inside.isNullOrEmpty()) key = inside
            JsonObject(frame - "api_key")
        }
        return key to frames
    }

    /** The token's ask for Soniox after AssemblyAI refused a start as busy and its two retries too. */
    const val FALLBACK = "soniox"

    /** The streams the phone opens. */
    val STREAMS = setOf("assemblyai_v3", "elevenlabs_realtime", SONIOX_HEADER, SONIOX)

    /** A start the server queued waits up to this much longer than it said, so the phones it queued together spread. */
    const val QUEUE_SPREAD_MS = 3_000L

    /** Before the stream has started once, the waits after a busy refusal (the last repeats, as long as it is wanted). */
    val FIRST_WAITS_MS = listOf(2_000L, 4_000L, 8_000L, 15_000L)

    /**
     * Once it has started, a busy refusal is a reconnect after these (the last repeats); a dropped stream reconnects after
     * them too, and after the last no more (the desktop's back-off).
     */
    val LIVE_WAITS_MS = listOf(5_000L, 15_000L, 30_000L, 60_000L)

    /**
     * A stream that was live and dropped reopens at most this many times in any [RECONNECT_WINDOW_MS]; one more waits,
     * still reconnecting, until the window allows it (the desktop's). Each start clears the failures, so a link that drops
     * right after each start would otherwise open a new provider session every 5 s for the whole call.
     */
    const val RECONNECTS_PER_WINDOW = 3
    const val RECONNECT_WINDOW_MS = 300_000L

    /** The busy refusals in a row after which a token asks for Soniox (a refusal, then its two retries)… */
    const val FALLBACK_AFTER = 3

    /** …within this long of the AssemblyAI start it last refused (the server takes the ask only then). */
    const val FALLBACK_WITHIN_MS = 120_000L

    /**
     * The server's queue (`429 streaming_busy`): its wait, `retry_after_ms` (2.0.0-ba) before `Retry-After`, 2 s with
     * neither, between a second and a minute.
     */
    fun queueWaitMs(e: ApiException): Long {
        val ms = (e.body?.get("retry_after_ms") as? kotlinx.serialization.json.JsonPrimitive)?.content?.toLongOrNull()
        return (ms ?: e.retryAfterSeconds?.times(1_000) ?: 2_000L).coerceIn(1_000L, 60_000L)
    }

    /**
     * No engine has room for one more stream (`429` of the speech token, only for an app that says it changes engines):
     * asked again after the server's wait, as its queue is.
     */
    const val ENGINES_FULL = "engines_full"

    /** An engine that refused a stream as full is left for another one at once at most so often in [CHANGE_WINDOW_MS]. */
    const val CHANGES_PER_WINDOW = 2
    const val CHANGE_WINDOW_MS = 60_000L

    /** What the caption bubble says while no stream is live (the desktop's words). */
    enum class Shown {
        /** A busy provider (or the server's queue) holds the first start back: "Starting…", never an error. */
        Starting,

        /** Trying again before captions first went live, or the server's queue holding a restart once they had. */
        Connecting,

        /** Captions were live and lost their stream: "Captions paused · reconnecting". */
        Reconnecting,

        /** No engine has room: captions come back by themselves, and the recording has every word. */
        NoRoom,

        /** Refused for good, or [UNAVAILABLE_AFTER] failures in a row: "Captions aren't available right now." */
        Unavailable
    }

    /** After a stream ended: start again after [waitMs] (null: no more tries), the bubble saying [shown] meanwhile. */
    data class Next(val waitMs: Long?, val shown: Shown)

    /** From this many failures in a row on, the bubble says captions aren't available (a last try may still follow). */
    const val UNAVAILABLE_AFTER = 3

    /**
     * Before captions first went live, a busy provider that has held them back this long since its first refusal: the
     * bubble says captions aren't available (the tries go on, and a stream that starts takes the line away).
     */
    const val BUSY_UNAVAILABLE_AFTER_MS = 60_000L

    /**
     * One speech start's ends (one recording's captions, one dictation, one practice's microphone), as the desktop's
     * `StreamPlan`: the waits before each new try and what the bubble says meanwhile, and when a token asks for Soniox.
     * Before captions first went live a busy provider is waited out ("Starting…"), and once it has held them back for
     * [BUSY_UNAVAILABLE_AFTER_MS] the bubble says they aren't available while the tries go on. After that a busy end is a
     * failure as a dropped stream is: it reconnects after 5, 15, 30 and 60 s, saying unavailable from its third failure
     * in a row, and after the last no more; a stream that was live and dropped reopens at most [RECONNECTS_PER_WINDOW]
     * times in any [RECONNECT_WINDOW_MS] (a start clears the failures). A refused one isn't tried again. Each token's streams are a set ([opened]);
     * only once every stream of the set has started ([started]) are the refusals over.
     */
    class Plan(
        private val clock: () -> Long = android.os.SystemClock::elapsedRealtime,
        private val firstWaitsMs: List<Long> = FIRST_WAITS_MS,
        private val liveWaitsMs: List<Long> = LIVE_WAITS_MS
    ) {
        /** Busy refusals in a row since a set last started all its streams; held first starts; failures in a row. */
        private var busy = 0
        private var held = 0
        private var failures = 0

        /** A set has started all its streams since this start was asked for: a refusal now is a reconnect. */
        private var live = false

        /** When the provider first refused a start as busy before captions went live (cleared once a set starts). */
        private var firstBusyAt: Long? = null

        /** The last AssemblyAI start this device was given, and the one the provider last refused as busy. */
        private var startAt: Long? = null
        private var refusedAt: Long? = null

        /** The set of streams open now, how many it has, and which of them have started. */
        private var set = Int.MIN_VALUE
        private var streams = 0
        private val begun = HashSet<Int>()

        /** When the streams reopened after a live stream dropped, within the last window; whether the next open is one. */
        private val reconnects = ArrayDeque<Long>()
        private var reconnectNext = false

        /** The engine of the last token, and whether the server has another one should it refuse the stream as full. */
        private var engine: String? = null
        private var otherEngine: Boolean? = null

        /** Another engine stands behind that one, also when it is lost before it began or refuses for good. */
        private var fallsBack = false

        /** The engine that refused last, until the server has heard it, and when an engine was left for another one. */
        private var refusedBy: String? = null
        private val changes = ArrayDeque<Long>()

        /**
         * A token came ([provider] its engine, [otherEngine]: the server has another one should this one be full, null
         * from one that never changes engines): an AssemblyAI start is the one the server's Soniox counts its 2 minutes from.
         * [fallsBack]: another engine stands behind this one also when it is lost before it began, or refuses for good.
         */
        @Synchronized
        fun granted(provider: String?, otherEngine: Boolean? = null, fallsBack: Boolean = false) {
            if (provider == "assemblyai") startAt = clock()
            engine = provider
            this.otherEngine = otherEngine
            this.fallsBack = fallsBack
            refusedBy = null
        }

        /**
         * The engine that refused the last stream as full, for the next token's ask. An ask that nobody answered (no
         * network) says it again; once the server has answered ([granted], [queued]) it is said no more, for each naming
         * keeps this phone away from that engine for a minute.
         */
        @Synchronized
        fun refused(): String? = refusedBy

        /** Set [set] of [streams] streams opens (one per channel of the token): none of them has started yet. */
        @Synchronized
        fun opened(set: Int, streams: Int) {
            if (reconnectNext) {
                reconnectNext = false
                reconnects.addLast(clock())
            }
            this.set = set
            this.streams = streams
            begun.clear()
        }

        /**
         * Stream [stream] of set [set] started (its provider's Begin, or Soniox's first reply). True once every stream of
         * the set has, the first time: the refusals and failures are over and captions are live. An older set's never is.
         */
        @Synchronized
        fun started(set: Int, stream: Int): Boolean {
            if (set != this.set || !begun.add(stream) || begun.size != streams) return false
            busy = 0
            held = 0
            failures = 0
            live = true
            firstBusyAt = null
            return true
        }

        /**
         * A stream of the set ended without being stopped ([end] how): when to start again, and what to say meanwhile. An
         * engine that is full is left at once when the server has another one, at most [CHANGES_PER_WINDOW] times in any
         * [CHANGE_WINDOW_MS]; after that the waits are as always. A server that changes engines is told in any case who
         * refused: it knows then that this one is full. One with another engine behind it is never refused for good: it is
         * lost, and lost before all its streams began it gives way at once too.
         */
        @Synchronized
        fun ended(end: End): Next {
            val other = otherEngine
            otherEngine = null
            val behind = fallsBack
            fallsBack = false
            val next = after(if (behind && end == End.Refused) End.Dropped else end)
            if (next.waitMs == null) return next
            val leaves = if (end == End.Busy) {
                if (other != null) refusedBy = engine
                other == true && engine != null
            } else {
                behind && begun.size != streams
            }
            if (!leaves) return next
            val now = clock()
            while (changes.firstOrNull()?.let { now - it >= CHANGE_WINDOW_MS } == true) changes.removeFirstOrNull()
            if (changes.size >= CHANGES_PER_WINDOW) return next
            changes.addLast(now)
            return next.copy(waitMs = 0)
        }

        private fun after(end: End): Next = when (end) {
            End.Refused -> {
                busy = 0
                Next(null, Shown.Unavailable)
            }

            End.Busy -> {
                busy++
                refusedAt = startAt
                if (live) {
                    // Once live, a failure as a dropped stream is: unavailable from the third, no more after the last wait.
                    failed()
                } else {
                    held++
                    val since = firstBusyAt ?: clock().also { firstBusyAt = it }
                    Next(firstWaitsMs[(held - 1).coerceAtMost(firstWaitsMs.size - 1)], beforeLive(since))
                }
            }

            End.Dropped -> {
                busy = 0
                val next = failed()
                val wait = next.waitMs
                if (live && wait != null) {
                    val now = clock()
                    next.copy(waitMs = reconnectAt(now + wait) - now)
                } else {
                    next
                }
            }
        }

        /**
         * When a live stream that dropped reopens, from [at] on: no sooner than [RECONNECT_WINDOW_MS] after the
         * [RECONNECTS_PER_WINDOW]th last reopen. The next [opened] counts as one.
         */
        private fun reconnectAt(at: Long): Long {
            while (reconnects.firstOrNull()?.let { at - it >= RECONNECT_WINDOW_MS } == true) reconnects.removeFirstOrNull()
            reconnectNext = true
            val oldest = reconnects.size - RECONNECTS_PER_WINDOW
            return if (oldest >= 0) maxOf(at, reconnects[oldest] + RECONNECT_WINDOW_MS) else at
        }

        /** One more failure in a row: the next wait (none after the last), unavailable from the [UNAVAILABLE_AFTER]th. */
        private fun failed(): Next {
            failures++
            val wait = liveWaitsMs.getOrNull(failures - 1)
            val shown = when {
                wait == null || failures >= UNAVAILABLE_AFTER -> Shown.Unavailable
                live -> Shown.Reconnecting
                else -> Shown.Connecting
            }
            return Next(wait, shown)
        }

        /** Held back before going live: "Starting…", or unavailable once busy for [BUSY_UNAVAILABLE_AFTER_MS] since [since]. */
        private fun beforeLive(since: Long?): Shown =
            if (since != null && clock() - since >= BUSY_UNAVAILABLE_AFTER_MS) Shown.Unavailable else Shown.Starting

        /**
         * The server queues the start (`429 streaming_busy`): before captions first went live "Starting…" (unavailable
         * once a busy provider has held them back for [BUSY_UNAVAILABLE_AFTER_MS]), else "Connecting…". [full]: no engine
         * has room, which is said as it is.
         */
        @Synchronized
        fun queued(full: Boolean = false): Shown {
            refusedBy = null
            return when {
                full -> Shown.NoRoom
                live -> Shown.Connecting
                else -> beforeLive(firstBusyAt)
            }
        }

        /** The next token asks for Soniox: a refusal and its two retries were refused, the last start recent enough. */
        @Synchronized
        fun fallback(): Boolean = refusedBy == null && busy >= FALLBACK_AFTER &&
            refusedAt?.let { clock() - it <= FALLBACK_WITHIN_MS } == true

        /** Nothing refused, held back or failed since a set last started: a token's arrival may take the bubble's line away. */
        @Synchronized
        fun quiet(): Boolean = busy == 0 && held == 0 && failures == 0
    }

    /** How a stream ended without the phone stopping it. */
    enum class End {
        /**
         * The provider is busy (AssemblyAI's too many sessions, Soniox's 429 or 503): never an error, tried again; once
         * captions went live, a failure as a drop is ([Plan.ended]).
         */
        Busy,

        /** Refused for good (a key, a balance, a disabled account). */
        Refused,

        /** Lost, or closed by the provider. */
        Dropped
    }

    /** Soniox said nothing for this long after its configuration, and neither refused it nor closed: the stream has started. */
    const val SONIOX_GRACE_MS = 1_500L

    /** How a Soniox error reply begins as the stream's words ([sonioxError]), in plain words like any text of the app. */
    private const val SONIOX_REFUSED = "the speech service refused the stream ("

    /**
     * How a stream ended (pure), as the desktop's `classify`: [code] its close code (null: an Error message or a failed
     * connection), [words] the provider's. AssemblyAI's too many sessions and a busy Soniox (429, 503) are busy; a
     * refusal [SttRefusals] knows, or Soniox refusing the key or the request (400 to 403), is refused; anything else
     * (a dropped connection, an expired token, a timeout) is dropped.
     */
    fun endOf(code: Int?, words: String?): End {
        if ("too many concurrent sessions" in words?.lowercase().orEmpty()) return End.Busy
        sonioxCode(words)?.let { soniox ->
            return when (soniox) {
                429, 503 -> End.Busy
                in 400..403 -> End.Refused
                else -> End.Dropped
            }
        }
        return if (SttRefusals.kindOf(code, words) != null) End.Refused else End.Dropped
    }

    /** A Soniox error reply as the stream's words: its code first, which [endOf] reads; its own words for the logs only. */
    fun sonioxError(code: Int, message: String?): String = "$SONIOX_REFUSED$code): ${message.orEmpty().trim()}"

    /** The code of a Soniox error's words ([sonioxError]); null for any other words. */
    fun sonioxCode(words: String?): Int? {
        val lower = words?.lowercase() ?: return null
        val at = lower.indexOf(SONIOX_REFUSED).takeIf { it >= 0 } ?: return null
        val rest = lower.substring(at + SONIOX_REFUSED.length)
        return rest.substringBefore(')').trim().toIntOrNull()
    }
}
