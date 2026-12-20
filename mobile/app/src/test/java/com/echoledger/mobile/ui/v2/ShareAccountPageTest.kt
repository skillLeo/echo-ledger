package com.echoledger.mobile.ui.v2

import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assert
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertIsOff
import androidx.compose.ui.test.assertIsOn
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.isToggleable
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import com.echoledger.mobile.R
import com.echoledger.mobile.core.LiveWindow
import com.echoledger.mobile.core.ShareGuard
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.ShareCaptureLine
import com.echoledger.mobile.ui.v2.settings.PrivacyPage
import com.echoledger.mobile.ui.v2.settings.shareRowTag
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import java.util.concurrent.atomic.AtomicInteger
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Test
import org.robolectric.Shadows.shadowOf

/**
 * V23-12 on the phone: Privacy & data's account switch "During calls, keep EchoLedger windows private" (only with the
 * account's value, `ca_privacy_v2`), the windows' rows with their state now, "Applies from your next call." in a call, and
 * a window's line with the account's reason (Change opens Privacy & data) or its failed flag (Try again).
 */
class ShareAccountPageTest : ScreenTest() {
    @After fun forget() = ShareGuard.resetForTest()

    private fun page(onPrivateCalls: ((Boolean) -> Unit)? = null) = show {
        val settings by vm.settings.collectAsState()
        EchoV2Theme {
            if (onPrivateCalls == null) {
                PrivacyPage(settings, vm::updateSettings, null, {}, {})
            } else {
                PrivacyPage(settings, vm::updateSettings, null, {}, {}, onPrivateCalls = onPrivateCalls)
            }
        }
    }

    private fun words(id: Int) = app.getString(id)

    private fun row(window: LiveWindow) = isToggleable() and hasAnyAncestor(hasTestTag(shareRowTag(window)))

    @Test
    fun `without the account's value the page keeps its note and has no account switch`() {
        page()
        compose.onNodeWithText(words(R.string.share_settings_note_old)).assertExists()
        compose.onNodeWithText(words(R.string.share_account_switch)).assertDoesNotExist()
    }

    @Test
    fun `the account's switch says what it does, and turning it off says what that means`() {
        vm.updateSettings { it.copy(accountPrivateCalls = true, privateCallsMigrated = true) }
        pumpUntil("stored") { vm.settings.value.accountPrivateCalls == true }
        val sent = mutableListOf<Boolean>()
        page { v ->
            sent += v
            vm.updateSettings { com.echoledger.mobile.core.PrivateCalls.chosen(it, v) }
        }
        compose.onNodeWithText(words(R.string.share_account_line)).assertExists()
        compose.onNodeWithText(words(R.string.share_settings_note_old)).assertDoesNotExist()
        compose.onNodeWithText(words(R.string.share_switch_decides)).assertExists()
        compose.onNodeWithText(words(R.string.share_next_call)).assertDoesNotExist()
        compose.onNodeWithText(words(R.string.share_account_switch)).performClick()
        pumpUntil("turned off") { vm.settings.value.accountPrivateCalls == false }
        assertEquals(listOf(false), sent)
        assertEquals("waiting to be sent", false, vm.settings.value.privateCallsPending)
        compose.onNodeWithText(words(R.string.share_account_off)).assertExists()
    }

    @Test
    fun `the rows show each window's state now, its reason, and a switch only while it is open`() {
        vm.updateSettings { it.copy(accountPrivateCalls = true, privateCallsMigrated = true) }
        pumpUntil("stored") { vm.settings.value.accountPrivateCalls == true }
        ShareGuard.setAccountDefault(private = true, kept = true)
        ShareGuard.opened(LiveWindow.CAPTIONS)
        page()
        compose.onNodeWithText(words(R.string.share_next_call)).assertExists()
        val set = words(R.string.share_private) + " · " + words(R.string.share_set_for_account)
        compose.onNodeWithText(set).assertExists()
        compose.onAllNodesWithText(set + " · " + words(R.string.share_row_closed)).assertCountEquals(2)
        compose.onNode(row(LiveWindow.ASSIST)).assertIsNotEnabled()
        compose.onNode(row(LiveWindow.CAPTIONS)).assertIsOn().performClick()
        compose.waitForIdle()
        assertEquals(false, ShareGuard.hides(LiveWindow.CAPTIONS))
        compose.onNode(row(LiveWindow.CAPTIONS)).assertIsOff()
        compose.onNodeWithText(words(R.string.share_visible)).assertExists()
    }

    @Test
    fun `the one-time notice goes when put away`() {
        vm.updateSettings { it.copy(accountPrivateCalls = true, privateCallsMigrated = true, privateCallsNotice = true) }
        pumpUntil("stored") { vm.settings.value.privateCallsNotice }
        page()
        compose.onNodeWithText(words(R.string.share_now_on)).assertExists()
        compose.onNode(SemanticsMatcher.expectValue(SemanticsProperties.ContentDescription, listOf(words(R.string.v2_close))))
            .performClick()
        pumpUntil("put away") { !vm.settings.value.privateCallsNotice }
        compose.onNodeWithText(words(R.string.share_now_on)).assertDoesNotExist()
    }

    @Test
    fun `a window the account made Private says so, and Change opens Privacy and data`() {
        ShareGuard.setAccountDefault(private = true, kept = true)
        show { EchoV2Theme { ShareCaptureLine(hidden = true, window = LiveWindow.CAPTIONS) } }
        compose.onNodeWithText(words(R.string.share_set_for_account), substring = true).assertExists()
        compose.onNodeWithText(words(R.string.share_change)).performClick()
        val opened = shadowOf(app).nextStartedActivity
        assertEquals(
            com.echoledger.mobile.MainActivity.OPEN_SETTINGS_PREFIX + "privacy",
            opened.getStringExtra(com.echoledger.mobile.MainActivity.EXTRA_OPEN)
        )
    }

    @Test
    fun `a window the person made Private, or one without a window, has no reason`() {
        ShareGuard.setAccountDefault(private = true, kept = true)
        ShareGuard.toggleCapture(LiveWindow.CAPTIONS)
        ShareGuard.toggleCapture(LiveWindow.CAPTIONS)
        show { EchoV2Theme { ShareCaptureLine(hidden = true, window = LiveWindow.CAPTIONS) } }
        compose.onNodeWithText(words(R.string.share_private_line)).assertExists()
        compose.onNodeWithText(words(R.string.share_set_for_account), substring = true).assertDoesNotExist()
    }

    @Test
    fun `a window whose flag did not hold says so, and Try again asks the windows again`() {
        val tries = AtomicInteger()
        val stop = ShareGuard.onRetry { tries.incrementAndGet() }
        ShareGuard.setFailed(LiveWindow.ASSIST, true)
        show { EchoV2Theme { ShareCaptureLine(hidden = true, window = LiveWindow.ASSIST) } }
        compose.onNodeWithText(words(R.string.share_failed_line), substring = true).assertExists()
        compose.onNodeWithText(words(R.string.share_try_again)).assert(SemanticsMatcher.keyIsDefined(SemanticsProperties.Role))
            .performClick()
        assertEquals(1, tries.get())
        stop()
    }
}
