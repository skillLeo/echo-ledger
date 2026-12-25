package com.echoledger.mobile.notify

import android.app.NotificationManager
import androidx.work.testing.TestListenableWorkerBuilder
import com.echoledger.mobile.core.NotifyCategory
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.net.UploadWorker
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.awaitAppIdle
import kotlinx.coroutines.runBlocking
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.Implementation
import org.robolectric.annotation.Implements
import org.robolectric.shadows.ShadowNotificationManager

/** Android's refusal to delete a channel a foreground service's notification is on (a SecurityException). */
@Implements(NotificationManager::class)
class RefusingNotificationManager : ShadowNotificationManager() {
    @Implementation
    override fun deleteNotificationChannel(channelId: String) {
        if (channelId in inUse) throw SecurityException("Not allowed to delete channel $channelId with a foreground service")
        super.deleteNotificationChannel(channelId)
    }

    companion object {
        @JvmStatic var inUse: Set<String> = emptySet()
    }
}

/**
 * P-133 review: on Android 10 and 11 an upload runs as a foreground service. Its notification is on Recording's channel,
 * which never goes, so Uploads switched off during an upload neither leaves the service without a channel nor crashes
 * the app when Android refuses a delete.
 */
@Config(shadows = [RefusingNotificationManager::class])
class UploadsChannelTest : AppTest() {
    private val manager get() = app.getSystemService(NotificationManager::class.java)

    @After
    fun noneInUse() {
        RefusingNotificationManager.inUse = emptySet()
    }

    @Test
    fun `the upload's foreground notification is on a channel Uploads off never takes away`() {
        Notifications.createChannels(app)
        val info = runBlocking { TestListenableWorkerBuilder<UploadWorker>(app).build().getForegroundInfo() }
        assertEquals(NotifyCategory.RECORDING.channelId, info.notification.channelId)

        // Uploads switched off while that notification shows.
        RefusingNotificationManager.inUse = setOf(info.notification.channelId)
        Notifications.switchKind(app, NotifyCategory.UPLOADS, on = false)
        runBlocking { app.graph.settings.update { it.copy(notifyOff = listOf(NotifyCategory.UPLOADS.key)) } }
        assertNull(manager.getNotificationChannel(NotifyCategory.UPLOADS.channelId))
        assertNotNull("the service keeps its channel", manager.getNotificationChannel(info.notification.channelId))
        Notifications.createChannels(app)
        assertNotNull(manager.getNotificationChannel(info.notification.channelId))
    }

    @Test
    fun `a delete Android refuses is no crash, the kind is still held back, and it is tried again`() {
        Notifications.createChannels(app)
        RefusingNotificationManager.inUse = setOf(NotifyCategory.UPLOADS.channelId)
        Notifications.switchKind(app, NotifyCategory.UPLOADS, on = false)
        val off = AppSettings(notifyOff = listOf(NotifyCategory.UPLOADS.key))
        runBlocking { app.graph.settings.update { off } }
        Notifications.createChannels(app)
        Notifications.followSwitches(app, off)
        assertNotNull("Android kept it", manager.getNotificationChannel(NotifyCategory.UPLOADS.channelId))
        assertFalse(Notifications.allows(app, NotifyCategory.UPLOADS))

        // Once Android lets it go, the next look at the switches deletes it.
        RefusingNotificationManager.inUse = emptySet()
        Notifications.followSwitches(app, off)
        assertNull(manager.getNotificationChannel(NotifyCategory.UPLOADS.channelId))
    }

    @Test
    fun `a channel that comes back while its kind is switched off goes again`() {
        Notifications.createChannels(app)
        val uploads = manager.getNotificationChannel(NotifyCategory.UPLOADS.channelId)
        Notifications.switchKind(app, NotifyCategory.UPLOADS, on = false)
        val off = AppSettings(notifyOff = listOf(NotifyCategory.UPLOADS.key))
        runBlocking { app.graph.settings.update { off } }
        awaitAppIdle()
        assertNull(manager.getNotificationChannel(NotifyCategory.UPLOADS.channelId))

        // The channels were just being made again (a new language, the first save) from the settings before the switch.
        manager.createNotificationChannel(uploads)
        Notifications.followSwitches(app, off)
        assertNull("off in the app, so Android doesn't offer it", manager.getNotificationChannel(NotifyCategory.UPLOADS.channelId))
    }
}
