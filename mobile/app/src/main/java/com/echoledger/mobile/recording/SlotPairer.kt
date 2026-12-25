package com.echoledger.mobile.recording

/**
 * Pairs the two sides of a call by capture time, not by arrival (pure, unit-tested). Each chunk carries the monotonic
 * time its first sample was captured; the timeline is cut into slots of [slotMs] and a stereo slot (L = me, R = the
 * other side) is released once both sides have reached it, or once one side is [maxLagMs] behind the other (its part
 * of the slot is then silence). A side's chunks stay back to back while their times agree within [jitterMs]; a larger
 * jump forward is a gap (filled with silence), a jump back an overlap (the newer samples replace what was written
 * there). A jump beyond [maxGapMs] is not believed (a recorder's clock glitch): the side simply continues. A side that
 * gave nothing for longer than that (a microphone that changes with the headset) is back at its own time as soon as that
 * time fits what is written by now. So the sides stay in sync however unevenly the two recorders deliver, and memory
 * stays bounded.
 */
class SlotPairer(
    private val rate: Int,
    slotMs: Int = 20,
    jitterMs: Int = 30,
    maxLagMs: Int = 400,
    maxGapMs: Int = 2_000,
    // What the recording held already when this pairer began: a call that was held goes on with a new one.
    private val before: Long = 0,
    // Told of every hole before [drain] or [flush] returns the block that holds it ([holeWord]).
    private val onHole: (side: Int, from: Long, to: Long) -> Unit = { _, _, _ -> }
) {
    val slotFrames = rate * slotMs / 1000
    private val jitter = rate.toLong() * jitterMs / 1000
    private val maxLag = rate * maxLagMs / 1000
    private val maxGap = rate.toLong() * maxGapMs / 1000

    private class Lane {
        /** Absolute frame of the next sample this side writes; -1 before its first chunk. */
        var cursor = -1L
        var data = ShortArray(8192)

        /** Samples held from the first unreleased frame on (index 0 = frame [released]). */
        var filled = 0
        var gapFrames = 0L
        var lateFrames = 0L

        /** The holes that are not over and done with, in their order (frames of this pairer). */
        val holes = ArrayList<Hole>()
    }

    /** Silence put in from [from] to before [to]; [said] is the end it was given out with. */
    private class Hole(var from: Long, var to: Long, var said: Long = UNSAID)

    private val lanes = arrayOf(Lane(), Lane())
    private var originNs = Long.MIN_VALUE
    private var released = 0L

    /** Frames released so far (both sides). */
    val releasedFrames: Long get() = released

    /** Frames of the whole recording so far, with what it held before this pairer. */
    val writtenFrames: Long get() = before + released

    /** Holes still kept: only those the next blocks may change or end. */
    internal val holesHeld: Int get() = lanes.sumOf { it.holes.size }

    /** Silence put in for a side's gaps, in ms (diagnostics). */
    fun gapMs(side: Int): Long = lanes[side].gapFrames * 1000 / rate

    /** A side's samples dropped because their slot had already been written, in ms (diagnostics). */
    fun lateMs(side: Int): Long = lanes[side].lateFrames * 1000 / rate

    /** [side] 0 = me, 1 = the other side; [timeNs] = when samples[0] was captured (monotonic clock). */
    fun push(side: Int, timeNs: Long, samples: ShortArray, count: Int = samples.size) {
        if (count <= 0) return
        if (originNs == Long.MIN_VALUE) originNs = timeNs
        var at = frameAt(timeNs)
        if (at < 0 && released == 0L && -at <= rate) {
            // This side's first sample came before the first one seen at all: start the timeline there.
            shiftOrigin(-at)
            at = 0
        }
        val lane = lanes[side]
        val drift = if (lane.cursor < 0) 0L else at - lane.cursor
        val start = when {
            lane.cursor < 0 -> at.coerceAtMost(released + maxGap)

            // Not believed: on behind its last sample. If that place is written already, this sample and every later one
            // would be dropped as late: then on beside the other side, which is where the call is by now.
            drift < -maxGap || (drift > maxGap && at > released + maxGap) ->
                if (lane.cursor < released) maxOf(released, lanes[1 - side].cursor) else lane.cursor

            drift > jitter -> {
                lane.gapFrames += drift
                at
            }

            drift < -jitter -> at

            else -> lane.cursor
        }
        write(lane, start, samples, count)
    }

    /** Interleaved stereo of every whole slot ready to write; empty when none is. */
    fun drain(): ShortArray {
        val a = lanes[0].filled
        val b = lanes[1].filled
        var ready = maxOf(minOf(a, b), maxOf(a, b) - maxLag)
        ready -= ready % slotFrames
        return if (ready > 0) release(ready) else EMPTY
    }

    /** Everything still held (the end of a recording), the shorter side padded with silence. */
    fun flush(): ShortArray {
        val frames = maxOf(lanes[0].filled, lanes[1].filled)
        return release(frames, last = true)
    }

    private fun frameAt(timeNs: Long): Long = Math.floorDiv((timeNs - originNs) * rate + HALF_SECOND_NS, NS_PER_SECOND)

    private fun shiftOrigin(frames: Long) {
        originNs -= frames * NS_PER_SECOND / rate
        val n = frames.toInt()
        for (lane in lanes) {
            if (lane.cursor < 0) continue
            ensure(lane, lane.filled + n)
            System.arraycopy(lane.data, 0, lane.data, n, lane.filled)
            java.util.Arrays.fill(lane.data, 0, n, 0)
            lane.filled += n
            lane.cursor += frames
            for (hole in lane.holes) {
                hole.from += frames
                hole.to += frames
            }
            val first = lane.holes.firstOrNull()
            if (first != null && first.from == frames) first.from = 0 else lane.holes.add(0, Hole(0, frames))
        }
    }

    private fun write(lane: Lane, start: Long, samples: ShortArray, count: Int) {
        var from = 0
        var at = start
        if (at < released) {
            val late = minOf(released - at, count.toLong()).toInt()
            lane.lateFrames += late
            from = late
            at = released
        }
        lane.cursor = start + count
        val n = count - from
        if (n <= 0) return
        val offset = (at - released).toInt()
        ensure(lane, offset + n)
        if (offset > lane.filled) {
            java.util.Arrays.fill(lane.data, lane.filled, offset, 0)
            missing(lane, released + lane.filled, at)
        } else {
            heard(lane, at, at + n)
        }
        System.arraycopy(samples, from, lane.data, offset, n)
        lane.filled = maxOf(lane.filled, offset + n)
    }

    /** Silence was put in behind all a side has so far: a new hole, or more of the one that ends there. */
    private fun missing(lane: Lane, from: Long, to: Long) {
        val last = lane.holes.lastOrNull()
        if (last != null && last.to == from) last.to = to else lane.holes += Hole(from, to)
    }

    /** Real samples were laid over what a side has (an overlap): what they cover is no hole any more. */
    private fun heard(lane: Lane, from: Long, to: Long) {
        var i = 0
        while (i < lane.holes.size) {
            val hole = lane.holes[i++]
            if (hole.to <= from || hole.from >= to) continue
            if (hole.to > to) lane.holes.add(i, Hole(to, hole.to))
            if (hole.from < from) hole.to = from else lane.holes.removeAt(--i)
        }
    }

    /** Gives out the holes that begin in what is released by now; [last]: nothing follows, so all of them end here. */
    private fun tell(side: Int, lane: Lane, last: Boolean) {
        val holes = lane.holes.iterator()
        while (holes.hasNext()) {
            val hole = holes.next()
            if (hole.from >= released) return
            // Nothing real lies behind it: the side is still away.
            val open = !last && hole.to >= released + lane.filled
            val end = if (open) STILL_OPEN else hole.to
            val worthIt = open || hole.said != UNSAID || hole.to - hole.from >= slotFrames
            if (worthIt && end != hole.said) {
                hole.said = end
                onHole(side, before + hole.from, if (open) STILL_OPEN else before + end)
            }
            if (!open && end <= released) holes.remove()
        }
    }

    private fun ensure(lane: Lane, size: Int) {
        if (size <= lane.data.size) return
        lane.data = lane.data.copyOf(maxOf(size, lane.data.size * 2))
    }

    private fun release(frames: Int, last: Boolean = false): ShortArray {
        val out = ShortArray(frames * 2)
        for ((index, lane) in lanes.withIndex()) {
            if (lane.filled < frames) missing(lane, released + lane.filled, released + frames)
            val have = minOf(lane.filled, frames)
            for (i in 0 until have) out[2 * i + index] = lane.data[i]
            if (lane.filled > frames) {
                System.arraycopy(lane.data, frames, lane.data, 0, lane.filled - frames)
                lane.filled -= frames
            } else {
                lane.filled = 0
            }
        }
        released += frames
        for ((side, lane) in lanes.withIndex()) tell(side, lane, last)
        return out
    }

    companion object {
        /** The end of a hole whose side is not back yet. */
        const val STILL_OPEN = Long.MAX_VALUE

        /**
         * The helper's word for a hole, `hole <side> <from> <to>`: silence put in where a side gave no sound, which nobody
         * can tell from silence that was heard once it is written. [from] is its first frame and [to] the frame after its
         * last, counted from the recording's start. While the side is still away nobody knows the end: it is `open`, and
         * the hole is told once more, with its end, before the block in which the side is back (or by [flush]). The same
         * side and first frame again always mean the same hole with a new end. A hole shorter than a slot is not told: the
         * two sides never begin on the same frame.
         */
        fun holeWord(side: Int, from: Long, to: Long): String = "hole $side $from ${if (to == STILL_OPEN) "open" else to}"

        private const val UNSAID = -1L
        private val EMPTY = ShortArray(0)
        private const val NS_PER_SECOND = 1_000_000_000L
        private const val HALF_SECOND_NS = NS_PER_SECOND / 2
    }
}

/**
 * Silence check of the other side for call capture (pure, unit-tested), fed the paired stereo blocks: the other side
 * digitally silent since the call began while I talked for [talkMs]: it is not being captured, so the helper says why
 * instead of leaving a one-sided recording ([farSilent], true once). A real call never gives exact zeros for long.
 * My own microphone is watched on its raw reads ([MicRetake]).
 */
class SilenceWatch(private val rate: Int, talkMs: Int = 8000, private val talkLevel: Int = 330) {
    private val talkFrames = rate.toLong() * talkMs / 1000
    private var talked = 0L
    private var farSilentSaid = false

    /** Whether the other side has given any sound in this call. */
    var farHeard = false
        private set

    /** Whether my side has given any sound in this call. */
    var micHeard = false
        private set

    /** How long I have talked in this call, in ms. */
    val talkedMs: Long get() = talked * 1000 / rate

    fun feed(stereo: ShortArray) {
        val frames = stereo.size / 2
        if (frames == 0) return
        var block = 0
        while (block < frames) {
            val end = minOf(frames, block + rate / 50)
            var micZero = true
            var energy = 0.0
            for (i in block until end) {
                val me = stereo[2 * i].toInt()
                if (me != 0) micZero = false
                energy += me.toDouble() * me
                if (!farHeard && kotlin.math.abs(stereo[2 * i + 1].toInt()) > 2) farHeard = true
            }
            val n = end - block
            if (!micZero) micHeard = true
            if (kotlin.math.sqrt(energy / n) >= talkLevel) talked += n
            block = end
        }
    }

    /** True once: the other side never gave a sound while I talked for long enough. */
    fun farSilent(): Boolean {
        if (farSilentSaid || farHeard || talked < talkFrames) return false
        farSilentSaid = true
        return true
    }
}
