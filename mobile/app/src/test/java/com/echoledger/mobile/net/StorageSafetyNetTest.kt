package com.echoledger.mobile.net

import android.Manifest
import android.app.Notification
import android.app.NotificationManager
import androidx.work.ListenableWorker
import androidx.work.WorkInfo
import androidx.work.WorkManager
import androidx.work.testing.TestListenableWorkerBuilder
import com.echoledger.mobile.MainActivity
import com.echoledger.mobile.core.StorageRules
import com.echoledger.mobile.notify.ActivityWorker
import com.echoledger.mobile.notify.Notifications
import com.echoledger.mobile.notify.StorageReminders
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.DEFAULT_RECORDING_ID
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.storeRecording
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.robolectric.Shadows.shadowOf

/**
 * The safety net while the app is closed (STO-C): held recordings upload by themselves once space is freed elsewhere
 * (a watch every couple of hours while anything is held, and at once when Activity's storage alert is resolved), and
 * reminders on the plan's last days, then once past them. Nothing is deleted by itself.
 */
class StorageSafetyNetTest : AppTest() {
    private val id = DEFAULT_RECORDING_ID
    private val day = StorageRules.DAY_MS
    private val manager get() = app.getSystemService(NotificationManager::class.java)

    private val full507 = """{"message":"Storage full","code":"storage_full","limit":"storage_bytes","used_bytes":2147483648,
        "total_bytes":2147483648,"level":"full","full_device_days":7}"""

    @Before
    fun pair() {
        shadowOf(app).grantPermissions(Manifest.permission.POST_NOTIFICATIONS)
        runBlocking { app.pairLocally(server) }
        Notifications.createChannels(app)
        server.on("GET", "/api/library", FakeServer.json(200, com.echoledger.mobile.testsupport.ServerFixtures.libraryPage(emptyList())))
    }

    private fun unique(name: String): List<WorkInfo> =
        WorkManager.getInstance(app).getWorkInfosForUniqueWork(name).get(10, TimeUnit.SECONDS)

    private fun live(name: String) = unique(name).any { it.state == WorkInfo.State.ENQUEUED || it.state == WorkInfo.State.RUNNING }

    private fun upload() {
        val future = TestListenableWorkerBuilder<UploadWorker>(
            app
        ).setInputData(androidx.work.workDataOf("recording_id" to id)).build().startWork()
        pumpUntil("the upload") { future.isDone }
    }

    private fun resume(): ListenableWorker.Result {
        val future = TestListenableWorkerBuilder<StorageResumeWorker>(app).build().startWork()
        pumpUntil("the storage watch") { future.isDone }
        return future.get()
    }

    private fun storage(used: Long, level: String) = FakeServer.json(
        200,
        """{"data":{"used_bytes":$used,"total_bytes":2147483648,"free_bytes":${2147483648 - used},"level":"$level","full_device_days":7}}"""
    )

    @Test
    fun `the watch runs only while something is held, and sends it once space was freed elsewhere`() {
        var now = 100 * day
        StorageWatch.clock = { now }
        app.storeRecording(id = id)
        server.on("POST", "/api/sessions", FakeServer.json(507, full507))
        server.on("GET", "/api/v1/storage", storage(2147483648, "full"))
        upload()
        assertEquals(StorageRules.HELD, app.graph.recordings.get(id)!!.state)
        assertTrue("watching while held", live(StorageResumeWorker.PERIODIC))

        // Still full: it stays.
        now += 2 * 60 * 60_000L
        resume()
        assertEquals(StorageRules.HELD, app.graph.recordings.get(id)!!.state)

        // Freed on the website: the next watch sends it, and stops watching.
        server.on("GET", "/api/v1/storage", storage(1073741824, "ok"))
        now += 2 * 60 * 60_000L
        resume()
        assertEquals("queued", app.graph.recordings.get(id)!!.state)
        assertTrue("nothing held: no watch", !live(StorageResumeWorker.PERIODIC))
    }

    private var n = 0

    private fun alert(resolved: Boolean) = """{"id":"S1","kind":"storage_alert","title":"Storage full","body":"","session_id":null,
        "read":false,"at":"2026-12-14T08:0${n++}:00+00:00","resolved":$resolved}"""

    private fun poll(vararg items: String) {
        server.on("GET", "/api/activity", FakeServer.json(200, """{"data":[${items.joinToString(",")}],"unread_count":0}"""))
        val future = TestListenableWorkerBuilder<ActivityWorker>(app).build().startWork()
        pumpUntil("the activity poll") { future.isDone }
    }

    @Test
    fun `a resolved storage alert in Activity sends the held recordings at once`() {
        app.storeRecording(id = id)
        app.graph.recordings.update(id) { it.copy(state = StorageRules.HELD, storageHeldAt = 1_000L) }

        poll(alert(resolved = false))
        assertTrue("still full: nothing to do", unique(StorageResumeWorker.NOW).isEmpty())

        poll(alert(resolved = true))
        assertTrue(live(StorageResumeWorker.NOW))
    }

    @Test
    fun `nothing held, a resolved alert runs nothing`() {
        poll(alert(resolved = true))
        assertTrue(unique(StorageResumeWorker.NOW).isEmpty())
    }

    private fun shown(): List<Notification> = shadowOf(manager).allNotifications

    private fun text(n: Notification) = n.extras.getCharSequence(Notification.EXTRA_TITLE).toString() + " | " +
        n.extras.getCharSequence(Notification.EXTRA_TEXT).toString()

    @Test
    fun `reminders on days 5, 6 and 7 of 7, then once past them, each once, opening Free up space`() {
        app.storeRecording(id = id)
        app.storeRecording(id = "rec-2")
        val start = 10 * day
        app.graph.recordings.update(id) { it.copy(state = StorageRules.HELD, storageHeldAt = start, storageHeldDays = 7) }
        app.graph.recordings.update("rec-2") { it.copy(state = StorageRules.HELD, storageHeldAt = start + 60_000, storageHeldDays = 7) }

        assertNull(StorageReminders.post(app, start + 4 * day))
        assertEquals(StorageRules.Reminder.Day(5), StorageReminders.post(app, start + 5 * day))
        assertEquals(
            "Storage still full | 2 recordings have waited 5 days on this phone. Free up space to upload them.",
            text(shown().last())
        )
        assertNull("once a stage", StorageReminders.post(app, start + 5 * day + 3_600_000))
        assertEquals(StorageRules.Reminder.Day(6), StorageReminders.post(app, start + 6 * day))
        assertEquals(StorageRules.Reminder.Day(7), StorageReminders.post(app, start + 7 * day))
        assertEquals(StorageRules.Reminder.Over, StorageReminders.post(app, start + 7 * day + 120_000))
        val over = shown().last()
        assertEquals("Storage still full | 2 recordings waited more than 7 days. Free up space to upload them.", text(over))
        assertEquals(
            MainActivity.OPEN_FREE_UP,
            shadowOf(over.contentIntent).savedIntent.getStringExtra(MainActivity.EXTRA_OPEN)
        )
        assertNull(StorageReminders.post(app, start + 9 * day))
        assertTrue("never deleted", app.graph.recordings.get(id) != null && app.graph.recordings.get("rec-2") != null)
    }

    @Test
    fun `with the safety net off there are no reminders`() {
        app.storeRecording(id = id)
        app.graph.recordings.update(id) { it.copy(state = StorageRules.HELD, storageHeldAt = 0L, storageHeldDays = 0) }
        assertNull(StorageReminders.post(app, 30 * day))
    }
}
