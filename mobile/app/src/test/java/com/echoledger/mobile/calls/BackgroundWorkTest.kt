package com.echoledger.mobile.calls

import android.app.NotificationManager
import android.content.Intent
import androidx.work.NetworkType
import androidx.work.WorkInfo
import androidx.work.WorkManager
import com.echoledger.mobile.data.SegmentDto
import com.echoledger.mobile.net.UploadWorker
import com.echoledger.mobile.notify.Notifications
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.awaitAppIdle
import com.echoledger.mobile.testsupport.awaitJobOver
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.peekRecording
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.somebodyIsHere
import com.echoledger.mobile.testsupport.storeRecording
import com.echoledger.mobile.widget.WidgetState
import com.echoledger.mobile.widget.WidgetStateStore
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.launch
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertSame
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.Shadows.shadowOf

/** Scheduling, notifications, the post-call decision receiver, the widget cache and the API client cache. */
class BackgroundWorkTest : AppTest() {
    private fun infos(id: String) = WorkManager.getInstance(app).getWorkInfosForUniqueWork("upload-$id").get(10, TimeUnit.SECONDS)

    // ---- upload scheduling ---------------------------------------------------------------------------------------------------

    @Test
    fun `enqueue schedules one upload that waits for a network connection`() {
        UploadWorker.enqueue(app, "rec-1")

        val work = infos("rec-1").single()
        assertEquals(WorkInfo.State.ENQUEUED, work.state)
        assertEquals(NetworkType.CONNECTED, work.constraints.requiredNetworkType)
    }

    @Test
    fun `enqueue twice keeps the first request so a running upload is never duplicated`() {
        UploadWorker.enqueue(app, "rec-1")
        val first = infos("rec-1").single().id

        UploadWorker.enqueue(app, "rec-1")

        assertEquals(listOf(first), infos("rec-1").map { it.id })
    }

    @Test
    fun `retryNow replaces a request that is waiting out its back-off`() {
        UploadWorker.enqueue(app, "rec-1")
        val first = infos("rec-1").single().id

        UploadWorker.retryNow(app, "rec-1")
        pumpUntil("the replacement request") { infos("rec-1").any { it.id != first && it.state == WorkInfo.State.ENQUEUED } }

        val all = infos("rec-1")
        val current = all.single { it.state == WorkInfo.State.ENQUEUED }
        assertTrue(current.id != first)
        assertTrue("the replaced request is cancelled or removed", all.none { it.id == first && it.state != WorkInfo.State.CANCELLED })
    }

    @Test
    fun `different recordings are scheduled independently`() {
        UploadWorker.enqueue(app, "a")
        UploadWorker.enqueue(app, "b")
        val firstA = infos("a").single().id
        UploadWorker.retryNow(app, "a")
        pumpUntil("the replacement request") { infos("a").any { it.id != firstA && it.state == WorkInfo.State.ENQUEUED } }

        assertEquals(1, infos("b").size)
        assertEquals(WorkInfo.State.ENQUEUED, infos("b").single().state)
    }

    // ---- notifications ------------------------------------------------------------------------------------------------------

    @Test
    fun `the notification channels are calm, and the post-call question is a silent heads-up`() {
        val manager = app.getSystemService(NotificationManager::class.java)

        assertEquals(NotificationManager.IMPORTANCE_LOW, manager.getNotificationChannel(Notifications.CHANNEL_RECORDING).importance)
        assertEquals(NotificationManager.IMPORTANCE_HIGH, manager.getNotificationChannel(Notifications.CHANNEL_DECISIONS).importance)
        assertNull("the empty Status channel is gone", manager.getNotificationChannel(Notifications.OLD_CHANNEL_STATUS))
        assertNull("no sound for the post-call question", manager.getNotificationChannel(Notifications.CHANNEL_DECISIONS).sound)
        assertFalse(manager.getNotificationChannel(Notifications.CHANNEL_DECISIONS).shouldVibrate())
        assertFalse(manager.getNotificationChannel(Notifications.CHANNEL_RECORDING).canShowBadge())
    }

    @Test
    fun `the recording notification is ongoing and can be stopped from the shade`() {
        val notification = Notifications.recording(app, "Recording", "Microphone")

        assertTrue(notification.flags and android.app.Notification.FLAG_ONGOING_EVENT != 0)
        assertEquals(listOf("Pause", "Stop", "Discard"), notification.actions.map { it.title.toString() })
        assertEquals("Recording", shadowOf(notification).contentTitle.toString())
    }

    @Test
    fun `the armed notification offers recording now and turning off`() {
        val notification = Notifications.armed(app)

        assertEquals(listOf("Record now", "Turn off"), notification.actions.map { it.title.toString() })
        assertEquals("Ready to record WhatsApp calls", shadowOf(notification).contentTitle.toString())
        // Ask me is the default since 2.0.5: the card after the call.
        assertEquals("Calls are recorded automatically; you decide after each call.", shadowOf(notification).contentText.toString())
        listOf(com.echoledger.mobile.calls.CallChoice.TRANSCRIBE, com.echoledger.mobile.calls.CallChoice.AUDIO).forEach {
            val noQuestion = Notifications.armed(app, afterEachCall = it)
            assertEquals(it, "Calls are recorded and kept automatically.", shadowOf(noQuestion).contentText.toString())
        }
    }

    @Test
    fun `with Don't record calls the armed notification says plainly that calls are not recorded`() {
        listOf(true, false).forEach { ready ->
            val off = Notifications.armed(app, ready = ready, afterEachCall = com.echoledger.mobile.calls.CallChoice.OFF)
            val words = "${shadowOf(off).contentTitle} ${shadowOf(off).contentText}"
            assertEquals("Automatic call recording is off", shadowOf(off).contentTitle.toString())
            assertEquals("After each call: Don't record calls.", shadowOf(off).contentText.toString())
            assertTrue(words, listOf("Ready to record", "are recorded").none { it in words })
        }
    }

    @Test
    fun `the post-call question is a heads-up with Keep and Discard and can be withdrawn`() {
        shadowOf(app).grantPermissions(android.Manifest.permission.POST_NOTIFICATIONS)
        app.somebodyIsHere(server)
        val rec = app.storeRecording(
            id = "rec-1",
            state = "pending_decision",
            durationMs = 125_000,
            liveSegments = listOf(SegmentDto(2, "Client", 400, 1_200, "Thanks for calling back"))
        )
        Notifications.showSaveDecision(app, rec, clientName = "Acme")
        val manager = shadowOf(app.getSystemService(NotificationManager::class.java))

        val posted = manager.allNotifications.single()
        assertEquals(Notifications.CHANNEL_DECISIONS, posted.channelId)
        assertEquals("Save this recording?", shadowOf(posted).contentTitle.toString())
        assertEquals("WhatsApp call · 2:05 · Acme", shadowOf(posted).contentText.toString())
        assertEquals(listOf("Transcribe", "Save audio only", "Delete"), posted.actions.map { it.title.toString() })
        assertEquals(10_000L, posted.timeoutAfter)
        assertTrue(
            posted.extras.getCharSequence(android.app.Notification.EXTRA_BIG_TEXT).toString().endsWith("Client: Thanks for calling back")
        )
        assertEquals("Save this recording?", posted.publicVersion.extras.getCharSequence(android.app.Notification.EXTRA_TITLE).toString())

        Notifications.cancelDecision(app, "rec-1")
        assertTrue(manager.allNotifications.isEmpty())
    }

    @Test
    fun `the post-call question goes after ten seconds, when the audio only is kept`() {
        shadowOf(app).grantPermissions(android.Manifest.permission.POST_NOTIFICATIONS)
        val rec = app.storeRecording(id = "rec-1", state = "pending_decision", sourceApp = "voice_note", durationMs = 42_000)
        Notifications.showSaveDecision(app, rec, clientName = null)

        val posted = shadowOf(app.getSystemService(NotificationManager::class.java)).allNotifications.single()
        assertEquals("Voice note · 0:42", shadowOf(posted).contentText.toString())
        assertEquals(DecisionTimeoutWorker.WINDOW_SECONDS * 1000, posted.timeoutAfter)
    }

    @Test
    fun `without the notification permission the question stays in the app only`() {
        shadowOf(app).denyPermissions(android.Manifest.permission.POST_NOTIFICATIONS)
        val rec = app.storeRecording(id = "rec-1", state = "pending_decision")
        Notifications.showSaveDecision(app, rec, clientName = null)

        assertTrue(shadowOf(app.getSystemService(NotificationManager::class.java)).allNotifications.isEmpty())
    }

    @Test
    fun `the heads-up channel replaces the old quiet decisions channel`() {
        Notifications.createChannels(app)
        val manager = app.getSystemService(NotificationManager::class.java)

        assertEquals(NotificationManager.IMPORTANCE_HIGH, manager.getNotificationChannel(Notifications.CHANNEL_DECISIONS).importance)
        assertNull(manager.getNotificationChannel("decisions"))
    }
    // ---- post-call decisions through the notification ----------------------------------------------------------------------------

    private fun decision(action: String, id: String?) = Intent(app, SaveDecisionReceiver::class.java).setAction(action).apply {
        if (id !=
            null
        ) {
            putExtra(SaveDecisionReceiver.EXTRA_ID, id)
        }
    }

    @Test
    fun `Save audio only from the notification queues the recording as audio and schedules the upload`() {
        val rec = app.storeRecording(id = "call-1", state = "pending_decision")
        Notifications.showSaveDecision(app, rec, clientName = null)

        app.sendBroadcast(decision(SaveDecisionReceiver.ACTION_KEEP, "call-1").putExtra(SaveDecisionReceiver.EXTRA_TRANSCRIBE, false))
        pumpUntil("the decision") { app.peekRecording("call-1")?.state == "queued" }
        assertEquals(false, app.peekRecording("call-1")?.transcribe)
        // The receiver saves the decision, then queues the upload: wait until it has finished, not for the first step.
        awaitAppIdle()

        assertEquals(listOf(WorkInfo.State.ENQUEUED), infos("call-1").map { it.state })
        assertTrue("the question is withdrawn", shadowOf(app.getSystemService(NotificationManager::class.java)).allNotifications.isEmpty())
    }

    private fun posted() = shadowOf(app.getSystemService(NotificationManager::class.java)).allNotifications

    private fun discardWork(id: String) =
        WorkManager.getInstance(app).getWorkInfosForUniqueWork(DiscardLaterWorker.workName(id)).get(10, TimeUnit.SECONDS)

    @Test
    fun `the notification's Delete posts its Undo before the widget refreshes`() {
        shadowOf(app).grantPermissions(android.Manifest.permission.POST_NOTIFICATIONS)
        val rec = app.storeRecording(id = "call-1", state = "pending_decision", durationMs = 272_000)
        Notifications.showSaveDecision(app, rec, clientName = null)
        // What the shade holds the moment the widget starts to refresh.
        val atRefresh = java.util.concurrent.atomic.AtomicReference<List<String>>()
        val usual = Decisions.refreshWidget
        Decisions.refreshWidget = { context ->
            atRefresh.compareAndSet(null, posted().map { shadowOf(it).contentTitle.toString() })
            usual(context)
        }
        try {
            app.sendBroadcast(decision(SaveDecisionReceiver.ACTION_DISCARD, "call-1"))
            pumpUntil("the widget to refresh") { atRefresh.get() != null }
            assertEquals("Deleted · Undo was already in the shade", listOf("Deleted · WhatsApp call · 4:32"), atRefresh.get())
            val due = java.time.Instant.parse(app.peekRecording("call-1")!!.discardAt).toEpochMilli()
            assertTrue("before the delete is due", System.currentTimeMillis() < due)
        } finally {
            Decisions.refreshWidget = usual
        }
    }

    @Test
    fun `Delete from the notification says Deleted with Undo and deletes only when that is over (P-006)`() {
        shadowOf(app).grantPermissions(android.Manifest.permission.POST_NOTIFICATIONS)
        val rec = app.storeRecording(id = "call-1", state = "pending_decision", durationMs = 272_000)
        Notifications.showSaveDecision(app, rec, clientName = null)

        app.sendBroadcast(decision(SaveDecisionReceiver.ACTION_DISCARD, "call-1"))
        pumpUntil("the call to be on its way out") { app.peekRecording("call-1")?.state == Decisions.DISCARDING }
        assertTrue("the tap deletes nothing", app.graph.recordings.encryptedFile("call-1").exists())
        pumpUntil("Deleted in place of the question") { posted().any { shadowOf(it).contentTitle.startsWith("Deleted") } }
        val discarded = posted().single()
        assertEquals("Deleted · WhatsApp call · 4:32", shadowOf(discarded).contentTitle.toString())
        assertEquals(listOf("Undo"), discarded.actions.map { it.title.toString() })
        assertEquals(com.echoledger.mobile.overlay.DecisionPopup.DISCARDED_MS, discarded.timeoutAfter)

        // The store says "on its way out" a moment before the delete is queued (another thread).
        pumpUntil("the delete queued") { discardWork("call-1").isNotEmpty() }
        val work = discardWork("call-1").single()
        androidx.work.testing.WorkManagerTestInitHelper.getTestDriver(app)!!.setInitialDelayMet(work.id)
        pumpUntil("the call to be deleted") { app.peekRecording("call-1") == null }
        awaitJobOver(work.id)
        assertFalse(app.graph.recordings.encryptedFile("call-1").exists())
        assertTrue(infos("call-1").isEmpty())
    }

    @Test
    fun `Undo on Deleted asks again, and the audio is kept after ten seconds without a choice`() {
        shadowOf(app).grantPermissions(android.Manifest.permission.POST_NOTIFICATIONS)
        app.storeRecording(id = "call-1", state = "pending_decision")
        app.sendBroadcast(decision(SaveDecisionReceiver.ACTION_DISCARD, "call-1"))
        pumpUntil("the call to be on its way out") { app.peekRecording("call-1")?.state == Decisions.DISCARDING }

        app.sendBroadcast(decision(SaveDecisionReceiver.ACTION_UNDO_DISCARD, "call-1"))
        pumpUntil("the question again") { posted().any { shadowOf(it).contentTitle.toString() == "Save this recording?" } }
        assertEquals("pending_decision", app.peekRecording("call-1")?.state)
        assertTrue(discardWork("call-1").all { it.state == WorkInfo.State.CANCELLED })
        assertTrue(app.graph.recordings.encryptedFile("call-1").exists())
        val timeout = WorkManager.getInstance(
            app
        ).getWorkInfosForUniqueWork(DecisionTimeoutWorker.workName("call-1")).get(10, TimeUnit.SECONDS)
        assertEquals(listOf(WorkInfo.State.ENQUEUED), timeout.map { it.state })
    }

    @Test
    fun `Undo on the Saved notification is a Discard with its own Undo, never a delete at once`() {
        shadowOf(app).grantPermissions(android.Manifest.permission.POST_NOTIFICATIONS)
        val rec = app.storeRecording(id = "call-1", state = "queued", durationMs = 272_000)
        Notifications.savedWithUndo(app, rec)

        app.sendBroadcast(decision(SaveDecisionReceiver.ACTION_UNDO, "call-1"))
        pumpUntil("the call to be on its way out") { app.peekRecording("call-1")?.state == Decisions.DISCARDING }
        assertTrue(app.graph.recordings.encryptedFile("call-1").exists())
        pumpUntil("Deleted with Undo") { posted().any { shadowOf(it).contentTitle.toString() == "Deleted · WhatsApp call · 4:32" } }
    }

    @Test
    fun `a late keep never brings back a call on its way out`() {
        app.storeRecording(id = "call-1", state = "pending_decision")
        runBlocking {
            Decisions.discardLater(app, "call-1")
            Decisions.apply(app, "call-1", keep = true)
        }
        assertEquals(Decisions.DISCARDING, app.peekRecording("call-1")?.state)
        assertTrue(infos("call-1").isEmpty())
    }

    @Test
    fun `applying a discard decision directly deletes the recording`() {
        app.storeRecording(id = "call-1", state = "pending_decision")

        runBlocking { Decisions.apply(app, "call-1", keep = false) }

        assertNull(app.graph.recordings.get("call-1"))
        assertFalse(app.graph.recordings.encryptedFile("call-1").exists())
    }

    @Test
    fun `a decision without a recording id is ignored`() {
        app.storeRecording(id = "call-1", state = "pending_decision")

        app.sendBroadcast(decision(SaveDecisionReceiver.ACTION_DISCARD, null))
        pumpUntil("the broadcast to be handled") { true }
        Thread.sleep(200)

        assertEquals("pending_decision", app.graph.recordings.get("call-1")!!.state)
    }

    // ---- widget cache -----------------------------------------------------------------------------------------------------------

    @Test
    fun `the widget cache starts unpaired and survives a round trip`() {
        assertEquals(WidgetState(), WidgetStateStore.load(app))

        val state =
            WidgetState(recording = true, armed = true, paired = true, lastTitle = "Café 你好", lastPreview = "Preview", pendingDecisions = 3)
        WidgetStateStore.save(app, state)

        assertEquals(state, WidgetStateStore.load(app))
    }

    @Test
    fun `a corrupt widget cache falls back to the default state`() {
        app.getSharedPreferences("echoledger_widget", 0).edit().putString("state", "{broken").commit()

        assertEquals(WidgetState(), WidgetStateStore.load(app))
    }

    @Test
    fun `refreshing the widget reflects pairing the newest recording and pending decisions`() {
        runBlocking {
            WidgetStateStore.refresh(app)
            assertFalse(WidgetStateStore.load(app).paired)
        }
        app.storeRecording(id = "p1", state = "pending_decision")
        app.storeRecording(id = "p2", state = "pending_decision")
        app.storeRecording(id = "q1", state = "queued")
        runBlocking {
            app.pairLocally(server)
            app.graph.settings.update { it.copy(autoRecordArmed = true) }
            WidgetStateStore.refresh(app)
        }

        val state = WidgetStateStore.load(app)
        assertTrue(state.paired)
        assertTrue(state.armed)
        assertFalse(state.recording)
        assertEquals(2, state.pendingDecisions)
        assertEquals("2 to review", state.statusLine)
    }

    @Test
    fun `an older refresh still at work never brings back what the widget showed before`() {
        app.storeRecording(id = "p1", state = "pending_decision")
        runBlocking { app.pairLocally(server) }
        repeat(40) { round ->
            val armed = round % 2 == 0
            runBlocking(Dispatchers.IO) {
                // Begun with the switch as it was, and maybe over only after the refresh below.
                repeat(4) { launch { WidgetStateStore.refresh(app) } }
                app.graph.settings.update { it.copy(autoRecordArmed = armed) }
                WidgetStateStore.refresh(app)
            }
            assertEquals("round $round", armed, WidgetStateStore.load(app).armed)
        }
    }

    // ---- API client cache ---------------------------------------------------------------------------------------------------------

    @Test
    fun `there is no API client for a phone that is not paired or has lost its token`() {
        assertNull(runBlocking { app.graph.api() })

        runBlocking { app.graph.settings.update { it.copy(serverUrl = server.baseUrl, deviceId = "d") } }
        assertNull("no token yet", runBlocking { app.graph.api() })
    }

    @Test
    fun `the API client is reused until the server or token changes`() {
        runBlocking { app.pairLocally(server, token = "7|eld_one") }
        val first = runBlocking { app.graph.api() }
        assertNotNull(first)
        assertSame(first, runBlocking { app.graph.api() })

        runBlocking { app.graph.settings.saveToken("7|eld_two") }
        val rotated = runBlocking { app.graph.api() }
        assertTrue("a new token needs a new client", rotated !== first)

        app.graph.invalidateApi()
        assertTrue(runBlocking { app.graph.api() } !== rotated)
    }
}
