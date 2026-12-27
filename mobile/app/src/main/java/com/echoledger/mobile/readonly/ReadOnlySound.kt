package com.echoledger.mobile.readonly

import android.media.MediaRecorder
import android.os.ParcelFileDescriptor
import com.echoledger.mobile.capture.ICaptureHelper
import com.echoledger.mobile.recording.Levels
import com.echoledger.mobile.recording.Pcm
import com.echoledger.mobile.recording.SilenceWatch
import java.io.DataInputStream
import java.io.IOException
import java.io.InputStream
import kotlin.concurrent.thread

/**
 * Both sides of a call to the captions' streams, and nowhere else ("Read only", [ReadOnly]): no file, no journal, no
 * line in the capture log. Nothing is kept here; what waits while a stream connects again waits in that stream
 * (SttStreamer: ten seconds at most, the oldest goes first).
 *
 * One for each call: a pause is [stop] and then [start] again. [send] gets 16 kHz mono of side 1 (me) or 2 (the other
 * side), 20 ms at a time; [level] how loud both are, for the meter; [gone] is told once when the sound ends without
 * [stop]; [oneSide] once in the call when the other side gave nothing but zeros while I talked for eight seconds: a
 * helper says that it has both sides, not that both are heard.
 */
class ReadOnlySound(
    private val send: (side: Int, pcm: ByteArray) -> Unit,
    private val level: (me: Float, other: Float) -> Unit,
    private val gone: () -> Unit,
    private val oneSide: () -> Unit
) {
    /**
     * One start: a thread that still stands in its own pipe after a pause never takes a later start for its own. [close]
     * lets the helper go.
     */
    internal class Opened(val close: () -> Unit = {})

    @Volatile private var now: Opened? = null

    /** Of the whole call: a side that was heard before a pause is there. */
    private val silence = SilenceWatch(Pcm.CAPTURE_RATE)

    /** Whether both sides are heard now. A helper that gives one side only is closed again: half a call is not read. */
    fun start(helper: ICaptureHelper, micSource: Int = MediaRecorder.AudioSource.VOICE_COMMUNICATION, phone: Boolean = false): Boolean {
        stop() // the helper holds one capture: letting go of an older one later would end this one
        // No pipe: the phone has too many files open.
        val (read, write) = runCatching { ParcelFileDescriptor.createPipe() }.getOrNull() ?: return false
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
        val mine = opened { runCatching { helper.stopCapture() } }
        thread(name = "el-read-only", isDaemon = true) { ParcelFileDescriptor.AutoCloseInputStream(read).use { follow(it, mine) } }
        return true
    }

    /** The sound ends now: nothing said after this goes anywhere, whatever is still in the pipe. */
    fun stop() {
        take(null)?.close?.invoke()
    }

    /** [next] in the place of what was open, which only one caller gets. */
    @Synchronized
    private fun take(next: Opened?): Opened? = now.also { now = next }

    /** [mine] has ended by itself; false when it is not the open one any more. */
    @Synchronized
    private fun ended(mine: Opened): Boolean = (now === mine).also { if (it) now = null }

    /** Reads until the pipe ends or [stop]; whole 20 ms stereo frames only, so the two sides never swap. */
    internal fun follow(input: InputStream, mine: Opened) {
        val frames = DataInputStream(input)
        val block = ByteArray(Pcm.CAPTURE_RATE / 50 * 4)
        try {
            while (now === mine) {
                frames.readFully(block)
                if (now !== mine) break
                val both = Pcm.fromLittleEndianBytes(block, block.size)
                val (me, other) = Pcm.deinterleave(both)
                level(Levels.rms(me), Levels.rms(other))
                send(1, Pcm.toLittleEndianBytes(Pcm.downsample48To16(me)))
                send(2, Pcm.toLittleEndianBytes(Pcm.downsample48To16(other)))
                silence.feed(both)
                if (silence.farSilent()) oneSide()
            }
        } catch (_: IOException) {
            // The pipe ended: the helper is gone, or [stop] closed it.
        }
        if (ended(mine)) gone()
    }

    /** A start that worked. */
    internal fun opened(close: () -> Unit = {}): Opened = Opened(close).also { take(it) }
}
