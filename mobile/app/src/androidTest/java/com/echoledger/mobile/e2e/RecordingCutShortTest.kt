/*
 * A recording whose app is ended in the middle, on a real Android: no server needed. The outside script runs phase record,
 * ends the process (kill -9) or the whole phone (a reset without warning) while it records, and then runs phase verify:
 *
 *     am instrument -w -e phase record -e class ...RecordingCutShortTest com.echoledger.mobile.debug.test/...
 *     (files/cut-short holds how much sound was recorded so far, in ms; the process is ended from outside)
 *     am instrument -w -e phase verify -e lost 2500 -e class ...RecordingCutShortTest com.echoledger.mobile.debug.test/...
 *
 * lost is the most sound, in ms, that may be missing at the end: next to none when the process ends, what was recorded
 * since the last write-through (UnfinishedRecordings.EVERY_MS) when the phone does.
 */
package com.echoledger.mobile.e2e

import android.media.MediaCodec
import android.media.MediaExtractor
import android.media.MediaFormat
import android.util.Log
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import com.echoledger.mobile.EchoLedgerApp
import com.echoledger.mobile.calls.SavedAfterClose
import com.echoledger.mobile.data.LocalRecording
import com.echoledger.mobile.e2e.support.ScriptDriven
import com.echoledger.mobile.recording.OpusOggEncoder
import com.echoledger.mobile.recording.Pcm
import com.echoledger.mobile.recording.RunningNote
import com.echoledger.mobile.recording.UnfinishedRecordings
import java.io.File
import java.io.FileOutputStream
import kotlin.math.PI
import kotlin.math.abs
import kotlin.math.sin
import kotlin.math.sqrt
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Assume.assumeTrue
import org.junit.FixMethodOrder
import org.junit.Test
import org.junit.runner.RunWith
import org.junit.runners.MethodSorters

/** What is recorded when the process or the phone ends is there at the next start, playable to the last second or two. */
@ScriptDriven
@RunWith(AndroidJUnit4::class)
@FixMethodOrder(MethodSorters.NAME_ASCENDING)
class RecordingCutShortTest {
    private val app = InstrumentationRegistry.getInstrumentation().targetContext.applicationContext as EchoLedgerApp
    private val arguments = InstrumentationRegistry.getArguments()
    private val progress = File(app.filesDir, "cut-short")

    /** The two kinds of file EchoLedger writes: a voice note on one track, a call on two. */
    private val kinds = listOf(1, 2)

    @Test
    fun phase1_recordUntilTheProcessIsEnded() {
        assumeTrue("run through the outside script (phase=record)", arguments.getString("phase") == "record")
        val started = System.currentTimeMillis()
        val runs = kinds.map { tracks ->
            val id = "cut-$tracks"
            val encoder = OpusOggEncoder(UnfinishedRecordings.begin(app, id), Pcm.CAPTURE_RATE, tracks)
            UnfinishedRecordings.watch(app, id) { RunningNote(id, "voice_note", startedAtMs = started, channels = tracks) }
            encoder to tracks
        }
        val step = 100L
        var ms = 0L
        while (ms < LONGEST_MS) {
            runs.forEach { (encoder, tracks) -> encoder.feed(tone(ms, step, tracks)) }
            ms += step
            if (ms % 500 == 0L) {
                val next = File(app.filesDir, "cut-short.tmp")
                FileOutputStream(next).use {
                    it.write("$ms\n".toByteArray())
                    it.fd.sync()
                }
                check(next.renameTo(progress))
            }
            Thread.sleep((started + ms - System.currentTimeMillis()).coerceAtLeast(0))
        }
        fail("nobody ended the process within ${LONGEST_MS / 1000} s")
    }

    @Test
    fun phase2_theRecordingsAreThereAndPlay() {
        assumeTrue("run through the outside script (phase=verify)", arguments.getString("phase") == "verify")
        val recorded = progress.readText().trim().toLong()
        val lost = arguments.getString("lost", "2500").toLong()
        // The app's own start saves them; nothing here asks it to.
        val deadline = System.currentTimeMillis() + 60_000
        while (app.graph.recordings.all().size < kinds.size && System.currentTimeMillis() < deadline) Thread.sleep(250)
        val saved = app.graph.recordings.all().associateBy { it.id }
        assertEquals(kinds.map { "cut-$it" }.toSet(), saved.keys)

        for (tracks in kinds) {
            val rec = saved.getValue("cut-$tracks")
            assertEquals(tracks, rec.channels)
            assertTrue("it says it was saved after the app closed", SavedAfterClose.has(app, rec.id))
            assertTrue("$tracks: ${rec.durationMs} of $recorded ms were kept", rec.durationMs >= recorded - lost)
            val heard = play(rec)
            val figures = "recorded $recorded ms, kept ${rec.durationMs}, played ${heard.ms}, level ${heard.level}"
            Log.i("RecordingCutShort", "tracks $tracks: $figures")
            assertEquals(tracks, heard.tracks)
            assertTrue("$tracks: played ${heard.ms} of ${rec.durationMs} ms", abs(heard.ms - rec.durationMs) <= 100)
            assertTrue("$tracks: the tone is in it: ${heard.level}", heard.level in 0.10..0.20)
        }
        assertFalse("no plain sound stays behind", File(app.noBackupFilesDir, "recording-now").list().orEmpty().any { it.endsWith(".ogg") })
        app.graph.recordings.all().forEach { app.graph.recordings.delete(it.id) }
        progress.delete()
    }

    private class Heard(val ms: Long, val tracks: Int, val level: Double)

    /** Android's own player reads it to its end: how long it is, on how many tracks, and how loud. */
    private fun play(rec: LocalRecording): Heard {
        val plain = File(app.cacheDir, "${rec.id}.ogg")
        plain.writeBytes(app.graph.recordings.readSlice(rec.id, 0, rec.plainSize.toInt()))
        val extractor = MediaExtractor().apply { setDataSource(plain.path) }
        extractor.selectTrack(0)
        val format = extractor.getTrackFormat(0)
        val tracks = format.getInteger(MediaFormat.KEY_CHANNEL_COUNT)
        val codec = MediaCodec.createDecoderByType(format.getString(MediaFormat.KEY_MIME)!!)
        codec.configure(format, null, null, 0)
        codec.start()
        val info = MediaCodec.BufferInfo()
        var samples = 0L
        var squares = 0.0
        var fed = false
        while (info.flags and MediaCodec.BUFFER_FLAG_END_OF_STREAM == 0) {
            val input = if (fed) -1 else codec.dequeueInputBuffer(10_000)
            if (input >= 0) {
                val size = extractor.readSampleData(codec.getInputBuffer(input)!!, 0)
                fed = size < 0
                codec.queueInputBuffer(
                    input,
                    0,
                    size.coerceAtLeast(0),
                    extractor.sampleTime.coerceAtLeast(0),
                    if (fed) MediaCodec.BUFFER_FLAG_END_OF_STREAM else 0
                )
                if (!fed) extractor.advance()
            }
            val output = codec.dequeueOutputBuffer(info, 10_000)
            if (output >= 0) {
                val sound = codec.getOutputBuffer(output)!!.order(java.nio.ByteOrder.LITTLE_ENDIAN).asShortBuffer()
                repeat(info.size / 2) {
                    val v = sound.get() / 32768.0
                    squares += v * v
                }
                samples += info.size / 2
                codec.releaseOutputBuffer(output, false)
            }
        }
        codec.release()
        extractor.release()
        plain.delete()
        return Heard(samples / tracks * 1000 / Pcm.CAPTURE_RATE, tracks, sqrt(squares / samples.coerceAtLeast(1)))
    }

    private fun tone(fromMs: Long, ms: Long, tracks: Int): ByteArray {
        val first = fromMs * Pcm.CAPTURE_RATE / 1000
        val frames = (ms * Pcm.CAPTURE_RATE / 1000).toInt()
        return Pcm.toLittleEndianBytes(
            ShortArray(frames * tracks) { i ->
                (sin(2 * PI * 440 * (first + i / tracks) / Pcm.CAPTURE_RATE) * 0.2 * 32767).toInt().toShort()
            }
        )
    }

    private companion object {
        const val LONGEST_MS = 120_000L
    }
}
