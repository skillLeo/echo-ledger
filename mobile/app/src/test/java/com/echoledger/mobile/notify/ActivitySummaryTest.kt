package com.echoledger.mobile.notify

import android.Manifest
import android.app.Notification
import android.app.NotificationManager
import androidx.work.testing.TestListenableWorkerBuilder
import com.echoledger.mobile.core.NotifyCategory
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Before
import org.junit.Test
import org.robolectric.Shadows.shadowOf

/** P-133: the activity poll's one line for a burst is posted under a kind that lets it through, on that kind's channel. */
class ActivitySummaryTest : AppTest() {
    private val manager get() = app.getSystemService(NotificationManager::class.java)

    @Before
    fun pair() {
        shadowOf(app).grantPermissions(Manifest.permission.POST_NOTIFICATIONS)
        runBlocking { app.pairLocally(server) }
        Notifications.createChannels(app)
    }

    private fun set(transform: (AppSettings) -> AppSettings) = runBlocking { app.graph.settings.update(transform) }

    private var n = 0

    private fun item(kind: String) = """{"id":"A${++n}","kind":"$kind","title":"Item $n","body":"Body $n","session_id":null,""" +
        """"read":false,"at":"2026-11-29T08:00:00+00:00"}"""

    private fun poll(vararg kinds: String): List<Notification> {
        server.on(
            "GET",
            "/api/activity",
            FakeServer.json(200, """{"data":[${kinds.map(::item).joinToString(",")}],"unread_count":${kinds.size}}""")
        )
        manager.cancelAll()
        val future = TestListenableWorkerBuilder<ActivityWorker>(app).build().startWork()
        pumpUntil("the activity poll") { future.isDone }
        return shadowOf(manager).allNotifications
    }

    @Test
    fun `a burst of one kind is said on its channel, of several on Other's, and with Other off on the first one's`() {
        poll() // the first run only learns what is there

        val shared = poll("shared_with_you", "shared_with_you", "invitation", "shared_with_you")
        assertEquals("4 new notifications", shared.single().extras.getCharSequence(Notification.EXTRA_TEXT).toString())
        assertEquals(NotifyCategory.SHARING.channelId, shared.single().channelId)

        assertEquals(
            NotifyCategory.OTHER.channelId,
            poll("shared_with_you", "device_paired", "budget_reached", "upload_failed").single().channelId
        )

        set { it.copy(notifyOff = listOf(NotifyCategory.OTHER.key, NotifyCategory.SHARING.key)) }
        val mixed = poll("shared_with_you", "device_paired", "budget_reached", "upload_failed", "sign_in")
        assertEquals("4 new notifications", mixed.single().extras.getCharSequence(Notification.EXTRA_TEXT).toString())
        assertEquals("the first one let through", NotifyCategory.ACCOUNT.channelId, mixed.single().channelId)

        set { it.copy(notifyOff = listOf(NotifyCategory.SHARING.key)) }
        assertEquals("all held back", 0, poll("shared_with_you", "invitation", "shared_with_you", "shared_with_you").size)
    }
}
