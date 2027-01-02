package com.echoledger.mobile.assist

import android.Manifest
import android.content.Intent
import android.media.AudioManager
import android.os.ParcelFileDescriptor
import android.provider.Settings
import androidx.activity.compose.LocalActivityResultRegistryOwner
import androidx.activity.result.ActivityResultRegistry
import androidx.activity.result.ActivityResultRegistryOwner
import androidx.activity.result.contract.ActivityResultContract
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.core.app.ActivityOptionsCompat
import com.echoledger.mobile.R
import com.echoledger.mobile.capture.ICallListener
import com.echoledger.mobile.capture.ICaptureHelper
import com.echoledger.mobile.recording.CaptureLog
import com.echoledger.mobile.recording.Pcm
import com.echoledger.mobile.recording.RecordingService
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpStep
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.MainViewModel
import com.echoledger.mobile.ui.v2.assist.V2AssistStart
import com.echoledger.mobile.ui.v2.assistant.helpOnCallOffered
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.withContext
import mockwebserver3.MockResponse
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.robolectric.Shadows.shadowOf
import org.robolectric.shadows.ShadowAudioRecord
import org.robolectric.shadows.ShadowToast

/**
 * Call Assistant on a recording whose captions nobody opened, as on a new phone: from the recording notification's
 * button, the start screen and the Assistant page. The app's own recording service runs, the server is scripted. The
 * start turns the captions on for its session alone, they open the recording's session on the server, and the assistant
 * starts on that; until somebody starts it the server is asked for nothing, so no caption minutes are used.
 */
class StartOnRecordingTest : ScreenTest() {
    /** Records a call from both sides (nothing here listens to its sound, so none comes). */
    private class CallHelper : ICaptureHelper.Stub() {
        override fun version() = 1
        override fun uid() = 2000
        override fun capabilities() = ""
        override fun startCapture(sink: ParcelFileDescriptor?, sampleRate: Int, micSource: Int) = true
        override fun startPhoneCapture(sink: ParcelFileDescriptor?, sampleRate: Int, micSource: Int) = true
        override fun arm(on: Boolean): String = if (on) "armed" else "disarmed"
        override fun setCallApps(packages: Array<out String>?) = Unit
        override fun selfTest(): String = "ok"
        override fun captureChannels(): Int = 2
        override fun players(): String = "[]"
        override fun armApps(uids: IntArray?, voiceChat: Boolean): String = "armed"
        override fun startAppCapture(sink: ParcelFileDescriptor?, uid: Int, usage: Int, voiceChat: Boolean): Boolean = false
        override fun stopAppCapture() = Unit
        override fun stopCapture() = Unit
        override fun setCallListener(listener: ICallListener?) = Unit
        override fun destroy() = Unit
    }

    /** Android's question for the microphone, answered at once. */
    private class Microphone(var allowed: Boolean) : ActivityResultRegistryOwner {
        val asked = mutableListOf<String>()

        override val activityResultRegistry: ActivityResultRegistry = object : ActivityResultRegistry() {
            override fun <I : Any?, O : Any?> onLaunch(
                requestCode: Int,
                contract: ActivityResultContract<I, O>,
                input: I,
                options: ActivityOptionsCompat?
            ) {
                asked += input.toString()
                dispatchResult(requestCode, allowed)
            }
        }
    }

    private var service: RecordingService? = null
    private var commands = 0

    /** The recording's session on the server, opened by its captions. */
    private val opened = """{"session":${ServerFixtures.libraryItem(ServerFixtures.SESSION_ID)},"recordings":[],""" +
        """"required_artifacts":["primary"]}"""

    /** A captions token that opens no stream. */
    private val noStream = """{"provider":"parakeet_local","mode":"on_device","grants":[]}"""

    @Before
    fun signedInOnANewPhone() {
        // No screen yet: at each step of a wait the rule would hold the main thread for 2 s, looking for one.
        pumpStep = null
        AssistHub.reset()
        runBlocking {
            app.pairLocally(server)
            app.graph.settings.update { it.copy(serverApiVersion = "2.0.0") }
        }
        server.on("POST", "/api/sessions", FakeServer.json(201, opened))
        server.on("POST", "/api/stt/token", FakeServer.json(200, noStream))
        server.on("GET", "/api/assist/preps", FakeServer.json(200, """{"data":[]}"""))
        server.on(FakeServer.ANY, "/api/assist/sessions/a1/.*", FakeServer.json(200, "{}"))
        server.on("POST", "/api/assist/sessions") { started() }
    }

    /** The server has started Call Assistant. */
    private fun started() = FakeServer.json(
        201,
        """{"session":{"id":"a1","auto_saved":true,"mode":"fast","practice":false},"transport":"http","relay":null,
            "http":{"live_url":"${server.baseUrl}/api/assist/sessions/a1/live","ready":{"protocol":1,"session_id":"a1","mode":"fast",
            "allowed_modes":["fast"],"resumed":false,"practice":false}},"stt":null,"plan":{"modes":["fast"],"seconds_left":1200}}"""
    )

    @After
    fun nothingRunsOn() {
        AssistHub.end()
        pumpUntil("Call Assistant to end") { AssistHub.active.value == null }
        if (RecordingService.isRecording) {
            send(RecordingService.ACTION_STOP)
            pumpUntil("the recording to stop") { !RecordingService.isRecording }
        }
        ShadowAudioRecord.clearSource()
    }

    /** What the record button, the pill and the recording's notification send to the recording service. */
    private fun send(action: String) {
        val recorder = service
            ?: buildService(RecordingService::class.java, Intent(app, RecordingService::class.java)).create().get().also { service = it }
        recorder.onStartCommand(RecordingService.intent(app, action, from = "test"), 0, ++commands)
    }

    /** A call is recorded from both sides; its captions stay closed. */
    private fun recordCall() {
        app.graph.helper.attach(CallHelper(), source = "adb")
        app.getSystemService(AudioManager::class.java).mode = AudioManager.MODE_IN_COMMUNICATION
        send(RecordingService.ACTION_TOGGLE)
        pumpUntil("the call to be recorded") { RecordingService.isRecording }
    }

    /** A silent microphone that is allowed and gives its sound in real time. */
    private fun allowMicrophone() {
        shadowOf(app).grantPermissions(Manifest.permission.RECORD_AUDIO)
        ShadowAudioRecord.setSource(
            object : ShadowAudioRecord.AudioRecordSource {
                override fun readInShortArray(audioData: ShortArray, offsetInShorts: Int, sizeInShorts: Int, isBlocking: Boolean): Int {
                    audioData.fill(0, offsetInShorts, offsetInShorts + sizeInShorts)
                    Thread.sleep(sizeInShorts * 1000L / Pcm.CAPTURE_RATE)
                    return sizeInShorts
                }
            }
        )
    }

    /** Shows [content]; from now on a wait runs its effects too. */
    private fun showScreen(content: @Composable () -> Unit) {
        pumpStep = { compose.waitForIdle() }
        show(content)
    }

    private fun showStartScreen(microphone: Microphone, onRecord: () -> Unit) = showScreen {
        CompositionLocalProvider(LocalActivityResultRegistryOwner provides microphone) {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                V2AssistStart(
                    onBack = {},
                    onRecord = onRecord,
                    // Off the screen's own test clock, which runs ahead while a button turns its wheel.
                    start = { endOther -> withContext(Dispatchers.Default) { AssistQuickStart.start(app, endOther) } },
                    cardAllowed = { true },
                    showCard = {},
                    onAllowCard = {}
                )
            }
        }
    }

    private fun shown(words: Int) = compose.onAllNodesWithText(app.getString(words)).fetchSemanticsNodes().isNotEmpty()

    private fun press(words: Int) = compose.onNodeWithText(app.getString(words)).performClick()

    /** What the server was asked for that opens the recording's session or uses captions. */
    private fun askedForCaptions() = server.requests.map { it.url.encodedPath }.filter { it == "/api/sessions" || it == "/api/stt/token" }

    /** The start reached the server on the recording's own session, after the captions had opened it. */
    private fun assertStartedOnTheRecording() {
        pumpUntil("Call Assistant to start") { AssistHub.active.value != null }
        val start = server.requestsTo("POST", "/api/assist/sessions").single()
        assertTrue(start.bodyText(), start.bodyText().contains("\"recording_session_id\":\"${ServerFixtures.SESSION_ID}\""))
        val asked = server.requests.map { it.url.encodedPath }
        assertTrue("$asked", asked.indexOf("/api/sessions") in 0 until asked.indexOf("/api/assist/sessions"))
        assertFalse("no caption panel opens", RecordingService.pillState.value.captions)
        assertTrue("the setting stays as it was", runBlocking { app.graph.settings.current() }.captionsEnabled)
    }

    @Test
    fun `the notification's button starts on a call whose captions nobody opened`() {
        // Captions may queue on the server: the start waits for the recording's session, never for them.
        val token = server.hold()
        server.on("POST", "/api/stt/token") {
            token.await()
            FakeServer.json(200, noStream)
        }
        recordCall()
        assertEquals("a recording alone asks for no captions", emptyList<String>(), askedForCaptions())

        send(RecordingService.ACTION_ASSIST)
        assertStartedOnTheRecording()
        token.open()
    }

    @Test
    fun `Record now on the start screen leads to Start now, and that starts`() {
        allowMicrophone()
        showStartScreen(Microphone(allowed = true)) { send(RecordingService.ACTION_TOGGLE) }
        press(R.string.v2_assist_start_record)
        pumpUntil("Start now") { shown(R.string.v2_assist_start_now) }
        assertEquals("a recording alone asks for no captions", emptyList<String>(), askedForCaptions())

        press(R.string.v2_assist_start_now)
        assertStartedOnTheRecording()
        pumpUntil("the screen to show the session") { shown(R.string.v2_assist_start_end) }
    }

    @Test
    fun `the start screen starts on a call recorded before it was opened`() {
        recordCall()
        showStartScreen(Microphone(allowed = true)) { error("a recording runs already") }
        press(R.string.v2_assist_start_now)
        assertStartedOnTheRecording()
    }

    @Test
    fun `Get help on this call is offered as soon as a call is recorded, and asks the server for nothing by itself`() {
        var offered = false
        showScreen { offered = helpOnCallOffered() }
        compose.waitForIdle()
        assertFalse("nothing is recorded", offered)
        recordCall()
        pumpUntil("Get help on this call") { offered }
        assertEquals("offered, not started: no captions, no minutes", emptyList<String>(), askedForCaptions())
        assertTrue(server.requestsTo("POST", "/api/assist/sessions").isEmpty())
    }

    @Test
    fun `a start that can't open the recording's session says why, and leaves no captions running`() {
        server.on("POST", "/api/sessions", FakeServer.json(503, """{"message":"down"}"""))
        recordCall()
        send(RecordingService.ACTION_ASSIST)
        pumpUntil("the reason") { ShadowToast.getTextOfLatestToast() == app.getString(R.string.v2_assist_server) }
        assertTrue("no session is asked for", server.requestsTo("POST", "/api/assist/sessions").isEmpty())
        pumpUntil("the captions to stop") { CaptureLog.lines(app).any { it.contains("captions stopped") } }
        assertNull("no Starting is left where captions show", RecordingService.captionFeed.value.notice)
        assertTrue("the recording goes on", RecordingService.isRecording)
    }

    /**
     * A call is being recorded, its person presses Get help in the recording's notification, and signs out in the very moment in
     * which that start asks the server for [path]; the answer comes once they have left. The recording service and the sign-out are
     * the app's own.
     */
    private fun signsOutWhileItAsksFor(path: String, answer: () -> MockResponse) {
        val vm = MainViewModel(app).clearedAfterTest()
        val gate = server.hold()
        server.on("POST", "/api/devices/sign-out", FakeServer.empty(204))
        server.on("POST", path) { answer().also { gate.await(60) } }
        recordCall()
        send(RecordingService.ACTION_ASSIST)
        pumpUntil("the start to ask for $path") { server.requestsTo("POST", path).isNotEmpty() }

        val out = vm.unpair()
        pumpUntil("signed out") { out.isCompleted }
        assertTrue("the recording goes on without its person", RecordingService.isRecording)
        gate.open()
        pumpUntil("the start to be over") { CaptureLog.lines(app).any { "notification start" in it } }
        pumpUntil("the captions it had turned on to stop") { CaptureLog.lines(app).any { "captions stopped" in it } }
        pumpUntil("its server to have heard all of it") { !AssistHub.needsItsKey }
        assertTrue("the recording goes on after the start was undone", RecordingService.isRecording)
        assertNull("nothing of it is there for whoever is here now", AssistHub.active.value)
    }

    @Test
    fun `signed out while the server starts Call Assistant, and the recording of the call goes on`() {
        signsOutWhileItAsksFor("/api/assist/sessions") { started() }

        val ends = server.requestsTo("POST", "/api/assist/sessions/a1/end").map { it.headers["Authorization"] }
        assertEquals("its session ends with its person's key", listOf("Bearer 7|eld_testtoken"), ends)
    }

    @Test
    fun `signed out while its captions open the recording on the server, and the recording of the call goes on`() {
        signsOutWhileItAsksFor("/api/sessions") { FakeServer.json(201, opened) }

        assertEquals("nothing more is asked for", 0, server.requestsTo("POST", "/api/assist/sessions").size)
    }

    @Test
    fun `captions that could not reach the server earlier are tried again for a start`() {
        server.on("POST", "/api/sessions", FakeServer.json(503, """{"message":"down"}"""))
        recordCall()
        send(RecordingService.ACTION_CAPTIONS)
        pumpUntil("the captions to say they are missing") { RecordingService.captionFeed.value.notice != null }
        send(RecordingService.ACTION_CAPTIONS)
        pumpUntil("the captions to be closed") { !RecordingService.pillState.value.captions }

        server.on("POST", "/api/sessions", FakeServer.json(201, opened))
        send(RecordingService.ACTION_ASSIST)
        assertStartedOnTheRecording()
        assertEquals(2, server.requestsTo("POST", "/api/sessions").size)
    }

    @Test
    fun `Record now asks for the microphone, and says where to allow it when it was refused`() {
        shadowOf(app).denyPermissions(Manifest.permission.RECORD_AUDIO)
        val microphone = Microphone(allowed = false)
        var records = 0
        showStartScreen(microphone) { records++ }
        press(R.string.v2_assist_start_record)
        pumpUntil("why nothing records") { shown(R.string.v2_setup_why_microphone) }
        assertEquals(listOf(Manifest.permission.RECORD_AUDIO), microphone.asked)
        assertEquals("nothing to record with", 0, records)

        press(R.string.ca_setup_mic_settings)
        pumpUntil("this app's page in the phone's settings") {
            shadowOf(app).nextStartedActivity?.action == Settings.ACTION_APPLICATION_DETAILS_SETTINGS
        }

        microphone.allowed = true
        press(R.string.v2_assist_start_record)
        pumpUntil("the recording to be asked for") { records == 1 }
        pumpUntil("the reason to go") { !shown(R.string.v2_setup_why_microphone) }
    }
}
