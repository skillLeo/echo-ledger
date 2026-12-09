package com.echoledger.mobile.translate

import android.app.Notification
import android.app.NotificationManager
import android.media.AudioManager
import android.os.ParcelFileDescriptor
import com.echoledger.mobile.capture.ICallListener
import com.echoledger.mobile.capture.ICaptureHelper
import com.echoledger.mobile.core.NotifyCategory
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.pumpUntil
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.robolectric.Shadows.shadowOf

/**
 * P-133: Live Translate's notices (what went wrong, the question to share the sound) follow its switch in Settings →
 * Notifications and quiet hours; what they lead to (stopping, Android's own question) happens all the same.
 */
class LiveTranslateNoticesTest : AppTest() {
    /** A helper that answers players() with [json]. */
    private class Helper(private val json: String) : ICaptureHelper.Stub() {
        override fun version() = com.echoledger.mobile.BuildConfig.HELPER_BUILD
        override fun uid() = 2000
        override fun capabilities() = ""
        override fun startCapture(sink: ParcelFileDescriptor?, sampleRate: Int, micSource: Int) = true
        override fun startPhoneCapture(sink: ParcelFileDescriptor?, sampleRate: Int, micSource: Int) = true
        override fun arm(on: Boolean): String = "armed"
        override fun setCallApps(packages: Array<out String>?) = Unit
        override fun selfTest(): String = "ok"
        override fun captureChannels(): Int = 2
        override fun players(): String = json
        override fun armApps(uids: IntArray?, voiceChat: Boolean): String = "armed"
        override fun startAppCapture(sink: ParcelFileDescriptor?, uid: Int, usage: Int, voiceChat: Boolean): Boolean = false
        override fun stopAppCapture() = Unit
        override fun stopCapture() = Unit
        override fun setCallListener(listener: ICallListener?) = Unit
        override fun destroy() = Unit
    }

    @Before
    fun allow() {
        shadowOf(app).grantPermissions(android.Manifest.permission.POST_NOTIFICATIONS)
    }

    private fun set(transform: (AppSettings) -> AppSettings) = runBlocking { app.graph.settings.update(transform) }

    private fun notice(): String? = shadowOf(app.getSystemService(NotificationManager::class.java))
        .getNotification(LiveTranslateService.NOTIFICATION_PROBLEM_ID)
        ?.extras?.getCharSequence(Notification.EXTRA_TEXT)?.toString()

    /** Watch translate from its tile, until it has stopped by itself. */
    private fun startWatch() {
        val controller = buildService(LiveTranslateService::class.java, LiveTranslateService.startIntent(app, TranslateMode.WATCH)).create()
        controller.startCommand(0, 1)
        pumpUntil("Watch translate to stop") { shadowOf(controller.get()).isStoppedBySelf }
    }

    private fun nothingPlaying() {
        app.graph.helper.attach(
            Helper(
                """[{"uid":10133,"packages":["com.samsung.android.video"],"usage":1,"content_type":3,"capture_policy":1,"state":3,"piid":2215}]"""
            ),
            source = "adb"
        )
        shadowOf(app.getSystemService(AudioManager::class.java)).setIsMusicActive(false)
    }

    @Test
    fun `with Live Translate off, what went wrong is not posted, and it stops all the same`() {
        set { it.copy(notifyOff = listOf(NotifyCategory.LIVE_TRANSLATE.key)) }
        nothingPlaying()
        startWatch()
        assertNull(notice())
        assertNull(LiveTranslateService.running.value)

        set { it.copy(notifyOff = emptyList()) }
        startWatch()
        assertTrue(notice()!!.startsWith("Nothing is playing yet"))
    }

    @Test
    fun `in quiet hours what went wrong is held back, as Live Translate is not critical`() {
        set { it.copy(quietHours = true, quietFrom = "00:00", quietTo = "00:00") }
        nothingPlaying()
        startWatch()
        assertNull(notice())
    }

    @Test
    fun `with Live Translate off, the question to share the sound is not posted, and Android still asks`() {
        set { it.copy(notifyOff = listOf(NotifyCategory.LIVE_TRANSLATE.key)) }
        app.graph.helper.attach(
            Helper("""[{"uid":-1,"packages":[],"usage":1,"content_type":3,"capture_policy":1,"state":-1,"piid":2215}]"""),
            source = "adb"
        )
        shadowOf(app.getSystemService(AudioManager::class.java)).setIsMusicActive(true)
        startWatch()
        assertNull(notice())
        val ask = shadowOf(app).nextStartedActivity
        assertEquals(TranslateToggleActivity::class.java.name, ask?.component?.className)
        assertTrue(ask!!.getBooleanExtra(TranslateToggleActivity.EXTRA_SHARE_SOUND, false))
    }
}
