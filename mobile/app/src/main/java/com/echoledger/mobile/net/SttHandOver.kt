package com.echoledger.mobile.net

import java.time.Instant
import java.time.OffsetDateTime

/**
 * Moving a live speech start to its next token before its grant ends (API 2.0.0-by: every grant lasts at most 15 minutes,
 * and its engine ends the stream there). [LEAD_MS] before the end the next token is asked for as a start asks for one,
 * its streams open while the audio still goes to the old ones, and once every new stream has started the audio moves to
 * them between two frames: the old streams' unsent audio first, every frame to exactly one stream. The old streams then
 * finish as a stop finishes them (their last words still come, each report under its own grant), and the new streams'
 * words wait for those last words, so the lines stay in order. Nothing is said while it happens. A refused token, or new
 * streams that have not started when the old ones end, leave the end as it was before (a reconnect).
 */
object SttHandOver {
    /** How long before a grant's end its hand-over starts. */
    const val LEAD_MS = 20_000L

    /** A grant shorter than this gets no hand-over: its end is a reconnect, as before. */
    const val SHORTEST_MS = 60_000L

    /**
     * When a stream's hand-over starts, in ms after its socket opened: [LEAD_MS] before its grant's
     * `max_session_seconds` ([maxSessionSeconds]); null for a grant with no length, or one shorter than [SHORTEST_MS].
     */
    fun startAfterMs(maxSessionSeconds: Long?): Long? {
        val lengthMs = maxSessionSeconds?.takeIf { it > 0 }?.times(1_000) ?: return null
        if (lengthMs < SHORTEST_MS) return null
        return lengthMs - LEAD_MS
    }

    /** When a stream's hand-over starts ([startAfterMs]); tests start it sooner. */
    @androidx.annotation.VisibleForTesting
    @Volatile
    internal var timing: (Long?) -> Long? = ::startAfterMs

    /**
     * A grant's time to open ([redeemBy]: its `redeem_by`, else its token's `expires_at`) ran out by [nowMs] (this phone's
     * clock, as Live Translate's key times are read); false when it names none or can't be read.
     */
    fun ranOut(redeemBy: String?, nowMs: Long = System.currentTimeMillis()): Boolean {
        val at = redeemBy?.let { text ->
            runCatching { OffsetDateTime.parse(text).toInstant() }.recoverCatching { Instant.parse(text) }.getOrNull()
        } ?: return false
        return at.toEpochMilli() <= nowMs
    }

    /** What the debug line ([line]) reads of a stream: when its socket opened and closed, and the frames it sent lately. */
    interface Measured {
        /** When its socket opened, and closed (wall clock ms); null before. */
        fun openedAt(): Long?
        fun closedAt(): Long?

        /** The audio frames it sent in the last [ms]. */
        fun framesWithin(ms: Long): Int
    }

    /**
     * The debug builds' one line for a hand-over: the time from asking for the token to the new streams' start, how long
     * old and new streams were both open, and the frames each stream got in the last second (the old one's before the
     * switch, the new one's at the end of the overlap). Never words, never a key.
     */
    fun line(askToStartMs: Long?, overlapMs: Long?, oldFrames: Int, newFrames: Int): String =
        "hand-over: token to start ${askToStartMs ?: "?"} ms, overlap ${overlapMs ?: "?"} ms, " +
            "frames in the last second: old $oldFrames, new $newFrames"

    /** The overlap of [old] and [next]: from the first new socket's open to the last old socket's close. */
    fun overlapMs(old: List<Measured>, next: List<Measured>): Long? {
        val opened = next.mapNotNull { it.openedAt() }.minOrNull() ?: return null
        val closed = old.mapNotNull { it.closedAt() }.maxOrNull() ?: return null
        return (closed - opened).coerceAtLeast(0)
    }

    /** Writes [line] to the debug log; release builds write nothing. */
    fun log(line: String) {
        if (!com.echoledger.mobile.BuildConfig.DEBUG) return
        runCatching { android.util.Log.d(TAG, line) }
    }

    const val TAG = "EchoLedgerSpeech"

    /**
     * One hand-over of a set of streams ([S] a stream): asked for once, its new streams kept while they open, the switch
     * once every one of them has started, or let go before that (a refused token, a new stream that failed, the old
     * streams' end, a stop). The new streams' words after the switch wait ([words]) until the stream each takes over from
     * has said its last ([lastWords]).
     */
    class Move<S : Any>(private val clock: () -> Long = { System.nanoTime() / 1_000_000 }) {
        private enum class State { Asking, Opening, Switched, LetGo }

        private var state = State.Asking
        private var next: List<S> = emptyList()
        private val begun = java.util.IdentityHashMap<S, Unit>()
        private val held = java.util.IdentityHashMap<S, Held>()
        private val askedAt = clock()
        private var startedAt: Long? = null

        /** The new streams [streams] open now: kept for the switch. False when it was let go meanwhile (close them). */
        @Synchronized
        fun opening(streams: List<S>): Boolean {
            if (state != State.Asking || streams.isEmpty()) return false
            next = streams
            state = State.Opening
            return true
        }

        /** New stream [stream] started: true once every new stream has, the first time; the switch is the caller's then. */
        @Synchronized
        fun started(stream: S): Boolean {
            if (state != State.Opening || next.none { it === stream }) return false
            begun[stream] = Unit
            if (begun.size < next.size) return false
            state = State.Switched
            startedAt = clock()
            return true
        }

        /** Let go before the switch: the new streams to close (none when there were none yet, or after the switch). */
        @Synchronized
        fun letGo(): List<S> {
            if (state == State.Switched || state == State.LetGo) return emptyList()
            state = State.LetGo
            return next
        }

        /** Asking for its token, or its streams opening: the old streams' end lets it go. */
        val pending: Boolean @Synchronized get() = state == State.Asking || state == State.Opening

        val switched: Boolean @Synchronized get() = state == State.Switched

        /** The new streams (in the order they were given). */
        val streams: List<S> @Synchronized get() = next

        /** From asking for the token to the last new stream's start; null before. */
        val askToStartMs: Long? @Synchronized get() = startedAt?.let { it - askedAt }

        /** New stream [stream]'s words after the switch: in turn, once the stream it took over from has said its last. */
        fun words(stream: S, deliver: () -> Unit) = heldFor(stream).pass(deliver)

        /** The stream that [stream] took over from has said its last: [stream]'s words held meanwhile go, in order. */
        fun lastWords(stream: S) = heldFor(stream).release()

        @Synchronized
        private fun heldFor(stream: S): Held = held.getOrPut(stream) { Held() }
    }

    /** How long a turn a hand-over cut waits for the new stream on its channel to say anything, once the old one closed. */
    const val QUIET_MS = 1_500L

    /** [QUIET_MS]; tests wait longer, so only the run's stop gives a cut turn out. */
    @androidx.annotation.VisibleForTesting
    @Volatile
    internal var quietMs: Long = QUIET_MS

    /** One daemon thread for [CutTurns]' waits. */
    private val timer = java.util.concurrent.ScheduledThreadPoolExecutor(1) { run ->
        Thread(run, "el-stt-handover").apply { isDaemon = true }
    }.apply { removeOnCancelPolicy = true }

    /** Runs [work] [ms] from now on the hand-over's timer thread. */
    fun later(ms: Long, work: () -> Unit) {
        timer.schedule({ runCatching(work) }, ms.coerceAtLeast(0), java.util.concurrent.TimeUnit.MILLISECONDS)
    }

    /**
     * The turn a hand-over cut on each channel ([SttEvent.Final.cut]: the old stream's last, ended by the switch, often
     * mid-sentence). It never counts as a finished turn alone while the person may still be saying it: it is held, the new
     * stream's partials on its channel go out after it ([partial]), and the new stream's first turn there is joined to it
     * ([final]). When the new stream has said nothing on that channel for [quietMs] since the old stream closed ([closed]),
     * or the run stops ([flush]), it goes out alone ([finished]). A caption line may still show it at once: only what
     * counts as a finished turn waits.
     */
    class CutTurns(
        private val finished: (channel: Int, turn: Turn) -> Unit,
        private val quietMs: Long = SttHandOver.quietMs,
        private val later: (Long, () -> Unit) -> Unit = SttHandOver::later,
        private val clock: () -> Long = { System.nanoTime() / 1_000_000 },
        private val join: (Turn, Turn) -> Turn = { first, second -> onOneTimeline(first, second) }
    ) {
        /** A turn's words and, when the engine gave them, its times. */
        data class Turn(val text: String, val startMs: Long?, val endMs: Long?) {
            override fun toString(): String = "Turn(<${text.length} chars>, $startMs-$endMs)"
        }

        private val held = HashMap<Int, Turn>()
        private val heardAt = HashMap<Int, Long>()

        /** A turn the switch cut on [channel]: held (a second one there joins the first). */
        @Synchronized
        fun cut(channel: Int, turn: Turn) {
            held[channel] = held[channel]?.let { join(it, turn) } ?: turn
        }

        /** A partial on [channel]: after a held cut turn, it reads on from it (the new stream heard more of the person). */
        @Synchronized
        fun partial(channel: Int, text: String): String {
            val cut = held[channel] ?: return text
            heardAt[channel] = clock()
            return joined(cut.text, text)
        }

        /** A turn on [channel] that no switch cut: what counts as finished, joined to a cut turn held there. */
        @Synchronized
        fun final(channel: Int, turn: Turn): Turn = held.remove(channel)?.let { join(it, turn) } ?: turn

        /** The old stream on [channel] closed (its last words came): a cut turn held there waits [quietMs] for more. */
        fun closed(channel: Int) {
            synchronized(this) {
                if (channel !in held) return
                heardAt[channel] = clock()
            }
            later(quietMs) { check(channel) }
        }

        /** Every cut turn held goes out alone now: the run stops. */
        fun flush() {
            val all = synchronized(this) { held.toMap().also { held.clear() } }
            all.forEach { (channel, turn) -> finished(channel, turn) }
        }

        /** A cut turn is held. */
        val holding: Boolean @Synchronized get() = held.isNotEmpty()

        /** Quiet on [channel] for [quietMs]: its cut turn goes out alone; otherwise it waits on. */
        private fun check(channel: Int) {
            val turn = synchronized(this) {
                held[channel] ?: return
                val quiet = clock() - (heardAt[channel] ?: 0L)
                if (quiet < quietMs) {
                    later(quietMs - quiet) { check(channel) }
                    return
                }
                held.remove(channel)
            } ?: return
            finished(channel, turn)
        }

        companion object {
            /** Two turns on one timeline (a hand-over stream's times go on from the old one's): from the first's start to the second's end. */
            fun onOneTimeline(first: Turn, second: Turn): Turn =
                Turn(joined(first.text, second.text), first.startMs ?: second.startMs, second.endMs ?: first.endMs)

            private fun joined(first: String, second: String): String =
                listOf(first.trim(), second.trim()).filter { it.isNotEmpty() }.joinToString(" ")
        }
    }

    /** Work held back until [release], then done in order; after it, done at once. */
    class Held {
        private var waiting: MutableList<() -> Unit>? = ArrayList()

        @Synchronized
        fun pass(work: () -> Unit) {
            val list = waiting
            if (list != null) list += work else work()
        }

        @Synchronized
        fun release() {
            val list = waiting ?: return
            waiting = null
            list.forEach { runCatching(it) }
        }
    }
}
