package com.echoledger.mobile.net

/**
 * Speech starts on launch day (CA-A9, docs/API.md 2.0.0-ba), as the desktop's `one_stream`: the phone speaks Soniox's
 * real-time stream too, a busy provider is never a failure, and after AssemblyAI refused a start as busy (close 1008,
 * "Too many concurrent sessions") and its two retries too, the next token asks for Soniox.
 */
object SttCapacity {
    /** Soniox's real-time stream: the server's fallback when AssemblyAI is busy. */
    const val SONIOX = "soniox_rt"

    /** What `POST /api/stt/token` is told the phone speaks besides AssemblyAI's and ElevenLabs' streams. */
    val PROTOCOLS = listOf(SONIOX)

    /** The token's ask for Soniox after AssemblyAI refused a start as busy and its two retries too. */
    const val FALLBACK = "soniox"

    /** The streams the phone opens. */
    val STREAMS = setOf("assemblyai_v3", "elevenlabs_realtime", SONIOX)

    /** A start the server queued waits up to this much longer than it said, so the phones it queued together spread. */
    const val QUEUE_SPREAD_MS = 3_000L

    /** Before the stream has started once, the waits after a busy refusal (the last repeats, as long as it is wanted). */
    val FIRST_WAITS_MS = listOf(2_000L, 4_000L, 8_000L, 15_000L)

    /** Once it has started, a busy refusal is a reconnect after these (the last repeats). */
    val LIVE_WAITS_MS = listOf(5_000L, 15_000L, 30_000L, 60_000L)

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
     * One speech start's busy refusals (one recording's captions, one dictation, one practice's microphone), as the
     * desktop's `StreamPlan`: the waits before each new try, and when a token asks for Soniox.
     */
    class Plan(
        private val clock: () -> Long = android.os.SystemClock::elapsedRealtime,
        private val firstWaitsMs: List<Long> = FIRST_WAITS_MS,
        private val liveWaitsMs: List<Long> = LIVE_WAITS_MS
    ) {
        /** Busy refusals in a row since a stream last started; whether one has started. */
        private var busy = 0
        private var live = false

        /** The last AssemblyAI start this device was given, and the one the provider last refused as busy. */
        private var startAt: Long? = null
        private var refusedAt: Long? = null

        /** A token came ([provider] its engine): an AssemblyAI start is the one the server's Soniox counts its 2 minutes from. */
        @Synchronized
        fun granted(provider: String?) {
            if (provider == "assemblyai") startAt = clock()
        }

        /** A stream started: the refusals are over, and a busy one later is a reconnect. */
        @Synchronized
        fun started() {
            busy = 0
            live = true
        }

        /** The provider refused the start as busy: the wait before a new token and stream. */
        @Synchronized
        fun refused(): Long {
            busy++
            refusedAt = startAt
            val waits = if (live) liveWaitsMs else firstWaitsMs
            return waits[(busy - 1).coerceAtMost(waits.size - 1)]
        }

        /** The next token asks for Soniox: a refusal and its two retries were refused, the last start recent enough. */
        @Synchronized
        fun fallback(): Boolean = busy >= FALLBACK_AFTER && refusedAt?.let { clock() - it <= FALLBACK_WITHIN_MS } == true

        /** The provider refused the start as busy since a stream last started. */
        @Synchronized
        fun busy(): Boolean = busy > 0
    }

    /** How a stream ended without the phone stopping it. */
    enum class End {
        /** The provider is busy (AssemblyAI's too many sessions, Soniox's 429 or 503): never a failure, tried again. */
        Busy,

        /** Refused for good (a key, a balance, a disabled account). */
        Refused,

        /** Lost, or closed by the provider. */
        Dropped
    }

    /** Soniox said nothing for this long after its configuration, and neither refused it nor closed: the stream has started. */
    const val SONIOX_GRACE_MS = 1_500L

    private const val SONIOX_REFUSED = "soniox refused the stream ("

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
