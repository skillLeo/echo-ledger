package com.echoledger.mobile.readonly

import android.media.MediaRecorder
import android.os.ParcelFileDescriptor
import com.echoledger.mobile.capture.ICaptureHelper
import com.echoledger.mobile.recording.Levels
import com.echoledger.mobile.recording.Pcm
import java.io.DataInputStream
import java.io.IOException
import java.io.InputStream
import kotlin.concurrent.thread

/**
 * Both sides of a call to the captions' streams, and nowhere else ("Read only", [ReadOnly]): no file, no journal, no
 * line in the capture log. Nothing is kept here; what waits while a stream connects again waits in that stream
 * (SttStreamer: ten seconds at most, the oldest goes first).
 *
 * [send] gets 16 kHz mono of side 1 (me) or 2 (the other side), 20 ms at a time; [level] how loud both are, for the
 * meter; [gone] is told once when the sound ends without [stop].
 */
class ReadOnlySound(
    private val send: (side: Int, pcm: ByteArray) -> Unit,
    private val level: (me: Float, other: Float) -> Unit,
    private val gone: () -> Unit
) {
    @Volatile private var open = false
    private var close: (() -> Unit)? = null

    /** Whether both sides are heard now. A helper that gives one side only is closed again: half a call is not read. */
    fun start(helper: ICaptureHelper, micSource: Int = MediaRecorder.AudioSource.VOICE_COMMUNICATION, phone: Boolean = false): Boolean {
        val (read, write) = ParcelFileDescriptor.createPipe()
        val started = runCatching {
            if (phone) {
                helper.startPhoneCapture(write, Pcm.CAPTURE_RATE, micSource)
            } else {
                helper.startCapture(write, Pcm.CAPTURE_RATE, micSource)
            }
        }.getOrDefault(false)
        runCatching { write.close() } // the helper holds its own copy
        val both = started && runCatching { helper.captureChannels() }.getOrDefault(1) == 2
        if (!both) {
            if (started) runCatching { helper.stopCapture() }
            runCatching { read.close() }
            return false
        }
        open = true
        close = { runCatching { helper.stopCapture() } }
        thread(name = "el-read-only", isDaemon = true) { ParcelFileDescriptor.AutoCloseInputStream(read).use(::follow) }
        return true
    }

    /** The sound ends now: nothing said after this goes anywhere, whatever is still in the pipe. */
    fun stop() {
        open = false
        close?.invoke()
        close = null
    }

    /** Reads until the pipe ends or [stop]; whole 20 ms stereo frames only, so the two sides never swap. */
    internal fun follow(input: InputStream) {
        val frames = DataInputStream(input)
        val block = ByteArray(Pcm.CAPTURE_RATE / 50 * 4)
        try {
            while (open) {
                frames.readFully(block)
                if (!open) break
                val (me, other) = Pcm.deinterleave(Pcm.fromLittleEndianBytes(block, block.size))
                level(Levels.rms(me), Levels.rms(other))
                send(1, Pcm.toLittleEndianBytes(Pcm.downsample48To16(me)))
                send(2, Pcm.toLittleEndianBytes(Pcm.downsample48To16(other)))
            }
        } catch (_: IOException) {
            // The pipe ended: the helper is gone, or [stop] closed it.
        }
        if (open) {
            open = false
            gone()
        }
    }

    /** For the tests: as after a [start] that worked. */
    internal fun opened(): ReadOnlySound = apply { open = true }
}
