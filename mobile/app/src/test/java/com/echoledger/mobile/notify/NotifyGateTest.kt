package com.echoledger.mobile.notify

import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import com.echoledger.mobile.core.NotifyCategory
import com.echoledger.mobile.core.ReadyProblem
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.pumpUntil
import java.time.LocalTime
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.robolectric.Shadows.shadowOf

/**
 * P-133: a kind switched off in Settings → Notifications posts nothing (the owner turned off Call capture & readiness
 * and still got "Call capture isn't ready" during a game), quiet hours hold back all but critical kinds, and the app's
 * switch and Android's channel agree both ways.
 */
class NotifyGateTest : AppTest() {
    private val manager get() = app.getSystemService(NotificationManager::class.java)

    @Before
    fun allowNotifications() {
        shadowOf(app).grantPermissions(android.Manifest.permission.POST_NOTIFICATIONS)
        Notifications.createChannels(app)
    }

    private fun set(transform: (AppSettings) -> AppSettings) = runBlocking { app.graph.settings.update(transform) }

    private fun switchOff(vararg kinds: NotifyCategory) = set { it.copy(notifyOff = kinds.map { k -> k.key }) }

    private val problem = ReadyProblem(
        key = "helper",
        title = "Capture helper isn't running",
        detail = "Start it again.",
        fix = null,
        blocking = true,
        critical = true
    )

    /** Each notice of Call capture & readiness, by name. */
    private val readiness: Map<String, () -> Unit> = linkedMapOf(
        "captureNotReady" to { Notifications.captureNotReady(app) },
        "readinessAlert" to { Notifications.readinessAlert(app, problem) },
        "onlyYourVoice" to { Notifications.onlyYourVoice(app, "The other side of this call gave no sound.") },
        "noAudio" to { Notifications.noAudio(app, callNotRecorded = true) },
        "phoneAppRecordingToCheck" to { Notifications.phoneAppRecordingToCheck(app, 0L) },
        "phoneLineNotRecorded" to { Notifications.phoneLineNotRecorded(app, "The phone line gave no sound.") },
        "autoRecordOff" to { Notifications.autoRecordOff(app) }
    )

    private fun posted(post: () -> Unit): List<Notification> {
        manager.cancelAll()
        post()
        return shadowOf(manager).allNotifications
    }

    @Test
    fun `with Call capture and readiness off none of its notices is posted, and with it on each one is`() {
        switchOff(NotifyCategory.READINESS)
        readiness.forEach { (name, post) -> assertEquals("$name while off", 0, posted(post).size) }

        switchOff()
        readiness.forEach { (name, post) ->
            val shown = posted(post)
            assertEquals("$name while on", 1, shown.size)
            assertEquals(name, NotifyCategory.READINESS.channelId, shown.single().channelId)
        }
    }

    @Test
    fun `the other kinds' notices follow their own switch`() {
        switchOff(NotifyCategory.UPLOADS, NotifyCategory.SHARING)
        assertEquals(0, posted { Notifications.sharedProgress(app, "n1", "Uploading", 40) }.size)
        assertEquals(
            0,
            posted {
                Notifications.activity(app, "a1", "Ana shared a recording", "Weekly", null, category = NotifyCategory.SHARING)
            }.size
        )
        assertFalse(Notifications.allows(app, NotifyCategory.UPLOADS))
        // Another kind is not held back by them.
        assertEquals(1, posted { Notifications.activity(app, "a2", "New device", "Pixel", null, category = NotifyCategory.ACCOUNT) }.size)

        switchOff(NotifyCategory.LIVE_TRANSLATE)
        assertFalse(Notifications.allows(app, NotifyCategory.LIVE_TRANSLATE))
        assertEquals(1, posted { Notifications.sharedProgress(app, "n1", "Uploading", 40) }.size)
        assertEquals(
            1,
            posted {
                Notifications.activity(app, "a1", "Ana shared a recording", "Weekly", null, category = NotifyCategory.SHARING)
            }.size
        )
    }

    @Test
    fun `a notice the person asked for comes through with its kind off, on a channel Android still has`() {
        switchOff(NotifyCategory.TRANSCRIPTION)
        val shown = posted {
            Notifications.activity(app, "ready:s1", "Transcript ready", "Call", "s1", category = NotifyCategory.TRANSCRIPTION, asked = true)
        }
        assertEquals(NotifyCategory.RECORDING.channelId, shown.single().channelId)
        assertEquals(
            0,
            posted {
                Notifications.activity(app, "ready:s2", "Transcript ready", "Call", "s2", category = NotifyCategory.TRANSCRIPTION)
            }.size
        )
    }

    @Test
    fun `quiet hours hold back all but critical kinds, as NotifyGate says`() {
        set { it.copy(quietHours = true, quietFrom = "22:00", quietTo = "07:00") }
        val night = LocalTime.of(23, 30)
        val noon = LocalTime.of(12, 0)
        NotifyCategory.entries.filter { it != NotifyCategory.RECORDING }.forEach { kind ->
            val settings = app.graph.liveSettings.value!!
            assertEquals("$kind at night", NotifyGate.allowed(settings, kind, night), Notifications.allows(app, kind, night))
            assertEquals("$kind at noon", NotifyGate.allowed(settings, kind, noon), Notifications.allows(app, kind, noon))
        }
        assertFalse(Notifications.allows(app, NotifyCategory.TRANSCRIPTION, night))
        assertTrue(Notifications.allows(app, NotifyCategory.TRANSCRIPTION, noon))
        assertTrue("critical", Notifications.allows(app, NotifyCategory.READINESS, night))
        // Switched off, a critical kind is off at any hour.
        switchOff(NotifyCategory.READINESS)
        assertFalse(Notifications.allows(app, NotifyCategory.READINESS, noon))

        // Quiet all day (from = to): the posters themselves hold back a non-critical notice, never a critical one.
        set { it.copy(notifyOff = emptyList(), quietHours = true, quietFrom = "00:00", quietTo = "00:00") }
        assertEquals(0, posted { Notifications.sharedProgress(app, "n1", "Uploading", 40) }.size)
        assertEquals(1, posted { Notifications.captureNotReady(app) }.size)
        // The old single switch still holds back the server's kinds, never a critical one.
        set { it.copy(quietHours = false, activityNotifications = false) }
        assertEquals(
            0,
            posted {
                Notifications.activity(app, "a1", "Ana shared a recording", "Weekly", null, category = NotifyCategory.SHARING)
            }.size
        )
        assertEquals(1, posted { Notifications.captureNotReady(app) }.size)
    }

    @Test
    fun `off in the app takes the kind's channel away, and on brings it back with the same id`() {
        val shadow = shadowOf(manager)
        assertNotNull(manager.getNotificationChannel(NotifyCategory.READINESS.channelId))

        assertNull(Notifications.switchKind(app, NotifyCategory.READINESS, on = false))
        switchOff(NotifyCategory.READINESS)
        assertNull("Android no longer offers it", manager.getNotificationChannel(NotifyCategory.READINESS.channelId))
        assertTrue(shadow.isChannelDeleted(NotifyCategory.READINESS.channelId))
        // Made again (a language change, the next start) without it.
        Notifications.createChannels(app)
        assertNull(manager.getNotificationChannel(NotifyCategory.READINESS.channelId))

        // As the page does it: the choice first, then the channel.
        switchOff()
        assertNull("nothing to allow in Android", Notifications.switchKind(app, NotifyCategory.READINESS, on = true))
        val back = manager.getNotificationChannel(NotifyCategory.READINESS.channelId)
        assertEquals(NotificationManager.IMPORTANCE_HIGH, back.importance)
        assertTrue(Notifications.channelOn(app, NotifyCategory.READINESS))
    }

    @Test
    fun `a switch saved from elsewhere moves the channel too, and the running notifications' channels always stay`() {
        switchOff(NotifyCategory.SHARING, NotifyCategory.LIVE_TRANSLATE)
        pumpUntil("the channel to go") { manager.getNotificationChannel(NotifyCategory.SHARING.channelId) == null }
        assertNotNull(
            "Android requires it for Live Translate's running notification",
            manager.getNotificationChannel(NotifyCategory.LIVE_TRANSLATE.channelId)
        )
        assertNotNull(manager.getNotificationChannel(NotifyCategory.RECORDING.channelId))
        assertNotNull(manager.getNotificationChannel(NotifyCategory.UPLOADS.channelId))

        switchOff()
        pumpUntil("the channel to come back") { manager.getNotificationChannel(NotifyCategory.SHARING.channelId) != null }
    }

    @Test
    fun `a kind blocked in Android stays blocked when the app takes it away and back, and on asks Android's page`() {
        // The person switched Sharing off in Android's settings.
        manager.createNotificationChannel(
            NotificationChannel(NotifyCategory.SHARING.channelId, "Sharing", NotificationManager.IMPORTANCE_NONE)
        )
        assertFalse(Notifications.channelOn(app, NotifyCategory.SHARING))

        // Already on in the app: switching it on opens Android's page of that channel, as only the person can unblock it.
        val page = Notifications.switchKind(app, NotifyCategory.SHARING, on = true)
        assertEquals(android.provider.Settings.ACTION_CHANNEL_NOTIFICATION_SETTINGS, page?.action)
        assertEquals(NotifyCategory.SHARING.channelId, page?.getStringExtra(android.provider.Settings.EXTRA_CHANNEL_ID))

        // Off in the app, then on: Android gives the channel back as it was, still blocked, so its page is asked again.
        // As the page does it, the choice is saved before the channel moves: channels being made again in the background
        // (the first save) then follow the same choice.
        switchOff(NotifyCategory.SHARING)
        Notifications.switchKind(app, NotifyCategory.SHARING, on = false)
        assertNull(manager.getNotificationChannel(NotifyCategory.SHARING.channelId))
        switchOff()
        assertNotNull(Notifications.switchKind(app, NotifyCategory.SHARING, on = true))
        assertEquals(NotificationManager.IMPORTANCE_NONE, manager.getNotificationChannel(NotifyCategory.SHARING.channelId).importance)
    }

    @Test
    fun `before the settings are read, every kind last seen off is held back, Live Translate's too`() {
        assertNull("not read yet in this process", app.graph.liveSettings.value)
        // As a read at the last start left them: Live Translate and Sharing off.
        Notifications.followSwitches(app, AppSettings(notifyOff = listOf(NotifyCategory.LIVE_TRANSLATE.key, NotifyCategory.SHARING.key)))
        assertNull(app.graph.liveSettings.value)
        assertFalse(Notifications.allows(app, NotifyCategory.LIVE_TRANSLATE))
        assertFalse(Notifications.allows(app, NotifyCategory.SHARING))
        assertTrue(Notifications.allows(app, NotifyCategory.UPLOADS))
        assertTrue(Notifications.allows(app, NotifyCategory.READINESS))
        assertNotNull("its running notification needs it", manager.getNotificationChannel(NotifyCategory.LIVE_TRANSLATE.channelId))
        assertNull(manager.getNotificationChannel(NotifyCategory.SHARING.channelId))

        // A switch flipped before the read keeps the rest of what was off.
        Notifications.switchKind(app, NotifyCategory.UPLOADS, on = false)
        assertFalse(Notifications.allows(app, NotifyCategory.UPLOADS))
        assertFalse(Notifications.allows(app, NotifyCategory.LIVE_TRANSLATE))
        assertEquals(0, posted { Notifications.sharedProgress(app, "n1", "Uploading", 40) }.size)
        // The next start's channels, still with nothing read.
        Notifications.createChannels(app)
        assertNull(manager.getNotificationChannel(NotifyCategory.SHARING.channelId))
        assertNull(manager.getNotificationChannel(NotifyCategory.UPLOADS.channelId))
        assertNotNull(manager.getNotificationChannel(NotifyCategory.LIVE_TRANSLATE.channelId))
    }

    @Test
    fun `several activity items at once are said under their shared kind, else Other, else the first one's`() {
        val (sharing, account, transcription) = Triple(NotifyCategory.SHARING, NotifyCategory.ACCOUNT, NotifyCategory.TRANSCRIPTION)
        assertEquals(sharing, ActivityWorker.summaryKind(listOf(sharing, sharing)) { true })
        assertEquals(NotifyCategory.OTHER, ActivityWorker.summaryKind(listOf(sharing, account)) { true })
        assertEquals(sharing, ActivityWorker.summaryKind(listOf(sharing, account, transcription)) { it != NotifyCategory.OTHER })
    }
}
