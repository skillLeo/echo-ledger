package com.echoledger.mobile.captions

/**
 * The calm rules' limit on painting (rule 8): the screen is painted at most [PER_SECOND] times in any second, however many
 * messages arrive, and what is there in the end is always painted. One for each window, not one for each speaker.
 *
 * It is the computer's rule (madad/store/lineStore.ts): the first [AT_ONCE] of a second each go with the next frame, so a
 * new word does not wait for its turn while few come. What is left of the second is shared out evenly, and nothing stands
 * still for long.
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

    /** When the paints of the last second started. */
    private val paints = ArrayDeque<Long>()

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
                    paints += clock()
                }
            }
        }
        // A scheduler that was early is asked again, for the rest.
        if (wait == 0L) paint() else later(wait, ::turn)
    }

    /** How long until the next paint may start; 0: now. A clock that went back does not hold it up. */
    private fun untilAllowed(): Long {
        val now = clock()
        if (paints.isNotEmpty() && now < paints.last()) paints.clear()
        while (paints.isNotEmpty() && paints.first() + SECOND_MS <= now) paints.removeFirst()
        val last = paints.lastOrNull() ?: return 0L
        val shared = if (paints.size < AT_ONCE) 0L else paints.first() + SECOND_MS - last
        val turns = PER_SECOND - paints.size + 1
        // Rounded up: a hair less than a second would be one paint too many.
        return (last + maxOf(FRAME_MS, (shared + turns - 1) / turns) - now).coerceAtLeast(0L)
    }

    companion object {
        const val PER_SECOND = 12
        const val AT_ONCE = 6

        /** Two paints in one frame would be one picture that counts twice. */
        const val FRAME_MS = 16L
        private const val SECOND_MS = 1_000L
    }
}
