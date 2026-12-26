package com.echoledger.mobile.readonly

import android.app.Notification
import android.content.ComponentName
import android.os.Process
import android.provider.Settings
import android.service.notification.StatusBarNotification
import com.echoledger.mobile.calls.CallSightings
import com.echoledger.mobile.calls.MissedRecordingWorker
import com.echoledger.mobile.calls.PhoneAppRecordings
import com.echoledger.mobile.calls.PhoneAppRecordings.LogCall
import com.echoledger.mobile.calls.PhoneAppRecordings.MediaFile
import com.echoledger.mobile.notify.CallerNameListener
import com.echoledger.mobile.recording.CallJournal
import com.echoledger.mobile.recording.CaptureLog
import com.echoledger.mobile.recording.CaptureProblems
import com.echoledger.mobile.recording.JournalIo
import com.echoledger.mobile.testsupport.AppTest
import java.io.ByteArrayInputStream
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.robolectric.Robolectric

/** The phone's own lists of calls hold nothing of one that is read only: not its app, not its time, not its length. */
class ReadOnlyTracesTest : AppTest() {
    private val min = 60_000L

    /** After the journal began and the choices reached it. */
    private var t = 0L

    @Before
    fun records() {
        runBlocking { app.graph.settings.update { it.copy(autoRecordArmed = true, phoneCalls = "always") } }
        // Notification access, so app calls are looked for too.
        Settings.Secure.putString(
            app.contentResolver,
            "enabled_notification_listeners",
            ComponentName(app, CallerNameListener::class.java).flattenToString()
        )
        CaptureLog.clear(app)
        CaptureProblems.clear(app)
        t = System.currentTimeMillis() + 2_000
    }

    /** WhatsApp's own call notification, as the listener hears of it. */
    private fun rings() {
        val call = Notification.Builder(app, "calls").setCategory(Notification.CATEGORY_CALL).setUsesChronometer(true)
            .setWhen(System.currentTimeMillis()).setContentText("Ongoing voice call").build()

        @Suppress("DEPRECATION")
        val shown = StatusBarNotification("com.whatsapp", "com.whatsapp", 7, null, 10_200, 0, 0, call, Process.myUserHandle(), 0)
        Robolectric.buildService(CallerNameListener::class.java).create().get().onNotificationPosted(shown)
        JournalIo.flush()
    }

    /** The log hears of it first; the journal's own work may wait for a second. */
    private fun aCall(id: String, journalWaitsMs: Long = 0) {
        CaptureLog.add(app, "call started", "WhatsApp")
        Thread.sleep(journalWaitsMs)
        CallJournal.seen(app, id, "whatsapp", CallJournal.Seen.HELPER)
        CallJournal.stage(app, id, CallJournal.Stage.ARMED, "helper ready")
        rings()
    }

    private fun stands(): Triple<Int, List<String>, Int> {
        JournalIo.flush()
        return Triple(CaptureLog.lines(app).size, CallJournal.book(app).calls.map { it.id }, CallSightings.all(app).size)
    }

    @Test
    fun `nothing is written of it, and what stands there already goes`() {
        aCall("before")
        CallJournal.ended(app, "before")
        CallSightings.update(app) { CallSightings.ended(it, "com.whatsapp", System.currentTimeMillis()) }
        assertEquals(Triple(1, listOf("before"), 1), stands())
        Thread.sleep(3_100) // a call before this one is over for longer than the journal ever waits
        aCall("read", journalWaitsMs = 1_100)
        assertEquals(Triple(2, listOf("before", "read"), 2), stands())
        // Chosen in the middle of the call.
        assertTrue(ReadOnlyTraces.begin(app))
        assertTrue(ReadOnlyTraces.quiet && ReadOnlyNote.of(app).wasQuiet())
        assertEquals("the one before stays", Triple(1, listOf("before"), 1), stands())
        aCall("read")
        CallJournal.finish(app, "read", CallJournal.Result.NOT_WANTED)
        CaptureProblems.record(app, "Call capture could not start: marker")
        assertEquals(Triple(1, listOf("before"), 1), stands())
        assertNull(CaptureProblems.load(app))
        // The next call is as always.
        assertTrue(ReadOnlyTraces.over(app))
        assertFalse(ReadOnlyTraces.quiet || ReadOnlyNote.of(app).wasQuiet())
        aCall("next")
        assertEquals(Triple(2, listOf("before", "next"), 2), stands())
    }

    @Test
    fun `nobody misses its recording, not during it and not after it`() {
        fun looks(atMs: Long) = runBlocking { MissedRecordingWorker.detect(app, atMs) }.map { it.app }
        val seen = listOf("whatsapp" to t, "zoom" to t + 60 * min).map { (which, at) ->
            CallSightings.Seen(which, at, at + 5 * min, if (which == "zoom") "us.zoom.videomeetings" else "com.whatsapp")
        }
        ReadOnlyTraces.begin(app, t)
        CallSightings.update(app) { seen.take(1) }
        assertEquals(emptyList<String>(), looks(t + 10 * min))
        ReadOnlyTraces.over(app, t + 6 * min)
        assertEquals("also from the phone's own call list", emptyList<String>(), looks(t + 20 * min))
        CallSightings.update(app) { seen }
        assertEquals("a call after it is missed as always", listOf("zoom"), looks(t + 80 * min))
    }

    @Test
    fun `the Phone app's own recording of it is never brought in, however short the call was`() {
        val call = LogCall(t, 30, "+923001234567", "Omar Khan", incoming = true)
        val end = call.dateMs + 38_000
        val file = MediaFile(1, "Call recording 1.m4a", "Recordings/Call/", end, 30_000, end, "com.samsung.android.dialer", 4_000)
        val store = object : PhoneAppRecordings.Sources {
            override fun files(sinceMs: Long) = listOf(file)

            override fun calls(sinceMs: Long) = listOf(call)

            override fun reload(file: MediaFile) = file

            override fun open(file: MediaFile) = ByteArrayInputStream(ByteArray(4_000))

            override fun thisPhone() = PhoneAppRecordings.ThisPhone("samsung", null, isSystemApp = { true })
        }

        fun brought(atMs: Long) = runBlocking { PhoneAppRecordings.run(app, store, atMs) }.imported.size
        ReadOnlyTraces.begin(app, t)
        assertEquals("while it is read", 0, brought(t + 3 * min))
        ReadOnlyTraces.over(app, t + min)
        assertEquals("after it", 0, brought(t + 3 * min))
        // The same call, had nobody chosen "Read only": this test sees one that is brought in.
        CallJournal.update(app) { it.copy(quietUntil = 0) }
        assertEquals(1, brought(t + 3 * min))
    }

    @Test
    fun `after a crash it stays silent, but not over a start of the phone and not for half a day`() {
        ReadOnlyNote.of(app).keepQuiet(true)
        val now = System.currentTimeMillis()
        ReadOnlyTraces.appStarts(app, now + 5 * min, upMs = 60 * min)
        assertTrue(ReadOnlyTraces.quiet)
        ReadOnlyTraces.appStarts(app, now + 5 * min, upMs = min)
        assertFalse("the phone was started since", ReadOnlyTraces.quiet || ReadOnlyNote.of(app).wasQuiet())
        assertEquals("what was read is still not looked for", now + 5 * min, CallJournal.book(app).quietUntil)
        ReadOnlyNote.of(app).keepQuiet(true)
        ReadOnlyTraces.appStarts(app, System.currentTimeMillis() + ReadOnlyTraces.MOST_MS, upMs = Long.MAX_VALUE)
        assertFalse("nobody saw its end", ReadOnlyTraces.quiet)
        ReadOnlyTraces.appStarts(app)
        assertFalse("nothing was read", ReadOnlyTraces.quiet)
    }

    @Test
    fun `it ends only when it is told, so no call is missed that nobody saw the end of`() {
        assertTrue(ReadOnlyTraces.begin(app, System.currentTimeMillis() - ReadOnlyTraces.MOST_MS - min))
        assertTrue("the end was not told yet", ReadOnlyTraces.quiet)
        assertEquals(0L, CallJournal.book(app).quietUntil)
        ReadOnlyTraces.over(app, t)
        assertFalse(ReadOnlyTraces.quiet)
        assertEquals(t, CallJournal.book(app).quietUntil)
    }
}
