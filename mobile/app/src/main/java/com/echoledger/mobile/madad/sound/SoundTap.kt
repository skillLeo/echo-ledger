package com.echoledger.mobile.madad.sound

import com.echoledger.mobile.recording.Pcm
import java.nio.ByteBuffer
import java.nio.ByteOrder
import java.util.concurrent.atomic.AtomicLong
import java.util.concurrent.atomic.AtomicReference
import java.util.concurrent.atomic.AtomicReferenceArray

/**
 * 20 ms of a call on its way to the relay: both sides, 16 kHz, in memory outside the collector's reach, so that wiping
 * it leaves no copy behind. It holds sound only between [SoundTap.put] and the end of [SoundTap.take].
 */
class SoundPiece internal constructor() {
    /** My side first ([SIDE_SAMPLES] 16-bit samples in the machine's order), then the other side. */
    val bytes: ByteBuffer = ByteBuffer.allocateDirect(2 * SIDE_BYTES).order(ByteOrder.nativeOrder())
    private val samples = bytes.asShortBuffer()

    /** Where it starts in the recording's file. */
    var startMs = 0L
        private set

    /** False when my side is not to be sent (I am muted): it is missing then, not silent. */
    var me = true
        private set

    /**
     * Where it stands in what the capture helper sent, in its own frames: [pipedFrom] is its first, [pipedTo] the one after
     * its last. The helper tells in these numbers where it had no sound of a side.
     */
    var pipedFrom = 0L
        private set
    var pipedTo = 0L
        private set

    /** The place in the queue; -1 when it holds nothing. */
    internal var turn = -1L

    // While it is being filled, in the recording's own frames (48 kHz):
    private var startFrame = 0L
    private var frames = 0
    private var meSum = 0
    private var themSum = 0

    internal val full: Boolean get() = frames == PIECE_FRAMES

    /** Whether [frame] is the one that comes next here. */
    internal fun goesOnAt(frame: Long): Boolean = frames > 0 && startFrame + frames == frame

    internal fun begin(frame: Long, piped: Long) {
        startFrame = frame
        startMs = frame * 1_000 / Pcm.CAPTURE_RATE
        pipedFrom = piped
        me = true
    }

    /**
     * Takes from [from] on what still fits of [stereo] (48 kHz, me and them in turn), whose first frame was the helper's
     * frame [piped]; the frame after the last taken.
     */
    internal fun fill(stereo: ShortArray, from: Int, piped: Long, muted: Boolean): Int {
        if (muted) me = false
        val to = minOf(stereo.size / 2, from + PIECE_FRAMES - frames)
        for (at in from until to) {
            meSum += stereo[2 * at]
            themSum += stereo[2 * at + 1]
            if (++frames % STEP != 0) continue
            // The same average the live captions get (Pcm.downsample48To16): both ears hear the same sound.
            val sample = frames / STEP - 1
            samples.put(sample, (meSum / STEP).toShort())
            samples.put(SIDE_SAMPLES + sample, (themSum / STEP).toShort())
            meSum = 0
            themSum = 0
        }
        pipedTo = piped + to
        if (full && !me) for (sample in 0 until SIDE_SAMPLES) samples.put(sample, 0)
        return to
    }

    internal fun wipe() {
        turn = -1
        frames = 0
        meSum = 0
        themSum = 0
        for (sample in 0 until 2 * SIDE_SAMPLES) samples.put(sample, 0)
    }

    internal val blank: Boolean get() = meSum == 0 && themSum == 0 && (0 until 2 * SIDE_SAMPLES).all { samples[it] == 0.toShort() }

    companion object {
        const val PIECE_MS = 20
        const val SIDE_SAMPLES = Pcm.STT_RATE / 1_000 * PIECE_MS
        const val SIDE_BYTES = 2 * SIDE_SAMPLES
        internal const val PIECE_FRAMES = Pcm.CAPTURE_RATE / 1_000 * PIECE_MS
        private const val STEP = Pcm.CAPTURE_RATE / Pcm.STT_RATE
    }
}

/**
 * The way of a call's sound from the recorder to the relay's connection. The recording comes first: [put] copies and
 * goes on, whatever the connection does. It waits for nobody, asks for no memory and touches no network; when nobody
 * fetches the sound, the oldest goes and the last five seconds stay.
 *
 * Every piece belongs to exactly one thread at any time. The queue's places are never empty: the recorder lays a full
 * piece down and takes up what lay there, the connection takes a full piece up and lays its empty one down, each in one
 * step. So neither can see a half-written piece, and there is no lock the other could be holding.
 *
 * The sound is never written anywhere (D-17). A piece is overwritten as soon as it was used or thrown away.
 */
class SoundTap(private val keep: Int = KEEP_PIECES) {
    /** One place more than is kept: the one the recorder writes next is never the one the connection reads. */
    private val places = AtomicReferenceArray<SoundPiece>(keep + 1).also { for (i in 0..keep) it.set(i, SoundPiece()) }

    /** The piece being filled; nobody's (null) while [put] has it. */
    private val pen = AtomicReference<SoundPiece?>(SoundPiece())

    /** The connection's own piece. */
    private var hand = SoundPiece()

    /** How many pieces were laid down, and how many of them the connection has passed. */
    private val laid = AtomicLong()
    private val passed = AtomicLong()

    /** Odd while somebody wants the sound. Each [want] and [forget] moves it on, so a [put] sees what changed meanwhile. */
    private val round = AtomicLong()
    private val lost = AtomicLong()

    /** I am muted in the call app: my side is left out, the other one goes on. */
    @Volatile
    var muted = false

    val wanted: Boolean get() = round.get() % 2 == 1L

    /** What waits here for the connection. */
    val waitingMs: Long get() = (laid.get() - passed.get()).coerceIn(0, keep.toLong()) * SoundPiece.PIECE_MS

    /** What was thrown away because the connection came too late. */
    val lostMs: Long get() = lost.get() * SoundPiece.PIECE_MS

    /** From now on the sound is wanted. Before it nothing is taken: not one sample. */
    fun want() {
        round.updateAndGet { if (it % 2 == 1L) it else it + 1 }
    }

    /** Nobody may have what waits here, and nothing more is taken until the next [want]. Any thread. */
    fun forget() {
        round.updateAndGet { if (it % 2 == 1L) it + 1 else it }
        sweep()
    }

    /**
     * The recorder's thread: [stereo] (48 kHz, me and them in turn) was just written to the recording, which now has
     * [recordedFrames]. Its place comes from there and is never counted here, so sound and recording cannot drift apart.
     * [pipedFrames]: how many frames the capture helper has sent with it since the capture began; more than are recorded
     * after a call that rang.
     */
    fun put(stereo: ShortArray, recordedFrames: Long, pipedFrames: Long = recordedFrames) {
        val now = round.get()
        if (now % 2 == 0L) return
        var piece = pen.getAndSet(null) ?: return
        val frames = stereo.size / 2
        val start = recordedFrames - frames
        val piped = pipedFrames - frames
        // A call that was held back until its answer arrives in one go, up to 90 seconds: only its end is copied.
        var at = maxOf(0, frames - keep * SoundPiece.PIECE_FRAMES)
        while (at < frames && round.get() == now) {
            if (!piece.goesOnAt(start + at)) {
                piece.wipe()
                at += Math.floorMod(-(start + at), SoundPiece.PIECE_FRAMES.toLong()).toInt()
                if (at >= frames) break
                piece.begin(start + at, piped + at)
            }
            at = piece.fill(stereo, at, piped, muted)
            if (piece.full) piece = lay(piece)
        }
        pen.set(piece)
        // Forgotten while this ran: what was laid down after the sweep goes too.
        if (round.get() != now) sweep()
    }

    private fun lay(piece: SoundPiece): SoundPiece {
        val turn = laid.get()
        piece.turn = turn
        val old = places.getAndSet((turn % places.length()).toInt(), piece)
        old.wipe()
        laid.set(turn + 1)
        return old
    }

    /**
     * The connection's thread: gives the oldest piece to [use] and overwrites it afterwards. False when nothing waits.
     * Where pieces were lost or left out, the next one's [SoundPiece.startMs] says so.
     */
    fun take(use: (SoundPiece) -> Unit): Boolean {
        while (true) {
            val next = passed.get()
            val end = laid.get()
            if (next >= end) return false
            val turn = maxOf(next, end - keep)
            // Somebody forgot everything at this very moment: look again.
            if (!passed.compareAndSet(next, turn + 1)) continue
            lost.addAndGet(turn - next)
            val piece = places.getAndSet((turn % places.length()).toInt(), hand)
            hand = piece
            if (piece.turn != turn) {
                // Swept away, or the recorder went once round the queue since the line above.
                if (piece.turn > turn) lost.incrementAndGet()
                piece.wipe()
                continue
            }
            try {
                use(piece)
            } finally {
                piece.wipe()
            }
            return true
        }
    }

    private fun sweep() {
        pen.getAndSet(null)?.let {
            it.wipe()
            pen.set(it)
        }
        val end = laid.get()
        var broom = SoundPiece()
        for (i in 0 until places.length()) {
            broom = places.getAndSet(i, broom)
            broom.wipe()
        }
        passed.updateAndGet { maxOf(it, end) }
    }

    /** For tests: whether no sample is left anywhere. */
    internal val blank: Boolean
        get() = hand.blank && pen.get()?.blank != false && (0 until places.length()).all { places.get(it).blank }

    companion object {
        /** Five seconds, as much as waits during a break of the connection. */
        const val KEEP_PIECES = 5_000 / SoundPiece.PIECE_MS
    }
}
