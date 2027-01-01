package com.echoledger.mobile.recording

import android.content.Intent
import androidx.work.testing.TestListenableWorkerBuilder
import androidx.work.workDataOf
import com.echoledger.mobile.calls.CallChoice
import com.echoledger.mobile.calls.Decisions
import com.echoledger.mobile.calls.DiscardLaterWorker
import com.echoledger.mobile.capture.ICallListener
import com.echoledger.mobile.capture.ICaptureHelper
import com.echoledger.mobile.core.Owner
import com.echoledger.mobile.data.ApiJson
import com.echoledger.mobile.data.LocalRecording
import com.echoledger.mobile.net.UploadWorker
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.awaitJobOver
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.signInLocally
import com.echoledger.mobile.testsupport.signInUntilRead
import com.echoledger.mobile.testsupport.signOutLocally
import com.echoledger.mobile.testsupport.waitFor
import com.echoledger.mobile.testsupport.whileSaving
import com.echoledger.mobile.tile.TileTrampolineActivity
import com.echoledger.mobile.ui.MainViewModel
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.Shadows.shadowOf

/**
 * Service entry points that need no audio hardware. Every start arrives through startForegroundService, so each path must
 * go foreground before it stops, and a missing permission or helper must end quietly.
 */
class RecordingServiceTest : AppTest() {
    /** A helper whose phone line gives both voices on one track: it always writes 48 kHz stereo frames, left = the line. */
    private class OneTrackHelper(private val seconds: Int) : ICaptureHelper.Stub() {
        @Volatile private var sink: android.os.ParcelFileDescriptor? = null

        override fun version() = 1
        override fun uid() = 2000
        override fun capabilities() = ""
        override fun startCapture(sink: android.os.ParcelFileDescriptor?, sampleRate: Int, micSource: Int): Boolean {
            // A real helper gets its own copy of the pipe through Binder; the service closes its end at once.
            val mine = sink!!.dup()
            this.sink = mine
            // Robolectric's pipe is a file: written before the capture's reader starts, else a reader that comes first
            // finds it empty and stops, as at the end of a real pipe (a busy machine lost that race).
            val out = java.io.FileOutputStream(mine.fileDescriptor)
            val second = ByteArray(Pcm.CAPTURE_RATE * 4)
            for (i in second.indices step 4) {
                val v = ((i / 4) % 200 - 100) * 100 // a sawtooth on the left, silence on the right
                second[i] = (v and 0xff).toByte()
                second[i + 1] = (v shr 8 and 0xff).toByte()
            }
            runCatching { repeat(seconds) { out.write(second) } }
            return true
        }
        override fun startPhoneCapture(sink: android.os.ParcelFileDescriptor?, sampleRate: Int, micSource: Int) =
            startCapture(sink, sampleRate, micSource)
        override fun arm(on: Boolean): String = if (on) "armed" else "disarmed"
        override fun setCallApps(packages: Array<out String>?) = Unit
        override fun selfTest(): String = "ok"
        override fun captureChannels(): Int = 1
        override fun players(): String = "[]"
        override fun armApps(uids: IntArray?, voiceChat: Boolean): String = "armed"
        override fun startAppCapture(sink: android.os.ParcelFileDescriptor?, uid: Int, usage: Int, voiceChat: Boolean): Boolean = false
        override fun stopAppCapture() = Unit
        override fun stopCapture() {
            runCatching { sink?.close() }
        }
        override fun setCallListener(listener: ICallListener?) = Unit
        override fun destroy() = Unit
    }

    private class RecordingHelper : ICaptureHelper.Stub() {
        var listener: ICallListener? = null
        var listenerSet = 0

        override fun version() = 1

        override fun uid() = 2000

        override fun capabilities() = ""

        override fun startCapture(sink: android.os.ParcelFileDescriptor?, sampleRate: Int, micSource: Int) = true

        override fun startPhoneCapture(sink: android.os.ParcelFileDescriptor?, sampleRate: Int, micSource: Int) = true
        override fun arm(on: Boolean): String = if (on) "armed" else "disarmed"
        override fun setCallApps(packages: Array<out String>?) = Unit
        override fun selfTest(): String = "ok"
        override fun captureChannels(): Int = 2
        override fun players(): String = "[]"
        override fun armApps(uids: IntArray?, voiceChat: Boolean): String = "armed"
        override fun startAppCapture(sink: android.os.ParcelFileDescriptor?, uid: Int, usage: Int, voiceChat: Boolean): Boolean = false
        override fun stopAppCapture() = Unit

        override fun stopCapture() = Unit

        override fun setCallListener(listener: ICallListener?) {
            this.listener = listener
            listenerSet++
        }

        override fun destroy() = Unit
    }

    private fun start(action: String?): RecordingService {
        val intent = Intent(app, RecordingService::class.java).apply { if (action != null) setAction(action) }
        val controller = buildService(RecordingService::class.java, intent).create()
        controller.startCommand(0, 1)
        return controller.get()
    }

    private fun settings() = runBlocking { app.graph.settings.current() }

    /** The recording's reader came to the end of what the helper gave. */
    @Volatile private var helperHeard = false

    @org.junit.Before
    fun noteTheEndOfTheHelpersSound() {
        RecordingService.pipeEndEndsRecording = {
            helperHeard = true
            false
        }
    }

    /** Until the recording has all of the helper's sound: a busy machine takes longer over it than a quiet one. */
    private fun hearTheHelper() = pumpUntil("all of the helper's sound to be heard") { helperHeard }

    /** A card or banner a test's call left on screen never reaches the next test (they live for the process). */
    @org.junit.After
    fun closeCallWindows() {
        com.echoledger.mobile.overlay.DecisionPopup.hide()
        com.echoledger.mobile.overlay.StartBanner.hide()
    }

    @Test
    fun `an unknown or missing action goes foreground briefly and stops the service`() {
        listOf(null, "com.echoledger.mobile.UNKNOWN").forEach { action ->
            val service = start(action)

            assertTrue("action $action", shadowOf(service).isStoppedBySelf)
        }
    }

    @Test
    fun `Stop with nothing recording stops the service without crashing`() {
        val service = start(RecordingService.ACTION_STOP)

        assertTrue(shadowOf(service).isStoppedBySelf)
        assertFalse(RecordingService.isRecording)
    }

    @Test
    fun `Disarm clears the armed setting and stops the service`() {
        runBlocking { app.graph.settings.update { it.copy(autoRecordArmed = true) } }

        val service = start(RecordingService.ACTION_DISARM)
        pumpUntil("the setting to be cleared") { !settings().autoRecordArmed }

        assertTrue(shadowOf(service).isStoppedBySelf)
    }

    @Test
    fun `Arm without the capture helper stays on and says capture is not ready instead of turning off`() {
        runBlocking { app.graph.settings.update { it.copy(autoRecordArmed = false) } }

        val service = start(RecordingService.ACTION_ARM)
        pumpUntil("the setting to be saved") { settings().autoRecordArmed }

        assertFalse(shadowOf(service).isStoppedBySelf)
        val notice = shadowOf(service).lastForegroundNotification
        assertEquals("Call capture isn't ready — tap to fix", notice.extras.getString(android.app.Notification.EXTRA_TITLE))
        assertTrue(CaptureLog.lines(app).any { it.contains("auto-record on: helper not running") })
    }

    @Test
    fun `Arm with the helper running stays alive in the foreground and listens for calls`() {
        val helper = RecordingHelper()
        app.graph.helper.attach(helper, source = "adb")

        val service = start(RecordingService.ACTION_ARM)
        pumpUntil("the setting to be saved") { settings().autoRecordArmed }

        assertFalse("an armed service keeps running", shadowOf(service).isStoppedBySelf)
        assertNotNull(shadowOf(service).lastForegroundNotification)
        assertNotNull("the helper must be told where to report calls", helper.listener)
    }

    @Test
    fun `Disarm after Arm removes the call listener and stops`() {
        val helper = RecordingHelper()
        app.graph.helper.attach(helper, source = "adb")
        val controller = buildService(
            RecordingService::class.java,
            Intent(app, RecordingService::class.java).setAction(RecordingService.ACTION_ARM)
        ).create()
        controller.startCommand(0, 1)
        pumpUntil("armed") { settings().autoRecordArmed }

        controller.get().onStartCommand(Intent(app, RecordingService::class.java).setAction(RecordingService.ACTION_DISARM), 0, 2)
        pumpUntil("disarmed") { !settings().autoRecordArmed }

        assertTrue(shadowOf(controller.get()).isStoppedBySelf)
        assertEquals(null, helper.listener)
    }

    /**
     * Seen on an Android 16 emulator: a 25 s phone call saved as 12 s at double speed. The pill's timer asked for the
     * recorded time before the helper said "one track", which made the encoder stereo; mono audio then went into it.
     */
    @Test
    @org.robolectric.annotation.Config(sdk = [34])
    fun `a one-track helper recording keeps its real length`() {
        val helper = OneTrackHelper(seconds = 4)
        app.graph.helper.attach(helper, source = "adb")
        app.getSystemService(android.media.AudioManager::class.java).mode = android.media.AudioManager.MODE_IN_COMMUNICATION
        val controller = buildService(
            RecordingService::class.java,
            Intent(app, RecordingService::class.java).setAction(RecordingService.ACTION_TOGGLE)
        ).create()
        controller.startCommand(0, 1)
        pumpUntil("the recording to start") { RecordingService.isRecording }
        org.robolectric.shadows.ShadowLooper.idleMainLooper(1, java.util.concurrent.TimeUnit.SECONDS)
        hearTheHelper()
        controller.get().onStartCommand(Intent(app, RecordingService::class.java).setAction(RecordingService.ACTION_TOGGLE), 0, 2)
        pumpUntil("the recording to be saved") { saved() && app.graph.recordings.all().isNotEmpty() }

        val saved = app.graph.recordings.all().single()
        assertEquals("one channel", 1, saved.channels)
        assertTrue(
            "4 s of audio is about 4 s long, not half: ${saved.durationMs} ms\n" + java.io.File(app.filesDir, "capture-log.txt").readText(),
            saved.durationMs in 3_500L..4_500L
        )
    }

    /**
     * The call still records after the session Help on every call started ended: its captions stopped, but the
     * recording's server session stays (the hub's On a call card, Start on a prep for this call), and a start turns
     * the captions on again first, for that session alone; captions the person opened meanwhile stay theirs, and with
     * captions off in Settings nothing starts.
     */
    @Test
    @org.robolectric.annotation.Config(sdk = [34])
    fun `a start on the call turns its stopped captions on again, and they stop with it while the call's session stays`() {
        com.echoledger.mobile.assist.AssistHub.reset()
        app.graph.helper.attach(OneTrackHelper(seconds = 60), source = "adb")
        app.getSystemService(android.media.AudioManager::class.java).mode = android.media.AudioManager.MODE_IN_COMMUNICATION
        val controller = buildService(
            RecordingService::class.java,
            Intent(app, RecordingService::class.java).setAction(RecordingService.ACTION_TOGGLE)
        ).create()
        val captions = com.echoledger.mobile.assist.AssistHub.captions
        assertNotNull("the service keeps the call's captions for a start", captions)
        val forStart = { runBlocking { captions!!.forStart() } }
        val running = com.echoledger.mobile.assist.AssistHub.ForStart.Running
        assertEquals("nothing records: nothing to turn on", running, forStart())
        controller.startCommand(0, 1)
        pumpUntil("the recording to start") { RecordingService.isRecording }
        // The captions' first start gave the recording its server session.
        com.echoledger.mobile.assist.AssistHub.recordingSession("rec-1")
        val log = java.io.File(app.filesDir, "capture-log.txt")
        val stops = { log.readText().split("on every call: captions stopped").size - 1 }

        val first = forStart()
        assertTrue("off: turned on for the start", first is com.echoledger.mobile.assist.AssistHub.ForStart.Started)
        assertTrue(log.readText().contains("captions started again for a start"))
        assertEquals("running: left alone", running, forStart())
        // The session ends: they stop, and the call's session stays.
        (first as com.echoledger.mobile.assist.AssistHub.ForStart.Started).stop()
        pumpUntil("the captions to stop") { stops() == 1 }
        assertEquals("rec-1", com.echoledger.mobile.assist.AssistHub.recordingSessionId.value)

        // Turned on again for the next start; the person opens captions meanwhile: they are theirs now, and stay.
        val second = forStart() as com.echoledger.mobile.assist.AssistHub.ForStart.Started
        controller.get().onStartCommand(Intent(app, RecordingService::class.java).setAction(RecordingService.ACTION_CAPTIONS), 0, 2)
        org.robolectric.shadows.ShadowLooper.idleMainLooper()
        second.stop()
        org.robolectric.shadows.ShadowLooper.idleMainLooper()
        assertEquals("opened by the person: not stopped", 1, stops())
        assertEquals("they still run", running, forStart())

        controller.get().onStartCommand(Intent(app, RecordingService::class.java).setAction(RecordingService.ACTION_TOGGLE), 0, 3)
        pumpUntil("the recording to be saved") { !RecordingService.isRecording }
        assertEquals("nothing records any more", running, forStart())
        com.echoledger.mobile.assist.AssistHub.reset()
    }

    /** Captions off in Settings: a start on the call would hear nothing, so the service says so and turns nothing on. */
    @Test
    @org.robolectric.annotation.Config(sdk = [34])
    fun `with captions off in Settings a start on the call is told so, and no captions start`() {
        com.echoledger.mobile.assist.AssistHub.reset()
        runBlocking { app.graph.settings.update { it.copy(captionsEnabled = false) } }
        app.graph.helper.attach(OneTrackHelper(seconds = 60), source = "adb")
        app.getSystemService(android.media.AudioManager::class.java).mode = android.media.AudioManager.MODE_IN_COMMUNICATION
        val controller = buildService(
            RecordingService::class.java,
            Intent(app, RecordingService::class.java).setAction(RecordingService.ACTION_TOGGLE)
        ).create()
        controller.startCommand(0, 1)
        // The record button reads the settings before the recording starts.
        pumpUntil("the recording to start") { RecordingService.isRecording }
        com.echoledger.mobile.assist.AssistHub.recordingSession("rec-1")
        val log = java.io.File(app.filesDir, "capture-log.txt")
        val before = log.readText().length
        assertEquals(
            com.echoledger.mobile.assist.AssistHub.ForStart.Off,
            runBlocking { com.echoledger.mobile.assist.AssistHub.captions!!.forStart() }
        )
        assertFalse("no captions started", log.readText().drop(before).contains("captions started again for a start"))
        controller.get().onStartCommand(Intent(app, RecordingService::class.java).setAction(RecordingService.ACTION_TOGGLE), 0, 2)
        pumpUntil("the recording to be saved") { !RecordingService.isRecording }
        com.echoledger.mobile.assist.AssistHub.reset()
    }

    /** The capture journal (v1.8 0.2b) from the service: the stages a call reached, and why it stopped. */
    @Test
    fun `a call the helper reports goes into the capture journal stage by stage, with why it stopped`() {
        val helper = RecordingHelper()
        app.graph.helper.attach(helper, source = "adb")
        start(RecordingService.ACTION_ARM)
        pumpUntil("armed") { settings().autoRecordArmed && helper.listener != null }
        assertTrue(CallJournal.book(app).marks.any { it.kind == CallJournal.State.ARMED && it.value == "helper ready" })

        helper.listener!!.onCallStarted("com.whatsapp")
        pumpUntil("the call to start recording") { CallJournal.book(app).calls.any { it.reached(CallJournal.Stage.STARTED) } }
        Thread.sleep(3_200) // a call shorter than 3 s is a missed or rejected one, dropped without a word
        helper.listener!!.onCallEnded()
        pumpUntil("the call to be finished") { CallJournal.book(app).calls.singleOrNull()?.finished == true }

        val call = CallJournal.book(app).calls.single()
        assertEquals("whatsapp", call.app)
        assertEquals(CallJournal.Seen.HELPER, call.seenBy)
        // Nothing said the call was answered, so it was saved and skipped (it can be restored for a day).
        assertEquals(listOf("detected", "armed", "started", "saved"), call.stages.map { it.stage })
        assertEquals("skipped", call.result)
        assertEquals("not answered", call.note)
        assertTrue(call.endedAtMs != null)
    }

    /**
     * A helper that plays [pcm] (48 kHz stereo, left = this side, right = the other side) into the call's pipe. Robolectric's
     * pipe is a file, so it is all written before the capture's reader starts (a reader that came first would find the
     * file empty and stop, as at the end of a real pipe).
     */
    private class ScriptedHelper(private val pcm: ShortArray, private val refuses: Int = 0) : ICaptureHelper.Stub() {
        var listener: ICallListener? = null

        /** How often it was asked to record; the first [refuses] times it says no. */
        @Volatile var asked = 0

        @Volatile private var sink: android.os.ParcelFileDescriptor? = null

        override fun version() = 1
        override fun uid() = 2000
        override fun capabilities() = ""
        override fun startCapture(sink: android.os.ParcelFileDescriptor?, sampleRate: Int, micSource: Int): Boolean {
            if (++asked <= refuses) return false
            val mine = sink!!.dup()
            this.sink = mine
            java.io.FileOutputStream(mine.fileDescriptor).write(Pcm.toLittleEndianBytes(pcm))
            return true
        }
        override fun startPhoneCapture(sink: android.os.ParcelFileDescriptor?, sampleRate: Int, micSource: Int) =
            startCapture(sink, sampleRate, micSource)
        override fun arm(on: Boolean): String = if (on) "armed" else "disarmed"
        override fun setCallApps(packages: Array<out String>?) = Unit
        override fun selfTest(): String = "ok"
        override fun captureChannels(): Int = 2
        override fun players(): String = "[]"
        override fun armApps(uids: IntArray?, voiceChat: Boolean): String = "armed"
        override fun startAppCapture(sink: android.os.ParcelFileDescriptor?, uid: Int, usage: Int, voiceChat: Boolean): Boolean = false
        override fun stopAppCapture() = Unit
        override fun stopCapture() {
            runCatching { sink?.close() }
        }
        override fun setCallListener(listener: ICallListener?) {
            this.listener = listener
        }
        override fun destroy() = Unit
    }

    private val rate = Pcm.CAPTURE_RATE

    private fun tone(ms: Long): ShortArray = ShortArray((rate * ms / 1000).toInt()) { i ->
        (kotlin.math.sin(2 * Math.PI * 425 * i / rate) * 0.2 * 32767).toInt().toShort()
    }

    private fun quiet(ms: Long): ShortArray = ShortArray((rate * ms / 1000).toInt())

    /** Voiced speech stand-in: many harmonics of a gliding pitch with syllable-like loudness (as ConnectGateTest's). */
    private fun speech(ms: Long): ShortArray {
        val random = kotlin.random.Random(1)
        var phase = 0.0
        return ShortArray((rate * ms / 1000).toInt()) { i ->
            val t = i.toDouble() / rate
            phase += 2 * Math.PI * (130 + 40 * kotlin.math.sin(2 * Math.PI * 1.7 * t)) / rate
            var v = 0.0
            for (h in 1..24) v += kotlin.math.sin(phase * h) / 24
            val syllable = 0.6 + 0.4 * kotlin.math.abs(kotlin.math.sin(2 * Math.PI * 3 * t))
            ((v * syllable * 0.5 + random.nextDouble(-0.02, 0.02)) * 32767).toInt().toShort()
        }
    }

    private fun join(vararg parts: ShortArray): ShortArray = parts.fold(ShortArray(0)) { a, b -> a + b }

    private fun stereo(near: ShortArray, far: ShortArray): ShortArray =
        ShortArray(minOf(near.size, far.size) * 2) { i -> if (i % 2 == 0) near[i / 2] else far[i / 2] }

    /**
     * A call ([pkg]: WhatsApp) through [helper] that lasts a little over 3 s; its journal entry once it is finished.
     * [meanwhile] happens before it ends.
     */
    private fun callThrough(helper: ScriptedHelper, pkg: String = "com.whatsapp", meanwhile: () -> Unit = {}): CallJournal.Call {
        app.graph.helper.attach(helper, source = "adb")
        start(RecordingService.ACTION_ARM)
        pumpUntil("armed") { settings().autoRecordArmed && helper.listener != null }
        helper.listener!!.onCallStarted(pkg)
        pumpUntil("the call to start recording") { CallJournal.book(app).calls.any { it.reached(CallJournal.Stage.STARTED) } }
        Thread.sleep(3_200) // a call shorter than 3 s is a missed or rejected one
        hearTheHelper()
        meanwhile()
        helper.listener!!.onCallEnded()
        pumpUntil("the call to be finished") { CallJournal.book(app).calls.singleOrNull()?.finished == true }
        return CallJournal.book(app).calls.single()
    }

    // ---- BW-165: a call whose recording the person ended is not recorded again while it goes on ------------------------

    private fun audioMode(mode: Int) {
        app.getSystemService(android.media.AudioManager::class.java).mode = mode
    }

    private fun answeredCall() = stereo(join(quiet(3_000), speech(4_000)), join(tone(1_000), quiet(2_000), speech(4_000)))

    /** Auto-record on, with [helper] as the phone's capture helper. */
    private fun armedWith(helper: ScriptedHelper): RecordingService {
        app.graph.helper.attach(helper, source = "adb")
        val service = start(RecordingService.ACTION_ARM)
        pumpUntil("armed") { settings().autoRecordArmed && helper.listener != null }
        return service
    }

    /** A WhatsApp call that is recorded by itself, [goesOnMs] long until now. */
    private fun recordedCall(helper: ScriptedHelper, goesOnMs: Long): RecordingService {
        audioMode(android.media.AudioManager.MODE_IN_COMMUNICATION)
        val service = armedWith(helper)
        helper.listener!!.onCallStarted("com.whatsapp")
        pumpUntil("the call to be recorded, or refused") { helper.asked == 1 }
        Thread.sleep(goesOnMs)
        return service
    }

    /** The person taps [tap] (Stop, or Stop and delete until its Undo has run out), and nothing is left to save. */
    private fun endedByHand(service: RecordingService, tap: String) {
        service.onStartCommand(RecordingService.intent(app, tap, from = "test"), 0, 2)
        pumpUntil("the recording to end") {
            org.robolectric.shadows.ShadowLooper.idleMainLooper(100, java.util.concurrent.TimeUnit.MILLISECONDS)
            !RecordingService.isRecording && !RecordingService.isSaving
        }
    }

    /** The service looks at its calls every 5 s (the backup start is there): two of those looks. */
    private fun twoLooks() = repeat(2) {
        org.robolectric.shadows.ShadowLooper.idleMainLooper(5, java.util.concurrent.TimeUnit.SECONDS)
        pumpUntil("nothing left to save") { !RecordingService.isSaving }
    }

    private fun assertLeftAlone(helper: ScriptedHelper, asked: Int) {
        twoLooks()
        assertFalse("it records again by itself", RecordingService.isRecording)
        assertEquals("how often the helper was asked to record", asked, helper.asked)
    }

    /** The backup start once took a call ended by hand for one whose start was missed, and wrote over what was saved. */
    private fun noBackupStart(tap: String) {
        val helper = ScriptedHelper(answeredCall())
        val service = recordedCall(helper, goesOnMs = 5_200)
        endedByHand(service, tap)
        val saved = app.graph.recordings.all().map { it.id to it.sha256 }

        assertLeftAlone(helper, asked = 1)

        assertEquals("what is saved stays as it is", saved, app.graph.recordings.all().map { it.id to it.sha256 })
        assertEquals(if (tap == RecordingService.ACTION_STOP) 1 else 0, saved.size)
    }

    @Test
    fun `a call stopped by hand gets no backup start`() = noBackupStart(RecordingService.ACTION_STOP)

    @Test
    fun `a call deleted by hand gets no backup start`() = noBackupStart(RecordingService.ACTION_DISCARD_NOW)

    /** Android closed the app, and the capture helper too: both are new, and the helper reports the call it finds. */
    private fun notAfterANewStart(tap: String) {
        val service = recordedCall(ScriptedHelper(answeredCall()), goesOnMs = 0)
        endedByHand(service, tap)
        closeService(service)

        val helper = ScriptedHelper(answeredCall())
        armedWith(helper)
        helper.listener!!.onCallStarted("com.whatsapp")

        assertLeftAlone(helper, asked = 0)
    }

    @Test
    fun `a call stopped by hand is left alone by an app that was started again`() = notAfterANewStart(RecordingService.ACTION_STOP)

    @Test
    fun `a call deleted by hand is left alone by an app that was started again`() = notAfterANewStart(RecordingService.ACTION_DISCARD_NOW)

    /** Nobody saw the end of the stopped call: the app was closed. A call hours later is another one, and is recorded. */
    @Test
    fun `an app that was closed for hours takes the next call for a new one`() {
        fun recordedAfter(hours: Long): Boolean {
            StoppedCall.keep(app, "whatsapp", nowMs = System.currentTimeMillis() - hours * 60 * 60_000)
            audioMode(android.media.AudioManager.MODE_IN_COMMUNICATION)
            val helper = ScriptedHelper(answeredCall())
            val service = armedWith(helper)
            helper.listener!!.onCallStarted("com.whatsapp")
            pumpUntil("the call to be heard") { true }
            val recorded = helper.asked == 1
            closeService(service)
            pumpUntil("nothing left to save") { !RecordingService.isSaving }
            return recorded
        }
        assertFalse("the same call, a moment later", recordedAfter(hours = 0))
        assertTrue("the next day", recordedAfter(hours = 20))
    }

    /** A new helper knows nothing of the call before it: it reports the one going on, and is there for a backup start. */
    private fun notWithANewHelper(tap: String) {
        val service = recordedCall(ScriptedHelper(answeredCall()), goesOnMs = 5_200)
        endedByHand(service, tap)

        val helper = ScriptedHelper(answeredCall())
        app.graph.helper.attach(helper, source = "shizuku")
        helper.listener!!.onCallStarted("com.whatsapp")

        assertLeftAlone(helper, asked = 0)
    }

    @Test
    fun `a call stopped by hand is left alone by a helper that comes back`() = notWithANewHelper(RecordingService.ACTION_STOP)

    @Test
    fun `a call deleted by hand is left alone by a helper that comes back`() = notWithANewHelper(RecordingService.ACTION_DISCARD_NOW)

    /** Another call rings and takes the audio mode, or the mode drops out for a moment: the helper says ended, then started. */
    private fun notWhenReportedTwice(tap: String) {
        val helper = ScriptedHelper(answeredCall())
        val service = recordedCall(helper, goesOnMs = 3_200)
        endedByHand(service, tap)
        for (between in listOf(android.media.AudioManager.MODE_RINGTONE, android.media.AudioManager.MODE_NORMAL)) {
            audioMode(between)
            helper.listener!!.onCallEnded()
            pumpUntil("the end to be heard") { true }
            audioMode(android.media.AudioManager.MODE_IN_COMMUNICATION)
            helper.listener!!.onCallStarted("com.whatsapp")
            pumpUntil("the start to be heard") { true }
            assertFalse("after mode $between", RecordingService.isRecording)
        }
        assertLeftAlone(helper, asked = 1)
    }

    @Test
    fun `a call stopped by hand is left alone when it is reported a second time`() = notWhenReportedTwice(RecordingService.ACTION_STOP)

    @Test
    fun `a call deleted by hand is left alone when it is reported a second time`() =
        notWhenReportedTwice(RecordingService.ACTION_DISCARD_NOW)

    /** The rule ends with its call, also when the helper went away before it could say so. */
    @Test
    fun `the call after one stopped by hand is recorded`() {
        val first = ScriptedHelper(answeredCall())
        val service = recordedCall(first, goesOnMs = 3_200)
        endedByHand(service, RecordingService.ACTION_STOP)
        audioMode(android.media.AudioManager.MODE_NORMAL)
        first.listener!!.onCallEnded()
        pumpUntil("the end to be heard") { true }
        Thread.sleep(StoppedCall.SAME_CALL_MS + 100)
        audioMode(android.media.AudioManager.MODE_IN_COMMUNICATION)
        first.listener!!.onCallStarted("com.whatsapp")
        pumpUntil("the next call to be recorded") { first.asked == 2 && RecordingService.isRecording }
        endedByHand(service, RecordingService.ACTION_STOP)

        val second = ScriptedHelper(answeredCall())
        app.graph.helper.attach(second, source = "shizuku")
        audioMode(android.media.AudioManager.MODE_NORMAL)
        twoLooks()
        Thread.sleep(StoppedCall.SAME_CALL_MS + 100)
        audioMode(android.media.AudioManager.MODE_IN_COMMUNICATION)
        second.listener!!.onCallStarted("com.whatsapp")
        pumpUntil("the call after that") { second.asked == 1 && RecordingService.isRecording }
    }

    /** The phone's own look at the audio mode, when the helper says nothing: a second call that rings is not the end of the first. */
    @Test
    fun `a call is not over while another one rings`() {
        val service = recordedCall(ScriptedHelper(answeredCall()), goesOnMs = 3_200)
        endedByHand(service, RecordingService.ACTION_STOP)
        fun ends() = CaptureLog.lines(app).count { it.contains("seen by the phone's audio mode") }
        val before = ends()
        audioMode(android.media.AudioManager.MODE_RINGTONE)
        repeat(2) { twoLooks() }
        assertEquals("while it rings", before, ends())
        audioMode(android.media.AudioManager.MODE_NORMAL)
        repeat(2) { twoLooks() }
        assertEquals("once the phone is quiet", before + 1, ends())
    }

    @Test
    fun `a Stop and delete taken back leaves its call as it was`() {
        val helper = ScriptedHelper(answeredCall())
        val service = recordedCall(helper, goesOnMs = 0)
        service.onStartCommand(RecordingService.intent(app, RecordingService.ACTION_DISCARD_NOW), 0, 2)
        assertEquals("whatsapp", StoppedCall.kept(app)?.app)
        service.onStartCommand(RecordingService.intent(app, RecordingService.ACTION_UNDO_DISCARD), 0, 3)
        assertNull(StoppedCall.kept(app))
        assertTrue(RecordingService.isRecording)
    }

    /** What the backup start is for: nobody ended this call's recording, its start was missed. */
    @Test
    fun `a call whose recording did not start is still made up for, once`() {
        val helper = ScriptedHelper(answeredCall(), refuses = 1)
        recordedCall(helper, goesOnMs = 5_200)
        assertFalse(RecordingService.isRecording)

        pumpUntil("the backup start") {
            org.robolectric.shadows.ShadowLooper.idleMainLooper(100, java.util.concurrent.TimeUnit.MILLISECONDS)
            RecordingService.isRecording
        }

        assertEquals(2, helper.asked)
    }

    /**
     * Review of 2.0.5: a Stop and delete (or the start banner's Don't record) still counting down when the call ends. The
     * call is stored only to be deleted when that Undo time is over: never kept, asked about or sent.
     */
    @Test
    fun `a call that ends during a pending Stop and delete is deleted after its Undo, never kept or sent`() {
        val far = join(tone(1_000), quiet(2_000), speech(4_000))
        val helper = ScriptedHelper(stereo(join(quiet(3_000), speech(4_000)), far))
        app.graph.helper.attach(helper, source = "adb")
        val service = start(RecordingService.ACTION_ARM)
        pumpUntil("armed") { settings().autoRecordArmed && helper.listener != null }
        helper.listener!!.onCallStarted("com.whatsapp")
        pumpUntil("the call to start recording") { CallJournal.book(app).calls.any { it.reached(CallJournal.Stage.STARTED) } }
        Thread.sleep(3_200)
        service.onStartCommand(Intent(app, RecordingService::class.java).setAction(RecordingService.ACTION_DISCARD_NOW), 0, 5)
        assertTrue("the delete counts down", RecordingService.pillState.value.discarding)
        // Overlays only from here: a live pill's pulse would never let the looper go idle; the card's line needs them.
        org.robolectric.shadows.ShadowSettings.setCanDrawOverlays(true)
        helper.listener!!.onCallEnded()
        pumpUntil("the call to be finished") { CallJournal.book(app).calls.singleOrNull()?.finished == true }
        pumpUntil("stored only to be deleted") { app.graph.recordings.all().singleOrNull()?.state == Decisions.DISCARDING }

        val rec = app.graph.recordings.all().single()
        assertEquals(CallJournal.Result.DISCARDED.wire, CallJournal.book(app).calls.single().result)
        assertNull("nothing asks about it", rec.transcribe)
        assertEquals("its Undo is on this process's card", Decisions.PROCESS, rec.undoIn)
        pumpUntil("Deleted · Undo on the card") {
            com.echoledger.mobile.overlay.DecisionPopup.showingMode == com.echoledger.mobile.overlay.DecisionPopup.Mode.DELETED
        }
        val work = androidx.work.WorkManager.getInstance(app)
        assertTrue(
            "nothing is sent",
            work.getWorkInfosForUniqueWork("upload-${rec.id}").get().none { it.state == androidx.work.WorkInfo.State.ENQUEUED }
        )
        val delete = work.getWorkInfosForUniqueWork(DiscardLaterWorker.workName(rec.id)).get().single()
        assertTrue(
            "deleted after the Undo time that was left",
            delete.initialDelayMillis <= PillMachine.UNDO_MS + Decisions.DISCARD_GRACE_MS
        )
        androidx.work.testing.WorkManagerTestInitHelper.getTestDriver(app)!!.setInitialDelayMet(delete.id)
        pumpUntil("deleted") { app.graph.recordings.all().isEmpty() }
        awaitJobOver(delete.id)
    }

    @Test
    @org.robolectric.annotation.Config(sdk = [34])
    fun `with Don't record calls, Record by hand still records`() {
        runBlocking { app.graph.settings.update { it.copy(afterEachCall = com.echoledger.mobile.calls.CallChoice.OFF) } }
        val helper = OneTrackHelper(seconds = 2)
        app.graph.helper.attach(helper, source = "adb")
        app.getSystemService(android.media.AudioManager::class.java).mode = android.media.AudioManager.MODE_IN_COMMUNICATION
        val controller = buildService(
            RecordingService::class.java,
            Intent(app, RecordingService::class.java).setAction(RecordingService.ACTION_TOGGLE)
        ).create()
        controller.startCommand(0, 1)
        pumpUntil("the recording to start") { RecordingService.isRecording }
        hearTheHelper()
        controller.get().onStartCommand(Intent(app, RecordingService::class.java).setAction(RecordingService.ACTION_TOGGLE), 0, 2)
        pumpUntil("the recording to be saved") { saved() && app.graph.recordings.all().isNotEmpty() }
        assertTrue(app.graph.recordings.all().single().durationMs > 0)
    }

    /**
     * v1.8 0.2 review: while an outgoing call rings, the ringback tone and your own voice fill both channels. That is
     * neither "both channels have audio" nor an answer: the journal keeps the answer the recording's gate saw.
     */
    @Test
    fun `a call that only rang has no answer and no both-channels stage in the journal, however loud the ringback`() {
        val far = join(tone(1_000), quiet(2_000), tone(1_000), quiet(2_000))
        val call = callThrough(ScriptedHelper(stereo(speech(6_000), far)))
        assertEquals(null, call.answeredAtMs)
        assertFalse(call.stages.map { it.stage }.toString(), call.reached(CallJournal.Stage.BOTH_AUDIO))
        assertEquals("skipped", call.result)
    }

    @Test
    fun `the answer the gate saw goes into the journal, and both channels count from it`() {
        val far = join(tone(1_000), quiet(2_000), speech(4_000))
        val call = callThrough(ScriptedHelper(stereo(join(quiet(3_000), speech(4_000)), far)))
        assertEquals("the other side spoke", call.answeredBy)
        val answeredAfterMs = call.answeredAtMs!! - call.atMs
        assertTrue("answered $answeredAfterMs ms after the call was seen", answeredAfterMs in 2_500L..4_500L)
        assertTrue(call.reached(CallJournal.Stage.BOTH_AUDIO))
    }

    /**
     * A helper that refuses to record, the way it does when another app holds the microphone ([words] what it says, null
     * for nothing).
     */
    private class RefusingHelper(private val words: String? = "Call capture could not start: mic: did not start") : ICaptureHelper.Stub() {
        var listener: ICallListener? = null

        override fun version() = 1
        override fun uid() = 2000
        override fun capabilities() = ""
        override fun startCapture(sink: android.os.ParcelFileDescriptor?, sampleRate: Int, micSource: Int): Boolean {
            words?.let { listener?.onError(it) }
            return false
        }
        override fun startPhoneCapture(sink: android.os.ParcelFileDescriptor?, sampleRate: Int, micSource: Int) =
            startCapture(sink, sampleRate, micSource)
        override fun arm(on: Boolean): String = if (on) "armed" else "disarmed"
        override fun setCallApps(packages: Array<out String>?) = Unit
        override fun selfTest(): String = "ok"
        override fun captureChannels(): Int = 2
        override fun players(): String = "[]"
        override fun armApps(uids: IntArray?, voiceChat: Boolean): String = "armed"
        override fun startAppCapture(sink: android.os.ParcelFileDescriptor?, uid: Int, usage: Int, voiceChat: Boolean): Boolean = false
        override fun stopAppCapture() = Unit
        override fun stopCapture() = Unit
        override fun setCallListener(listener: ICallListener?) {
            this.listener = listener
        }
        override fun destroy() = Unit
    }

    @Test
    fun `a call the helper cannot record is journaled where it stopped, with the reason from the helper's words`() {
        val helper = RefusingHelper()
        app.graph.helper.attach(helper, source = "adb")
        start(RecordingService.ACTION_ARM)
        pumpUntil("armed") { settings().autoRecordArmed && helper.listener != null }

        helper.listener!!.onCallStarted("us.zoom.videomeetings")
        pumpUntil("the call to be journaled") { CallJournal.book(app).calls.singleOrNull()?.finished == true }

        val call = CallJournal.book(app).calls.single()
        assertEquals("zoom", call.app)
        assertEquals(listOf("detected", "armed"), call.stages.map { it.stage })
        assertEquals(CallJournal.Failure("started", "mic_busy", com.echoledger.mobile.calls.MissedReason.MIC_BUSY.detail), call.failure)
        assertFalse(RecordingService.isRecording)
    }

    @Test
    fun `with Don't record calls a call is not recorded, and the journal says why`() {
        runBlocking { app.graph.settings.update { it.copy(afterEachCall = com.echoledger.mobile.calls.CallChoice.OFF) } }
        val helper = RefusingHelper()
        app.graph.helper.attach(helper, source = "adb")
        start(RecordingService.ACTION_ARM)
        pumpUntil("armed") { settings().autoRecordArmed && helper.listener != null }

        helper.listener!!.onCallStarted("us.zoom.videomeetings")
        pumpUntil("the call to be journaled") { CallJournal.book(app).calls.singleOrNull()?.finished == true }

        val call = CallJournal.book(app).calls.single()
        assertEquals(CallJournal.Result.NOT_WANTED.wire, call.result)
        assertEquals(CallJournal.NotWanted.CALLS_OFF, call.note)
        assertNull("nothing was asked of the helper", call.failure)
        assertFalse(RecordingService.isRecording)
    }

    @Test
    fun `with the storage known full and the safety net off a call is not recorded, and the phone says so`() {
        shadowOf(app).grantPermissions(android.Manifest.permission.POST_NOTIFICATIONS)
        com.echoledger.mobile.notify.Notifications.createChannels(app)
        val gb = com.echoledger.mobile.core.StorageRules.GB
        com.echoledger.mobile.net.StorageWatch.take(
            app,
            com.echoledger.mobile.data.StorageInfoDto(usedBytes = 2 * gb, totalBytes = 2 * gb, level = "full", fullDeviceDays = 0)
        )
        val helper = RefusingHelper()
        app.graph.helper.attach(helper, source = "adb")
        start(RecordingService.ACTION_ARM)
        pumpUntil("armed") { settings().autoRecordArmed && helper.listener != null }

        helper.listener!!.onCallStarted("us.zoom.videomeetings")
        pumpUntil("the call to be journaled") { CallJournal.book(app).calls.singleOrNull()?.finished == true }

        val call = CallJournal.book(app).calls.single()
        assertEquals(CallJournal.Result.NOT_WANTED.wire, call.result)
        assertEquals(CallJournal.NotWanted.STORAGE_FULL, call.note)
        assertNull("nothing was asked of the helper", call.failure)
        assertFalse(RecordingService.isRecording)
        val manager = app.getSystemService(android.app.NotificationManager::class.java)
        val said = shadowOf(manager).allNotifications.single {
            it.extras.getCharSequence(android.app.Notification.EXTRA_TITLE).toString() == "Not recorded · storage full"
        }
        assertEquals(
            com.echoledger.mobile.MainActivity.OPEN_FREE_UP,
            shadowOf(said.contentIntent).savedIntent.getStringExtra(com.echoledger.mobile.MainActivity.EXTRA_OPEN)
        )
    }

    @Test
    fun `with the safety net on a call is still recorded while the storage is full`() {
        val gb = com.echoledger.mobile.core.StorageRules.GB
        com.echoledger.mobile.net.StorageWatch.take(
            app,
            com.echoledger.mobile.data.StorageInfoDto(usedBytes = 2 * gb, totalBytes = 2 * gb, level = "full", fullDeviceDays = 7)
        )
        val helper = RefusingHelper()
        app.graph.helper.attach(helper, source = "adb")
        start(RecordingService.ACTION_ARM)
        pumpUntil("armed") { settings().autoRecordArmed && helper.listener != null }

        helper.listener!!.onCallStarted("us.zoom.videomeetings")
        pumpUntil("the call to be journaled") { CallJournal.book(app).calls.singleOrNull()?.finished == true }

        // The helper was asked to record it (it refused here: the test's helper records nothing).
        assertNotNull(CallJournal.book(app).calls.single().failure)
    }

    @Test
    fun `a refused start is never blamed on a problem from an earlier capture`() {
        // An hour ago another app held the microphone; this time the helper gives no reason.
        CaptureProblems.record(app, "Call capture could not start: mic: did not start")
        val helper = RefusingHelper(words = null)
        app.graph.helper.attach(helper, source = "adb")
        start(RecordingService.ACTION_ARM)
        pumpUntil("armed") { settings().autoRecordArmed && helper.listener != null }

        helper.listener!!.onCallStarted("us.zoom.videomeetings")
        pumpUntil("the start to be refused") { CallJournal.book(app).calls.isNotEmpty() && !RecordingService.isRecording }
        // The helper's words may still be on their way from its process: it waits a moment for them.
        org.robolectric.shadows.ShadowLooper.idleMainLooper(1, java.util.concurrent.TimeUnit.SECONDS)
        pumpUntil("the call to be journaled") { CallJournal.book(app).calls.singleOrNull()?.finished == true }

        val failure = CallJournal.book(app).calls.single().failure
        assertEquals(CallJournal.Failure("started", "unknown", com.echoledger.mobile.calls.MissedReason.UNKNOWN.detail), failure)
    }

    @Test
    fun `a phone line that would not open is said so, not blamed on the microphone`() {
        runBlocking { app.graph.settings.update { it.copy(phoneCalls = "always") } }
        val helper = RefusingHelper("Call capture could not start: phone line (both directions): did not start; phone line: did not start")
        app.graph.helper.attach(helper, source = "adb")
        start(RecordingService.ACTION_ARM)
        pumpUntil("armed") { settings().autoRecordArmed && helper.listener != null }

        helper.listener!!.onCallStarted(com.echoledger.mobile.core.CallTargets.TELEPHONY)
        pumpUntil("the call to be journaled") { CallJournal.book(app).calls.singleOrNull()?.finished == true }

        val call = CallJournal.book(app).calls.single()
        assertEquals("phone_call", call.app)
        assertEquals(CallJournal.Failure("started", "unknown", com.echoledger.mobile.calls.MissedReason.PHONE_LINE), call.failure)
    }

    /** v1.8 0.3 review: a SIM call whose line would not open, said once and quietly; never the helper advice. */
    @Test
    fun `a phone line that would not open says nothing when the Phone app's recording is coming, else one quiet line`() {
        org.robolectric.shadows.ShadowBuild.setManufacturer("samsung")
        shadowOf(app).grantPermissions(
            android.Manifest.permission.POST_NOTIFICATIONS,
            android.Manifest.permission.READ_CALL_LOG,
            com.echoledger.mobile.calls.PhoneAppRecordings.permission()
        )
        android.provider.Settings.System.putString(
            app.contentResolver,
            com.echoledger.mobile.calls.PhoneAppRecordings.SAMSUNG_AUTO_RECORD,
            "1"
        )
        runBlocking { app.graph.settings.update { it.copy(phoneCalls = "always") } }
        val helper = RefusingHelper("Call capture could not start: phone line (both directions): did not start; phone line: did not start")
        app.graph.helper.attach(helper, source = "adb")
        start(RecordingService.ACTION_ARM)
        pumpUntil("armed") { settings().autoRecordArmed && helper.listener != null }
        val notifications = shadowOf(app.getSystemService(android.app.NotificationManager::class.java))
        fun titles() = notifications.allNotifications.map { it.extras.getString(android.app.Notification.EXTRA_TITLE) }

        helper.listener!!.onCallStarted(com.echoledger.mobile.core.CallTargets.TELEPHONY)
        pumpUntil("the call to be journaled") { CallJournal.book(app).calls.singleOrNull()?.finished == true }
        org.robolectric.shadows.ShadowLooper.idleMainLooper(1, java.util.concurrent.TimeUnit.SECONDS)
        assertTrue(
            "the Phone app records every call: its recording comes in, nothing to say: ${titles()}",
            titles().none {
                it?.contains("not recorded") ==
                    true ||
                    it == "No audio was captured"
            }
        )
        helper.listener!!.onCallEnded()

        android.provider.Settings.System.putString(
            app.contentResolver,
            com.echoledger.mobile.calls.PhoneAppRecordings.SAMSUNG_AUTO_RECORD,
            "0"
        )
        helper.listener!!.onCallStarted(com.echoledger.mobile.core.CallTargets.TELEPHONY)
        pumpUntil("the second call to be journaled") { CallJournal.book(app).calls.count { it.finished } == 2 }
        pumpUntil("the line about it") { titles().contains("Phone call not recorded") }
        val text = notifications.allNotifications.single {
            it.extras.getString(android.app.Notification.EXTRA_TITLE) ==
                "Phone call not recorded"
        }
            .extras.getCharSequence(android.app.Notification.EXTRA_BIG_TEXT).toString()
        assertTrue(text, text.contains(com.echoledger.mobile.calls.PhoneAppRecordings.guide("samsung")))
        assertFalse(text, text.contains("helper"))
        assertTrue("never the high-priority helper alert", titles().none { it == "Call not recorded" || it == "No audio was captured" })
    }

    /**
     * v1.8 0.3 review: a SIM call that kept your voice only, on a phone whose Phone app records every call: its two-sided
     * copy is looked for and brought in, so nothing tells the person to restart the helper.
     */
    @Test
    fun `a one-sided phone call whose Phone app recording is coming says nothing, and its copy is looked for`() {
        org.robolectric.shadows.ShadowBuild.setManufacturer("samsung")
        shadowOf(app).grantPermissions(
            android.Manifest.permission.POST_NOTIFICATIONS,
            android.Manifest.permission.READ_CALL_LOG,
            com.echoledger.mobile.calls.PhoneAppRecordings.permission()
        )
        android.provider.Settings.System.putString(
            app.contentResolver,
            com.echoledger.mobile.calls.PhoneAppRecordings.SAMSUNG_AUTO_RECORD,
            "1"
        )
        runBlocking { app.graph.settings.update { it.copy(phoneCalls = "always") } }
        // Your voice the whole call; the other side's channel digital silence (the line gave only your side).
        val call = callThrough(ScriptedHelper(stereo(speech(18_000), quiet(18_000))), com.echoledger.mobile.core.CallTargets.TELEPHONY)
        assertEquals(call.toString(), "kept", call.result)
        org.robolectric.shadows.ShadowLooper.idleMainLooper(1, java.util.concurrent.TimeUnit.SECONDS)
        val titles = shadowOf(app.getSystemService(android.app.NotificationManager::class.java)).allNotifications
            .map { it.extras.getString(android.app.Notification.EXTRA_TITLE) }
        assertTrue(titles.toString(), titles.none { it == "Only your voice was recorded" })
        assertEquals("the Phone app's two-sided copy is looked for", 1, com.echoledger.mobile.calls.PendingImports.waiting(app).size)
        // It waits for that copy undecided, with no card of its own: the copy replaces it, so one call is one card.
        val own = app.graph.recordings.all().single()
        assertEquals("pending_decision", own.state)
        assertEquals(null, com.echoledger.mobile.overlay.DecisionPopup.showingFor)
        val keptLater = androidx.work.WorkManager.getInstance(app)
            .getWorkInfosForUniqueWork(
                com.echoledger.mobile.calls.DecisionTimeoutWorker.workName(own.id)
            ).get(10, java.util.concurrent.TimeUnit.SECONDS)
        assertTrue(keptLater.isEmpty())
    }

    /** v1.8 0.3 re-review: only the phone line's own failure gets the Phone app line; others keep their words and fix. */
    @Test
    fun `a phone call that could not start for another reason keeps its own words and the Setup button`() {
        shadowOf(app).grantPermissions(android.Manifest.permission.POST_NOTIFICATIONS)
        runBlocking { app.graph.settings.update { it.copy(phoneCalls = "always") } }
        val helper = RefusingHelper("Call capture could not start: mic: did not start")
        app.graph.helper.attach(helper, source = "adb")
        start(RecordingService.ACTION_ARM)
        pumpUntil("armed") { settings().autoRecordArmed && helper.listener != null }
        helper.listener!!.onCallStarted(com.echoledger.mobile.core.CallTargets.TELEPHONY)
        pumpUntil("the call to be journaled") { CallJournal.book(app).calls.singleOrNull()?.finished == true }
        val notifications = shadowOf(app.getSystemService(android.app.NotificationManager::class.java))
        pumpUntil("the notice") {
            notifications.allNotifications.any { it.extras.getString(android.app.Notification.EXTRA_TITLE) == "Call not recorded" }
        }
        val text = notifications.allNotifications.single {
            it.extras.getString(android.app.Notification.EXTRA_TITLE) == "Call not recorded"
        }
            .extras.getCharSequence(android.app.Notification.EXTRA_BIG_TEXT).toString()
        assertTrue(text, text.contains("mic: did not start"))
        assertTrue(
            notifications.allNotifications.none {
                it.extras.getString(android.app.Notification.EXTRA_TITLE) ==
                    "Phone call not recorded"
            }
        )
    }

    /**
     * v1.8 0.3 re-review: a one-sided recording is held only once its call waits for the Phone app's copy, so a release
     * that runs in between (another call's check ending, the app opening) never lets it go before the copy can come.
     */
    @Test
    fun `a one-sided phone call's recording is held only after its wait for the Phone app's copy is there`() {
        org.robolectric.shadows.ShadowBuild.setManufacturer("samsung")
        shadowOf(
            app
        ).grantPermissions(android.Manifest.permission.READ_CALL_LOG, com.echoledger.mobile.calls.PhoneAppRecordings.permission())
        android.provider.Settings.System.putString(
            app.contentResolver,
            com.echoledger.mobile.calls.PhoneAppRecordings.SAMSUNG_AUTO_RECORD,
            "1"
        )
        runBlocking { app.graph.settings.update { it.copy(phoneCalls = "always") } }
        val helper = ScriptedHelper(stereo(speech(18_000), quiet(18_000)))
        app.graph.helper.attach(helper, source = "adb")
        start(RecordingService.ACTION_ARM)
        pumpUntil("armed") { settings().autoRecordArmed && helper.listener != null }
        helper.listener!!.onCallStarted(com.echoledger.mobile.core.CallTargets.TELEPHONY)
        pumpUntil("the call to start recording") { CallJournal.book(app).calls.any { it.reached(CallJournal.Stage.STARTED) } }
        Thread.sleep(3_200)
        hearTheHelper()
        helper.listener!!.onCallEnded()
        org.robolectric.shadows.ShadowLooper.idleMainLooper()
        // Held on the saving thread; the main thread has not run since.
        val prefs = app.getSharedPreferences("phone_app_recordings", android.content.Context.MODE_PRIVATE)
        waitFor("the recording to be held", 20_000) { !prefs.getString("held", null).isNullOrEmpty() }
        val id = prefs.getString("held", null)!!.substringBefore(':')
        // A release now (another call's check ending) must leave it held: its call already waits for the copy.
        runBlocking { com.echoledger.mobile.calls.PhoneAppRecordings.releaseHeld(app) }
        assertEquals("pending_decision", app.graph.recordings.get(id)?.state)
        assertEquals(1, com.echoledger.mobile.calls.PendingImports.waiting(app).size)
    }

    /** v1.8 0.3 review: a SIM call EchoLedger recorded itself is not left waiting for the Phone app's copy. */
    @Test
    fun `a phone call EchoLedger recorded on both sides is not left waiting for the Phone app's copy`() {
        org.robolectric.shadows.ShadowBuild.setManufacturer("samsung")
        runBlocking { app.graph.settings.update { it.copy(phoneCalls = "always") } }
        val far = join(tone(1_000), quiet(2_000), speech(4_000))
        val call =
            callThrough(ScriptedHelper(stereo(join(quiet(3_000), speech(4_000)), far)), com.echoledger.mobile.core.CallTargets.TELEPHONY)
        assertEquals("phone_call", call.app)
        assertTrue(call.reached(CallJournal.Stage.BOTH_AUDIO))
        assertEquals(emptyList<LongRange>(), com.echoledger.mobile.calls.PendingImports.waiting(app))
        // A call is not the voice note the Record tile's offer follows (v2.1 UX-24).
        Thread.sleep(300)
        org.robolectric.shadows.ShadowLooper.idleMainLooper()
        assertFalse(settings().recordedOnce)
    }

    @Test
    fun `a call in an app whose auto-record is off is journaled as not wanted, and nothing records`() {
        runBlocking { app.graph.settings.update { it.copy(autoRecordApps = mapOf("whatsapp" to false)) } }
        val helper = RecordingHelper()
        app.graph.helper.attach(helper, source = "adb")
        start(RecordingService.ACTION_ARM)
        pumpUntil("armed") { settings().autoRecordArmed && helper.listener != null }
        pumpUntil("the choices to reach the journal") {
            CallJournal.book(app).settings.lastOrNull()?.choices?.appsOff == listOf("whatsapp")
        }

        helper.listener!!.onCallStarted("com.whatsapp")
        pumpUntil("the call to be journaled") { CallJournal.book(app).calls.singleOrNull()?.finished == true }

        val call = CallJournal.book(app).calls.single()
        assertEquals("not_wanted", call.result)
        assertEquals("auto-record is off for WhatsApp", call.note)
        assertFalse(RecordingService.isRecording)
    }

    @Test
    @org.robolectric.annotation.Config(sdk = [34])
    fun `the pill's look is read when a recording starts, never during it`() {
        runBlocking { app.graph.settings.update { it.copy(uiFlags = mapOf("ui_v2.recording_controls" to true)) } }
        app.graph.helper.attach(OneTrackHelper(seconds = 4), source = "adb")
        app.getSystemService(android.media.AudioManager::class.java).mode = android.media.AudioManager.MODE_IN_COMMUNICATION
        val toggle = Intent(app, RecordingService::class.java).setAction(RecordingService.ACTION_TOGGLE)
        val controller = buildService(RecordingService::class.java, toggle).create()
        controller.startCommand(0, 1)
        pumpUntil("the recording to start") { RecordingService.isRecording }
        assertTrue("on when it started", RecordingService.pillV2)

        // The server turns it off during the recording: the pill stays as it began.
        runBlocking { app.graph.settings.update { it.copy(uiFlags = emptyMap()) } }
        Thread.sleep(300)
        org.robolectric.shadows.ShadowLooper.idleMainLooper(200, java.util.concurrent.TimeUnit.MILLISECONDS)
        assertTrue("never changed during it", RecordingService.pillV2)
        hearTheHelper()
        controller.get().onStartCommand(toggle, 0, 2)
        pumpUntil("the recording to be saved") { saved() && app.graph.recordings.all().isNotEmpty() }
        pumpUntil("the first recording by hand counted") { settings().recordedOnce }

        // The next recording reads the flags again.
        controller.get().onStartCommand(toggle, 0, 3)
        pumpUntil("the next recording to start") { RecordingService.isRecording }
        assertFalse(RecordingService.pillV2)
        controller.get().onStartCommand(toggle, 0, 4)
        pumpUntil("the next recording to be saved") { !RecordingService.isRecording }
    }

    @Test
    @org.robolectric.annotation.Config(sdk = [34])
    fun `the new design chosen on this phone draws the new pill with no server flag (parity PH-OTH-032)`() {
        com.echoledger.mobile.ui.v2.shell.DesignChoice.set(app, com.echoledger.mobile.ui.v2.shell.Design.V2)
        try {
            app.graph.helper.attach(OneTrackHelper(seconds = 4), source = "adb")
            app.getSystemService(android.media.AudioManager::class.java).mode = android.media.AudioManager.MODE_IN_COMMUNICATION
            val toggle = Intent(app, RecordingService::class.java).setAction(RecordingService.ACTION_TOGGLE)
            val controller = buildService(RecordingService::class.java, toggle).create()
            controller.startCommand(0, 1)
            pumpUntil("the recording to start") { RecordingService.isRecording }
            assertTrue("the pill window draws the new pill", RecordingService.pillV2)
            controller.get().onStartCommand(toggle, 0, 2)
            pumpUntil("the recording to be saved") { !RecordingService.isRecording }
            // Back on classic, the next recording has classic's pill.
            com.echoledger.mobile.ui.v2.shell.DesignChoice.set(app, com.echoledger.mobile.ui.v2.shell.Design.Classic)
            controller.get().onStartCommand(toggle, 0, 3)
            pumpUntil("the next recording to start") { RecordingService.isRecording }
            assertFalse(RecordingService.pillV2)
            controller.get().onStartCommand(toggle, 0, 4)
            pumpUntil("the next recording to be saved") { !RecordingService.isRecording }
        } finally {
            com.echoledger.mobile.ui.v2.shell.DesignChoice.set(app, null)
        }
    }

    @Test
    fun `recording without the microphone permission ends quietly`() {
        shadowOf(app).denyPermissions(android.Manifest.permission.RECORD_AUDIO)
        val service = start(RecordingService.ACTION_TOGGLE)
        pumpUntil("the service to settle") { shadowOf(service).isStoppedBySelf }

        assertFalse(RecordingService.isRecording)
    }

    @Test
    fun `the service intent helper targets the service with the requested action`() {
        val intent = RecordingService.intent(app, RecordingService.ACTION_TOGGLE)

        assertEquals(RecordingService::class.java.name, intent.component!!.className)
        assertEquals(RecordingService.ACTION_TOGGLE, intent.action)
        assertEquals(
            setOf("ARM", "DISARM", "TOGGLE", "STOP"),
            setOf(
                RecordingService.ACTION_ARM,
                RecordingService.ACTION_DISARM,
                RecordingService.ACTION_TOGGLE,
                RecordingService.ACTION_STOP
            ).map {
                it.substringAfterLast('.')
            }.toSet()
        )
    }

    /** Signed in, set up and with the microphone: what the trampoline needs to record (v2.1 UX-24). */
    private fun readyToRecord() {
        shadowOf(app).grantPermissions(android.Manifest.permission.RECORD_AUDIO)
        runBlocking {
            app.graph.settings.update { it.copy(serverUrl = "https://echo.example", deviceId = "01JDEVICE", onboardingDone = true) }
        }
    }

    /** What the trampoline opened in the app (MainActivity's page), or null. */
    private fun openedPage(): String? = shadowOf(app).nextStartedActivity?.takeIf {
        it.component?.className == com.echoledger.mobile.MainActivity::class.java.name
    }?.getStringExtra(com.echoledger.mobile.MainActivity.EXTRA_OPEN)

    @Test
    fun `the quick settings trampoline starts a toggle and closes at once`() {
        readyToRecord()
        val controller = buildActivity(TileTrampolineActivity::class.java).create()
        pumpUntil("closed") { controller.get().isFinishing }

        val started = shadowOf(app).nextStartedService
        assertEquals(RecordingService.ACTION_TOGGLE, started.action)
        assertEquals("Quick Settings tile", started.getStringExtra(RecordingService.EXTRA_FROM))
    }

    @Test
    fun `the Record now app shortcut only starts, and says where it came from (Phase 1C A4)`() {
        readyToRecord()
        val shortcut = com.echoledger.mobile.shortcuts.AppShortcuts.build(app, app.resources, assist = true)
            .first { it.id == com.echoledger.mobile.shortcuts.AppShortcuts.RECORD }.intent
        val controller = buildActivity(TileTrampolineActivity::class.java, shortcut).create()
        pumpUntil("closed") { controller.get().isFinishing }

        val started = shadowOf(app).nextStartedService
        assertEquals(RecordingService.ACTION_START, started.action)
        assertEquals("App shortcut", started.getStringExtra(RecordingService.EXTRA_FROM))
    }

    @Test
    fun `the shortcut and the tile open the app when it could not record from them`() {
        val tile = android.content.Intent(app, TileTrampolineActivity::class.java)
        // Not signed in.
        shadowOf(app).grantPermissions(android.Manifest.permission.RECORD_AUDIO)
        buildActivity(TileTrampolineActivity::class.java, tile).create().also { c -> pumpUntil("closed") { c.get().isFinishing } }
        assertEquals(com.echoledger.mobile.shortcuts.AppShortcuts.OPEN_VOICE_NOTE, openedPage())
        assertNull(shadowOf(app).nextStartedService)
        // Signed in and set up, but no microphone permission: the Ready check, which asks for it.
        readyToRecord()
        shadowOf(app).denyPermissions(android.Manifest.permission.RECORD_AUDIO)
        buildActivity(TileTrampolineActivity::class.java, tile).create().also { c -> pumpUntil("closed") { c.get().isFinishing } }
        assertOpenedTheReadyCheckForTheMicrophone()
        assertNull(shadowOf(app).nextStartedService)
    }

    private fun assertOpenedTheReadyCheckForTheMicrophone() {
        val opened = shadowOf(app).nextStartedActivity
        assertEquals(com.echoledger.mobile.MainActivity::class.java.name, opened?.component?.className)
        assertEquals(com.echoledger.mobile.MainActivity.OPEN_READY, opened?.getStringExtra(com.echoledger.mobile.MainActivity.EXTRA_OPEN))
        assertEquals(
            com.echoledger.mobile.core.ReadyFix.MICROPHONE.name,
            opened?.getStringExtra(com.echoledger.mobile.MainActivity.EXTRA_FIX)
        )
    }

    @Test
    @org.robolectric.annotation.Config(sdk = [34])
    fun `when Android refuses the start, the shortcut opens the voice note page`() {
        readyToRecord()
        val refusing = TileTrampolineActivity.startService
        TileTrampolineActivity.startService = { _, _ -> throw android.app.ForegroundServiceStartNotAllowedException("not now") }
        try {
            val shortcut = com.echoledger.mobile.shortcuts.AppShortcuts.build(app, app.resources, assist = true)
                .first { it.id == com.echoledger.mobile.shortcuts.AppShortcuts.RECORD }.intent
            buildActivity(TileTrampolineActivity::class.java, shortcut).create().also { c -> pumpUntil("closed") { c.get().isFinishing } }
            assertEquals(com.echoledger.mobile.shortcuts.AppShortcuts.OPEN_VOICE_NOTE, openedPage())
        } finally {
            TileTrampolineActivity.startService = refusing
        }
    }

    @Test
    fun `a start from the shortcut that cannot record opens the app, and nothing else does`() {
        shadowOf(app).denyPermissions(android.Manifest.permission.RECORD_AUDIO)
        // The microphone permission went between the trampoline's check and the service's: the Ready check asks.
        val service = start(null)
        service.onStartCommand(RecordingService.intent(app, RecordingService.ACTION_START, from = "App shortcut"), 0, 2)
        pumpUntil("the app opened") { shadowOf(app).peekNextStartedActivity() != null }
        assertOpenedTheReadyCheckForTheMicrophone()
        // A start with no such origin (the app's own button, which asks itself) opens nothing.
        service.onStartCommand(RecordingService.intent(app, RecordingService.ACTION_TOGGLE, from = "record button"), 0, 3)
        Thread.sleep(300)
        org.robolectric.shadows.ShadowLooper.idleMainLooper()
        assertNull(shadowOf(app).nextStartedActivity)
    }

    /** A recording under way (the helper's, as the pill's tests). */
    private fun recordingUnderWay(): RecordingService {
        app.graph.helper.attach(OneTrackHelper(seconds = 4), source = "adb")
        app.getSystemService(android.media.AudioManager::class.java).mode = android.media.AudioManager.MODE_IN_COMMUNICATION
        val service = start(RecordingService.ACTION_TOGGLE)
        pumpUntil("the recording to start") { RecordingService.isRecording }
        return service
    }

    @Test
    @org.robolectric.annotation.Config(sdk = [34])
    fun `a start-only Record over a recording under way stops nothing`() {
        readyToRecord()
        val service = recordingUnderWay()

        service.onStartCommand(RecordingService.intent(app, RecordingService.ACTION_START, from = "App shortcut"), 0, 2)
        org.robolectric.shadows.ShadowLooper.idleMainLooper()

        assertTrue(RecordingService.isRecording)
        service.onStartCommand(RecordingService.intent(app, RecordingService.ACTION_STOP), 0, 3)
        pumpUntil("stopped") { !RecordingService.isRecording }
    }

    @Test
    @org.robolectric.annotation.Config(sdk = [34])
    fun `the shortcut over a recording under way opens it instead`() {
        readyToRecord()
        val service = recordingUnderWay()
        shadowOf(app).clearStartedServices()

        val shortcut = com.echoledger.mobile.shortcuts.AppShortcuts.build(app, app.resources, assist = true)
            .first { it.id == com.echoledger.mobile.shortcuts.AppShortcuts.RECORD }.intent
        buildActivity(TileTrampolineActivity::class.java, shortcut).create().also { c -> pumpUntil("closed") { c.get().isFinishing } }

        assertEquals(com.echoledger.mobile.shortcuts.AppShortcuts.OPEN_VOICE_NOTE, openedPage())
        assertNull(shadowOf(app).nextStartedService)
        assertTrue(RecordingService.isRecording)
        service.onStartCommand(RecordingService.intent(app, RecordingService.ACTION_STOP), 0, 3)
        pumpUntil("stopped") { !RecordingService.isRecording }
    }

    @Test
    fun `the app's shortcuts start with Record now, pointing at the trampoline`() {
        // Since v2.1 (UX-24) the shortcuts are published by the app, in its own language (no static shortcuts.xml).
        val first = com.echoledger.mobile.shortcuts.AppShortcuts.build(app, app.resources, assist = true).first()
        assertEquals(com.echoledger.mobile.shortcuts.AppShortcuts.RECORD, first.id)
        assertEquals("com.echoledger.mobile.tile.TileTrampolineActivity", first.intent.component?.className)
        assertEquals("App shortcut", first.intent.getStringExtra(TileTrampolineActivity.EXTRA_FROM))
        assertFalse(java.io.File("src/main/res/xml/shortcuts.xml").exists())
    }

    /** WhatsApp's ongoing call notification as the notification listener sees it (answered at [atMs]). */
    private fun whatsAppCall(atMs: Long): android.service.notification.StatusBarNotification {
        val call = android.app.Notification.Builder(app, "calls")
            .setCategory(android.app.Notification.CATEGORY_CALL)
            .setUsesChronometer(true)
            .setWhen(atMs)
            .setContentText("Ongoing voice call")
            .build()
        @Suppress("DEPRECATION")
        return android.service.notification.StatusBarNotification(
            "com.whatsapp",
            "com.whatsapp",
            7,
            null,
            10_200,
            0,
            0,
            call,
            android.os.Process.myUserHandle(),
            atMs
        )
    }

    /**
     * P-133: a game's voice chat puts the phone in MODE_IN_COMMUNICATION as a call does. Without the helper, only a call
     * EchoLedger would record says "Call capture isn't ready", once per call; another app's voice chat says nothing.
     */
    @Test
    fun `without the helper a game's voice chat says nothing, and a recorded app's call says capture isn't ready once`() {
        shadowOf(app).grantPermissions(android.Manifest.permission.POST_NOTIFICATIONS)
        com.echoledger.mobile.core.CallNotices.clearForTest()
        runBlocking { app.graph.settings.update { it.copy(autoRecordArmed = false) } }
        val nm = app.getSystemService(android.app.NotificationManager::class.java)
        val audio = app.getSystemService(android.media.AudioManager::class.java)
        val listener = org.robolectric.Robolectric.buildService(com.echoledger.mobile.notify.CallerNameListener::class.java).create().get()
        fun notReady() = shadowOf(nm).getNotification(com.echoledger.mobile.notify.Notifications.NOT_READY_ID)
        fun watch() = repeat(3) { shadowOf(android.os.Looper.getMainLooper()).idleFor(java.time.Duration.ofSeconds(6)) }
        fun warnings() = CaptureLog.lines(app).count { it.contains("call seen without the helper") }
        start(RecordingService.ACTION_ARM)
        pumpUntil("armed") { settings().autoRecordArmed }

        audio.mode = android.media.AudioManager.MODE_IN_COMMUNICATION
        watch()
        assertNull("a game in communication mode is not a call", notReady())

        // WhatsApp's call notification names the call: it is one EchoLedger records, so it is said, once.
        audio.mode = android.media.AudioManager.MODE_NORMAL
        watch()
        Thread.sleep(5)
        val call = whatsAppCall(System.currentTimeMillis())
        listener.onNotificationPosted(call)
        audio.mode = android.media.AudioManager.MODE_IN_COMMUNICATION
        watch()
        assertEquals("Call capture isn't ready — tap to fix", notReady()?.extras?.getString(android.app.Notification.EXTRA_TITLE))
        nm.cancel(com.echoledger.mobile.notify.Notifications.NOT_READY_ID)
        watch()
        assertNull("once per call", notReady())
        assertEquals(1, warnings())

        // The call ends (the mode is normal again; its notification's removal is not even seen), and a game's voice chat
        // follows within the 3 minutes a notice is kept, with no new call notification: not that call.
        Thread.sleep(5)
        audio.mode = android.media.AudioManager.MODE_NORMAL
        watch()
        audio.mode = android.media.AudioManager.MODE_IN_COMMUNICATION
        watch()
        assertNull("the game after the call", notReady())
        assertEquals(1, warnings())

        // A call notification taken away (a call called off while it rang out) no longer names a call either.
        audio.mode = android.media.AudioManager.MODE_NORMAL
        watch()
        Thread.sleep(5)
        val calledOff = whatsAppCall(System.currentTimeMillis())
        listener.onNotificationPosted(calledOff)
        listener.onNotificationRemoved(calledOff)
        audio.mode = android.media.AudioManager.MODE_IN_COMMUNICATION
        watch()
        assertNull("the game after a call notification went", notReady())
        assertEquals(1, warnings())
        audio.mode = android.media.AudioManager.MODE_NORMAL
    }

    /** The call notices live for the process: this test's calls never reach the next test. */
    @org.junit.After
    fun forgetCallNotices() {
        com.echoledger.mobile.core.CallNotices.clearForTest()
    }

    @Test
    fun `only a call EchoLedger would record is warned about without the helper`() {
        val inComm = android.media.AudioManager.MODE_IN_COMMUNICATION
        val inCall = android.media.AudioManager.MODE_IN_CALL
        val on = com.echoledger.mobile.data.AppSettings(autoRecordArmed = true)
        val sw = com.echoledger.mobile.core.SourceApp.WHATSAPP
        assertEquals(sw, RecordingService.callToWarn(inComm, sw, on))
        assertNull("no call notice: a game, or an app that can't be told", RecordingService.callToWarn(inComm, null, on))
        assertNull(
            "its auto-record switch is off",
            RecordingService.callToWarn(inComm, sw, on.copy(autoRecordApps = mapOf("whatsapp" to false)))
        )
        assertNull(
            "Don't record calls",
            RecordingService.callToWarn(inComm, sw, on.copy(afterEachCall = com.echoledger.mobile.calls.CallChoice.OFF))
        )
        assertNull("Record phone calls is off", RecordingService.callToWarn(inCall, null, on))
        assertEquals(
            com.echoledger.mobile.core.SourceApp.PHONE_CALL,
            RecordingService.callToWarn(inCall, null, on.copy(phoneCalls = "ask"))
        )
        assertNull(RecordingService.callToWarn(android.media.AudioManager.MODE_NORMAL, sw, on))
    }

    // ---- PILL-08: the phone pill's service part --------------------------------------------------------------------

    /**
     * A microphone that gives a steady tone in real time (Robolectric's own gives silence as fast as it is read), until
     * it is [broken]: then Android's error for a recorder whose audio service has gone.
     */
    private fun toneMicrophone(broken: () -> Boolean = { false }) {
        org.robolectric.shadows.ShadowAudioRecord.setSource(
            object : org.robolectric.shadows.ShadowAudioRecord.AudioRecordSource {
                private var n = 0L

                override fun readInShortArray(audioData: ShortArray, offsetInShorts: Int, sizeInShorts: Int, isBlocking: Boolean): Int {
                    if (broken()) return android.media.AudioRecord.ERROR_DEAD_OBJECT
                    for (i in 0 until sizeInShorts) {
                        audioData[offsetInShorts + i] = (kotlin.math.sin(2 * Math.PI * 440 * n++ / rate) * 0.2 * 32767).toInt().toShort()
                    }
                    Thread.sleep(sizeInShorts * 1000L / rate)
                    return sizeInShorts
                }
            }
        )
    }

    /** A microphone whose sound says where it belongs: every 10 ms are one level higher. [said] counts its samples. */
    private fun numberedMicrophone(said: java.util.concurrent.atomic.AtomicLong) {
        org.robolectric.shadows.ShadowAudioRecord.setSource(
            object : org.robolectric.shadows.ShadowAudioRecord.AudioRecordSource {
                override fun readInShortArray(audioData: ShortArray, offsetInShorts: Int, sizeInShorts: Int, isBlocking: Boolean): Int {
                    val from = said.getAndAdd(sizeInShorts.toLong())
                    for (i in 0 until sizeInShorts) audioData[offsetInShorts + i] = (3_000 + (from + i) / (rate / 100)).toInt().toShort()
                    Thread.sleep(sizeInShorts * 1000L / rate)
                    return sizeInShorts
                }
            }
        )
    }

    /** EchoLedger's floating windows on screen now (the pill, captions, cards), in the order they were added. */
    private fun windows(): List<android.view.View> =
        org.robolectric.shadow.api.Shadow.extract<org.robolectric.shadows.ShadowWindowManagerImpl>(
            app.getSystemService(android.view.WindowManager::class.java)
        ).views

    /** The recording controls' windows on screen now (the pill). */
    private fun pills(): List<android.view.View> = windows().filter {
        (it.layoutParams as? android.view.WindowManager.LayoutParams)?.title?.toString() == "EchoLedger recording controls"
    }

    /** A recording service that has been created and given nothing to do yet. */
    private fun created(): RecordingService =
        buildService(RecordingService::class.java, Intent(app, RecordingService::class.java)).create().get()

    /**
     * Records on until the recording holds [ms] of sound: the main looper's clock moves on, so the service's ticks run
     * and bring the pill's clock (the sound really recorded) up to date, while the microphone gives its tone in real time.
     * It waits as long as sound comes, however slowly, and gives up when no more does.
     * A recording stopped before its first sound is dropped: one that is to be saved records on for a moment at least.
     */
    private fun recordFor(ms: Long) {
        var recorded = 0L
        while (recorded < ms) {
            val before = recorded
            pumpUntil("more sound: $before of $ms ms are recorded") {
                org.robolectric.shadows.ShadowLooper.idleMainLooper(100, java.util.concurrent.TimeUnit.MILLISECONDS)
                recorded = RecordingService.pillState.value.elapsedMs
                recorded > before
            }
        }
    }

    /** A voice note recorded by hand with the microphone, from the Record button. */
    private fun startVoiceNote(service: RecordingService, startId: Int) {
        service.onStartCommand(RecordingService.intent(app, RecordingService.ACTION_TOGGLE, from = "test"), 0, startId)
        pumpUntil("the voice note to start") { RecordingService.isRecording && RecordingService.pillState.value.voiceNote }
    }

    /**
     * Remove animations on in every test: a pill on the screen with a live recording pulses, a pulse asks for frames for
     * ever, and [pumpUntil] would never see the main looper idle.
     */
    @org.junit.Before
    fun stillPills() {
        android.provider.Settings.Global.putFloat(app.contentResolver, android.provider.Settings.Global.ANIMATOR_DURATION_SCALE, 0f)
    }

    @org.junit.After
    fun forgetCallerNamesAndMicrophone() {
        com.echoledger.mobile.core.CallerNames.clear()
        org.robolectric.shadows.ShadowAudioRecord.clearSource()
        org.robolectric.shadows.ShadowMediaCodec.clearCodecs()
    }

    /**
     * CA-A4 and D2 through the service's own paths: closing the captions ends their Visible choice, and the recording's
     * end ends the pill's and the captions', so the next recording starts Private.
     */
    @Test
    fun `closing the captions and the end of the recording put their windows back to Private`() {
        shadowOf(app).grantPermissions(android.Manifest.permission.RECORD_AUDIO)
        toneMicrophone()
        org.robolectric.shadows.ShadowSettings.setCanDrawOverlays(true)
        val pill = com.echoledger.mobile.core.LiveWindow.PILL
        val captions = com.echoledger.mobile.core.LiveWindow.CAPTIONS
        val guard = com.echoledger.mobile.core.ShareGuard
        val service = created()
        startVoiceNote(service, startId = 1)
        guard.setCaptureHidden(pill, false)
        service.onPillEvent(PillEvent.ToggleCaptions)
        pumpUntil("captions open") { RecordingService.pillState.value.captions }
        guard.setCaptureHidden(captions, false)
        service.onPillEvent(PillEvent.ToggleCaptions)
        pumpUntil("captions closed") { !RecordingService.pillState.value.captions }
        assertTrue("closed: Private next time", guard.hides(captions))
        assertFalse("the pill keeps its choice while the recording goes on", guard.hides(pill))

        guard.setCaptureHidden(captions, false)
        service.onStartCommand(RecordingService.intent(app, RecordingService.ACTION_STOP, from = "test"), 0, 2)
        pumpUntil("the recording to end") { !RecordingService.isRecording }
        assertTrue("the next call starts Private: the pill", guard.hides(pill))
        assertTrue("and the captions", guard.hides(captions))
    }

    @Test
    fun `only a voice note recorded by hand gives way to a call, and only when the capture helper can record it`() {
        val note = com.echoledger.mobile.core.SourceApp.VOICE_NOTE.wire
        assertTrue(RecordingService.givesWayToCall(note, fromCall = false, helperReady = true))
        assertFalse("no helper: the voice note goes on", RecordingService.givesWayToCall(note, fromCall = false, helperReady = false))
        assertFalse("a recording by hand during a call", RecordingService.givesWayToCall("other", fromCall = false, helperReady = true))
        assertFalse("a call already", RecordingService.givesWayToCall("whatsapp", fromCall = true, helperReady = true))
    }

    @Test
    fun `a voice note's choice on the pill becomes its transcribe flag, and nothing else changes`() {
        val note = com.echoledger.mobile.core.SourceApp.VOICE_NOTE.wire
        assertEquals(true, RecordingService.voiceNoteTranscribe(note, CallChoice.Pick.TRANSCRIBE))
        assertEquals(false, RecordingService.voiceNoteTranscribe(note, CallChoice.Pick.AUDIO))
        assertNull("no choice: transcribed as before", RecordingService.voiceNoteTranscribe(note, null))
        assertNull(RecordingService.voiceNoteTranscribe(note, CallChoice.Pick.DELETE))
        assertNull("a recording by hand during a call keeps its path", RecordingService.voiceNoteTranscribe("other", CallChoice.Pick.AUDIO))
    }

    /**
     * PILL-01 on the phone: a WhatsApp call that begins during a voice note was not recorded (the voice note went on and
     * recorded the call app's silence). Now the voice note is saved, the call recorded, in the one pill that was there.
     */
    @Test
    fun `a call that begins during a voice note saves the voice note and records the call in the same pill`() {
        shadowOf(app).grantPermissions(android.Manifest.permission.RECORD_AUDIO)
        toneMicrophone()
        val helper = ScriptedHelper(stereo(speech(4_000), speech(4_000)))
        app.graph.helper.attach(helper, source = "adb")
        val service = start(RecordingService.ACTION_ARM)
        pumpUntil("armed") { settings().autoRecordArmed && helper.listener != null }
        org.robolectric.shadows.ShadowSettings.setCanDrawOverlays(true)
        startVoiceNote(service, startId = 2)
        val voiceNote = RecordingService.pillState.value
        assertFalse("a voice note offers no screenshot", voiceNote.inCall)
        assertEquals(com.echoledger.mobile.core.SourceApp.VOICE_NOTE.wire, voiceNote.source)
        val pillWindow = pills().single()
        recordFor(1_500)

        com.echoledger.mobile.core.ShareGuard.setCaptureHidden(com.echoledger.mobile.core.LiveWindow.PILL, false)
        helper.listener!!.onCallStarted("com.whatsapp")
        pumpUntil("the call to take over the pill") { RecordingService.pillState.value.source == "whatsapp" }
        assertTrue(
            "the same pill window, yet the call starts Private (CA-A4)",
            com.echoledger.mobile.core.ShareGuard.hides(com.echoledger.mobile.core.LiveWindow.PILL)
        )

        val call = RecordingService.pillState.value
        assertEquals(PillState.Notice.VOICE_NOTE_SAVED, call.notice)
        assertTrue("both sides of the call: the pill offers a screenshot", call.inCall)
        assertTrue(call.call)
        assertTrue(RecordingService.isRecording)
        assertTrue("the same pill window, never closed and opened again", pills().single() === pillWindow)
        pumpUntil("the voice note to be saved") { app.graph.recordings.all().any { it.sourceApp == "voice_note" } }
        val saved = app.graph.recordings.all().single { it.sourceApp == "voice_note" }
        assertEquals("queued", saved.state)
        assertTrue("it kept what was said: ${saved.durationMs} ms", saved.durationMs >= 1_000)
        assertTrue(CaptureLog.lines(app).any { it.contains("voice note saved: a call began (WhatsApp)") })
        assertTrue(CaptureLog.lines(app).any { it.contains("stopped: a call began") })
        assertTrue(
            "the call is recorded",
            CallJournal.book(app).calls.any { it.app == "whatsapp" && it.reached(CallJournal.Stage.STARTED) }
        )

        // The call ends: its pill goes with it, and none is left behind.
        helper.listener!!.onCallEnded()
        pumpUntil("the call to end") { !RecordingService.isRecording }
        assertEquals(emptyList<android.view.View>(), pills())
    }

    @Test
    fun `without the capture helper a call that begins during a voice note leaves the voice note going`() {
        shadowOf(app).grantPermissions(android.Manifest.permission.RECORD_AUDIO)
        toneMicrophone()
        val helper = RecordingHelper()
        app.graph.helper.attach(helper, source = "adb")
        val service = start(RecordingService.ACTION_ARM)
        pumpUntil("armed") { settings().autoRecordArmed && helper.listener != null }
        startVoiceNote(service, startId = 2)
        app.graph.helper.lost(helper)

        helper.listener!!.onCallStarted("com.whatsapp")
        org.robolectric.shadows.ShadowLooper.idleMainLooper()

        val pill = RecordingService.pillState.value
        assertTrue(RecordingService.isRecording)
        assertTrue("still the voice note", pill.voiceNote)
        assertNull(pill.notice)
        assertTrue(app.graph.recordings.all().isEmpty())
        assertFalse(CaptureLog.lines(app).any { it.contains("a call began") })
        recordFor(100)
        service.onStartCommand(RecordingService.intent(app, RecordingService.ACTION_STOP), 0, 3)
        pumpUntil("the voice note to be saved") { saved() && app.graph.recordings.all().isNotEmpty() }
    }

    @Test
    fun `a voice note's Save audio only or Transcribe on the pill is stored with it and sent as chosen`() {
        shadowOf(app).grantPermissions(android.Manifest.permission.RECORD_AUDIO)
        toneMicrophone()
        val service = created()
        val choices = listOf<Pair<CallChoice.Pick?, Boolean?>>(
            CallChoice.Pick.AUDIO to false,
            CallChoice.Pick.TRANSCRIBE to true,
            null to null
        )
        for ((n, choice) in choices.withIndex()) {
            val (chosen, transcribe) = choice
            startVoiceNote(service, startId = 10 + n * 2)
            assertTrue("a voice note chooses on its pill", RecordingService.pillState.value.choosable)
            recordFor(800)
            if (chosen != null) {
                service.onPillEvent(PillEvent.Tap)
                service.onPillEvent(PillEvent.More)
                service.onPillEvent(PillEvent.Choose(chosen))
                assertEquals(chosen.wire, RecordingService.pillState.value.choice)
            }
            val before = app.graph.recordings.all().map { it.id }.toSet()
            service.onStartCommand(RecordingService.intent(app, RecordingService.ACTION_STOP), 0, 11 + n * 2)
            pumpUntil("voice note ${n + 1} to be saved") {
                !RecordingService.isRecording && app.graph.recordings.all().any { it.id !in before }
            }
            val saved = app.graph.recordings.all().single { it.id !in before }
            assertEquals("voice_note", saved.sourceApp)
            assertEquals("queued", saved.state)
            assertEquals("chose $chosen", transcribe, saved.transcribe)
            pumpUntil("voice note ${n + 1} to be sent at once") {
                androidx.work.WorkManager.getInstance(app).getWorkInfosForUniqueWork("upload-${saved.id}").get().isNotEmpty()
            }
        }
        assertTrue(CaptureLog.lines(app).any { it.contains("voice note choice: audio (on the pill)") })
    }

    /** What a recording keeps beside its sound while it runs (UnfinishedRecordings). */
    private val recordingNow get() = java.io.File(app.noBackupFilesDir, "recording-now")

    /** A full phone at Stop once deleted the sound (BW-134): it stays, the person reads so, and it is saved later. */
    @Test
    fun `a voice note that cannot be saved at Stop keeps its sound, says so, and is saved as soon as it can be`() {
        shadowOf(app).grantPermissions(android.Manifest.permission.RECORD_AUDIO, android.Manifest.permission.POST_NOTIFICATIONS)
        toneMicrophone()
        val service = created()
        startVoiceNote(service, startId = 10)
        recordFor(1_500)
        val id = recordingNow.list()!!.first { it.endsWith(".ogg") }.removeSuffix(".ogg")
        // The library's folder takes no file any more.
        val library = java.io.File(app.noBackupFilesDir, "recordings")
        library.deleteRecursively()
        library.writeText("")

        service.onStartCommand(RecordingService.intent(app, RecordingService.ACTION_STOP), 0, 11)
        val notices = shadowOf(app.getSystemService(android.app.NotificationManager::class.java))
        fun says() = notices.allNotifications.mapNotNull { it.extras.getString(android.app.Notification.EXTRA_TITLE) }
        pumpUntil("the person to be told") { "Recording not saved yet" in says() }

        val sound = java.io.File(recordingNow, "$id.ogg")
        assertTrue("the sound is kept", sound.length() > 0)
        assertTrue(CaptureLog.lines(app).any { it.contains("the sound is kept and tried again") })
        assertFalse("not lost", CallJournal.book(app).call(id)?.result == CallJournal.Result.FAILED.wire)

        library.delete()
        library.mkdirs()
        assertTrue(runBlocking { UnfinishedRecordings.keepAll(app) })

        val saved = app.graph.recordings.all().single()
        assertEquals(id, saved.id)
        assertEquals("voice_note", saved.sourceApp)
        assertTrue("with the length Stop knew: ${saved.durationMs} ms", saved.durationMs >= 1_500)
        assertEquals("nothing stays behind", emptyList<String>(), recordingNow.list()!!.toList())
        assertFalse("Recording not saved yet" in says())
    }

    // ---- a recording whose sound ends by itself ----------------------------------------------------------------------

    private fun notices(): List<String> {
        val manager = app.getSystemService(android.app.NotificationManager::class.java)
        return shadowOf(manager).allNotifications.mapNotNull { it.extras.getString(android.app.Notification.EXTRA_TITLE) }
    }

    /** An encoder of the phone that writes [frames] buffers of sound and then fails, as one the system took away does. */
    private fun encoderThatFails(frames: Int) {
        var written = 0
        org.robolectric.shadows.ShadowMediaCodec.addEncoder(
            android.media.MediaFormat.MIMETYPE_AUDIO_OPUS,
            org.robolectric.shadows.ShadowMediaCodec.CodecConfig(4_096, 4_096) { sound, out ->
                check(written++ < frames) { "the encoder has gone" }
                out.put(sound)
            }
        )
    }

    /** The clock once stood still and nobody was told: it ends as at Stop, with what it has, and the person reads so. */
    @Test
    fun `a voice note whose microphone gives up is kept as far as it got, and the person is told`() {
        shadowOf(app).grantPermissions(android.Manifest.permission.RECORD_AUDIO, android.Manifest.permission.POST_NOTIFICATIONS)
        val broken = java.util.concurrent.atomic.AtomicBoolean()
        toneMicrophone(broken::get)
        val service = created()
        startVoiceNote(service, startId = 20)
        recordFor(1_500)

        broken.set(true)
        pumpUntil("the person to be told") { "Recording stopped early" in notices() }

        pumpUntil("the recording to end") { !RecordingService.isRecording && !RecordingService.isSaving }
        val saved = app.graph.recordings.all().single()
        assertEquals("goes up like any other", "queued", saved.state)
        assertTrue("${saved.durationMs} ms", saved.durationMs >= 1_500)
        // Nothing stands in the way of the next one.
        broken.set(false)
        startVoiceNote(service, startId = 21)
        recordFor(100)
        service.onStartCommand(RecordingService.intent(app, RecordingService.ACTION_STOP), 0, 22)
        pumpUntil("the next one to be saved") { app.graph.recordings.all().size == 2 && !RecordingService.isSaving }
    }

    /**
     * Waits as [pumpUntil] does while the service's clock moves on: its ticks, its waits and its look every 5 seconds.
     * [stepMs] at a time: for a wait of some seconds in whole seconds, so that a slow machine has few steps to make.
     */
    private fun clockUntil(what: String, stepMs: Long = 100, condition: () -> Boolean) = pumpUntil(what) {
        org.robolectric.shadows.ShadowLooper.idleMainLooper(stepMs, java.util.concurrent.TimeUnit.MILLISECONDS)
        condition()
    }

    /** The helper's sound in these tests lasts until it is counted down here: the helper has gone, or the line is dead. */
    @Volatile private var soundEnds = java.util.concurrent.CountDownLatch(1)

    /** Auto-record on, and a helper whose WhatsApp calls have both sides and are answered after 3 seconds. */
    private fun armedWithHelper(): Pair<RecordingService, ScriptedHelper> {
        shadowOf(app).grantPermissions(android.Manifest.permission.POST_NOTIFICATIONS)
        RecordingService.pipeEndEndsRecording = { soundEnds.await(60, java.util.concurrent.TimeUnit.SECONDS) }
        val helper = ScriptedHelper(answeredCall())
        return armedWith(helper) to helper
    }

    /** A call begins and is recorded: the helper is asked for the [nth] time. */
    private fun call(helper: ScriptedHelper, nth: Int) {
        soundEnds = java.util.concurrent.CountDownLatch(1)
        audioMode(android.media.AudioManager.MODE_IN_COMMUNICATION)
        helper.listener!!.onCallStarted("com.whatsapp")
        pumpUntil("call $nth to be recorded") { helper.asked == nth && RecordingService.isRecording }
    }

    /** Nothing records and nothing is being saved: one without sound is in the library for a moment before it is dropped. */
    private fun saved() = !RecordingService.isRecording && !RecordingService.isSaving

    /** An encoder that fails during a call once ended the whole app: its thread caught nothing. */
    @Test
    fun `a call whose sound the phone can no longer write is kept as far as it got, and the person is told`() {
        encoderThatFails(frames = 100)
        val (_, helper) = armedWithHelper()
        audioMode(android.media.AudioManager.MODE_IN_COMMUNICATION)
        helper.listener!!.onCallStarted("com.whatsapp")
        clockUntil("the person to be told") { "Recording stopped early" in notices() }

        pumpUntil("the call to be saved") { saved() }
        val saved = app.graph.recordings.all().single()
        assertEquals("whatsapp", saved.sourceApp)
        assertEquals("asks like any call", "pending_decision", saved.state)
        assertTrue("${saved.durationMs} ms", saved.durationMs > 0)
    }

    @Test
    fun `a phone that cannot write any sound says that nothing was recorded`() {
        shadowOf(app).grantPermissions(android.Manifest.permission.RECORD_AUDIO, android.Manifest.permission.POST_NOTIFICATIONS)
        encoderThatFails(frames = 0)
        toneMicrophone()
        val service = created()
        startVoiceNote(service, startId = 23)

        pumpUntil("the person to be told") { "Nothing was recorded" in notices() }

        pumpUntil("the recording to end") { !RecordingService.isRecording && !RecordingService.isSaving }
        assertTrue(app.graph.recordings.all().isEmpty())
        assertEquals("nothing stays behind", emptyList<String>(), recordingNow.list().orEmpty().toList())
    }

    /** The line was heard and could not be written: a second notice about a line that gave nothing would be wrong. */
    @Test
    fun `a SIM call the phone could not write is said once`() {
        runBlocking { app.graph.settings.update { it.copy(phoneCalls = "always") } }
        encoderThatFails(frames = 0)
        val (_, helper) = armedWithHelper()
        audioMode(android.media.AudioManager.MODE_IN_CALL)
        helper.listener!!.onCallStarted(com.echoledger.mobile.core.CallTargets.TELEPHONY)
        clockUntil("the person to be told") { "Nothing was recorded" in notices() }

        clockUntil("nothing left to save") { saved() }
        org.robolectric.shadows.ShadowLooper.idleMainLooper(1, java.util.concurrent.TimeUnit.SECONDS)
        assertFalse("${notices()}", "Phone call not recorded" in notices())
    }

    /** The recording ran on with a clock that stood still, and the rest of the call was in nothing. */
    @Test
    fun `a helper that goes during a call leaves what it heard, and back it records the rest`() {
        val (_, helper) = armedWithHelper()
        call(helper, 1)
        audioMode(android.media.AudioManager.MODE_RINGTONE) // another call that rings is not the end of this one
        soundEnds.countDown()
        clockUntil("the person to be told") { "Recording stopped early" in notices() }
        audioMode(android.media.AudioManager.MODE_IN_COMMUNICATION)
        pumpUntil("the first part to be saved") { saved() }
        val first = app.graph.recordings.all().single()
        assertTrue("${first.durationMs} ms", first.durationMs >= 3_000)

        soundEnds = java.util.concurrent.CountDownLatch(1)
        // Back in the same call, it says the call as if it had just begun.
        helper.listener!!.onCallStarted("com.whatsapp")
        clockUntil("the rest to be recorded") { helper.asked == 2 && RecordingService.isRecording }
        Thread.sleep(3_200)
        soundEnds.countDown()
        audioMode(android.media.AudioManager.MODE_NORMAL)
        helper.listener!!.onCallEnded()
        pumpUntil("the rest to be saved") { app.graph.recordings.all().size == 2 && saved() }
        assertEquals("the first part stays as it was", first.sha256, app.graph.recordings.get(first.id)?.sha256)
    }

    /** At hang-up a phone line can go dead before the phone leaves the call's audio mode: that is no loss. */
    @Test
    fun `a call whose line goes dead at hang-up ends as always, without a word`() {
        val (_, helper) = armedWithHelper()
        runBlocking { app.graph.settings.update { it.copy(skipCallsShorterThanS = 0) } } // this one has 4 s of talk
        call(helper, 1)
        Thread.sleep(3_200) // a call shorter than 3 s is a missed or rejected one
        soundEnds.countDown()
        org.robolectric.shadows.ShadowLooper.idleMainLooper(500, java.util.concurrent.TimeUnit.MILLISECONDS)
        assertTrue("not before the phone had time to say so", RecordingService.isRecording)
        audioMode(android.media.AudioManager.MODE_NORMAL)
        clockUntil("the call to be saved") { app.graph.recordings.all().size == 1 && saved() }
        helper.listener!!.onCallEnded()
        org.robolectric.shadows.ShadowLooper.idleMainLooper(2, java.util.concurrent.TimeUnit.SECONDS)

        assertFalse(notices().toString(), "Recording stopped early" in notices())
        assertEquals("pending_decision", app.graph.recordings.all().single().state)
        assertEquals(CallJournal.Result.KEPT.wire, CallJournal.book(app).calls.single().result)
    }

    /**
     * A call the person refused stays refused when its helper goes and comes back. That helper never says that the call
     * ended: the phone's audio mode does, and the next call is recorded.
     */
    @Test
    fun `a call being deleted or paused when its helper goes is not recorded again, and the next one is`() {
        val (service, helper) = armedWithHelper()
        val refusals = listOf(RecordingService.ACTION_DISCARD_NOW, RecordingService.ACTION_PAUSE)
        refusals.forEachIndexed { n, action ->
            call(helper, n + 1)
            service.onStartCommand(RecordingService.intent(app, action, from = "test"), 0, 30 + n)
            pumpUntil("$action: the person's no") { RecordingService.pillState.value.paused }
            soundEnds.countDown()
            clockUntil("$action: the end of its sound") { saved() }

            helper.listener!!.onCallStarted("com.whatsapp")
            Thread.sleep(com.echoledger.mobile.core.AfterCallCheck.BACKUP_AFTER_MS + 200)
            assertLeftAlone(helper, asked = n + 1)

            audioMode(android.media.AudioManager.MODE_NORMAL)
            theCallIsOver()
        }
        call(helper, refusals.size + 1)
        soundEnds.countDown()
        clockUntil("its end") { saved() }
    }

    @Test
    fun `a call whose end no helper told is over when the phone is in no call any more, and the next one is recorded`() {
        val (_, helper) = armedWithHelper()
        call(helper, 1)
        soundEnds.countDown()
        clockUntil("the end of its sound") { saved() }
        audioMode(android.media.AudioManager.MODE_NORMAL)
        theCallIsOver()

        call(helper, 2)
        soundEnds.countDown()
        clockUntil("its end") { saved() }
    }

    /** Looks without a call, over more than the 2 seconds a call may drop out of the phone's audio mode. */
    private fun theCallIsOver() = repeat(3) {
        org.robolectric.shadows.ShadowLooper.idleMainLooper(5, java.util.concurrent.TimeUnit.SECONDS)
        Thread.sleep(1_100)
    }

    /** While it runs, the sound and what is known of it lie beside each other; a saved or deleted one leaves nothing. */
    @Test
    fun `a running call can be found again by the next start, and neither a saved nor a deleted one stays behind`() {
        runBlocking { app.graph.settings.update { it.copy(afterEachCall = CallChoice.AUDIO) } }
        org.robolectric.shadows.ShadowSettings.setCanDrawOverlays(true)
        fun note(id: String) = runCatching {
            com.echoledger.mobile.data.ApiJson.decodeFromString(
                RunningNote.serializer(),
                java.io.File(recordingNow, "$id.json").readText()
            )
        }.getOrNull()

        for (deleted in listOf(false, true)) {
            CallJournal.clear(app)
            val helper = ScriptedHelper(stereo(speech(12_000), speech(12_000)))
            val (service, id) = whatsAppCall(helper)
            pumpUntil("the note beside the sound") { note(id)?.spoke == true && java.io.File(recordingNow, "$id.ogg").exists() }
            val known = note(id)!!
            assertEquals("whatsapp", known.sourceApp)
            assertTrue(known.fromCall)
            assertEquals(2, known.channels)
            assertFalse(known.deleting)
            if (deleted) {
                service.onStartCommand(RecordingService.intent(app, RecordingService.ACTION_DISCARD_NOW), 0, 5)
                assertTrue("the delete counts down", RecordingService.pillState.value.discarding)
                pumpUntil("the note to know it at once") { note(id)?.deleting == true }
                pumpUntil("the delete to be done") {
                    org.robolectric.shadows.ShadowLooper.idleMainLooper(500, java.util.concurrent.TimeUnit.MILLISECONDS)
                    !RecordingService.isRecording
                }
            } else {
                Thread.sleep(3_200)
                helper.listener!!.onCallEnded()
                pumpUntil("the call to be saved") { app.graph.recordings.get(id) != null }
            }
            pumpUntil("nothing to stay behind") { recordingNow.list().orEmpty().isEmpty() }
            assertEquals("only the saved one is there", 1, app.graph.recordings.all().size)
        }
    }

    /** A WhatsApp call recorded through the helper (the pill on screen when overlays are allowed): the service and the recording id. */
    private fun whatsAppCall(helper: ScriptedHelper): Pair<RecordingService, String> {
        app.graph.helper.attach(helper, source = "adb")
        val service = start(RecordingService.ACTION_ARM)
        pumpUntil("armed") { settings().autoRecordArmed && helper.listener != null }
        helper.listener!!.onCallStarted("com.whatsapp")
        pumpUntil("the call to start recording") { RecordingService.isRecording && RecordingService.pillState.value.inCall }
        return service to CallJournal.book(app).calls.single().id
    }

    @Test
    fun `the pill knows who the call is with, where it comes from, and learns a name that comes later`() {
        com.echoledger.mobile.core.CallerNames.record("com.whatsapp", "Omar Khan", System.currentTimeMillis())
        whatsAppCall(ScriptedHelper(stereo(speech(6_000), speech(6_000))))

        val pill = RecordingService.pillState.value
        assertEquals("Omar Khan", pill.who)
        assertEquals("whatsapp", pill.source)
        assertTrue("both sides of the call", pill.inCall)
        assertFalse(pill.voiceNote)

        // The call app's notification names someone else now (a group call renamed, a second line); on a tie the last wins.
        com.echoledger.mobile.core.CallerNames.record("com.whatsapp", "Sara Ahmed", System.currentTimeMillis())
        org.robolectric.shadows.ShadowLooper.idleMainLooper(1, java.util.concurrent.TimeUnit.SECONDS)
        assertEquals("Sara Ahmed", RecordingService.pillState.value.who)
    }

    /**
     * Take a screenshot (PILL-08): Android's own dialog is asked for with every EchoLedger window off the screen; its
     * answer reaches the pill ("Screenshot saved", counted; "not taken"; nothing for Cancel), and the windows come back
     * every time.
     */
    @Test
    fun `Take a screenshot hides the windows, asks Android, tells the pill and brings the windows back`() {
        org.robolectric.shadows.ShadowSettings.setCanDrawOverlays(true)
        val (service, id) = whatsAppCall(ScriptedHelper(stereo(speech(8_000), speech(8_000))))
        val pillWindow = pills().single()
        assertTrue(RecordingService.running)

        fun ask() {
            service.onPillEvent(PillEvent.Tap)
            service.onPillEvent(PillEvent.CaptureScreen)
            val asked = shadowOf(app).nextStartedActivity
            assertEquals(com.echoledger.mobile.screenshot.ScreenshotActivity::class.java.name, asked.component!!.className)
            assertEquals(id, com.echoledger.mobile.screenshot.Screenshots.Request.from(asked)!!.recordingId)
            assertTrue("never in Recents", asked.flags and Intent.FLAG_ACTIVITY_EXCLUDE_FROM_RECENTS != 0)
            assertEquals("no EchoLedger window in the picture", emptyList<android.view.View>(), windows())
        }

        fun answer(outcome: com.echoledger.mobile.screenshot.Screenshots.Outcome) {
            service.onStartCommand(
                RecordingService.intent(app, RecordingService.ACTION_SCREENSHOT)
                    .putExtra(RecordingService.EXTRA_SHOT_OUTCOME, outcome.wire)
                    .putExtra(RecordingService.EXTRA_SHOT_RECORDING, id),
                0,
                99
            )
            org.robolectric.shadows.ShadowLooper.idleMainLooper()
        }

        ask()
        answer(com.echoledger.mobile.screenshot.Screenshots.Outcome.SAVED)
        assertEquals(1, RecordingService.pillState.value.shots)
        assertEquals(PillState.Notice.SHOT_SAVED, RecordingService.pillState.value.notice)
        assertEquals("the pill is back", 1, pills().size)
        assertFalse("put back on the screen", pills().single() === pillWindow)

        ask()
        answer(com.echoledger.mobile.screenshot.Screenshots.Outcome.CANCELLED)
        assertEquals("Cancel counts nothing", 1, RecordingService.pillState.value.shots)
        assertEquals("and says nothing new", PillState.Notice.SHOT_SAVED, RecordingService.pillState.value.notice)
        assertEquals(1, pills().size)

        ask()
        answer(com.echoledger.mobile.screenshot.Screenshots.Outcome.FAILED)
        assertEquals(1, RecordingService.pillState.value.shots)
        assertEquals(PillState.Notice.SHOT_FAILED, RecordingService.pillState.value.notice)
        assertEquals(1, pills().size)
        assertTrue("the recording never stopped", RecordingService.isRecording)
        assertTrue(CaptureLog.lines(app).any { it.contains("screenshot: asked on the pill") })
    }

    /**
     * Screen help's look carries its press's number to Android's dialog and back. A dialog left open past the 60 s
     * timeout and accepted after a new press is a late answer: the windows stay away for the new press's dialog.
     */
    @Test
    fun `a look's press number goes to Android's dialog, and an earlier look's late answer leaves the windows away`() {
        org.robolectric.shadows.ShadowSettings.setCanDrawOverlays(true)
        val (service, id) = whatsAppCall(ScriptedHelper(stereo(speech(90_000), speech(90_000))))

        fun look(press: Int) {
            service.onStartCommand(
                RecordingService.intent(app, RecordingService.ACTION_SCREEN_LOOK).putExtra(RecordingService.EXTRA_LOOK_PRESS, press),
                0,
                98
            )
            val asked = com.echoledger.mobile.screenshot.Screenshots.Request.from(shadowOf(app).nextStartedActivity)!!
            assertEquals(id, asked.recordingId)
            assertTrue(asked.look)
            assertEquals(press, asked.press)
            assertEquals("no EchoLedger window in the picture", emptyList<android.view.View>(), windows())
        }

        fun answer(press: Int, look: Boolean = true) {
            service.onStartCommand(
                RecordingService.intent(app, RecordingService.ACTION_SCREENSHOT)
                    .putExtra(RecordingService.EXTRA_SHOT_OUTCOME, com.echoledger.mobile.screenshot.Screenshots.Outcome.LOOKED.wire)
                    .putExtra(RecordingService.EXTRA_SHOT_RECORDING, id)
                    .putExtra(RecordingService.EXTRA_SHOT_LOOK, look)
                    .putExtra(RecordingService.EXTRA_SHOT_PRESS, press),
                0,
                99
            )
            org.robolectric.shadows.ShadowLooper.idleMainLooper()
        }

        look(4)
        org.robolectric.shadows.ShadowLooper.idleMainLooper(
            RecordingService.SHOT_TIMEOUT_MS + 1_000,
            java.util.concurrent.TimeUnit.MILLISECONDS
        )
        assertEquals("no answer in time: the pill is back", 1, pills().size)
        look(5)
        answer(4)
        assertEquals("the new look's dialog is still up", emptyList<android.view.View>(), windows())
        answer(0, look = false)
        assertEquals("a pill screenshot's late answer is not the look's either", emptyList<android.view.View>(), windows())
        answer(5)
        assertEquals(1, pills().size)
        assertTrue(RecordingService.isRecording)
    }

    @Test
    fun `a voice note offers no screenshot, so the pill asks Android for nothing`() {
        shadowOf(app).grantPermissions(android.Manifest.permission.RECORD_AUDIO)
        toneMicrophone()
        val service = created()
        startVoiceNote(service, startId = 2)

        service.onPillEvent(PillEvent.Tap)
        service.onPillEvent(PillEvent.CaptureScreen)

        assertNull(shadowOf(app).nextStartedActivity)
        recordFor(100)
        service.onStartCommand(RecordingService.intent(app, RecordingService.ACTION_STOP), 0, 3)
        pumpUntil("the voice note to be saved") { saved() && app.graph.recordings.all().isNotEmpty() }
    }

    @Test
    fun `a caption session that opens after its recording ended is deleted after a Discard and kept on a stopped recording`() {
        val service = buildService(RecordingService::class.java, Intent(app, RecordingService::class.java)).create().get()
        val work = { id: String ->
            androidx.work.WorkManager.getInstance(app)
                .getWorkInfosForUniqueWork(com.echoledger.mobile.net.DiscardWorker.workName(id))
                .get(10, java.util.concurrent.TimeUnit.SECONDS)
        }
        val saved = { id: String, session: String? ->
            com.echoledger.mobile.data.LocalRecording(
                id = id, sourceApp = "whatsapp", startedAt = "2026-12-11T08:00:00Z", endedAt = "2026-12-11T08:01:00Z",
                durationMs = 60_000, mime = "audio/ogg", codec = "opus", channels = 1, sampleRate = 48_000, plainSize = 1,
                sha256 = "x", state = "queued", serverSessionId = session
            )
        }
        // Discarded while the server opened it: deleted on the server, as a Discard during the recording does.
        service.lateCaptionSession("rec-d", "s-late", discarded = true)
        assertEquals(1, work("rec-d").size)
        // Stopped while the server opened it: the saved recording gets it, so Keep finishes it...
        app.graph.recordings.save(saved("rec-s", null))
        service.lateCaptionSession("rec-s", "s-late", discarded = false)
        assertEquals("s-late", app.graph.recordings.get("rec-s")?.serverSessionId)
        assertTrue("never deleted for a stop", work("rec-s").isEmpty())
        // ...and one it already has stays.
        app.graph.recordings.save(saved("rec-k", "s-first"))
        service.lateCaptionSession("rec-k", "s-late", discarded = false)
        assertEquals("s-first", app.graph.recordings.get("rec-k")?.serverSessionId)
        // The caption start hands a session that opens too late to it, and stops there once the recording has gone.
        val source = java.io.File("src/main/java/com/echoledger/mobile/recording/RecordingService.kt").readText()
        val handedOn = "if (!stillWanted()) thread(name = \"el-late-session\") { lateCaptionSession(session.id, id, session.discarded) }"
        assertTrue(source.contains(handedOn))
        val notWanted = "session.serverSessionId = outcome.sessionId\n        if (!stillWanted()) {"
        assertTrue(source.contains(notWanted))
        // A token that came all the same is reported at 0 ms there, and nothing more starts.
        val late = source.substringAfter(notWanted).substringBefore("\n        }")
        assertTrue(late, late.contains("session.reportUnopened(it.token)") && late.trimEnd().endsWith("return null"))
    }

    // ---- CA-A9: captions on launch day ------------------------------------------------------------------------------

    /** A provider's stream that refuses as AssemblyAI does when its minute is full (an Error, then close 1008). */
    private fun busyAssemblyAi() = mockwebserver3.MockResponse.Builder().webSocketUpgrade(
        object : okhttp3.WebSocketListener() {
            override fun onOpen(webSocket: okhttp3.WebSocket, response: okhttp3.Response) {
                webSocket.send("""{"type":"Error","error_code":1008,"error":"Unauthorized Connection: Too many concurrent sessions"}""")
                webSocket.close(1008, "Unauthorized Connection: Too many concurrent sessions")
            }
        }
    ).build()

    /**
     * A recording's captions through the service's own start, their streams on a provider of [streams] (in order):
     * tokens ask for Soniox when the plan says so (its grant then), else AssemblyAI's; [plan] the busy and drop waits.
     * [body] gets the service, the provider and every notice the bubble showed as the main looper's clock moves on.
     * [beforeToken] runs on the server's thread before each token is answered (a test holds the answer there);
     * [instead] is what the server does in a token's place, null: it gives one. [microphone] is what the phone hears.
     * [sonioxFirst] says of the n-th token whether the server asked Soniox first: true, and it has the start; false, and
     * it gave no key; null, it was not asked.
     */
    private fun captionsOn(
        streams: List<mockwebserver3.MockResponse>,
        plan: () -> com.echoledger.mobile.net.SttCapacity.Plan,
        beforeToken: () -> Unit = {},
        instead: () -> mockwebserver3.MockResponse? = { null },
        otherEngine: Boolean = false,
        sonioxFirst: (nth: Int) -> Boolean? = { null },
        microphone: () -> Unit = { toneMicrophone() },
        body: (RecordingService, mockwebserver3.MockWebServer, () -> List<String?>) -> Unit
    ) {
        // Each token names its own grant (API 2.0.0-bx): the n-th token's ends in n.
        val granted = java.util.concurrent.atomic.AtomicInteger()
        shadowOf(app).grantPermissions(android.Manifest.permission.RECORD_AUDIO)
        microphone()
        org.robolectric.shadows.ShadowSettings.setCanDrawOverlays(true)
        runBlocking {
            app.pairLocally(server)
            app.graph.settings.update { it.copy(serverApiVersion = "2.0.0", captionsEnabled = true) }
        }
        val before = RecordingService.capacityPlan
        RecordingService.capacityPlan = plan
        val provider = mockwebserver3.MockWebServer()
        streams.forEach(provider::enqueue)
        provider.start()
        val ws = provider.url("/").toString().replaceFirst("http", "ws")
        val opened = """{"session":${com.echoledger.mobile.testsupport.ServerFixtures.libraryItem(
            com.echoledger.mobile.testsupport.ServerFixtures.SESSION_ID
        )},"recordings":[],"required_artifacts":["primary"]}"""
        server.on("POST", "/api/sessions", com.echoledger.mobile.testsupport.FakeServer.json(201, opened))
        server.on("POST", "/api/stt/token") { request ->
            val asked = request.body?.utf8().orEmpty()
            beforeToken()
            instead()?.let { return@on it }
            val nth = granted.incrementAndGet()
            val grant = "01kxsamplegrant000000000%02d".format(nth)
            val first = sonioxFirst(nth)
            com.echoledger.mobile.testsupport.FakeServer.json(
                200,
                if (first == true || asked.contains("\"fallback\":\"soniox\"")) {
                    com.echoledger.mobile.testsupport.ServerFixtures.sonioxGrants(
                        wsUrl = ws + "soniox",
                        grantId = grant
                    )
                } else {
                    com.echoledger.mobile.testsupport.ServerFixtures.assemblyAiGrants(
                        listOf("me"),
                        emptyList(),
                        wsUrl = ws + "assemblyai",
                        grantId = grant
                    )
                }.let { if (otherEngine) it.replaceFirst("{", "{\"other_engine\":true,") else it }
                    .let { if (first == true) it.replaceFirst("{", "{\"falls_back\":true,") else it }
                    .let { if (first != null) it.replaceFirst("{", "{\"keeps_sound\":true,") else it }
            )
        }
        server.on("POST", "/api/usage", com.echoledger.mobile.testsupport.FakeServer.json(201, """{"report":{},"usage":{}}"""))
        val notices = java.util.concurrent.CopyOnWriteArrayList<String?>()
        try {
            val service = created()
            startVoiceNote(service, startId = 1)
            service.onPillEvent(PillEvent.ToggleCaptions)
            body(service, provider) {
                // The main looper's clock moves on, so the waits between the starts run out.
                org.robolectric.shadows.ShadowLooper.idleMainLooper(20, java.util.concurrent.TimeUnit.MILLISECONDS)
                notices += RecordingService.captionFeed.value.notice
                notices.toList()
            }
        } catch (e: AssertionError) {
            val log = java.io.File(app.filesDir, "capture-log.txt").takeIf { it.exists() }?.readText().orEmpty().takeLast(3_000)
            throw AssertionError(
                "tokens ${server.requestsTo("POST", "/api/stt/token").size}, streams ${provider.requestCount}, " +
                    "lines ${RecordingService.captionFeed.value.lines}, notices ${notices.toSet()}\n$log",
                e
            )
        } finally {
            RecordingService.capacityPlan = before
            provider.close()
        }
    }

    private fun shortWaits() = com.echoledger.mobile.net.SttCapacity.Plan(
        firstWaitsMs = listOf(100L, 200L, 300L, 400L),
        liveWaitsMs = listOf(100L, 200L, 300L, 400L)
    )

    private fun tokenAsks() = server.requestsTo("POST", "/api/stt/token").map { it.body?.utf8().orEmpty() }

    private fun stopRecording(service: RecordingService) {
        service.onStartCommand(RecordingService.intent(app, RecordingService.ACTION_STOP, from = "test"), 0, 2)
        pumpUntil("the recording to end") { !RecordingService.isRecording }
    }

    private val unavailable = "Captions aren't available right now. Your recording is safe."

    /**
     * Through the service's own captions: AssemblyAI refusing the start as busy is never a failure. "Starting…" while
     * each new token's stream is tried again; after a refusal and its two retries the token asks for Soniox, whose
     * stream gets its configuration first, then the audio, gives the lines, and is reported as Soniox's.
     */
    @Test
    fun `captions refused as busy start again with new tokens, then on Soniox, saying Starting and never a failure`() {
        val sonioxText = java.util.concurrent.CopyOnWriteArrayList<String>()
        val sonioxAudio = java.util.concurrent.atomic.AtomicInteger()
        val soniox = mockwebserver3.MockResponse.Builder().webSocketUpgrade(
            object : okhttp3.WebSocketListener() {
                override fun onMessage(webSocket: okhttp3.WebSocket, text: String) {
                    sonioxText += text
                    if (sonioxText.size == 1) {
                        webSocket.send(
                            """{"tokens":[{"text":"Salaam","is_final":true,"start_ms":0,"end_ms":400},{"text":"<end>","is_final":true}]}"""
                        )
                    }
                }

                override fun onMessage(webSocket: okhttp3.WebSocket, bytes: okio.ByteString) {
                    sonioxAudio.incrementAndGet()
                }
            }
        ).build()
        captionsOn(
            List(3) {
                busyAssemblyAi()
            } + soniox,
            { com.echoledger.mobile.net.SttCapacity.Plan(firstWaitsMs = listOf(100L, 200L, 300L, 400L)) }
        ) { service, _, look ->
            pumpUntil("Soniox's stream to take the audio and give its line") {
                look()
                sonioxAudio.get() > 0 && RecordingService.captionFeed.value.lines.any { it.text == "Salaam" }
            }
            val tokens = tokenAsks()
            assertEquals(4, tokens.size)
            assertTrue(tokens.all { it.contains("\"protocols\":[\"soniox_rt_header\",\"soniox_rt\"]") })
            assertEquals(
                "a refusal, its two retries, then the ask for Soniox",
                listOf(false, false, false, true),
                tokens.map { it.contains("\"fallback\":\"soniox\"") }
            )
            assertTrue("its configuration first", sonioxText.first().contains("stt-rt-v6"))
            val notices = look()
            assertTrue("Starting… while it waited: ${notices.toSet()}", "Starting…" in notices)
            assertFalse("never the unavailable line", notices.any { it == unavailable })
            pumpUntil("the line to go once Soniox's stream started") { RecordingService.captionFeed.value.notice == null }

            stopRecording(service)
            // Each stream's time, queued or already sent: the refused ones as AssemblyAI's, Soniox's as its own.
            fun reported(): List<Pair<String, String>> =
                com.echoledger.mobile.net.UsageQueue.of(app).all().map { it.provider to it.useCase } +
                    server.requestsTo("POST", "/api/usage").map { request ->
                        val body = kotlinx.serialization.json.Json.parseToJsonElement(request.body?.utf8().orEmpty()).toString()
                        (if (body.contains("\"provider\":\"soniox\"")) "soniox" else "assemblyai") to "live_captions"
                    }
            pumpUntil("Soniox's stream to be reported") { ("soniox" to "live_captions") in reported() }
            assertEquals("Soniox's stream once, as Soniox's", 1, reported().count { it.first == "soniox" })
            assertTrue(reported().all { it.second == "live_captions" })
        }
    }

    private val noRoom = "Captions come back as soon as there is room. Your recording goes on and will have every word."

    /** AssemblyAI with room: the sound it gets is counted in [sound] and kept in [heard], and the first piece gives one line. */
    private fun hearsAll(
        sound: java.util.concurrent.atomic.AtomicInteger,
        heard: java.io.ByteArrayOutputStream = java.io.ByteArrayOutputStream()
    ) = mockwebserver3.MockResponse.Builder().webSocketUpgrade(
        object : okhttp3.WebSocketListener() {
            override fun onOpen(webSocket: okhttp3.WebSocket, response: okhttp3.Response) {
                webSocket.send("""{"type":"Begin","id":"s"}""")
            }

            override fun onMessage(webSocket: okhttp3.WebSocket, bytes: okio.ByteString) {
                heard.write(bytes.toByteArray())
                if (sound.getAndAdd(bytes.size) > 0) return
                webSocket.send(
                    """{"type":"Turn","turn_order":0,"end_of_turn":true,"turn_is_formatted":true,"transcript":"Salaam",""" +
                        """"words":[{"text":"Salaam","start":0,"end":400,"word_is_final":true}]}"""
                )
            }
        }
    ).build()

    /**
     * No engine has room at the start: the bubble says so, and the first one that has gets every sample said since the
     * server's first no, in its order, none missing and none twice. [otherEngine]: the server counts its engines.
     */
    private fun theWaitIsHeardWhole(otherEngine: Boolean) {
        val said = java.util.concurrent.atomic.AtomicLong()
        val askedAgainAt = java.util.concurrent.atomic.AtomicLong()
        val givenAt = java.util.concurrent.atomic.AtomicLong()
        val asked = java.util.concurrent.atomic.AtomicInteger()
        val heard = java.io.ByteArrayOutputStream()
        val full = """{"message":"Every engine is full.","code":"engines_full","retry_after_ms":1000}"""
        captionsOn(
            listOf(hearsAll(java.util.concurrent.atomic.AtomicInteger(), heard)),
            ::shortWaits,
            instead = {
                val nth = asked.getAndIncrement()
                if (nth == 1) askedAgainAt.set(said.get())
                if (nth == 2) {
                    // Half a second at least is said before an engine has room.
                    val until = System.nanoTime() + 10_000_000_000
                    while (said.get() < askedAgainAt.get() + rate / 2 && System.nanoTime() < until) Thread.sleep(5)
                    givenAt.set(said.get())
                }
                if (nth < 2) com.echoledger.mobile.testsupport.FakeServer.json(429, full) else null
            },
            otherEngine = otherEngine,
            microphone = { numberedMicrophone(said) }
        ) { service, provider, look ->
            fun samples(): ShortArray = heard.toByteArray().let { Pcm.fromLittleEndianBytes(it, it.size) }

            // The engine gets 16 of the microphone's 48 samples, so 10 ms are 160 of them.
            fun begins(samples: ShortArray) = (samples[0] - 3_000 + 1) * 160 - samples.takeWhile { it == samples[0] }.size
            // One to four seconds between two asks, on the main looper's clock.
            clockUntil("a third ask", stepMs = 1_000) {
                look()
                asked.get() > 2
            }
            pumpUntil("the engine to have all that was said before it had room") {
                look()
                val got = samples()
                got.isNotEmpty() && givenAt.get() > 0 && (begins(got) + got.size) * 3L >= givenAt.get()
            }
            val got = samples()
            val from = begins(got)
            assertTrue("from the first no on: $from, asked again at ${askedAgainAt.get() / 3}", from * 3L <= askedAgainAt.get())
            assertTrue("half a second of it was said in the wait", givenAt.get() - from * 3L >= rate / 2)
            val wrong = got.indices.firstOrNull { got[it].toInt() != 3_000 + (from + it) / 160 }
            assertEquals("the first sample that is missing, twice or in the wrong place, of ${got.size}", null, wrong)

            pumpUntil("its line") {
                look()
                RecordingService.captionFeed.value.lines.any { it.text == "Salaam" }
            }
            assertTrue("said honestly: ${look().toSet()}", noRoom in look())
            assertFalse("never a failure", unavailable in look())
            assertEquals(1, provider.requestCount)
            pumpUntil("the sentence to go") { RecordingService.captionFeed.value.notice == null }
            stopRecording(service)
        }
    }

    @Test
    fun `captions no engine has room for say so, and what was said meanwhile goes first to the one that has`() =
        theWaitIsHeardWhole(otherEngine = true)

    @Test
    fun `the wait for an engine is heard whole also when the server stops counting meanwhile`() = theWaitIsHeardWhole(otherEngine = false)

    /** Refused at the socket while the server has another engine: asked for at once, naming the one that refused. */
    @Test
    fun `captions refused by a full engine go on at another one at once`() {
        val sound = java.util.concurrent.atomic.AtomicInteger()
        captionsOn(
            listOf(busyAssemblyAi(), hearsAll(sound)),
            // Its own wait would be a minute.
            { com.echoledger.mobile.net.SttCapacity.Plan(firstWaitsMs = listOf(60_000L)) },
            otherEngine = true
        ) { service, _, look ->
            pumpUntil("the line of the other engine") {
                look()
                RecordingService.captionFeed.value.lines.any { it.text == "Salaam" }
            }
            assertEquals(listOf(false, true), tokenAsks().map { "\"refused\":\"assemblyai\"" in it })
            assertTrue("the server chooses", tokenAsks().none { "\"fallback\"" in it })
            stopRecording(service)
        }
    }

    /** Soniox takes the stream, hears a little and refuses for good (its credit is used up). */
    private fun sonioxWithoutCredit() = mockwebserver3.MockResponse.Builder().webSocketUpgrade(
        object : okhttp3.WebSocketListener() {
            override fun onMessage(webSocket: okhttp3.WebSocket, bytes: okio.ByteString) {
                webSocket.send("""{"tokens":[],"error_code":402,"error_message":"Organization balance exhausted."}""")
                webSocket.close(1000, null)
            }
        }
    ).build()

    /**
     * The server takes half a second over the first token. The engine that hears in the end gets every sample from the ask
     * on, in its order ([wholeFromTheAsk]), or only what is said once the token is there, as always. [full]: that first
     * answer is that no engine can take it.
     */
    private fun heardFromTheAsk(streams: Int, sonioxFirst: (Int) -> Boolean?, wholeFromTheAsk: Boolean, full: Boolean = false) {
        val said = java.util.concurrent.atomic.AtomicLong()
        val askedAt = java.util.concurrent.atomic.AtomicLong(-1)
        val givenAt = java.util.concurrent.atomic.AtomicLong()
        val heard = java.io.ByteArrayOutputStream()
        val hears = hearsAll(java.util.concurrent.atomic.AtomicInteger(), heard)
        val noes = java.util.concurrent.atomic.AtomicInteger(if (full) 1 else 0)
        val nobody = """{"message":"Every engine is full.","code":"engines_full","retry_after_ms":1000}"""
        captionsOn(
            if (streams == 2) listOf(sonioxWithoutCredit(), hears) else listOf(hears),
            // Its own waits would be a minute.
            { com.echoledger.mobile.net.SttCapacity.Plan(firstWaitsMs = listOf(60_000L), liveWaitsMs = listOf(60_000L, 60_000L)) },
            beforeToken = {
                if (askedAt.compareAndSet(-1, said.get())) {
                    val until = System.nanoTime() + 10_000_000_000
                    while (said.get() < askedAt.get() + rate / 2 && System.nanoTime() < until) Thread.sleep(5)
                    givenAt.set(said.get())
                }
            },
            instead = { if (noes.getAndDecrement() > 0) com.echoledger.mobile.testsupport.FakeServer.json(429, nobody) else null },
            otherEngine = true,
            sonioxFirst = sonioxFirst,
            microphone = { numberedMicrophone(said) }
        ) { service, provider, look ->
            fun samples(): ShortArray = heard.toByteArray().let { Pcm.fromLittleEndianBytes(it, it.size) }
            fun begins(samples: ShortArray) = (samples[0] - 3_000 + 1) * 160 - samples.takeWhile { it == samples[0] }.size
            pumpUntil("the engine to have what was said up to the token and a while after it") {
                look()
                val got = samples()
                got.isNotEmpty() && givenAt.get() > 0 && (begins(got) + got.size) * 3L >= givenAt.get() + rate / 4
            }
            val got = samples()
            val from = begins(got)
            if (wholeFromTheAsk) {
                // The microphone's own buffers lie between what it said and what the recording has of it.
                assertTrue("from the ask on: $from, asked at ${askedAt.get() / 3}", from * 3L <= askedAt.get() + rate / 10)
            } else {
                assertTrue("only from the token on: $from, asked at ${askedAt.get() / 3}", from * 3L >= askedAt.get() + rate / 4)
            }
            val wrong = got.indices.firstOrNull { got[it].toInt() != 3_000 + (from + it) / 160 }
            assertEquals("the first sample that is missing, twice or in the wrong place, of ${got.size}", null, wrong)
            pumpUntil("its line") {
                look()
                RecordingService.captionFeed.value.lines.any { it.text == "Salaam" }
            }
            assertFalse("never a failure", unavailable in look())
            assertEquals(streams, provider.requestCount)
            assertTrue("nobody is called full", tokenAsks().none { "\"refused\"" in it })
            stopRecording(service)
        }
    }

    @Test
    fun `captions whose first engine refuses for good go on at the one behind it, with all that was said since the ask`() =
        heardFromTheAsk(streams = 2, sonioxFirst = { nth -> if (nth == 1) true else null }, wholeFromTheAsk = true)

    @Test
    fun `an engine that gave no key costs no word, for the one that takes its start hears from the ask on`() =
        heardFromTheAsk(streams = 1, sonioxFirst = { false }, wholeFromTheAsk = true)

    @Test
    fun `a start that no engine can take waits with all that was said since the ask`() =
        heardFromTheAsk(streams = 1, sonioxFirst = { null }, wholeFromTheAsk = true, full = true)

    @Test
    fun `a server that asked nobody else first is heard from its token on, as always`() =
        heardFromTheAsk(streams = 1, sonioxFirst = { null }, wholeFromTheAsk = false)

    /**
     * Every sample the microphone heard from its first one until Stop, in its order, is in the saved file: [body] is a
     * recording with a full engine.
     */
    private fun recordsEverySample(body: (NumberedMicrophone) -> Unit) {
        val microphone = NumberedMicrophone()
        body(microphone)
        assertWhole(savedSound(), 0 until microphone.saidAtStop)
    }

    @Test
    fun `no engine with room for the whole recording changes no sample of it`() {
        val body = """{"message":"Every engine is full.","code":"engines_full","retry_after_ms":200}"""
        val full = { com.echoledger.mobile.testsupport.FakeServer.json(429, body) }
        recordsEverySample { microphone ->
            captionsOn(emptyList(), ::shortWaits, instead = full, microphone = microphone::plugIn) { service, _, look ->
                // One to four seconds between two asks, on the main looper's clock.
                clockUntil("it asked again and again", stepMs = 1_000) { noRoom in look() && tokenAsks().size >= 3 }
                // The microphone's sound comes in real time: three asks can be over before a second of it is there.
                recordFor(1_100)
                stopNow(service, microphone)
            }
        }
    }

    @Test
    fun `an engine that refuses and another that takes over change no sample of the recording`() {
        val sound = java.util.concurrent.atomic.AtomicInteger()
        recordsEverySample { microphone ->
            captionsOn(
                listOf(busyAssemblyAi(), hearsAll(sound)),
                ::shortWaits,
                otherEngine = true,
                microphone = microphone::plugIn
            ) { service, _, look ->
                pumpUntil("the other engine hears") {
                    look()
                    sound.get() > rate
                }
                stopNow(service, microphone)
            }
        }
    }

    // ---- no moment of a recording is missing: every sample has its number ---------------------------------------------

    /** The numbers begin again after so many samples, 1.4 s. */
    private val numbers = 65_521L

    /** Sample [n] of a sound whose samples are numbered: each is one step louder than the one before. */
    private fun numbered(n: Long): Short = (n % numbers - numbers / 2).toInt().toShort()

    /**
     * A microphone that numbers its samples ([numbered]) and hears on whether the app reads or not, as a phone's does:
     * what is not read yet waits in the recorder's buffer, as large as the app asked for, and what finds no room there is
     * lost. Its time is its own, so a busy computer loses nothing: it passes while the app waits for sound, and by [passes].
     */
    private inner class NumberedMicrophone : org.robolectric.shadows.ShadowAudioRecord.AudioRecordSource {
        /** The samples heard until now: their numbers are 0 until this. */
        @Volatile var heard = 0L
            private set

        /** What it had heard when the person tapped Stop ([stopNow]). */
        @Volatile var saidAtStop = 0L

        /** The next sample the app gets, and how many the recorder's buffer holds. */
        private var next = 0L
        private var room = 0L

        @Volatile private var stillAt = Long.MAX_VALUE

        @Volatile private var still = false

        @Volatile private var goesOn = java.util.concurrent.CountDownLatch(0)

        fun plugIn() = org.robolectric.shadows.ShadowAudioRecord.setSourceProvider { record ->
            room = org.robolectric.util.ReflectionHelpers.getField<Int>(record, "mNativeBufferSizeInBytes") / 2L
            this
        }

        /** So much time passes for the microphone while the app does something else. */
        fun passes(ms: Long) {
            heard += ms * rate / 1000
        }

        /**
         * Its time stands still [ms] from now, while the app waits for the rest of a piece of sound, and [then] happens at
         * exactly that moment. The samples heard by then.
         */
        fun at(ms: Long, then: () -> Unit): Long {
            goesOn = java.util.concurrent.CountDownLatch(1)
            stillAt = heard + ms * rate / 1000
            try {
                pumpUntil("the microphone to have heard $ms ms more") { still }
                return heard.also { then() }
            } finally {
                stillAt = Long.MAX_VALUE
                still = false
                goesOn.countDown()
            }
        }

        override fun readInShortArray(audioData: ShortArray, offsetInShorts: Int, sizeInShorts: Int, isBlocking: Boolean): Int {
            while (heard - next < sizeInShorts) {
                Thread.sleep(2)
                heard += rate / 100
                if (heard >= stillAt && heard - next < sizeInShorts) {
                    still = true
                    goesOn.await(30, java.util.concurrent.TimeUnit.SECONDS)
                }
            }
            if (heard - next > room) next = heard - room
            for (i in 0 until sizeInShorts) audioData[offsetInShorts + i] = numbered(next + i)
            next += sizeInShorts
            return sizeInShorts
        }
    }

    /** An encoder that calls [takesTime] with the samples it has had, before each piece of sound: a slow phone. */
    private fun encoder(takesTime: (had: Long) -> Unit) {
        var had = 0L
        org.robolectric.shadows.ShadowMediaCodec.addEncoder(
            android.media.MediaFormat.MIMETYPE_AUDIO_OPUS,
            org.robolectric.shadows.ShadowMediaCodec.CodecConfig(4_096, 4_096) { sound, out ->
                if (sound.hasRemaining()) takesTime(had)
                had += sound.remaining() / 2
                out.put(sound)
            }
        )
    }

    /** The sound of the one saved recording of [sourceApp], as it stands in its file (the encoder in tests changes nothing). */
    private fun savedSound(sourceApp: String = "voice_note"): ShortArray {
        pumpUntil("the recording to be saved") { saved() && app.graph.recordings.all().any { it.sourceApp == sourceApp } }
        val recording = app.graph.recordings.all().single { it.sourceApp == sourceApp }
        return Pcm.fromLittleEndianBytes(app.graph.recordings.readSlice(recording.id, 0, recording.plainSize.toInt()))
    }

    /** The numbers of the samples in [sound]: one stretch when it is whole, a new one behind every hole. */
    private fun stretches(sound: ShortArray): List<LongRange> {
        val found = mutableListOf<LongRange>()
        var from = 0L
        var next = 0L
        for ((i, sample) in sound.withIndex()) {
            val jump = Math.floorMod(sample + numbers / 2 - next, numbers)
            if (jump != 0L) {
                if (i > 0) found += from until next
                next += jump
                from = next
            }
            next++
        }
        if (sound.isNotEmpty()) found += from until next
        return found
    }

    /** Everything that was [said] is in [sound], each sample once and in its place; else it says which milliseconds are not. */
    private fun assertWhole(sound: ShortArray, vararg said: LongRange) {
        fun ms(samples: Long) = samples * 1000.0 / rate
        val kept = stretches(sound)
        val missing = said.flatMap { part ->
            kept.fold(listOf(part)) { left, piece ->
                left.flatMap { listOf(it.first..minOf(it.last, piece.first - 1), maxOf(it.first, piece.last + 1)..it.last) }
                    .filterNot { it.isEmpty() }
            }
        }
        assertEquals(
            "missing of what was said, ${said.map { "${ms(it.first)} to ${ms(it.last + 1)} ms" }}",
            emptyList<String>(),
            missing.map { "${ms(it.last - it.first + 1)} ms from ${ms(it.first)} ms on" }
        )
    }

    private fun tap(service: RecordingService, action: String) {
        service.onStartCommand(RecordingService.intent(app, action, from = "test"), 0, 2)
    }

    /** The person taps Stop a moment from now: what [microphone] has heard by then has to be in the recording. */
    private fun stopNow(service: RecordingService, microphone: NumberedMicrophone) {
        microphone.saidAtStop = microphone.at(ms = 230) { tap(service, RecordingService.ACTION_STOP) }
        pumpUntil("the recording to end") { !RecordingService.isRecording }
    }

    /** A recording with [microphone] begun by [starts] lasts a good second, until [ends]; its file has all that was said. */
    private fun wholeRecording(
        microphone: NumberedMicrophone = NumberedMicrophone(),
        starts: (RecordingService) -> Unit = { startVoiceNote(it, startId = 1) },
        ends: (RecordingService) -> Unit = { stopNow(it, microphone) }
    ) {
        readyToRecord()
        microphone.plugIn()
        val service = created()
        starts(service)
        pumpUntil("a second of sound") { microphone.heard > rate }
        ends(service)
        assertWhole(savedSound(), 0 until microphone.saidAtStop)
    }

    /** A tap on the tile, the widget or the shortcut ([extras]) goes through the trampoline to the service. */
    private fun throughTheTrampoline(service: RecordingService, extras: Intent.() -> Unit = {}) {
        buildActivity(TileTrampolineActivity::class.java, Intent(app, TileTrampolineActivity::class.java).apply(extras)).create()
        var asked: Intent? = null
        pumpUntil("the service to be asked") {
            asked = shadowOf(app).nextStartedService
            asked != null
        }
        service.onStartCommand(asked, 0, 1)
    }

    @Test
    fun `a recording started by hand has every sample from the first to the last`() = wholeRecording()

    @Test
    fun `a recording started by the quick tile has every sample from the first to the last`() =
        wholeRecording(starts = { throughTheTrampoline(it) })

    @Test
    fun `a recording started by the widget has every sample from the first to the last`() = wholeRecording(starts = { service ->
        throughTheTrampoline(service) { putExtra(TileTrampolineActivity.EXTRA_FROM, "home-screen widget") }
    })

    @Test
    fun `a recording started by the shortcut has every sample from the first to the last`() = wholeRecording(starts = { service ->
        throughTheTrampoline(service) {
            putExtra(TileTrampolineActivity.EXTRA_FROM, com.echoledger.mobile.shortcuts.AppShortcuts.FROM)
            putExtra(TileTrampolineActivity.EXTRA_START_ONLY, true)
        }
    })

    /** The encoder is made with the first sound, and a phone may take its time over it. */
    @Test
    fun `an encoder that is late costs no sample`() {
        val microphone = NumberedMicrophone()
        encoder { had -> if (had == 0L) microphone.passes(ms = 800) }
        wholeRecording(microphone)
    }

    /** The sound is written through to the storage every two seconds, and a slow phone holds the reader up meanwhile. */
    @Test
    fun `a slow phone costs no sample in the middle`() {
        val microphone = NumberedMicrophone()
        encoder { had -> if (had % (rate / 2) == 0L) microphone.passes(ms = 400) }
        wholeRecording(microphone)
    }

    // The same for a call: the capture helper gives both sides, the other one's numbers with the sign turned round.

    private fun numberedCall(samples: LongRange): ShortArray {
        val near = ShortArray((samples.last - samples.first + 1).toInt()) { numbered(samples.first + it) }
        return stereo(near, ShortArray(near.size) { (-near[it]).toShort() })
    }

    private fun assertWholeCall(said: LongRange) {
        val (near, far) = Pcm.deinterleave(savedSound("whatsapp"))
        assertWhole(near, said)
        assertWhole(ShortArray(far.size) { (-far[it]).toShort() }, said)
    }

    /** An incoming call that was taken is recorded from its first moment on: it does not ring any more. */
    private fun taken() {
        com.echoledger.mobile.core.CallNotices.record(
            com.echoledger.mobile.core.CallNotices.Notice(
                "com.whatsapp",
                com.echoledger.mobile.core.CallNotices.Kind.INCOMING,
                System.currentTimeMillis()
            )
        )
    }

    @org.junit.After
    fun forgetCallsTaken() = com.echoledger.mobile.core.CallNotices.clearForTest()

    @Test
    fun `a call that begins has every sample of both sides from the first to the last`() {
        val said = 0L until 4L * rate
        taken()
        callThrough(ScriptedHelper(numberedCall(said)))
        assertWholeCall(said)
    }

    @Test
    fun `a voice note that gives way to a call is whole, and so is the call`() {
        val said = 0L until 4L * rate
        shadowOf(app).grantPermissions(android.Manifest.permission.RECORD_AUDIO)
        val microphone = NumberedMicrophone()
        microphone.plugIn()
        val helper = ScriptedHelper(numberedCall(said))
        val service = armedWith(helper)
        startVoiceNote(service, startId = 2)
        pumpUntil("a second of sound") { microphone.heard > rate }
        taken()
        val begins = microphone.at(ms = 230) {
            helper.listener!!.onCallStarted("com.whatsapp")
            pumpUntil("the call to be recorded") { helper.asked == 1 }
        }
        Thread.sleep(3_200) // a call shorter than 3 s is a missed or rejected one
        hearTheHelper()
        helper.listener!!.onCallEnded()
        assertWhole(savedSound(), 0 until begins)
        assertWholeCall(said)
    }

    /** The recording's captions usage reports (queued or sent) as their streamed milliseconds. */
    private fun captionReports(): List<Long> =
        com.echoledger.mobile.net.UsageQueue.of(app).all().filter { it.useCase == "live_captions" }.map { it.streamedMs } +
            server.requestsTo("POST", "/api/usage").map { it.body?.utf8().orEmpty() }
                .filter { it.contains("\"use_case\":\"live_captions\"") }
                .map { it.substringAfter("\"streamed_ms\":").takeWhile(Char::isDigit).toLong() }

    /** The recording's captions usage reports (queued or sent) as their grants (API 2.0.0-bx). */
    private fun captionGrants(): List<String?> =
        com.echoledger.mobile.net.UsageQueue.of(app).all().filter { it.useCase == "live_captions" }.map { it.grantId } +
            server.requestsTo("POST", "/api/usage").map { it.body?.utf8().orEmpty() }
                .filter { it.contains("\"use_case\":\"live_captions\"") }
                .map { body -> body.substringAfter("\"grant_id\":\"", "").substringBefore('"').ifEmpty { null } }

    /**
     * Caption streams the provider never took (no socket opened): each token's streams report 0 ms, the replaced ones
     * at their restart and the last at the stop, so the server closes every grant at nothing (API 2.0.0-bf), each
     * report under its own token's grant (API 2.0.0-bx).
     */
    @Test
    fun `caption streams whose sockets never opened report 0 ms, one report a token`() {
        captionsOn(List(8) { mockwebserver3.MockResponse.Builder().code(404).build() }, ::shortWaits) { service, provider, look ->
            pumpUntil("a stream to be tried twice") {
                look()
                provider.requestCount >= 2
            }
            stopRecording(service)
            pumpUntil("every token's report") { captionReports().size >= tokenAsks().size }
            assertEquals(tokenAsks().size, captionReports().size)
            assertTrue("never opened: 0 ms, ${captionReports()}", captionReports().all { it == 0L })
            assertTrue(tokenAsks().all { it.contains("\"reports_all\":true") })
            assertEquals(
                (1..tokenAsks().size).map { "01kxsamplegrant000000000%02d".format(it) },
                captionGrants().map { it.orEmpty() }.sorted()
            )
            assertTrue("no checkpoint left", com.echoledger.mobile.net.StreamingCheckpoints.of(app).all().isEmpty())
        }
    }

    /** A token that comes after the recording stopped opens nothing, and reports 0 ms so its grant closes at nothing. */
    @Test
    fun `a captions token that comes after the stop reports 0 ms and opens no stream`() {
        val gate = server.hold()
        captionsOn(emptyList(), ::shortWaits, beforeToken = { gate.await() }) { service, provider, _ ->
            pumpUntil("the token to be asked for") { tokenAsks().isNotEmpty() }
            stopRecording(service)
            gate.open()
            pumpUntil("the token's report") { captionReports().isNotEmpty() }
            assertEquals(listOf(0L), captionReports())
            assertEquals("no stream was made", 0, provider.requestCount)
            assertEquals("the 0 ms report settles its token's grant", listOf("01kxsamplegrant00000000001"), captionGrants())
        }
    }

    /** A Soniox key refused after a busy AssemblyAI is no wait: the bubble says captions are unavailable, and stays so. */
    @Test
    fun `a Soniox stream refused after a busy AssemblyAI says captions are unavailable, never stuck on Starting`() {
        val refused = mockwebserver3.MockResponse.Builder().webSocketUpgrade(
            object : okhttp3.WebSocketListener() {
                override fun onMessage(webSocket: okhttp3.WebSocket, text: String) {
                    webSocket.send("""{"error_code":401,"error_message":"Invalid API key."}""")
                }

                override fun onClosing(webSocket: okhttp3.WebSocket, code: Int, reason: String) {
                    webSocket.close(code, null)
                }
            }
        ).build()
        captionsOn(List(3) { busyAssemblyAi() } + refused, ::shortWaits) { service, provider, look ->
            pumpUntil("the unavailable line") { look().lastOrNull() == unavailable }
            assertTrue("Starting… while AssemblyAI was busy: ${look().toSet()}", "Starting…" in look())
            // A refused key is never asked again: no more tokens or streams, and the line stays.
            val until = System.nanoTime() + 1_500_000_000L
            while (System.nanoTime() < until) look()
            assertEquals(4, tokenAsks().size)
            assertEquals(4, provider.requestCount)
            assertEquals(unavailable, RecordingService.captionFeed.value.notice)
            // The service's caption streams wait a set time for a provider to take the connection and answer it.
            assertEquals(com.echoledger.mobile.net.SttStreamer.CONNECT_TIMEOUT_MS.toInt(), service.wsClient.connectTimeoutMillis)
            assertEquals(com.echoledger.mobile.net.SttStreamer.READ_TIMEOUT_MS.toInt(), service.wsClient.readTimeoutMillis)
            stopRecording(service)
        }
    }

    /**
     * Captions that went live and then lost their stream (a provider error, not a busy one) say they are paused and
     * reconnect after the plan's wait, the new stream's start taking the line away; never "Starting…" once live.
     */
    @Test
    fun `live captions whose stream dropped say paused, reconnecting, and come back on a new stream`() {
        val frames = java.util.concurrent.atomic.AtomicInteger()
        val dropping = mockwebserver3.MockResponse.Builder().webSocketUpgrade(
            object : okhttp3.WebSocketListener() {
                override fun onOpen(webSocket: okhttp3.WebSocket, response: okhttp3.Response) {
                    webSocket.send("""{"type":"Begin","id":"s1"}""")
                }

                override fun onMessage(webSocket: okhttp3.WebSocket, bytes: okio.ByteString) {
                    if (frames.incrementAndGet() == 10) webSocket.close(1011, "Internal error")
                }
            }
        ).build()
        val back = java.util.concurrent.atomic.AtomicInteger()
        val again = mockwebserver3.MockResponse.Builder().webSocketUpgrade(
            object : okhttp3.WebSocketListener() {
                override fun onOpen(webSocket: okhttp3.WebSocket, response: okhttp3.Response) {
                    webSocket.send("""{"type":"Begin","id":"s2"}""")
                }

                override fun onMessage(webSocket: okhttp3.WebSocket, bytes: okio.ByteString) {
                    back.incrementAndGet()
                }

                override fun onClosing(webSocket: okhttp3.WebSocket, code: Int, reason: String) {
                    webSocket.close(code, null)
                }
            }
        ).build()
        captionsOn(listOf(dropping, again), ::shortWaits) { service, _, look ->
            pumpUntil("the paused line") { look().lastOrNull() == "Captions paused · reconnecting" }
            pumpUntil("the new stream to take the audio and the line to go") {
                look()
                back.get() > 0 && RecordingService.captionFeed.value.notice == null
            }
            assertEquals(2, tokenAsks().size)
            assertFalse("never Starting… for captions that were live: ${look().toSet()}", "Starting…" in look())
            assertFalse(look().any { it == unavailable })
            stopRecording(service)
        }
    }

    /** A provider's stream that starts, then breaks at its tenth piece of sound, once [atTheBreak] has run. */
    private fun breakingStream(atTheBreak: () -> Unit) = mockwebserver3.MockResponse.Builder().webSocketUpgrade(
        object : okhttp3.WebSocketListener() {
            private val frames = java.util.concurrent.atomic.AtomicInteger()

            override fun onOpen(webSocket: okhttp3.WebSocket, response: okhttp3.Response) {
                webSocket.send("""{"type":"Begin","id":"s1"}""")
            }

            override fun onMessage(webSocket: okhttp3.WebSocket, bytes: okio.ByteString) {
                if (frames.incrementAndGet() != 10) return
                atTheBreak()
                webSocket.close(1011, "Internal error")
            }
        }
    ).build()

    /** A provider's stream that starts and counts the sound it gets in [heard]. */
    private fun hearingStream(heard: java.util.concurrent.atomic.AtomicInteger) = mockwebserver3.MockResponse.Builder().webSocketUpgrade(
        object : okhttp3.WebSocketListener() {
            override fun onOpen(webSocket: okhttp3.WebSocket, response: okhttp3.Response) {
                webSocket.send("""{"type":"Begin","id":"s2"}""")
            }

            override fun onMessage(webSocket: okhttp3.WebSocket, bytes: okio.ByteString) {
                heard.incrementAndGet()
            }

            override fun onClosing(webSocket: okhttp3.WebSocket, code: Int, reason: String) {
                webSocket.close(code, null)
            }
        }
    ).build()

    /**
     * A network that is still away when the first wait is over (a lift, a change from Wi-Fi to mobile data) must not end
     * the captions for the rest of the call: an ask that nobody answers follows the plan's next waits, as on the computer.
     */
    @Test
    fun `captions come back when the network was away for longer than their first wait`() {
        val away = java.util.concurrent.atomic.AtomicBoolean()
        val back = java.util.concurrent.atomic.AtomicInteger()
        val nobody = mockwebserver3.MockResponse.Builder().onResponseStart(mockwebserver3.SocketEffect.CloseSocket()).build()
        captionsOn(
            listOf(breakingStream { away.set(true) }, hearingStream(back)),
            ::shortWaits,
            instead = { nobody.takeIf { away.get() } }
        ) { service, _, look ->
            pumpUntil("the plan's third failure in a row: the break, and two asks that nobody answered") {
                look().lastOrNull() == unavailable
            }
            away.set(false)
            pumpUntil("the new stream to take the audio and the line to go") {
                look()
                back.get() > 0 && RecordingService.captionFeed.value.notice == null
            }
            assertTrue("it says that it tries again: ${look().toSet()}", "Captions paused · reconnecting" in look())
            stopRecording(service)
        }
    }

    /** The same at the start of a recording: captions opened where there is no network start as soon as there is one. */
    @Test
    fun `captions opened while the server fails start once it answers`() {
        val asks = java.util.concurrent.atomic.AtomicInteger()
        val heard = java.util.concurrent.atomic.AtomicInteger()
        captionsOn(
            listOf(hearingStream(heard)),
            ::shortWaits,
            instead = { serverDown().takeIf { asks.incrementAndGet() <= 2 } }
        ) { service, _, look ->
            pumpUntil("the stream to hear") {
                look()
                heard.get() > 0 && RecordingService.captionFeed.value.notice == null
            }
            assertEquals("one ask at a time, and none after it was answered", 3, tokenAsks().size)
            stopRecording(service)
        }
    }

    private fun serverDown() = com.echoledger.mobile.testsupport.FakeServer.json(503, """{"message":"down"}""")

    @Test
    fun `captions refused for good are asked for once, however long the call goes on`() {
        val budget = com.echoledger.mobile.testsupport.FakeServer.json(403, """{"message":"no","code":"budget_exceeded"}""")
        captionsOn(emptyList(), ::shortWaits, instead = { budget }) { service, _, look ->
            pumpUntil("the reason") { look().lastOrNull() != null }
            repeat(100) { look() }
            assertEquals(1, tokenAsks().size)
            stopRecording(service)
        }
    }

    @Test
    fun `a server that stays away ends the tries after the plan's last wait`() {
        captionsOn(emptyList(), ::shortWaits, instead = ::serverDown) { service, _, look ->
            pumpUntil("the first try and one after each of the four waits") {
                look()
                tokenAsks().size == 5
            }
            repeat(100) { look() }
            assertEquals(5, tokenAsks().size)
            assertEquals(unavailable, look().last())
            stopRecording(service)
        }
    }

    // ---- whose a recording is, when the account changes while it runs ------------------------------------------------

    private fun signIn(email: String, token: String) = runBlocking { app.signInLocally(server, email, token) }

    /** Whoever is signed in signs out, and [email] signs in. */
    private fun changeTo(email: String, token: String) = runBlocking {
        app.signOutLocally()
        app.signInLocally(server, email, token)
    }

    /** The [nth] voice note, during which [meanwhile] happens, as it is stored. Its upload is asked for as ever. */
    private fun voiceNoteWhile(service: RecordingService, nth: Int = 1, meanwhile: () -> Unit): LocalRecording {
        val before = app.graph.recordings.all().map { it.id }.toSet()
        startVoiceNote(service, startId = 2 * nth)
        recordFor(1_100)
        meanwhile()
        service.onStartCommand(RecordingService.intent(app, RecordingService.ACTION_STOP, from = "test"), 0, 2 * nth + 1)
        pumpUntil("the voice note to be saved") { saved() }
        val rec = app.graph.recordings.all().single { it.id !in before }
        pumpUntil("its upload to be asked for") {
            androidx.work.WorkManager.getInstance(app).getWorkInfosForUniqueWork("upload-${rec.id}").get().isNotEmpty()
        }
        return rec
    }

    /** The key [id] is sent with when its upload runs now; none: nothing of it leaves the phone. */
    private fun sentWith(id: String): List<String?> {
        val before = server.requestsTo("POST", "/api/sessions").size
        val upload = TestListenableWorkerBuilder<UploadWorker>(app).setInputData(workDataOf("recording_id" to id)).build().startWork()
        pumpUntil("the upload to end") { upload.isDone }
        return server.requestsTo("POST", "/api/sessions").drop(before).map { it.headers["Authorization"] }.distinct()
    }

    private val nothing = emptyList<String?>()

    @Test
    fun `a recording during which someone else signs in waits for the account it began under, and goes there`() {
        shadowOf(app).grantPermissions(android.Manifest.permission.RECORD_AUDIO)
        toneMicrophone()
        val ana = signIn("ana@example.com", "1|ana")

        val rec = voiceNoteWhile(created()) { changeTo("ben@example.com", "2|ben") }

        assertEquals(ana, rec.owner)
        assertEquals("nothing of it goes as Ben", nothing, sentWith(rec.id))
        assertTrue("its sound waits here", app.graph.recordings.encryptedFile(rec.id).exists())
        changeTo("ana@example.com", "3|ana")
        assertEquals("Ana is back", listOf("Bearer 3|ana"), sentWith(rec.id))
    }

    /** The sign-in comes once its owner is worked out and before it is listed: it could not mark it as Ana's. */
    @Test
    fun `someone else who signs in while it is being saved gets none of it either`() {
        shadowOf(app).grantPermissions(android.Manifest.permission.RECORD_AUDIO)
        toneMicrophone()
        app.whileSaving { changeTo("ben@example.com", "2|ben") }
        val ana = signIn("ana@example.com", "1|ana")

        val rec = voiceNoteWhile(created()) {}

        assertEquals("Ben is signed in", "ben@example.com", settings().account?.email)
        assertEquals(ana, rec.owner)
        assertEquals("nothing of it goes as Ben", nothing, sentWith(rec.id))
    }

    /** Ben's key is in use by then, and the server has not said yet whose account it is. */
    @Test
    fun `one that ends while the next sign-in is still being read waits for the account it began under`() {
        shadowOf(app).grantPermissions(android.Manifest.permission.RECORD_AUDIO)
        toneMicrophone()
        val ana = signIn("ana@example.com", "1|ana")
        val vm = MainViewModel(app).clearedAfterTest()
        val answer = server.hold()

        val rec = voiceNoteWhile(created()) {
            runBlocking { app.signOutLocally() }
            vm.signInUntilRead(server, answer, "ben@example.com", "2|ben")
        }

        assertEquals(ana, rec.owner)
        assertEquals("nothing of it goes as Ben", nothing, sentWith(rec.id))
        answer.open()
        pumpUntil("the sign-in to be over") { !vm.busy.value }
        assertEquals("nor afterwards", nothing, sentWith(rec.id))
    }

    @Test
    fun `signed out, or signed in again as the same person, a recording goes up as ever`() {
        shadowOf(app).grantPermissions(android.Manifest.permission.RECORD_AUDIO)
        toneMicrophone()
        signIn("ana@example.com", "1|ana")
        val service = created()

        val alone = voiceNoteWhile(service, nth = 1) { runBlocking { app.signOutLocally() } }
        assertNull("nobody is signed in", alone.owner)
        signIn("ana@example.com", "2|ana")
        assertEquals(listOf("Bearer 2|ana"), sentWith(alone.id))

        val again = voiceNoteWhile(service, nth = 2) { changeTo("ana@example.com", "3|ana") }
        assertNull("the same person", again.owner)
        assertEquals(listOf("Bearer 3|ana"), sentWith(again.id))
    }

    @Test
    fun `a phone that never had an account gives its recordings to the first one that signs in`() {
        shadowOf(app).grantPermissions(android.Manifest.permission.RECORD_AUDIO)
        toneMicrophone()
        val service = created()

        val before = voiceNoteWhile(service, nth = 1) {}
        assertNull(before.owner)
        val during = voiceNoteWhile(service, nth = 2) { signIn("ben@example.com", "1|ben") }
        assertNull(during.owner)

        for (rec in listOf(before, during)) assertEquals(listOf("Bearer 1|ben"), sentWith(rec.id))
    }

    private val chosen = "01JPROJECT0000000000000000"

    /** Paired before accounts were known: nobody has read whose account it is. A project is chosen for what is recorded. */
    private fun pairedInProject() = runBlocking {
        app.pairLocally(server)
        app.graph.settings.update { it.copy(clientId = chosen) }
    }

    /** The server has no such project for the one who asks, and takes everything else. */
    private fun refuseProject() = server.on("POST", "/api/sessions") { request ->
        if (chosen in request.bodyText()) {
            com.echoledger.mobile.testsupport.FakeServer.json(404, """{"message":"no","code":"client_not_found"}""")
        } else {
            com.echoledger.mobile.testsupport.FakeServer.json(200, ServerFixtures.sessionCreated(uploadStatus = "ready"))
        }
    }

    /** Whether each session the server was asked for was one in that project, in order. */
    private fun askedInProject(): List<Boolean> = server.requestsTo("POST", "/api/sessions").map { chosen in it.bodyText() }

    /** [rec] was made in the project before Ben signed in, and nobody can say whether that was someone else. */
    private fun assertStaysInProject(rec: LocalRecording) {
        assertEquals("made under an account nobody has read", Owner.of(server.baseUrl, null), rec.owner)
        assertEquals("asked for as Ben", listOf("Bearer 2|ben"), sentWith(rec.id))
        assertEquals("once, in its project", listOf(true), askedInProject())
        val here = app.graph.recordings.get(rec.id)!!
        assertEquals("which it keeps", chosen, here.clientId)
        assertEquals("with Try again", "failed", here.state)
        assertTrue("its sound waits here", app.graph.recordings.encryptedFile(rec.id).exists())
    }

    @Test
    fun `a recording in a project stays in it when someone signs in while it runs under an account nobody ever read`() {
        shadowOf(app).grantPermissions(android.Manifest.permission.RECORD_AUDIO)
        toneMicrophone()
        pairedInProject()
        refuseProject()

        assertStaysInProject(voiceNoteWhile(created()) { changeTo("ben@example.com", "2|ben") })
    }

    @Test
    fun `it stays in it as well when that sign-in comes while it is being saved`() {
        shadowOf(app).grantPermissions(android.Manifest.permission.RECORD_AUDIO)
        toneMicrophone()
        app.whileSaving { changeTo("ben@example.com", "2|ben") }
        pairedInProject()
        refuseProject()

        assertStaysInProject(voiceNoteWhile(created()) {})
    }

    @Test
    fun `while the same one stays signed in a recording leaves a project that is gone, its account read or not`() {
        shadowOf(app).grantPermissions(android.Manifest.permission.RECORD_AUDIO)
        toneMicrophone()
        pairedInProject()
        refuseProject()
        val service = created()

        val unread = voiceNoteWhile(service, nth = 1) {}
        val read = voiceNoteWhile(service, nth = 2) {
            runBlocking { app.graph.settings.update { it.copy(account = Owner.of(server.baseUrl, "ana@example.com")) } }
        }

        for (rec in listOf(unread, read)) {
            assertNull(rec.owner)
            assertEquals("made in it", chosen, rec.clientId)
            sentWith(rec.id)
            assertNull("sent, so no longer on the phone", app.graph.recordings.get(rec.id))
        }
        assertEquals("each once more, in none", listOf(true, false, true, false), askedInProject())
    }

    /** The question after the call stays as it is; whose the call is stands there before an answer sends anything. */
    @Test
    fun `a call during which someone else signs in asks as ever, and Keep sends nothing as that person`() {
        val ana = signIn("ana@example.com", "1|ana")
        runBlocking { app.graph.settings.update { it.copy(skipCallsShorterThanS = 0) } } // this one has 4 s of talk

        callThrough(ScriptedHelper(answeredCall())) { changeTo("ben@example.com", "2|ben") }
        pumpUntil("the call to be saved") { saved() }

        val call = app.graph.recordings.all().single()
        assertEquals("pending_decision", call.state)
        assertEquals(ana, call.owner)
        runBlocking { Decisions.apply(app, call.id, keep = true) }
        assertEquals("nothing of it goes as Ben", nothing, sentWith(call.id))
        assertEquals("it waits", "queued", app.graph.recordings.get(call.id)?.state)
    }

    /** What is left of a recording when the app is closed in it. */
    @Test
    fun `the note beside a running recording keeps the account it began under`() {
        shadowOf(app).grantPermissions(android.Manifest.permission.RECORD_AUDIO)
        toneMicrophone()
        val ana = signIn("ana@example.com", "1|ana")
        val service = created()
        startVoiceNote(service, startId = 1)
        recordFor(1_100)
        changeTo("ben@example.com", "2|ben")
        // The service hears of the new sign-in; a choice on the pill has the note written again after that.
        recordFor(1_600)
        service.onPillEvent(PillEvent.Tap)
        service.onPillEvent(PillEvent.More)
        service.onPillEvent(PillEvent.Choose(CallChoice.Pick.AUDIO))
        val file = recordingNow.listFiles()!!.single { it.extension == "json" }
        fun note() = runCatching { ApiJson.decodeFromString(RunningNote.serializer(), file.readText()) }.getOrNull()
        pumpUntil("the note to be written again") { note()?.pick == CallChoice.Pick.AUDIO.wire }

        assertEquals(ana, note()?.owner)
        stopRecording(service)
    }

    @Test
    fun `saved later because the phone was full, a recording still waits for the account it began under`() {
        shadowOf(app).grantPermissions(android.Manifest.permission.RECORD_AUDIO, android.Manifest.permission.POST_NOTIFICATIONS)
        toneMicrophone()
        val ana = signIn("ana@example.com", "1|ana")
        val service = created()
        startVoiceNote(service, startId = 1)
        recordFor(1_100)
        changeTo("ben@example.com", "2|ben")
        recordFor(1_600)
        // The library's folder takes no file any more.
        val library = java.io.File(app.noBackupFilesDir, "recordings")
        library.deleteRecursively()
        library.writeText("")
        stopRecording(service)
        pumpUntil("the person to be told") { "Recording not saved yet" in notices() && saved() }

        library.delete()
        library.mkdirs()
        assertTrue(runBlocking { UnfinishedRecordings.keepAll(app) })

        assertEquals(ana, app.graph.recordings.all().single().owner)
    }

    /** The key the phone holds then is not for this recording: what is shown is what a phone that is signed out shows. */
    @Test
    fun `captions turned on after someone else signed in open nothing there, and the recording goes on`() {
        val heard = java.util.concurrent.atomic.AtomicInteger()
        captionsOn(listOf(hearingStream(heard)), ::shortWaits) { service, _, look ->
            fun asked() = server.requestsTo("POST", "/api/sessions|/api/stt/token").map { it.headers["Authorization"] }
            pumpUntil("captions while the sign-in stays the same") {
                look()
                heard.get() > 0
            }
            stopRecording(service)
            pumpUntil("the first voice note to be saved") { saved() }
            val before = asked()
            signIn("ana@example.com", "1|ana")
            startVoiceNote(service, startId = 3)
            changeTo("ben@example.com", "2|ben")

            service.onPillEvent(PillEvent.ToggleCaptions)
            // The hub hears that they could not open the recording's session.
            pumpUntil("the start to end") {
                look()
                com.echoledger.mobile.assist.AssistHub.openAgain() || asked().size > before.size
            }

            assertEquals("no session and no token as Ben", before, asked())
            recordFor(1_100)
            stopRecording(service)
            pumpUntil("its sound to be saved") { saved() }
            assertEquals(2, app.graph.recordings.all().size)
        }
    }
}
