package com.echoledger.mobile.ui

import androidx.compose.runtime.collectAsState
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertIsOn
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import com.echoledger.mobile.data.CaptionStyle
import com.echoledger.mobile.data.MarkerDto
import com.echoledger.mobile.notify.Notifications
import com.echoledger.mobile.recording.LiveRecording
import com.echoledger.mobile.recording.MicTestResult
import com.echoledger.mobile.recording.RecordingService
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import kotlinx.coroutines.runBlocking
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.Shadows.shadowOf

/** Capture and control screens on the phone (B1-B5): the live recording card, the settings page and the notification. */
class CaptureUiTest : ScreenTest() {
    private fun settings() = runBlocking { app.graph.settings.current() }

    /** The Record screen's stage (timer, Pause, Stop, Discard) with the live card under it. */
    @androidx.compose.runtime.Composable
    private fun LiveControls(live: LiveRecording) {
        androidx.compose.foundation.layout.Column {
            RecordStage(live)
            LiveRecordingCard(live, settings())
        }
    }

    @After
    fun resetLive() {
        RecordingService.live.value = LiveRecording()
    }

    // ---- live recording card --------------------------------------------------------------------------------------

    @Test
    fun `nothing shows while not recording`() {
        show { LiveRecordingCard(LiveRecording(), settings()) }
        compose.onNodeWithText("Mark").assertDoesNotExist()
    }

    @Test
    fun `Pause and Mark go to the recording service`() {
        show { LiveControls(LiveRecording(active = true, elapsedMs = 65_000)) }
        compose.onNodeWithText("1:05").assertExists()

        compose.onNodeWithText("Pause").performClick()
        assertEquals(RecordingService.ACTION_PAUSE, shadowOf(app).nextStartedService.action)
        compose.onNodeWithText("Mark").performClick()
        assertEquals(RecordingService.ACTION_MARK, shadowOf(app).nextStartedService.action)
    }

    @Test
    fun `a paused recording offers Resume and says paused time is not recorded`() {
        show { LiveControls(LiveRecording(active = true, paused = true)) }
        compose.onNodeWithText("Paused").assertExists()
        compose.onNodeWithText("Paused time is not recorded or sent for captions.").assertExists()
        compose.onNodeWithText("Resume").performClick()
        assertEquals(RecordingService.ACTION_RESUME, shadowOf(app).nextStartedService.action)
    }

    @Test
    fun `the latest bookmark can be tagged, untagged and undone`() {
        runBlocking { app.graph.settings.update { it.copy(markerTags = listOf("Scope", "Risk")) } }
        val live = LiveRecording(active = true, markers = 2, lastMarker = MarkerDto(65_000, "Risk", null))
        show { LiveRecordingCard(live, settings()) }
        compose.onNodeWithText("2 bookmarks").assertExists()
        compose.onNodeWithText("Last bookmark at 1:05 · Risk").assertExists()

        compose.onNodeWithText("Scope").performClick()
        val tagged = shadowOf(app).nextStartedService
        assertEquals(RecordingService.ACTION_TAG_LAST, tagged.action)
        assertEquals("Scope", tagged.getStringExtra(RecordingService.EXTRA_TAG))
        compose.onNodeWithText("Risk").performClick()
        assertEquals("", shadowOf(app).nextStartedService.getStringExtra(RecordingService.EXTRA_TAG))
        compose.onNodeWithText("Undo").performClick()
        assertEquals(RecordingService.ACTION_UNDO_MARK, shadowOf(app).nextStartedService.action)
    }

    @Test
    fun `the silent other side is called out with the meters`() {
        show { LiveRecordingCard(LiveRecording(active = true, twoSided = true, clientLevel = 0f, farSideSilentSeconds = 30), settings()) }
        compose.onNodeWithContentDescription("Warning: not hearing the other side for 30 seconds").assertExists()
        compose.onNodeWithContentDescription("Client level 0 percent").assertExists()
    }

    // ---- settings page --------------------------------------------------------------------------------------------

    @Test
    fun `Settings opens the calls group and back returns`() {
        show { SettingsScreen(vm, onSetup = {}) }
        compose.onNodeWithText("Calls & meetings").performClick()
        compose.onNodeWithText("Auto-record apps").assertExists()
        compose.onNodeWithContentDescription("Back").performClick()
        compose.onNodeWithText("Auto-record apps").assertDoesNotExist()
    }

    @Test
    fun `switching an app off is saved and explained`() {
        runBlocking { app.graph.settings.update { it.copy(autoRecordArmed = true) } }
        pumpUntil("settings to load") { vm.settings.value.autoRecordArmed }
        show {
            AutoRecordSection(vm, vm.settings.collectAsState().value)
        }
        compose.onNodeWithContentDescription("Auto-record WhatsApp").assertIsOn().performClick()
        pumpUntil("the switch to be saved") { settings().autoRecordApps["whatsapp"] == false }
        assertTrue(settings().autoRecordApps.getValue("whatsapp").not())
    }

    /**
     * P-054: with Auto-record off, every app's switch still read On under "these apps are recorded only when you start a
     * recording". While it's off the apps' switches are dimmed and can't be changed (as on the desktop); the choices stay.
     */
    @Test
    fun `while Auto-record is off the apps' switches are dimmed, and come back when it's on`() {
        runBlocking { app.graph.settings.update { it.copy(autoRecordArmed = false) } }
        pumpUntil("settings to load") { !vm.settings.value.autoRecordArmed }
        show {
            AutoRecordSection(vm, vm.settings.collectAsState().value)
        }
        compose.onNodeWithText("Auto-record is off: these apps are recorded only when you start a recording.").assertExists()
        compose.onNodeWithContentDescription("Auto-record WhatsApp").assertIsNotEnabled()
        compose.onNodeWithContentDescription("Auto-record Zoom").assertIsNotEnabled()

        runBlocking { app.graph.settings.update { it.copy(autoRecordArmed = true) } }
        pumpUntil("Auto-record on") { vm.settings.value.autoRecordArmed }
        compose.onNodeWithContentDescription("Auto-record WhatsApp").assertIsEnabled().assertIsOn()
    }

    @Test
    fun `caption style choices are saved`() {
        show { CaptionStyleSection(vm, vm.settings.collectAsState().value) }
        compose.onNodeWithText("Large").performClick()
        pumpUntil("the size to be saved") { settings().captionStyle.size == "large" }
        compose.onNodeWithText("Top").performClick()
        pumpUntil("the position to be saved") { settings().captionStyle.position == "top" }
        assertEquals(CaptionStyle(size = "large", position = "top"), settings().captionStyle)
    }

    @Test
    fun `the microphone page lists the permissions and the silence warning`() {
        show { CaptureHealthSection(vm, settings(), helperConnected = false, recording = true, onSetup = {}) }
        compose.onNodeWithText("Call capture helper").assertExists()
        compose.onNodeWithText("Finish the current recording to run a test.").assertExists()
        compose.onNodeWithText("Warn me when the other side is silent").assertExists()
        compose.onNodeWithText("Automatic").performClick()
        compose.waitForIdle()
        assertEquals(null, settings().inputDevice)
    }

    @Test
    fun `the test verdict is plain`() {
        assertTrue(micTestVerdict(MicTestResult(0.2f, true, ShortArray(0))).startsWith("Your microphone is working"))
        assertTrue(micTestVerdict(MicTestResult(0f, false, ShortArray(0))).startsWith("We did not hear your microphone"))
    }

    // ---- notification -----------------------------------------------------------------------------------------------

    @Test
    fun `the recording notification mirrors the pill, with Undo while a discard can still be taken back`() {
        val running = Notifications.recording(app, "Recording call", "Both sides recorded", startedAtMs = 1_000L, call = true)
        // A call is deleted only in the app, after a question: no delete one tap from Stop here; a recording by hand keeps
        // Discard.
        assertEquals(listOf("Pause", "Stop"), running.actions.map { it.title.toString() })
        val byHand = Notifications.recording(app, "Recording", "Microphone")
        assertEquals(listOf("Pause", "Stop", "Discard"), byHand.actions.map { it.title.toString() })
        val byHandDiscarding = Notifications.recording(app, "Recording", "Microphone", discarding = true)
        assertEquals(listOf("Pause", "Stop", "Undo discard"), byHandDiscarding.actions.map { it.title.toString() })
        // Four buttons (Pause, Stop, Captions, Discard) sit in the expanded custom row.
        assertTrue(running.bigContentView != null)
        assertTrue(running.extras.getBoolean(android.app.Notification.EXTRA_SHOW_CHRONOMETER))
        val paused = Notifications.recording(app, "Recording call", "Both sides recorded", paused = true, call = true)
        assertEquals(listOf("Resume", "Stop"), paused.actions.map { it.title.toString() })
        assertEquals("Paused · Recording call", shadowOf(paused).contentTitle.toString())
        // A delete asked for in the app can still be taken back here.
        val discarding = Notifications.recording(app, "Recording call", "Both sides recorded", discarding = true, call = true)
        assertEquals(listOf("Pause", "Stop", "Undo"), discarding.actions.map { it.title.toString() })
    }
}
