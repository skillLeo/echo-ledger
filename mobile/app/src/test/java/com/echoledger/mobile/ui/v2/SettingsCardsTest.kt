package com.echoledger.mobile.ui.v2

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.test.SemanticsNodeInteraction
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isHeading
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.text.TextLayoutResult
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.font.FontWeight
import com.echoledger.mobile.R
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.dictation.DictationHistory
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.GROUP_CARD_TAG
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.settings.CaptionsPage
import com.echoledger.mobile.ui.v2.settings.GamesPage
import com.echoledger.mobile.ui.v2.settings.SettingsGoal
import com.echoledger.mobile.ui.v2.settings.SettingsGroupPage
import com.echoledger.mobile.ui.v2.settings.SettingsTree
import com.echoledger.mobile.ui.v2.settings.V2SettingsRoot
import com.echoledger.mobile.ui.v2.settings.VoicePage
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.ProfileState
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.Shadows.shadowOf

/**
 * v2.1 UX-16 (One UI's settings): each group's title is text only (14 sp medium, the secondary colour), a heading that
 * is never tapped, with no icon or line under it; its rows sit in one rounded group; no two rows share an icon (the mic
 * is Microphone & audio's alone); and a row's value is the real setting, never an instruction ("Tap to start").
 */
class SettingsCardsTest : ScreenTest() {
    private fun hub(settings: AppSettings = AppSettings()) = show {
        EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
            V2SettingsRoot(settings, ProfileState.Loading, false, {}, {}, { _, _ -> }, {}, {})
        }
    }

    private fun list() = compose.onNode(androidx.compose.ui.test.hasScrollToIndexAction())

    @Test
    fun eachGroupsTitleIsTextOnlyAHeadingAndItsRowsSitInOneRoundedGroup() {
        // UX-11, two levels: the root's goals are rows of one rounded group.
        hub()
        val res = V2Testing.resources(EchoLanguage.English)
        for ((goal, _) in SettingsTree.goals) {
            val title = res.getString(goal.title)
            list().performScrollToNode(hasText(title, substring = true))
            compose.onNode(hasText(title, substring = true) and hasClickAction() and hasAnyAncestor(hasTestTag(GROUP_CARD_TAG)))
                .assertExists()
        }
    }

    @Test
    fun onAGroupsPageEachPagesTitleIsAHeadingNeverTappedAndItsRowsSitInRoundedGroups() {
        // UX-11: on a goal's page each page's title is a heading (16 sp, semibold) over its own headings (14 sp, medium),
        // text only and never tapped, and its rows sit in rounded groups.
        val res = V2Testing.resources(EchoLanguage.English)
        val s = AppSettings()
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                CompositionLocalProvider(
                    LocalEchoToasts provides rememberEchoToastState()
                ) {
                    SettingsGroupPage(SettingsGoal.Live, listOf("captions", "games"), null, {}) { id ->
                        if (id == "captions") {
                            CaptionsPage(s, {}, null, {})
                        } else {
                            GamesPage(s, {}, null, {})
                        }
                    }
                }
            }
        }
        fun styleOf(node: SemanticsNodeInteraction): TextStyle {
            val layouts = mutableListOf<TextLayoutResult>()
            node.fetchSemanticsNode().config[SemanticsActions.GetTextLayoutResult].action?.invoke(layouts)
            return layouts.single().layoutInput.style
        }
        val section = compose.onNode(hasText(res.getString(R.string.v2_set_page_games)) and isHeading())
        section.performScrollTo()
        assertTrue(!hasClickAction().matches(section.fetchSemanticsNode()))
        assertEquals(16f, styleOf(section).fontSize.value, 0.01f)
        assertEquals(FontWeight(600), styleOf(section).fontWeight)
        val own = compose.onNode(hasText(res.getString(R.string.v2_gm_privacy)) and isHeading())
        own.performScrollTo()
        assertTrue(!hasClickAction().matches(own.fetchSemanticsNode()))
        assertEquals(14f, styleOf(own).fontSize.value, 0.01f)
        assertEquals(FontWeight(500), styleOf(own).fontWeight)
        val grip = res.getString(R.string.v2_gm_grip)
        compose.onNode(hasText(grip, substring = true) and hasAnyAncestor(hasTestTag(GROUP_CARD_TAG))).performScrollTo().assertIsDisplayed()
    }

    @Test
    fun noTwoRowsOfSettingsShareAnIcon() {
        val icons = SettingsTree.goals.flatMap { (_, pages) -> pages.map { SettingsTree.pageIcons.getValue(it) } } +
            EchoIcons.SignOut + com.echoledger.mobile.ui.v2.settings.UsageMeterIcon
        val shared = icons.groupBy { it.name }.filterValues { it.size > 1 }.keys
        assertTrue("shared icons: $shared", shared.isEmpty())
        // The root's rows (UX-11): each goal its own icon, and Sign out's.
        val root = SettingsTree.goals.map { it.first.icon } + EchoIcons.SignOut
        assertEquals(root.size, root.map { it.name }.toSet().size)
        // The mic is Microphone & audio's alone.
        assertEquals(EchoIcons.Mic.name, SettingsTree.pageIcons.getValue("mic").name)
        assertEquals(SettingsGoal.entries.size, SettingsTree.goals.size)
    }

    /** In two levels (UX-11) the value lives on the voice page, as a row of its own: the real setting, never an instruction. */
    private fun voicePage() = show {
        EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
            CompositionLocalProvider(
                LocalEchoToasts provides rememberEchoToastState()
            ) {
                VoicePage(AppSettings(), {}, DictationHistory.of(app), null, {})
            }
        }
    }

    @Test
    fun theVoiceRowShowsWhetherTheVoiceKeyboardIsOnNeverAnInstruction() {
        voicePage()
        val row = compose.onNode(hasText("Voice keyboard", substring = true) and hasText("Keyboard off", substring = true))
        // "Tap to start" is one of the page's dictation modes, never the keyboard row's value.
        assertTrue(!hasText("Tap to start", substring = true).matches(row.fetchSemanticsNode()))
    }

    @Test
    fun withTheVoiceKeyboardTurnedOnTheRowSaysSo() {
        val keyboard = android.view.inputmethod.InputMethodInfo(
            app.packageName,
            com.echoledger.mobile.dictation.VoiceKeyboardService::class.java.name,
            app.getString(R.string.app_name),
            null
        )
        val keyboards = app.getSystemService(android.view.inputmethod.InputMethodManager::class.java)
        shadowOf(keyboards).setEnabledInputMethodInfoList(listOf(keyboard))
        voicePage()
        compose.onNode(hasText("Voice keyboard", substring = true) and hasText("Keyboard on", substring = true)).assertExists()
    }
}
