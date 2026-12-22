package com.echoledger.mobile.net

/**
 * Speech starts on launch day (CA-A9, docs/API.md 2.0.0-ba), as the desktop's `one_stream`: the phone speaks Soniox's
 * real-time stream too, a busy provider is never a failure, and after AssemblyAI refused a start as busy (close 1008,
 * "Too many concurrent sessions") and its two retries too, the next token asks for Soniox.
 */
object SttCapacity {
    /** Soniox's real-time stream: the server's fallback when AssemblyAI is busy. */
    const val SONIOX = "soniox_rt"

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
