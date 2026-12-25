package com.echoledger.mobile.madad.sound

import java.nio.ByteBuffer

/**
 * The names of the library's door for the sound (services/madad-phone/src/java.rs), and nothing else: use [CallSound].
 * A handle belongs to one thread; the buffers are direct ones, so the library reads and writes the only copy there is.
 */
internal object SoundLibrary {
    /** The longest message ([take]): five packets of plain sound, each with its length, behind the head. */
    const val MOST_BYTES = 10 + 5 * (2 + 640)

    @JvmStatic
    external fun create(): Long

    /**
     * 20 ms of both sides ([SoundPiece.bytes]), which start at [startMs] in the recording and are the helper's frames
     * [pipedFrom] to [pipedTo]. [me], [them]: whether that side is in it.
     */
    @JvmStatic
    external fun push(
        handle: Long,
        nowMs: Long,
        startMs: Long,
        pipedFrom: Long,
        pipedTo: Long,
        me: Boolean,
        them: Boolean,
        sound: ByteBuffer
    )

    /** The helper gave nothing for [side] (0 me, 1 them) from frame [from] to [to]; below 0: it is still away. */
    @JvmStatic
    external fun hole(handle: Long, side: Int, from: Long, to: Long)

    /** Writes the next message into [message] ([MOST_BYTES]); how long it is, 0 for none. */
    @JvmStatic
    external fun take(handle: Long, nowMs: Long, flush: Boolean, message: ByteBuffer): Int

    @JvmStatic
    external fun waitingMs(handle: Long): Long

    @JvmStatic
    external fun thrownMs(handle: Long): Long

    @JvmStatic
    external fun forget(handle: Long)

    /** Where the packer broke since the last question, the place in the code alone; null when it did not. */
    @JvmStatic
    external fun fault(handle: Long): ByteArray?

    @JvmStatic
    external fun close(handle: Long)
}
