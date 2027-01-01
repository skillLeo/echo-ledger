package com.echoledger.mobile.madad.after

import android.Manifest
import android.app.Notification
import android.app.NotificationManager
import androidx.work.WorkManager
import androidx.work.testing.TestListenableWorkerBuilder
import androidx.work.workDataOf
import com.echoledger.mobile.MainActivity
import com.echoledger.mobile.core.NotifyCategory
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.notify.NoticeWords
import com.echoledger.mobile.notify.Notifications
import com.echoledger.mobile.notify.ReadyWatchWorker
import com.echoledger.mobile.recording.LiveRecording
import com.echoledger.mobile.recording.RecordingService
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.shell.UiFlags
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.CoroutineStart
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.cancel
import kotlinx.coroutines.launch
import kotlinx.coroutines.runBlocking
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.robolectric.Shadows.shadowOf

/** "What now?" by itself: when it comes, what stands on the lock screen, and that a recording always goes first. */
class WhatNowTest : AppTest() {
    private val session = AfterSample.call("ready").call.id
    private val page = "/api/madad/calls/$session/page"
    private val came = mutableListOf<String>()
    private val watching = CoroutineScope(Dispatchers.Unconfined)

    @Before
    fun pair() {
        shadowOf(app).grantPermissions(Manifest.permission.POST_NOTIFICATIONS)
        runBlocking { app.pairLocally(server) }
        settings { it.copy(uiFlags = it.uiFlags + (UiFlags.CALL_PAGE to true)) }
        watching.launch(start = CoroutineStart.UNDISPATCHED) { WhatNow.comes.collect { came += it } }
    }

    @After
    fun quiet() {
        watching.cancel()
        RecordingService.live.value = LiveRecording()
    }

    private fun settings(change: (AppSettings) -> AppSettings) {
        runBlocking { app.graph.settings.update(change) }
        val wanted = runBlocking { app.graph.settings.current() }
        pumpUntil("the settings") { app.graph.liveSettings.value == wanted }
    }

    private fun serve(sample: String) = server.on("GET", page, FakeServer.json(200, AfterSample.json(sample)))

    private fun run(local: String? = null) {
        val future = TestListenableWorkerBuilder<WhatNowWorker>(app)
            .setInputData(workDataOf("session" to session, "local" to local, "round" to 0))
            .build()
            .startWork()
        pumpUntil("the worker") { future.isDone }
    }

    private fun asked() = server.requestsTo("GET", page).size

    private fun notices(): List<Notification> =
        app.getSystemService(NotificationManager::class.java).activeNotifications.map { it.notification }

    private fun title(notice: Notification) = notice.extras.getCharSequence("android.title").toString()

    private fun again() = WorkManager.getInstance(app).getWorkInfosForUniqueWork(WhatNowWorker.name(session)).get().size

    /** Everything that a notice says anywhere. */
    private fun said(notice: Notification): String {
        val here = listOf("android.title", "android.text", "android.bigText", "android.subText")
            .mapNotNull { notice.extras.getCharSequence(it) }
        return (here + listOfNotNull(notice.tickerText, notice.publicVersion?.let { said(it) })).joinToString(" ")
    }

    @Test
    fun `a call with a price asks once, with no name, no price and no day, and opens the page`() {
        serve("ready")
        run()
        val notice = notices().single()
        assertEquals("What now?", title(notice))
        val call = AfterSample.call("ready")
        for (secret in listOf(call.call.person, call.call.project, "3,200", "SAR", "40", "Thursday", "January", "Delivery")) {
            assertFalse("\"$secret\" on a lock screen", secret in said(notice))
        }
        assertTrue(said(notice).none { it.isDigit() })
        val opens = shadowOf(notice.contentIntent).savedIntent.getStringExtra(MainActivity.EXTRA_OPEN)
        assertEquals(AfterTarget.Call(session), AfterTarget.of(opens))
        assertEquals("the page may open where nothing else is open", listOf(session), came)
        run()
        assertEquals("once for each call", 1, came.size)
        assertEquals(1, asked())
    }

    @Test
    fun `it takes the place of Transcript ready`() {
        for (key in listOf("local-1", "ready:$session")) {
            Notifications.activity(app, key, "Transcript ready", "Call with Acme", session, category = NotifyCategory.TRANSCRIPTION)
        }
        assertEquals(2, notices().size)
        serve("ready")
        run(local = "local-1")
        assertEquals(listOf("What now?"), notices().map(::title))
        assertTrue("and the poll of Activity does not say it again", session in ReadyWatchWorker.notified(app))
        assertTrue(WhatNow.stands(app, session))
        WhatNow.opened(app, session)
        assertFalse(WhatNow.stands(app, session))
    }

    @Test
    fun `a call whose person signs out while the server answers is nobody's`() {
        server.on("GET", page) {
            runBlocking { app.graph.settings.clearPairing() }
            FakeServer.json(200, AfterSample.json("ready"))
        }
        run()
        assertEquals(1, asked())
        assertTrue(notices().isEmpty() && came.isEmpty())
    }

    @Test
    fun `while something is recorded nothing is asked, read or shown`() {
        serve("ready")
        RecordingService.live.value = LiveRecording(active = true)
        run()
        assertEquals(0, asked())
        assertTrue(notices().isEmpty() && came.isEmpty())
        assertEquals("it comes back after the recording", 1, again())
        RecordingService.live.value = LiveRecording()
        run()
        assertEquals(1, notices().size)
    }

    @Test
    fun `with the switch off nothing of it is there`() {
        settings { it.copy(uiFlags = it.uiFlags - UiFlags.CALL_PAGE) }
        serve("ready")
        WhatNow.uploaded(app, "local-1", session)
        assertEquals("no work", 0, again())
        run()
        assertEquals(0, asked())
        assertTrue(notices().isEmpty())
    }

    @Test
    fun `an upload asks later, never at once`() {
        WhatNow.uploaded(app, "local-1", session)
        assertEquals(1, again())
        assertEquals(0, asked())
    }

    @Test
    fun `an imported file or a voice note gives the notice, and no page by itself`() {
        server.on("GET", page, FakeServer.json(200, AfterSample.json("ready").replace("\"is_call\": true", "\"is_call\": false")))
        run()
        assertEquals("What now?", title(notices().single()))
        assertTrue(came.isEmpty())
    }

    @Test
    fun `a private call and one that is gone say nothing`() {
        serve("keep")
        run()
        assertTrue(notices().isEmpty() && came.isEmpty())
        assertEquals(0, again())
        server.on("GET", page, FakeServer.json(404, """{"message":"Not found"}"""))
        run()
        assertTrue(notices().isEmpty())
        assertEquals(0, again())
    }

    @Test
    fun `a line that broke is asked again later`() {
        server.on("GET", page, FakeServer.json(500, """{"message":"Server error"}"""))
        run()
        assertTrue(notices().isEmpty())
        assertEquals(1, again())
    }

    @Test
    fun `it is said in the language of the account`() {
        settings { it.copy(accountLanguage = "ur") }
        serve("ready")
        run()
        assertEquals("drawn from the right, as every notice in Urdu", NoticeWords.RLM + "اب کیا کریں؟", title(notices().single()))
        assertEquals("ur", server.requestsTo("GET", page).last().url.queryParameter("lang"))
    }

    @Test
    fun `the switch of the notices holds the notice back, not the page`() {
        settings { it.copy(notifyOff = it.notifyOff + NotifyCategory.TRANSCRIPTION.key) }
        serve("ready")
        run()
        assertTrue(notices().isEmpty())
        assertEquals(listOf(session), came)
    }

    @Test
    fun `when it asks follows what was chosen`() {
        val price = AfterSample.call("ready")
        val none = price.copy(hasPrice = false)
        assertEquals(Turn.Ask, WhatNow.turn(price, Asks.WithPrice))
        assertEquals(Turn.Never, WhatNow.turn(none, Asks.WithPrice))
        assertEquals(Turn.Ask, WhatNow.turn(none, Asks.Always))
        for (one in listOf(price, none)) assertEquals(Turn.Never, WhatNow.turn(one, Asks.Never))
        assertEquals("a private call is never asked about", Turn.Never, WhatNow.turn(AfterSample.call("keep"), Asks.Always))
        assertEquals("nobody read it yet", Turn.Later, WhatNow.turn(CallPage(CallPage.Talk("s1"), later = true), Asks.Always))
        assertEquals("nobody will read it by itself", Turn.Never, WhatNow.turn(CallPage(CallPage.Talk("s1")), Asks.Always))
        assertEquals("one that went out", Turn.Never, WhatNow.turn(AfterSample.call("sent"), Asks.Always))
    }

    @Test
    fun `what was chosen and which calls are done stay on the phone`() {
        assertEquals("only with a price or a date, until they choose", Asks.WithPrice, AfterMemory(app).asks)
        AfterMemory(app).asks = Asks.Never
        assertEquals(Asks.Never, AfterMemory(app).asks)
        assertFalse(AfterMemory(app).isDone("a"))
        for (n in 1..150) AfterMemory(app).done("call-$n")
        assertTrue(AfterMemory(app).isDone("call-150"))
        assertFalse("the oldest are forgotten", AfterMemory(app).isDone("call-1"))
    }

    @Test
    fun `only an id opens a page`() {
        assertEquals(AfterTarget.Call("01ABC"), AfterTarget.of("what-now:01ABC"))
        assertEquals(AfterTarget.Page("01ABC"), AfterTarget.of("page-answer:01ABC"))
        for (bad in listOf(null, "", "what-now:", "what-now:../settings", "what-now:a b", "page-answer:a/b", "session:01ABC")) {
            assertNull("$bad", AfterTarget.of(bad))
        }
    }
}
