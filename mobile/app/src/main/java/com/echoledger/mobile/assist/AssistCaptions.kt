package com.echoledger.mobile.assist

/**
 * A recording's captions and the person's own Call Assistant session beside it (API 2.0.0-ch). A plan without live
 * captions gives them during that session only, and the recording asks for its captions' token before the session
 * exists (the session starts on the recording's open server session), so the first ask is refused. Once the session has
 * started, captions that were refused (for the plan, or for now) are asked for once more; a token that was on
 * its way while the session started and is refused after it is asked for once more too. The next refusal is final: no
 * loop, and the recording always continues. One per recording; [clock] is monotonic (a test's clock).
 */
class AssistCaptions(private val clock: () -> Long = System::nanoTime) {
    /** Captions were refused and not asked for again yet. */
    private var refusedWaiting = false

    /** When the person's Call Assistant session started on this recording; null until it has. */
    private var sessionAt: Long? = null

    /** Captions were asked for once more already: what comes next is final. */
    private var askedAgain = false

    /** A token is asked for now: when, for [refused]. */
    @Synchronized
    fun asking(): Long = clock()

    /** What a refusal does ([refused]). */
    enum class Refusal {
        /** Say why captions are missing, as today. */
        SAY,

        /** Say nothing yet: the Call Assistant start they were turned on for is on its way, and its session asks again. */
        QUIET,

        /** Ask once more now, quietly: the token was on its way while the session started. */
        ASK_AGAIN
    }

    /**
     * The token asked for at [askedAt] was refused. [forAStart]: the captions were turned on for a Call Assistant start
     * (Help on every call, a start while they were off), so that start is on its way until its session starts or the
     * start fails (which turns them off again). A refusal before any session waits for the session's start to ask again.
     */
    @Synchronized
    fun refused(askedAt: Long, forAStart: Boolean): Refusal {
        if (askedAgain) return Refusal.SAY
        val at = sessionAt
        if (at != null && askedAt < at) {
            askedAgain = true
            return Refusal.ASK_AGAIN
        }
        if (at != null) return Refusal.SAY
        refusedWaiting = true
        return if (forAStart) Refusal.QUIET else Refusal.SAY
    }

    /** Captions run (a token came): nothing waits to be asked again. */
    @Synchronized
    fun running() {
        refusedWaiting = false
    }

    /** The person's Call Assistant session started on this recording. True: ask for its captions once more now. */
    @Synchronized
    fun sessionStarted(): Boolean {
        if (sessionAt == null) sessionAt = clock()
        if (!refusedWaiting || askedAgain) return false
        refusedWaiting = false
        askedAgain = true
        return true
    }
}
