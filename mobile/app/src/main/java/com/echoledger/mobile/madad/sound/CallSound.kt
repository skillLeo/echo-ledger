package com.echoledger.mobile.madad.sound

import android.os.SystemClock
import android.util.Log
import com.echoledger.mobile.madad.relay.SoundOut
import java.nio.ByteBuffer
import java.util.concurrent.ConcurrentLinkedQueue

/**
 * The sound of one call for the relay's connection: takes it out of the recorder's queue ([tap]) and gets the messages cut
 * and packed by the library. What waits, waits in the library; the queue only bridges the time until somebody looks.
 *
 * Everything of [SoundOut] and [close] belong to the connection's thread. [hole] and [stop] come from anywhere.
 *
 * Nothing here writes a byte of sound anywhere (D-17), and what was used is overwritten. The one copy that is not ours is
 * the message on its way through the network library.
 */
internal class CallSound(
    private val tap: SoundTap,
    private val library: Door = Door.Real,
    private val steadyMs: () -> Long = SystemClock::elapsedRealtime
) : SoundOut,
    AutoCloseable {
    /** [SoundLibrary], so that a test can stand in its place. */
    interface Door {
        fun create(): Long
        fun push(handle: Long, nowMs: Long, piece: SoundPiece)
        fun hole(handle: Long, hole: Hole)
        fun take(handle: Long, nowMs: Long, flush: Boolean, message: ByteBuffer): Int
        fun waitingMs(handle: Long): Long
        fun thrownMs(handle: Long): Long
        fun forget(handle: Long)
        fun fault(handle: Long): String?
        fun close(handle: Long)

        object Real : Door {
            override fun create() = SoundLibrary.create()

            override fun push(handle: Long, nowMs: Long, piece: SoundPiece) = piece.run {
                SoundLibrary.push(handle, nowMs, startMs, pipedFrom, pipedTo, me, them = true, sound = bytes)
            }

            override fun hole(handle: Long, hole: Hole) = SoundLibrary.hole(handle, hole.side, hole.from, hole.to ?: -1)

            override fun take(handle: Long, nowMs: Long, flush: Boolean, message: ByteBuffer) =
                SoundLibrary.take(handle, nowMs, flush, message)

            override fun waitingMs(handle: Long) = SoundLibrary.waitingMs(handle)

            override fun thrownMs(handle: Long) = SoundLibrary.thrownMs(handle)

            override fun forget(handle: Long) = SoundLibrary.forget(handle)

            override fun fault(handle: Long) = SoundLibrary.fault(handle)?.decodeToString()

            override fun close(handle: Long) = SoundLibrary.close(handle)
        }
    }

    /**
     * The capture helper had no sound of [side] (0 me, 1 them) from its frame [from] to [to], the first one that is sound
     * again; null while the side is still away. The same side and [from] again: the same hole with a new end.
     */
    data class Hole(val side: Int, val from: Long, val to: Long?) {
        companion object {
            private val WORD = Regex("""hole ([01]) (\d{1,15}) (open|\d{1,15})""")

            /** The helper's word, "hole 1 48000 57600" or "hole 1 48000 open"; null for any other word of it. */
            fun read(word: String): Hole? {
                val (side, from, to) = WORD.matchEntire(word)?.destructured ?: return null
                return Hole(side.toInt(), from.toLong(), to.toLongOrNull())
            }
        }
    }

    private var handle = library.create()
    private val message = ByteBuffer.allocateDirect(SoundLibrary.MOST_BYTES)
    private val holes = ConcurrentLinkedQueue<Hole>()

    @Volatile private var stopped = false

    init {
        tap.want()
    }

    /** The helper's word about a side without sound. */
    fun hole(hole: Hole) {
        if (!stopped) holes += hole
    }

    override fun take(flush: Boolean): ByteArray? {
        fetch()
        val length = library.take(handle, steadyMs(), flush, message)
        library.fault(handle)?.let { Log.w(TAG, "the packer broke at $it") }
        if (length <= 0) return null
        return ByteArray(length).also { bytes ->
            message.clear()
            message.get(bytes)
            for (at in 0 until length) message.put(at, 0)
        }
    }

    override fun waitingMs(): Long {
        fetch()
        return library.waitingMs(handle)
    }

    override fun thrownMs(): Long {
        fetch()
        return library.thrownMs(handle) + tap.lostMs
    }

    /** The recorder's queue is empty and takes nothing more until the connection asks for sound again. */
    override fun forget() {
        tap.forget()
        library.forget(handle)
    }

    /** The call is over, or nobody may have its sound any more: from now on nothing is taken, for good. */
    fun stop() {
        stopped = true
        tap.forget()
    }

    /** After the last use, when the connection has ended. */
    override fun close() {
        stop()
        library.close(handle)
        handle = 0
    }

    private fun fetch() {
        if (stopped) return library.forget(handle)
        if (!tap.wanted) {
            tap.want()
            // Stopped at this very moment: then it stays closed.
            if (stopped) tap.forget()
        }
        // The words first: the helper says where a hole is before it lets its sound go.
        while (true) library.hole(handle, holes.poll() ?: break)
        val now = steadyMs()
        while (tap.take { library.push(handle, now, it) }) Unit
    }

    private companion object {
        const val TAG = "CallSound"
    }
}
