package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.layout.width
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.setValue
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assert
import androidx.compose.ui.test.assertContentDescriptionEquals
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertIsOff
import androidx.compose.ui.test.assertIsOn
import androidx.compose.ui.test.assertTextEquals
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isToggleable
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.dp
import com.echoledger.mobile.R
import com.echoledger.mobile.core.LiveWindow
import com.echoledger.mobile.core.ShareGuard
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.ShareCaptureLine
import com.echoledger.mobile.ui.v2.settings.PRIVACY_LEARN_MORE_TAG
import com.echoledger.mobile.ui.v2.settings.PrivacyPage
import com.echoledger.mobile.ui.v2.settings.SHARE_NEXT_CALL_TAG
import com.echoledger.mobile.ui.v2.settings.SHARE_NOT_CHECKED_TAG
import com.echoledger.mobile.ui.v2.settings.shareRowTag
import com.echoledger.mobile.ui.v2.settings.shareValueTag
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import java.util.concurrent.atomic.AtomicInteger
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.Shadows.shadowOf

/**
 * V23-12 on the phone: Privacy & data's account switch "During calls, keep EchoLedger windows private" (only with the
 * account's value, `ca_privacy_v2`) with one short line, the windows' rows with their state now, "Applies from your next
 * call." under the switch in a call, Learn more, and a window's line with the account's reason (Change opens Privacy &
 * data) or its failed flag (Try again).
 */
class ShareAccountPageTest : ScreenTest() {
    @After fun forget() = ShareGuard.resetForTest()

    private fun page(onPrivateCalls: ((Boolean) -> Unit)? = null, onLearnMore: (() -> Unit)? = null) = show {
        val settings by vm.settings.collectAsState()
        EchoV2Theme {
            if (onPrivateCalls == null) {
                PrivacyPage(settings, vm::updateSettings, null, {}, {}, onLearnMore = onLearnMore)
            } else {
                PrivacyPage(settings, vm::updateSettings, null, {}, {}, onPrivateCalls = onPrivateCalls, onLearnMore = onLearnMore)
            }
        }
    }

    private fun words(id: Int) = app.getString(id)

    private fun row(window: LiveWindow) = isToggleable() and hasAnyAncestor(hasTestTag(shareRowTag(window)))

    @Test
    fun `without the account's value the page keeps its note, in short, and has no account switch`() {
        page()
        compose.onNodeWithText(words(R.string.v2_priv_share_note_old)).assertExists()
        compose.onNodeWithText(words(R.string.share_settings_note_old)).assertDoesNotExist()
        compose.onNodeWithText(words(R.string.share_account_switch)).assertDoesNotExist()
    }

    /** Android 15 and later: each window says only "Private · Change"; what isn't checked yet is said here, once. */
    @Test
    @org.robolectric.annotation.Config(sdk = [35])
    fun `from Android 15 Privacy and data says what isn't checked on this phone yet`() {
        vm.updateSettings { it.copy(accountPrivateCalls = true, privateCallsMigrated = true) }
        pumpUntil("stored") { vm.settings.value.accountPrivateCalls == true }
        page()
        compose.onNodeWithTag(SHARE_NOT_CHECKED_TAG).assertExists()
        compose.onNodeWithText(words(R.string.v2_priv_not_checked_line)).assertExists()
        compose.onNodeWithText(words(R.string.v2_priv_decides_line)).assertDoesNotExist()
    }

    @Test
    fun `before Android 15 there is no such line, the switch decides there`() {
        page()
        compose.onNodeWithText(words(R.string.v2_priv_not_checked_line)).assertDoesNotExist()
    }

    @Test
    fun `the account's switch says what it does, and turning it off says what that means`() {
        vm.updateSettings { it.copy(accountPrivateCalls = true, privateCallsMigrated = true) }
        pumpUntil("stored") { vm.settings.value.accountPrivateCalls == true }
        val sent = mutableListOf<Boolean>()
        page(onPrivateCalls = { v ->
            sent += v
            vm.updateSettings { com.echoledger.mobile.core.PrivateCalls.chosen(it, v) }
        })
        compose.onNodeWithText(words(R.string.v2_priv_share_on)).assertExists()
        compose.onNodeWithText(words(R.string.v2_priv_share_note_old)).assertDoesNotExist()
        compose.onNodeWithText(words(R.string.v2_priv_decides_line)).assertExists()
        compose.onNodeWithText(words(R.string.share_next_call)).assertDoesNotExist()
        compose.onNodeWithText(words(R.string.share_account_switch)).performClick()
        pumpUntil("turned off") { vm.settings.value.accountPrivateCalls == false }
        assertEquals(listOf(false), sent)
        assertEquals("waiting to be sent", false, vm.settings.value.privateCallsPending)
        compose.onNodeWithText(words(R.string.v2_priv_share_off)).assertExists()
    }

    @Test
    fun `the rows show each window's state now, its reason, and a switch only while it is open`() {
        vm.updateSettings { it.copy(accountPrivateCalls = true, privateCallsMigrated = true) }
        pumpUntil("stored") { vm.settings.value.accountPrivateCalls == true }
        ShareGuard.setAccountDefault(private = true, kept = true)
        ShareGuard.setCall(true)
        ShareGuard.opened(LiveWindow.CAPTIONS)
        page()
        // Under the switch it is about, in its card.
        val next = compose.onNodeWithTag(
            SHARE_NEXT_CALL_TAG
        ).assertTextEquals(words(R.string.share_next_call)).fetchSemanticsNode().boundsInRoot
        val switch = compose.onNodeWithText(words(R.string.share_account_switch)).fetchSemanticsNode().boundsInRoot
        val rows = compose.onNodeWithTag(shareRowTag(LiveWindow.PILL)).fetchSemanticsNode().boundsInRoot
        assertTrue("$next under $switch, above $rows", next.top >= switch.bottom && next.bottom <= rows.top)
        // The state once: on the switch of the open window, in plain words on the closed ones (no faded switch); under
        // the name only why and whether it is open.
        val set = words(R.string.share_set_for_account)
        compose.onNodeWithText(set).assertExists()
        compose.onAllNodesWithText(set + "\u00A0· " + words(R.string.share_row_closed)).assertCountEquals(2)
        compose.onAllNodesWithText(words(R.string.share_private), substring = true).assertCountEquals(2)
        compose.onAllNodes(row(LiveWindow.ASSIST)).assertCountEquals(0)
        compose.onNodeWithTag(shareValueTag(LiveWindow.ASSIST)).assertTextEquals(words(R.string.share_private))
        val captions = "Hide captions from screen shares"
        compose.onNode(row(LiveWindow.CAPTIONS)).assertContentDescriptionEquals(captions).assertIsOn().performClick()
        compose.waitForIdle()
        assertEquals(false, ShareGuard.hides(LiveWindow.CAPTIONS))
        compose.onNode(row(LiveWindow.CAPTIONS)).assertIsOff()
        compose.onNodeWithText(set).assertDoesNotExist()
    }

    @Test
    fun `with large text each row's switch goes under its words, so no word is broken`() {
        vm.updateSettings { it.copy(accountPrivateCalls = true, privateCallsMigrated = true) }
        pumpUntil("stored") { vm.settings.value.accountPrivateCalls == true }
        show {
            val settings by vm.settings.collectAsState()
            val density = LocalDensity.current
            CompositionLocalProvider(LocalDensity provides Density(density.density, 2f)) {
                EchoV2Theme { PrivacyPage(settings, vm::updateSettings, null, {}, {}) }
            }
        }
        for ((window, title) in listOf(LiveWindow.PILL to R.string.share_row_pill, LiveWindow.ASSIST to R.string.share_row_card)) {
            val words = compose.onNode(hasText(words(title)) and hasAnyAncestor(hasTestTag(shareRowTag(window))), useUnmergedTree = true)
                .fetchSemanticsNode().boundsInRoot
            // Not open: its state in plain words, under its name as a switch would be.
            val chip = compose.onNodeWithTag(shareValueTag(window), useUnmergedTree = true).fetchSemanticsNode().boundsInRoot
            assertTrue("$window: its state under its words", chip.top >= words.bottom)
        }
    }

    @Test
    fun `outside a call there is no next-call line, even with the pill of a voice note open`() {
        vm.updateSettings { it.copy(accountPrivateCalls = true, privateCallsMigrated = true) }
        pumpUntil("stored") { vm.settings.value.accountPrivateCalls == true }
        ShareGuard.opened(LiveWindow.PILL)
        page()
        compose.onNodeWithText(words(R.string.share_next_call)).assertDoesNotExist()
        compose.onNode(row(LiveWindow.PILL)).assertIsEnabled()
    }

    @Test
    fun `classic design - the same switch, rows, Android 14 line and notice, opened at the switch`() {
        vm.updateSettings { it.copy(accountPrivateCalls = false, privateCallsMigrated = true, privateCallsNotice = true) }
        pumpUntil("stored") { vm.settings.value.accountPrivateCalls == false }
        show { com.echoledger.mobile.ui.SettingsScreen(vm, onSetup = {}, openPage = com.echoledger.mobile.ui.v2.components.SHARE_SETTING) }
        compose.onNodeWithText(words(R.string.share_account_switch)).assertExists()
        compose.onNodeWithText(words(R.string.share_account_off)).assertExists()
        compose.onNodeWithText(words(R.string.share_now_on)).assertExists()
        compose.onNodeWithText(words(R.string.share_switch_decides)).assertExists()
        listOf(LiveWindow.PILL, LiveWindow.CAPTIONS, LiveWindow.ASSIST).forEach { compose.onNode(row(it)).assertIsNotEnabled() }
        compose.onNode(SemanticsMatcher.expectValue(SemanticsProperties.ContentDescription, listOf(words(R.string.v2_close))))
            .performClick()
        pumpUntil("put away") { !vm.settings.value.privateCallsNotice }
    }

    @Test
    fun `a page or one of its settings opens where it is`() {
        assertEquals("privacy" to "privacy.share", com.echoledger.mobile.core.SettingsIndex.opening("privacy.share"))
        assertEquals("privacy" to null, com.echoledger.mobile.core.SettingsIndex.opening("privacy"))
    }

    /** The switch already says it is on: the one-time notice is Library's, not a banner repeating the row here. */
    @Test
    fun `the one-time notice is not repeated over the switch`() {
        vm.updateSettings { it.copy(accountPrivateCalls = true, privateCallsMigrated = true, privateCallsNotice = true) }
        pumpUntil("stored") { vm.settings.value.privateCallsNotice }
        page()
        compose.onNodeWithText(words(R.string.share_account_switch)).assertExists()
        compose.onNodeWithText(words(R.string.share_now_on)).assertDoesNotExist()
        assertTrue("kept for Library", vm.settings.value.privateCallsNotice)
    }

    @Test
    fun `Learn more is a row under the screen-share settings that opens the guide, and only where there is one`() {
        vm.updateSettings { it.copy(accountPrivateCalls = true, privateCallsMigrated = true) }
        pumpUntil("stored") { vm.settings.value.accountPrivateCalls == true }
        var opened = 0
        page(onLearnMore = { opened++ })
        val row = compose.onNodeWithTag(PRIVACY_LEARN_MORE_TAG)
        row.assert(SemanticsMatcher.keyIsDefined(SemanticsProperties.Role))
        val learn = row.fetchSemanticsNode().boundsInRoot
        val pill = compose.onNodeWithTag(shareRowTag(LiveWindow.ASSIST)).fetchSemanticsNode().boundsInRoot
        assertTrue("$learn under $pill", learn.top >= pill.bottom)
        compose.onNodeWithText(words(R.string.v2_priv_learn_more)).performClick()
        assertEquals(1, opened)
    }

    @Test
    fun `without Help there is no Learn more`() {
        page()
        compose.onNodeWithTag(PRIVACY_LEARN_MORE_TAG).assertDoesNotExist()
    }

    /** On a common phone (411 dp wide), with the real fonts. */
    @Test
    @org.robolectric.annotation.GraphicsMode(org.robolectric.annotation.GraphicsMode.Mode.NATIVE)
    fun `each line on screen shares and Block screenshots is at most two lines`() {
        vm.updateSettings { it.copy(accountPrivateCalls = true, privateCallsMigrated = true) }
        pumpUntil("stored") { vm.settings.value.accountPrivateCalls == true }
        ShareGuard.setCall(true)
        page(onLearnMore = {})
        val lines = listOf(
            R.string.v2_priv_block_line,
            R.string.v2_priv_share_on,
            R.string.share_next_call,
            R.string.v2_priv_decides_line,
            R.string.v2_priv_learn_more_sub
        )
        for (id in lines) {
            val node = compose.onNodeWithText(words(id), useUnmergedTree = true).fetchSemanticsNode()
            val layout = mutableListOf<androidx.compose.ui.text.TextLayoutResult>()
            node.config[androidx.compose.ui.semantics.SemanticsActions.GetTextLayoutResult].action?.invoke(layout)
            assertTrue("${words(id)}: ${layout.first().lineCount} lines", layout.first().lineCount <= 2)
        }
    }

    @Test
    fun `a window the account made Private says so, and Change opens Privacy and data`() {
        ShareGuard.setAccountDefault(private = true, kept = true)
        show { EchoV2Theme { ShareCaptureLine(hidden = true, window = LiveWindow.CAPTIONS) } }
        compose.onNodeWithText(words(R.string.share_private_for_account), substring = true).assertExists()
        compose.onNodeWithText(words(R.string.share_change)).performClick()
        val opened = shadowOf(app).nextStartedActivity
        assertEquals(
            com.echoledger.mobile.MainActivity.OPEN_SETTINGS_PREFIX + "privacy.share",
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
        compose.onNodeWithText(words(R.string.share_private_for_account), substring = true).assertDoesNotExist()
    }

    @Test
    fun `a window whose flag did not hold says so, and Try again asks the windows again`() {
        val tries = AtomicInteger()
        val stop = ShareGuard.onRetry { tries.incrementAndGet() }
        ShareGuard.setFailed(LiveWindow.ASSIST, true)
        show { EchoV2Theme { ShareCaptureLine(hidden = true, window = LiveWindow.ASSIST) } }
        // A sentence: only a space before Try again, never " · ".
        compose.onNodeWithText(words(R.string.share_failed_line) + " ").assertExists()
        val tryAgain = compose.onNodeWithText(words(R.string.share_try_again))
        tryAgain.assert(SemanticsMatcher.keyIsDefined(SemanticsProperties.Role))
        val size = tryAgain.fetchSemanticsNode().size
        val min = with(compose.density) { com.echoledger.mobile.ui.v2.tokens.EchoTokens.Layout.controlTouchMin.roundToPx() }
        assertTrue("a touch target of at least 48 dp: $size", size.height >= min && size.width >= min)
        tryAgain.performClick()
        assertEquals(1, tries.get())
        stop()
    }

    @Test
    fun `a Visible window has no failure line`() {
        ShareGuard.setFailed(LiveWindow.ASSIST, true)
        show { EchoV2Theme { ShareCaptureLine(hidden = false, window = LiveWindow.ASSIST) } }
        compose.onNodeWithText(words(R.string.share_failed_line), substring = true).assertDoesNotExist()
        compose.onNodeWithText(words(R.string.share_visible_line)).assertExists()
    }

    @Test
    fun `Library shows the one-time notice - Settings opens Privacy at its switch, and x puts it away`() {
        var privacy = 0
        var closed = 0
        show {
            EchoV2Theme {
                com.echoledger.mobile.ui.v2.home.V2LibraryTop(
                    emptyList(),
                    true,
                    null,
                    com.echoledger.mobile.ui.v2.home.LibraryTopActions(
                        {},
                        {},
                        {},
                        {},
                        {},
                        {},
                        {},
                        {},
                        onPrivacy = { privacy++ },
                        onClosePrivateCalls = { closed++ }
                    ),
                    privateCallsNotice = true
                )
            }
        }
        compose.onNodeWithText(words(R.string.share_now_on_home)).assertExists()
        compose.onNodeWithText(words(R.string.v2_settings)).performClick()
        compose.onNode(SemanticsMatcher.expectValue(SemanticsProperties.ContentDescription, listOf(words(R.string.v2_close))))
            .performClick()
        assertEquals(1 to 1, privacy to closed)
    }

    @Test
    fun `classic Library shows the one-time notice too - Settings opens Privacy at its switch, and x puts it away`() {
        vm.updateSettings { it.copy(accountPrivateCalls = true, privateCallsMigrated = true, privateCallsNotice = true) }
        pumpUntil("stored") { vm.settings.value.privateCallsNotice }
        var privacy = 0
        show {
            com.echoledger.mobile.ui.LibraryScreen(
                vm,
                readiness = com.echoledger.mobile.testsupport.ReadinessFixtures.READY,
                onReady = {},
                onPrivacy = { privacy++ },
                onOpen = {}
            )
        }
        compose.onNodeWithText(words(R.string.share_now_on_home)).assertExists()
        compose.onNodeWithText(words(R.string.v2_settings)).performClick()
        assertEquals(1, privacy)
        compose.onNode(SemanticsMatcher.expectValue(SemanticsProperties.ContentDescription, listOf("Dismiss"))).performClick()
        pumpUntil("put away for good") { !vm.settings.value.privateCallsNotice }
        pumpUntil("gone") { compose.onAllNodesWithText(words(R.string.share_now_on_home)).fetchSemanticsNodes().isEmpty() }
    }

    @Test
    @org.robolectric.annotation.GraphicsMode(org.robolectric.annotation.GraphicsMode.Mode.NATIVE)
    fun `a line that wraps leaves its action in a column of its own, with no dot trailing the words`() {
        ShareGuard.setAccountDefault(private = true, kept = true)
        var room by androidx.compose.runtime.mutableStateOf(600.dp)
        show {
            EchoV2Theme {
                androidx.compose.foundation.layout.Box(androidx.compose.ui.Modifier.width(room)) {
                    ShareCaptureLine(hidden = true, window = LiveWindow.PILL)
                }
            }
        }
        val set = words(R.string.share_private_for_account)
        fun said() = compose.onNodeWithText(set, substring = true).fetchSemanticsNode()
            .config[SemanticsProperties.Text].joinToString("") { it.text }
        assertTrue("on one line, the dot leads to the action: ${said()}", said().endsWith("$set · "))
        // Real fonts (native graphics), narrow enough to wrap; the action keeps its 48 dp.
        room = 120.dp
        compose.waitForIdle()
        assertTrue("wrapped, the words end with them: ${said()}", said().endsWith(set))
    }
}
