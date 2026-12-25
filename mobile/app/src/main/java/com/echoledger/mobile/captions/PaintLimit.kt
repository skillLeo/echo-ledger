package com.echoledger.mobile.captions

/**
 * The calm rules' limit on painting (rule 8): the screen is painted at most [PER_SECOND] times a second, however many
 * messages arrive, and what is there in the end is always painted. A change after a quiet time is painted at once. One for
 * each window, not one for each speaker.
 *
 * [clock] is a monotonic millisecond clock and [later] runs a task after so many milliseconds, on the thread that paints:
 * in the app `SystemClock::uptimeMillis` and the main thread's `Handler.postDelayed`. [paint] is called by those tasks only,
 * and reads the newest state itself: a state no one gets to see is never copied, and an older one never comes after a newer.
 */
class PaintLimit(
    private val clock: () -> Long,
    private val later: (delayMs: Long, task: () -> Unit) -> Unit,
    private val paint: () -> Unit
) {
    private val lock = Any()

    /** A paint is on its way, and it will show every change until it starts. */
    private var planned = false

    /** When the last paint started; null before the first. */
    private var paintedAt: Long? = null

    /** Something on the screen changed. From any thread, after the change itself is made. */
    fun changed() {
        val wait = synchronized(lock) {
            if (planned) return
            planned = true
            untilAllowed()
        }
        later(wait, ::turn)
    }

    private fun turn() {
        val wait = synchronized(lock) {
            untilAllowed().also {
                if (it == 0L) {
                    // From here on a change plans the next paint: this one may have read the state already.
                    planned = false
                    paintedAt = clock()
                }
            }
        }
        // A scheduler that was early is asked again, for the rest.
        if (wait == 0L) paint() else later(wait, ::turn)
    }

    /** How long until the next paint may start; 0: now. A clock that went back does not hold it up. */
    private fun untilAllowed(): Long {
        val since = clock() - (paintedAt ?: return 0L)
        return if (since in 0L until GAP_MS) GAP_MS - since else 0L
    }

    companion object {
        const val PER_SECOND = 12

        /** From one paint to the next, rounded up: with 83 ms there would be 13 paints in some seconds. */
        const val GAP_MS = (1_000L + PER_SECOND - 1) / PER_SECOND
    }
}
