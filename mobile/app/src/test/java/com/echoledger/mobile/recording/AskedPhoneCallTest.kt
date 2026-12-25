package com.echoledger.mobile.recording

import android.app.Notification
import android.app.NotificationManager
import android.content.Intent
import android.media.AudioManager
import android.os.ParcelFileDescriptor
import com.echoledger.mobile.capture.ICallListener
import com.echoledger.mobile.capture.ICaptureHelper
import com.echoledger.mobile.core.CallTargets
import com.echoledger.mobile.core.PhoneCalls
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.pumpUntil
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.Shadows.shadowOf
import org.robolectric.android.controller.ServiceController

/** Record on "Record this phone call?": it records, or it says why not. Before, the question could close without a word. */
class AskedPhoneCallTest : AppTest() {
    /** The capture helper, with an empty line. */
    private class Helper : ICaptureHelper.Stub() {
        @Volatile var listener: ICallListener? = null

        override fun version() = 1

        override fun uid() = 2000

        override fun capabilities() = ""

        override fun startCapture(sink: ParcelFileDescriptor?, sampleRate: Int, micSource: Int) = true

        override fun startPhoneCapture(sink: ParcelFileDescriptor?, sampleRate: Int, micSource: Int) = true

        override fun arm(on: Boolean): String = if (on) "armed" else "disarmed"

        override fun setCallApps(packages: Array<out String>?) = Unit

        override fun selfTest(): String = "ok"

        override fun captureChannels(): Int = 1

        override fun players(): String = "[]"

        override fun armApps(uids: IntArray?, voiceChat: Boolean): String = "armed"

        override fun startAppCapture(sink: ParcelFileDescriptor?, uid: Int, usage: Int, voiceChat: Boolean): Boolean = false

        override fun stopAppCapture() = Unit

        override fun stopCapture() = Unit

        override fun setCallListener(listener: ICallListener?) {
            this.listener = listener
        }

        override fun destroy() = Unit
    }

    private val helper = Helper()
    private lateinit var service: ServiceController<RecordingService>

    private fun armed() {
        runBlocking { app.graph.settings.update { it.copy(phoneCalls = PhoneCalls.ASK) } }
        shadowOf(app).grantPermissions(android.Manifest.permission.POST_NOTIFICATIONS)
        app.graph.helper.attach(helper, source = "adb")
        val arm = Intent(app, RecordingService::class.java).setAction(RecordingService.ACTION_ARM)
        service = buildService(RecordingService::class.java, arm).create()
        service.startCommand(0, 1)
        pumpUntil("armed") { runBlocking { app.graph.settings.current() }.autoRecordArmed && helper.listener != null }
    }

    private fun shown(which: (Notification) -> Boolean = { true }) =
        shadowOf(app.getSystemService(NotificationManager::class.java)).allNotifications
            .filter(which)
            .map { it.extras.getCharSequence(Notification.EXTRA_TITLE)?.toString().orEmpty() }

    /** Without the service's own line, which says it too: nobody looks there. */
    private fun notices() = shown { it.flags and Notification.FLAG_AUTO_CANCEL != 0 }

    private fun asked() {
        helper.listener!!.onCallStarted(CallTargets.TELEPHONY)
        pumpUntil("the question") { QUESTION in shown() }
    }

    private fun record() = service.get().onStartCommand(
        Intent(app, RecordingService::class.java).setAction(RecordingService.ACTION_RECORD_PHONE_CALL),
        0,
        2
    )

    @Test
    fun `without the capture helper it says at once that the call is not recorded`() {
        armed()
        asked()
        app.graph.helper.lost(helper)
        assertEquals(0, notices().count { it == NOT_READY })
        record()
        assertFalse(RecordingService.isRecording)
        assertFalse("the question stays", QUESTION in shown())
        assertEquals(1, notices().count { it == NOT_READY })
    }

    @Test
    fun `it records the call that was asked about`() {
        armed()
        asked()
        record()
        pumpUntil("the recording") { RecordingService.isRecording }
        assertFalse(QUESTION in shown())
    }

    /** The app was started again since the question: a new service, and nobody in it asked. */
    private fun startedAgain(autoRecord: Boolean) {
        runBlocking { app.graph.settings.update { it.copy(phoneCalls = PhoneCalls.ASK, autoRecordArmed = autoRecord) } }
        shadowOf(app).grantPermissions(android.Manifest.permission.POST_NOTIFICATIONS)
        app.graph.helper.attach(helper, source = "adb")
        service = buildService(RecordingService::class.java, Intent(app, RecordingService::class.java)).create()
    }

    private fun aMoment() {
        val end = System.nanoTime() + 700_000_000
        pumpUntil("a moment") { System.nanoTime() > end }
    }

    @Test
    fun `an app that was started again since the question records the call until its end`() {
        startedAgain(autoRecord = true)
        app.getSystemService(AudioManager::class.java).mode = AudioManager.MODE_IN_CALL
        record()
        pumpUntil("the recording") { RecordingService.isRecording }
        assertTrue(CallJournal.book(app).calls.isNotEmpty())
        // Without auto-record nobody would hear this, and the recording would go on after the call.
        app.getSystemService(AudioManager::class.java).mode = AudioManager.MODE_NORMAL
        helper.listener!!.onCallEnded()
        pumpUntil("the end") { !RecordingService.isRecording }
    }

    @Test
    fun `an app that was started again records nothing when the call is over`() {
        startedAgain(autoRecord = true)
        record()
        aMoment()
        assertFalse(RecordingService.isRecording)
    }

    @Test
    fun `whoever turns auto-record off is not asked any more, and nothing records`() {
        armed()
        asked()
        service.get().onStartCommand(Intent(app, RecordingService::class.java).setAction(RecordingService.ACTION_DISARM), 0, 3)
        pumpUntil("no question") { QUESTION !in shown() }
        closeService(service.get())

        startedAgain(autoRecord = false)
        app.getSystemService(AudioManager::class.java).mode = AudioManager.MODE_IN_CALL
        record()
        aMoment()
        assertFalse(RecordingService.isRecording)
    }

    private companion object {
        const val QUESTION = "Record this phone call?"
        const val NOT_READY = "Call capture isn't ready — tap to fix"
    }
}
