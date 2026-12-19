package com.echoledger.mobile.ui

import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsOff
import androidx.compose.ui.test.assertIsOn
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import com.echoledger.mobile.core.LiveWindow
import com.echoledger.mobile.core.SettingsIndex
import com.echoledger.mobile.core.ShareGuard
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.currentSettings
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Test
import org.robolectric.annotation.Config

/**
 * Settings → Privacy & data (the owner's decisions, 2.0.5, 2.1's MOM-02 and 2026-12-19's docs/PLAN_CALL_ASSISTANT.md
 * CA-A4; words from docs/v2/copy/call-choice.md): Block screenshots of EchoLedger (off by default) and the note that each
 * live-words window starts Private in a call, with its own switch in its header. No switch for the windows here, and no
 * During screen sharing.
 */
class ScreenShareSettingTest : ScreenTest() {
    private val block = "Block screenshots of EchoLedger"
    private val title = "Screen shares and recordings"

    private fun openPrivacy() {
        runBlocking { app.pairLocally(server) }
        show { SettingsScreen(vm, onSetup = {}) }
        compose.onNodeWithText("Privacy & data").performScrollTo().performClick()
        compose.onNodeWithText(title).assertExists()
    }

    @Test
    @Config(sdk = [35])
    fun `Block screenshots with the deck's line, the note on Private windows, and no During screen sharing`() {
        openPrivacy()
        compose.onNodeWithContentDescription(block).performScrollTo().assertIsOff()
        compose.onNodeWithText(
            "Off: you can take screenshots of the app, except screens that show keys or recovery codes. On: " +
                "EchoLedger's own screens can't be captured and are hidden in Recents.",
            useUnmergedTree = true
        ).assertExists()
        compose.onNodeWithText(
            "In a call, the captions, Live Assist and Live Translate start Private: hidden in screen shares and " +
                "recordings, and screenshots keep working. Each window has its own switch to make it Visible until " +
                "it closes or the call ends. The recording pill and the after-call card always show.",
            useUnmergedTree = true
        ).assertExists()
        listOf("During screen sharing", "Private (black box)", "On this Android version", "Hide EchoLedger's live words").forEach {
            compose.onAllNodesWithText(it, substring = true, useUnmergedTree = true).assertCountEquals(0)
        }
    }

    @Test
    fun `on Android 14 the note says Private windows block screenshots`() {
        openPrivacy()
        compose.onNodeWithText(
            "In a call, the captions, Live Assist and Live Translate start Private: hidden in screen shares and " +
                "recordings, and screenshots are blocked while they are open. Each window has its own switch to make " +
                "it Visible until it closes or the call ends. The recording pill and the after-call card always " +
                "show.",
            useUnmergedTree = true
        ).assertExists()
    }

    /** The old switch's one-time line is gone with the switch (CA-A4): every window starts Private in each call. */
    @Test
    fun `the line about 2_1 turning the old switch off is no longer shown`() {
        vm.updateSettings { it.copy(liveWordsTurnedOff = true) }
        pumpUntil("stored") { vm.settings.value.liveWordsTurnedOff }
        openPrivacy()
        compose.onAllNodesWithText("This update turned this setting off", substring = true, useUnmergedTree = true).assertCountEquals(0)
    }

    @Test
    @Config(sdk = [35])
    fun `Block screenshots is saved and never changes the windows`() {
        openPrivacy()
        compose.onNodeWithContentDescription(block).performScrollTo().performClick()
        pumpUntil("Block screenshots saved") { runBlocking { app.currentSettings().blockScreens } }
        compose.onNodeWithContentDescription(block).assertIsOn()
        assertEquals(LiveWindow.ALL, ShareGuard.captureHidden.value)
    }

    @Test
    fun `search finds it by the words people use`() {
        listOf("floating windows", "black box", "screen share", "live words").forEach { words ->
            assertEquals(words, "privacy.share", SettingsIndex.search(words).first().item.id)
        }
        assertEquals("privacy.block", SettingsIndex.search("block screenshots").first().item.id)
    }
}
