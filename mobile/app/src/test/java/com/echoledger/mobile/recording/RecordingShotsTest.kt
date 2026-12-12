package com.echoledger.mobile.recording

import android.net.Uri
import com.echoledger.mobile.calls.CallPictures
import com.echoledger.mobile.calls.CallShot
import com.echoledger.mobile.calls.Decisions
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.storeRecording
import java.io.File
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** The screenshots kept per recording for the recording page's "2 screenshots from this call" (MOM-03). */
class RecordingShotsTest : AppTest() {
    private fun shot(n: Int, at: Long = 1_000L * n) = Shot(Uri.parse("content://media/external_primary/images/media/$n"), at, 500L * n)

    @Test
    fun `screenshots are kept per recording, in time order, read without a context`() {
        RecordingShots.add(app, "rec-a", shot(2))
        RecordingShots.add(app, "rec-b", shot(9))
        RecordingShots.add(app, "rec-a", shot(1))

        assertEquals(listOf(shot(1), shot(2)), RecordingShots.forRecording("rec-a"))
        assertEquals(listOf(shot(9)), RecordingShots.forRecording("rec-b"))
        assertEquals(emptyList<Shot>(), RecordingShots.forRecording("rec-none"))
        val json = File(app.filesDir, "recording-shots.json").readText()
        assertTrue(json, json.contains("\"offsetMs\":500") && json.contains("rec-a") && json.contains("content://media/"))
    }

    @Test
    fun `the application attaches its context as it starts, so a new process reads what was saved`() {
        RecordingShots.add(app, "rec-a", shot(1))
        // A later process: only the file is left, and the application attached its context on start.
        RecordingShots.attach(app)

        assertEquals(listOf(shot(1)), RecordingShots.forRecording("rec-a"))
        assertEquals(Uri.parse("content://media/external_primary/images/media/1"), RecordingShots.forRecording("rec-a").single().uri)
    }

    @Test
    fun `forgetting a recording leaves the others`() {
        RecordingShots.add(app, "rec-a", shot(1))
        RecordingShots.add(app, "rec-b", shot(2))

        RecordingShots.forget(app, "rec-a")

        assertEquals(emptyList<Shot>(), RecordingShots.forRecording("rec-a"))
        assertEquals(listOf(shot(2)), RecordingShots.forRecording("rec-b"))
    }

    /**
     * The store deletes on the main thread, so forgetting never touches the file there: the list is gone at once for
     * anyone who asks, the file follows on a thread of its own, and a picture whose answer comes after is not kept.
     */
    @Test
    fun `forgetting is at once for readers, writes the file off the main thread, and a late picture is not kept`() {
        RecordingShots.add(app, "rec-a", shot(1))
        RecordingShots.add(app, "rec-b", shot(2))
        val file = File(app.filesDir, "recording-shots.json")
        val before = file.readText()
        // The file's own thread waits for the list while this one holds it: what forget wrote here would show now.
        val writtenHere = synchronized(RecordingShots) {
            RecordingShots.forget(app, "rec-a")
            file.readText() != before
        }
        assertFalse("the file is not written on the caller's thread", writtenHere)

        assertEquals("gone at once", emptyList<Shot>(), RecordingShots.forRecording("rec-a"))
        assertEquals(listOf(shot(2)), RecordingShots.forRecording("rec-b"))
        assertFalse("a picture that comes after is not kept", RecordingShots.add(app, "rec-a", shot(3)))
        assertEquals(emptyList<Shot>(), RecordingShots.forRecording("rec-a"))
        RecordingShots.drain()
        val json = file.readText()
        assertTrue(json, !json.contains("rec-a") && json.contains("rec-b"))
        // A new start reads the file, where it is gone too.
        RecordingShots.attach(app)
        assertEquals(emptyList<Shot>(), RecordingShots.forRecording("rec-a"))
        assertTrue(RecordingShots.add(app, "rec-c", shot(4)))
    }

    @Test
    fun `a damaged file reads as no screenshots and is written whole again`() {
        File(app.filesDir, "recording-shots.json").writeText("{not json")

        assertEquals(emptyList<Shot>(), RecordingShots.forRecording("rec-a"))
        RecordingShots.add(app, "rec-a", shot(1))
        assertEquals(listOf(shot(1)), RecordingShots.forRecording("rec-a"))
    }

    @Test
    fun `it keeps at most its limits, dropping the oldest`() {
        repeat(RecordingShots.MAX_PER_RECORDING + 3) { RecordingShots.add(app, "busy", shot(it + 1)) }
        val kept = RecordingShots.forRecording("busy")
        assertEquals(RecordingShots.MAX_PER_RECORDING, kept.size)
        assertEquals(4_000L, kept.first().timeMs)

        repeat(RecordingShots.MAX_RECORDINGS) { RecordingShots.add(app, "rec-$it", shot(1, at = 10_000_000L + it)) }
        assertEquals("the recording with the oldest screenshots went", emptyList<Shot>(), RecordingShots.forRecording("busy"))
        assertEquals(1, RecordingShots.forRecording("rec-0").size)
    }

    @Test
    fun `a recording deleted for good loses its list, an Undo or an upload keeps it`() {
        // Discard: the list stays while Undo can bring the call back, and goes with the call once that time is over.
        app.storeRecording(id = "call-1", state = "pending_decision")
        RecordingShots.add(app, "call-1", shot(1))
        runBlocking { Decisions.discardLater(app, "call-1") }
        assertEquals("kept during Undo", listOf(shot(1)), RecordingShots.forRecording("call-1"))
        runBlocking { Decisions.finishDiscard(app, "call-1") }
        assertNull("deleted for good", app.graph.recordings.get("call-1"))
        assertEquals(emptyList<Shot>(), RecordingShots.forRecording("call-1"))

        // Undo first: the delete finds the call back and leaves it, with its list.
        app.storeRecording(id = "call-2", state = "pending_decision")
        RecordingShots.add(app, "call-2", shot(2))
        runBlocking { Decisions.discardLater(app, "call-2") }
        assertNotNull(runBlocking { Decisions.undoDiscard(app, "call-2") })
        runBlocking { Decisions.finishDiscard(app, "call-2") }
        assertNotNull("still here", app.graph.recordings.get("call-2"))
        assertEquals(listOf(shot(2)), RecordingShots.forRecording("call-2"))

        // A Delete of one never sent (the Library's or Stop and delete's end) goes through the same store path.
        app.storeRecording(id = "call-3", state = "queued")
        RecordingShots.add(app, "call-3", shot(3))
        app.graph.recordings.delete("call-3")
        assertEquals(emptyList<Shot>(), RecordingShots.forRecording("call-3"))

        // Sent: the server has the recording now, so only the phone's copy goes and the list stays.
        app.storeRecording(id = "call-4", state = "uploading")
        RecordingShots.add(app, "call-4", shot(4))
        assertNotNull(app.graph.recordings.deleteIf("call-4", uploaded = true) { true })
        assertNull(app.graph.recordings.get("call-4"))
        assertEquals(listOf(shot(4)), RecordingShots.forRecording("call-4"))
        assertEquals("the other lists are untouched", listOf(shot(2)), RecordingShots.forRecording("call-2"))
    }

    /**
     * MOM-03's recording page asks for a call's own pictures by the phone's id for it, or by the client reference its
     * copy went with: a copy sent again goes with a new one, and the pill's pictures are still found.
     */
    @Test
    fun `a call's own pictures for the recording page, by the phone's id or the reference a copy sent again went with`() {
        app.storeRecording(id = "rec-a")
        app.graph.recordings.save(checkNotNull(app.graph.recordings.get("rec-a")).copy(clientRef = "ref-again"))
        RecordingShots.add(app, "rec-a", shot(1))
        val ours = CallPictures.ours
        val expected = listOf(CallShot(shot(1).uri, shot(1).timeMs, shot(1).offsetMs))

        assertEquals(expected, ours.forRecording("rec-a"))
        assertEquals(expected, ours.forRecording("ref-again"))
        assertEquals("another phone's recording", emptyList<CallShot>(), ours.forRecording("ref-elsewhere"))
    }
}
