package com.echoledger.mobile.ui.v2

import android.app.Application
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assert
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.assertTextEquals
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.createComposeRule
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.text.TextLayoutResult
import androidx.compose.ui.text.style.ResolvedTextDirection
import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.dp
import com.echoledger.mobile.ui.v2.assist.AssistCard
import com.echoledger.mobile.ui.v2.assist.AssistFixtures
import com.echoledger.mobile.ui.v2.assist.AssistMessage
import com.echoledger.mobile.ui.v2.assist.CONSENT_TAG
import com.echoledger.mobile.ui.v2.assist.CardState
import com.echoledger.mobile.ui.v2.assist.EndStatus
import com.echoledger.mobile.ui.v2.assist.FirstWords
import com.echoledger.mobile.ui.v2.assist.FixtureAssistAdapter
import com.echoledger.mobile.ui.v2.assist.HintLevel
import com.echoledger.mobile.ui.v2.assist.LiveMode
import com.echoledger.mobile.ui.v2.assist.MeetingType
import com.echoledger.mobile.ui.v2.assist.ModeReason
import com.echoledger.mobile.ui.v2.assist.STYLE_TAG
import com.echoledger.mobile.ui.v2.assist.SendKind
import com.echoledger.mobile.ui.v2.assist.SuggestionKind
import com.echoledger.mobile.ui.v2.assist.TEXT_TAG
import com.echoledger.mobile.ui.v2.assist.THINKING_TAG
import com.echoledger.mobile.ui.v2.assist.TITLE_TAG
import com.echoledger.mobile.ui.v2.assist.ThinkingInfo
import com.echoledger.mobile.ui.v2.assist.ThinkingLevel
import com.echoledger.mobile.ui.v2.assist.V2AssistCard
import com.echoledger.mobile.ui.v2.assist.V2AssistHost
import com.echoledger.mobile.ui.v2.live.LiveEntry
import com.echoledger.mobile.ui.v2.live.V2LiveTab
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import com.github.takahirom.roborazzi.captureRoboImage
import java.io.File
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/** The Live tab and the Live Assist card on a fixture stream: what they show, send and report, and how they look. */
@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w411dp-h891dp-420dpi", application = Application::class)
class LiveAssistUiTest {
    @get:Rule
    val compose = createComposeRule()

    private val outDir =
        File(File(System.getProperty("screenshots.dir") ?: "build/screenshots").parentFile!!.parentFile, "v2/gate3/phone/live")

    private fun show(language: EchoLanguage = EchoLanguage.English, content: @Composable () -> Unit) =
        compose.setContent { EchoV2Theme(darkTheme = false, language = language, content = content) }

    @Test
    fun liveAssistIsOnTheLiveTabOnlyWithItsFlag() {
        var on by mutableStateOf(false)
        val opened = mutableListOf<LiveEntry>()
        show { V2LiveTab(liveAssist = on, liveTranslate = true, onOpen = { opened += it }) }
        compose.onNodeWithText("Start Call Assistant").assertDoesNotExist()
        compose.onNodeWithText("Voice note").performClick()
        on = true
        compose.onNodeWithText("Start Call Assistant").performClick()
        assertEquals(listOf(LiveEntry.VoiceNote, LiveEntry.LiveAssist), opened)
    }

    /** While a call is recorded the same button is help on that call, as the hub and the notification say it. */
    @Test
    fun inACallTheButtonIsGetHelpOnThisCall() {
        com.echoledger.mobile.assist.AssistHub.reset()
        try {
            val opened = mutableListOf<LiveEntry>()
            show { V2LiveTab(liveAssist = true, liveTranslate = true, onOpen = { opened += it }) }
            compose.onNodeWithText("Start Call Assistant").assertExists()
            com.echoledger.mobile.assist.AssistHub.recordingSession("rec-1")
            compose.waitForIdle()
            compose.onNodeWithText("Start Call Assistant").assertDoesNotExist()
            compose.onNodeWithText("Get help on this call").performClick()
            assertEquals(listOf(LiveEntry.LiveAssist), opened)
        } finally {
            com.echoledger.mobile.assist.AssistHub.reset()
        }
    }

    /** One condition for "Get help on this call", the start screen's: a call recorded and no assistant on it yet. */
    @Test
    fun getHelpOnThisCallIsOfferedOnlyWhereTheStartScreenStartsOnTheCall() {
        assertEquals(false, com.echoledger.mobile.ui.v2.assistant.helpsOnCall(onCall = false, active = null))
        assertEquals(true, com.echoledger.mobile.ui.v2.assistant.helpsOnCall(onCall = true, active = null))
        // An assistant on the call already: the start screen shows it, so the button is not "Get help on this call".
        assertEquals(false, com.echoledger.mobile.ui.v2.assistant.helpsOnCall(onCall = true, active = Any()))
    }

    @Test
    fun theFixtureStreamFillsTheCardAndTheButtonsAsk() {
        val adapter = FixtureAssistAdapter(meetingType = MeetingType.ExistingClient, stepMs = 10)
        show { V2AssistHost(adapter, startExpanded = true) }
        compose.mainClock.advanceTimeBy(500)
        compose.waitForIdle()
        compose.onNodeWithText("Delivery to the Hyderabad godown by Thursday", substring = true).assertExists()
        // One rewrite at a time: the fixture never answers, so each waits out the card's 1.5 s.
        val rewrite = { words: String ->
            compose.onNodeWithText(words).performClick()
            compose.waitUntil(5_000) { runCatching { compose.onNodeWithText("Regenerate").assertIsEnabled() }.isSuccess }
        }
        compose.onNodeWithText("Help me now").performClick()
        rewrite("Shorter")
        rewrite("Detailed")
        // Professional, Humanize and Explain in Urdu wait behind More rewrites.
        compose.onNodeWithText("Professional").assertDoesNotExist()
        compose.onNodeWithText("More rewrites").performClick()
        rewrite("Professional")
        rewrite("Humanize")
        rewrite("Explain in Urdu")
        compose.onNodeWithText("Fewer rewrites").performClick()
        compose.onNodeWithText("Humanize").assertDoesNotExist()
        assertEquals(
            listOf(SendKind.HelpNow, SendKind.Shorter, SendKind.Detailed, SendKind.Formal, SendKind.Humanize, SendKind.Translate),
            adapter.sent
        )
        // "shown" once, when the first text was drawn.
        assertEquals(listOf("s-1"), adapter.shown.map { it.first })
        assertTrue(adapter.shown.single().second >= 0)
    }

    @Test
    fun theDotLightsWhenASuggestionIsReadyAndOpensTheCard() {
        var expanded by mutableStateOf(false)
        val state = AssistCard.reduce(AssistFixtures.clientCall)
        show { V2AssistCard(state, expanded, { expanded = it }, {}, {}) }
        compose.onNodeWithContentDescription("A suggestion is ready. Tap to see it.").performClick()
        compose.onNodeWithText("Help me now").assertExists()
    }

    @Test
    fun anInterviewHasNoWarningAndAClientCallTheConsentLine() {
        var state by mutableStateOf(CardState(sessionId = "a", meetingType = MeetingType.Interview))
        show { V2AssistCard(state, true, {}, {}, {}) }
        // No interview warning (D9), and no consent line on an interview either.
        compose.onAllNodesWithText("Some interviews don't allow AI help", substring = true).assertCountEquals(0)
        compose.onNodeWithTag(CONSENT_TAG).assertDoesNotExist()
        state = CardState(sessionId = "b", meetingType = MeetingType.ExistingClient)
        compose.onNodeWithTag(CONSENT_TAG).assertExists()
        compose.onNodeWithText("OK").performClick()
        compose.onNodeWithTag(CONSENT_TAG).assertDoesNotExist()
    }

    /** A finished answer from a relay of 1.9.0-s, which tells [waits]; [extra] after it. */
    private fun withControls(waits: FirstWords = FirstWords(420, 1_600, 12_400, measured = true), vararg extra: AssistMessage) =
        AssistCard.reduce(
            listOf(
                AssistMessage.Ready(
                    "01JS",
                    LiveMode.Balanced,
                    listOf(LiveMode.Balanced),
                    resumed = false,
                    meetingType = null,
                    thinking = ThinkingInfo(ThinkingLevel.Less, "claude-haiku-5-5", waits)
                ),
                AssistMessage.SuggestionStart("s-1", null, SuggestionKind.Answer, false, null, LiveMode.Balanced, false),
                AssistMessage.Token("s-1", "Yes, 4,200 holds for sixty cartons."),
                AssistMessage.SuggestionEnd("s-1", EndStatus.Done)
            ) + extra
        )

    @Test
    fun theThinkingRowShowsEachLevelsWaitFromTheRelayAndPicksOne() {
        val adapter = FixtureAssistAdapter(meetingType = null, stepMs = 10)
        show { V2AssistHost(adapter, startExpanded = true) }
        compose.mainClock.advanceTimeBy(500)
        compose.waitForIdle()
        // TalkBack hears the group's name once, on the choice itself.
        compose.onNode(hasContentDescription("Thinking") and hasAnyAncestor(hasTestTag(THINKING_TAG)), useUnmergedTree = true)
            .assertExists()
        // Each level's name over its wait, from the relay.
        compose.onNodeWithText("Less").assertIsSelected().assert(hasText("~0.4 s"))
        compose.onNodeWithText("Medium").assert(hasText("~1.6 s"))
        // The relay's median past 10 s is "~10+ s".
        compose.onNodeWithText("More").assert(hasText("~10+ s")).performClick()
        assertEquals(listOf<Any>(ThinkingLevel.More), adapter.chosen)
    }

    @Test
    fun aChosenLevelShowsAtOnceAndEachTouchTargetIsAtLeast48dp() {
        var state by mutableStateOf(withControls())
        show { V2AssistCard(state, true, {}, {}, {}) }
        state = AssistCard.reduce(state, AssistMessage.Choice(HintLevel.Outline, ThinkingLevel.Medium))
        compose.onNodeWithText("Medium").assertIsSelected()
        val min = 48 * compose.onRoot().fetchSemanticsNode().layoutInfo.density.density - 0.5f
        for (words in listOf("Less", "Medium", "More", "Regenerate", "Shorter", "Detailed", "More rewrites")) {
            val size = compose.onNodeWithText(words).fetchSemanticsNode().size
            assertTrue("$words is ${size.height} px high", size.height >= min)
        }
        val style = compose.onNodeWithTag(STYLE_TAG).fetchSemanticsNode().size
        assertTrue("the style button is ${style.height} px high", style.height >= min && style.width >= min)
    }

    @Test
    fun theRewritesWaitWhileAnAnswerIsWritten() {
        val writing = AssistCard.reduce(
            listOf(
                AssistMessage.SuggestionStart("s-2", null, SuggestionKind.Answer, false, null, LiveMode.Balanced, false),
                AssistMessage.Token("s-2", "Yes, 4,200 holds")
            ),
            withControls()
        )
        var state by mutableStateOf(writing)
        val sent = mutableListOf<SendKind>()
        show { V2AssistCard(state, true, {}, { sent += it }, {}) }
        for (words in listOf("Regenerate", "Shorter", "Detailed")) compose.onNodeWithText(words).assertIsNotEnabled()
        compose.onNodeWithText("Help me now").assertIsEnabled()
        compose.onNodeWithText("More rewrites").performClick()
        for (words in listOf("Professional", "Humanize", "Explain in Urdu")) compose.onNodeWithText(words).assertIsNotEnabled()
        state = AssistCard.reduce(state, AssistMessage.SuggestionEnd("s-2", EndStatus.Done))
        compose.onNodeWithText("Humanize").assertIsEnabled().performClick()
        assertEquals(listOf(SendKind.Humanize), sent)
    }

    @Test
    fun theStyleButtonTurnsToTheNextStyle() {
        var state by mutableStateOf(withControls(extra = arrayOf(AssistMessage.Choice(HintLevel.Full, ThinkingLevel.Less))))
        val picked = mutableListOf<HintLevel>()
        show { V2AssistCard(state, true, {}, {}, {}, onHint = { picked += it }) }
        compose.onNodeWithTag(STYLE_TAG).assertTextEquals("Full answer")
        compose.onNodeWithContentDescription("Hints: Full answer. Change to Humanize answers").performClick()
        state = AssistCard.reduce(state, AssistMessage.Choice(HintLevel.Natural, ThinkingLevel.Less))
        compose.onNodeWithTag(STYLE_TAG).assertTextEquals("Humanize answers").performClick()
        assertEquals(listOf(HintLevel.Natural, HintLevel.Keywords), picked)
    }

    @Test
    fun aRewriteTapWaitsForTheRelaySoADoubleTapSendsOne() {
        compose.mainClock.autoAdvance = false
        var state by mutableStateOf(withControls())
        val sent = mutableListOf<SendKind>()
        show { V2AssistCard(state, true, {}, { sent += it }, {}) }
        compose.mainClock.advanceTimeByFrame()
        compose.onNodeWithText("Regenerate").performClick()
        compose.onNodeWithText("Shorter").performClick()
        compose.mainClock.advanceTimeByFrame()
        assertEquals("one tap reached the relay", listOf(SendKind.Regenerate), sent)
        compose.onNodeWithText("Detailed").assertIsNotEnabled()
        compose.onNodeWithText("Help me now").assertIsEnabled()
        // No answer within 1.5 s: the rewrites open again.
        compose.mainClock.advanceTimeBy(1_600)
        compose.onNodeWithText("Detailed").assertIsEnabled().performClick()
        compose.waitForIdle()
        compose.mainClock.advanceTimeByFrame()
        compose.onNodeWithText("Shorter").assertIsNotEnabled()
        // The relay's answer (here rate_limited) opens them at once.
        state = AssistCard.reduce(state, AssistMessage.Error("rate_limited", "One change at a time.", true, null, false))
        compose.waitForIdle()
        compose.mainClock.advanceTimeByFrame()
        compose.onNodeWithText("Shorter").assertIsEnabled()
        assertEquals(listOf(SendKind.Regenerate, SendKind.Detailed), sent)
    }

    @Test
    fun moreRewritesSaysWhetherItIsOpenToTalkBack() {
        show { V2AssistCard(withControls(), true, {}, {}, {}) }
        compose.onNodeWithText("More rewrites")
            .assert(SemanticsMatcher.expectValue(SemanticsProperties.StateDescription, "Collapsed"))
            .assert(SemanticsMatcher.keyIsDefined(SemanticsActions.Expand))
            .performClick()
        compose.onNodeWithText("Fewer rewrites")
            .assert(SemanticsMatcher.expectValue(SemanticsProperties.StateDescription, "Expanded"))
            .assert(SemanticsMatcher.keyIsDefined(SemanticsActions.Collapse))
    }

    @Test
    fun onACardOf384dpTheTitleKeepsItsWordsBesideTheLongestStyle() {
        var lang by mutableStateOf(EchoLanguage.English)
        val state = withControls(extra = arrayOf(AssistMessage.Choice(HintLevel.Natural, ThinkingLevel.Less)))
        compose.setContent {
            EchoV2Theme(darkTheme = true, language = lang) {
                androidx.compose.foundation.layout.Box(Modifier.width(384.dp).testTag("card-384")) { V2AssistCard(state, true, {}, {}, {}) }
            }
        }
        for (language in EchoLanguage.entries) {
            lang = language
            compose.waitForIdle()
            val results = mutableListOf<TextLayoutResult>()
            compose.onNodeWithTag(TITLE_TAG).fetchSemanticsNode().config[SemanticsActions.GetTextLayoutResult].action?.invoke(results)
            val title = results.single()
            assertTrue("$language: the title is cut", !title.hasVisualOverflow)
            assertEquals(language.name, 1, title.lineCount)
            // The longest style stays whole too.
            compose.onNodeWithTag(STYLE_TAG).assertTextEquals(
                if (language ==
                    EchoLanguage.Urdu
                ) {
                    "قدرتی انداز کے جواب"
                } else {
                    "Humanize answers"
                }
            )
            // The picture: the card at its widest, More rewrites open.
            compose.onNodeWithText(if (language == EchoLanguage.Urdu) "مزید انداز" else "More rewrites").performClick()
            compose.waitForIdle()
            compose.onNodeWithTag("card-384").captureRoboImage(
                File(outDir, "assist-384-more-${if (language == EchoLanguage.Urdu) "ur" else "en"}.png")
            )
            compose.onNodeWithText(if (language == EchoLanguage.Urdu) "کم انداز" else "Fewer rewrites").performClick()
        }
    }

    @Test
    fun anOlderRelayHasNoThinkingDetailedOrHumanize() {
        val older = AssistCard.reduce(
            listOf(
                AssistMessage.Ready("01JS", LiveMode.Balanced, listOf(LiveMode.Balanced), resumed = false, meetingType = null),
                AssistMessage.Choice(HintLevel.Natural, ThinkingLevel.More),
                AssistMessage.SuggestionStart("s-1", null, SuggestionKind.Answer, false, null, LiveMode.Balanced, false),
                AssistMessage.Token("s-1", "Yes."),
                AssistMessage.SuggestionEnd("s-1", EndStatus.Done)
            )
        )
        show { V2AssistCard(older, true, {}, {}, {}) }
        compose.onNodeWithTag(THINKING_TAG).assertDoesNotExist()
        compose.onNode(hasContentDescription("Thinking"), useUnmergedTree = true).assertDoesNotExist()
        for (words in listOf("Detailed", "Humanize", "More rewrites")) compose.onNodeWithText(words).assertDoesNotExist()
        for (words in listOf("Regenerate", "Shorter", "Professional", "Explain in Urdu")) compose.onNodeWithText(words).assertIsEnabled()
        // It gets the full style for the natural one, and the card says so.
        compose.onNodeWithTag(STYLE_TAG).assertTextEquals("Full answer")
    }

    @Test
    fun theAnswerControlsInUrdu() {
        show(EchoLanguage.Urdu) { V2AssistCard(withControls(), true, {}, {}, {}) }
        compose.onNode(hasContentDescription("سوچ") and hasAnyAncestor(hasTestTag(THINKING_TAG)), useUnmergedTree = true).assertExists()
        compose.onNodeWithText("کم").assertIsSelected().assert(hasText("تقریباً 0.4 سیکنڈ"))
        compose.onNodeWithText("مزید").assert(hasText("تقریباً \u206610+\u2069 سیکنڈ"))
        // Drawn, the plus is to the right of the 10, and the words go right to left around it.
        val wait = "تقریباً \u206610+\u2069 سیکنڈ"
        val results = mutableListOf<TextLayoutResult>()
        compose.onNode(hasText(wait), useUnmergedTree = true).fetchSemanticsNode().config[SemanticsActions.GetTextLayoutResult]
            .action?.invoke(results)
        val layout = results.single()
        val one = layout.getBoundingBox(wait.indexOf('1'))
        val zero = layout.getBoundingBox(wait.indexOf('0'))
        val plus = layout.getBoundingBox(wait.indexOf('+'))
        assertTrue("1 ${one.left}, 0 ${zero.left}, + ${plus.left}", one.left < zero.left && zero.left < plus.left)
        assertTrue("about is at the right", layout.getBoundingBox(0).left > plus.left)
        assertTrue("seconds is at the left", layout.getBoundingBox(wait.length - 1).left < one.left)
        compose.onNodeWithText("تفصیلی").assertExists()
        compose.onNodeWithText("مزید انداز").performClick()
        for (words in listOf("پیشہ ورانہ", "قدرتی انداز", "اردو میں سمجھائیں")) compose.onNodeWithText(words).assertExists()
    }

    @Test
    fun errorsAndModeChangesAreInPlainWords() {
        var state by mutableStateOf(
            AssistCard.reduce(listOf(AssistMessage.Error("budget_exhausted", "budget_exhausted", true, null, false)))
        )
        show { V2AssistCard(state, true, {}, {}, {}) }
        compose.onNodeWithText("Try again in a moment.").assertExists()
        compose.onNodeWithText("budget_exhausted").assertDoesNotExist()
        state = AssistCard.reduce(state, AssistMessage.ModeChanged(LiveMode.Fast, ModeReason.Budget))
        compose.onNodeWithText("Switched to Fast to stay within your Call Assistant hours.").assertExists()
    }

    @Test
    fun atLargeTextNothingIsCutAndTheTextScrollsPastSixLines() {
        val long = "Yes, 4,200 holds for sixty cartons if payment stays at 45 days and the order is confirmed by Friday.\n" +
            "- Delivery to the Hyderabad godown by Thursday, unloading by their own labour\n" +
            "- Their PO number on every invoice, and the Sukkur order on the same terms\n" +
            "- Rate held until the end of the month, then reviewed with the new freight charges"
        val state = AssistCard.reduce(
            listOf(
                AssistMessage.Ready("01JS", LiveMode.Balanced, listOf(LiveMode.Balanced), resumed = false, meetingType = null),
                AssistMessage.SuggestionStart("s-1", null, SuggestionKind.Answer, false, null, LiveMode.Balanced, false),
                AssistMessage.Token("s-1", long),
                AssistMessage.SuggestionEnd("s-1", EndStatus.Done)
            )
        )
        var scale by mutableStateOf(1f)
        show {
            val d = LocalDensity.current
            CompositionLocalProvider(LocalDensity provides Density(d.density, scale)) { V2AssistCard(state, true, {}, {}, {}) }
        }
        val scrolls = { compose.onNodeWithTag(TEXT_TAG).fetchSemanticsNode().config.contains(SemanticsActions.ScrollBy) }
        // Normal text: three lines, no scrolling.
        assertTrue(!scrolls())
        compose.onNodeWithText("Rate held", substring = true).assertDoesNotExist()
        // 200 %: every bullet is there, the area is at most six lines high and scrolls to the last one.
        scale = 2f
        compose.waitForIdle()
        assertTrue(scrolls())
        val node = compose.onNodeWithTag(TEXT_TAG).fetchSemanticsNode()
        val sixLines = EchoTokens.Type.bodyMobile.lineHeight.value * 6 * 2f * node.layoutInfo.density.density
        assertTrue("${node.size.height} > $sixLines", node.size.height <= sixLines + 1)
        compose.onNodeWithText("Rate held", substring = true).performScrollTo().assertIsDisplayed()
    }

    @Test
    fun theConsentSentenceReadsLeftToRightOnAnUrduScreen() {
        show(EchoLanguage.Urdu) { V2AssistCard(AssistCard.reduce(AssistFixtures.clientCall), true, {}, {}, {}) }
        val node = compose.onNodeWithTag(CONSENT_TAG).fetchSemanticsNode()
        val results = mutableListOf<TextLayoutResult>()
        node.config[SemanticsActions.GetTextLayoutResult].action?.invoke(results)
        val layout = results.single()
        val text = layout.layoutInput.text.text
        assertTrue(text, text.endsWith("Is that okay with you?"))
        assertEquals(ResolvedTextDirection.Ltr, layout.getParagraphDirection(0))
        // Every line starts at the left, and the "?" is the last thing on the last line, at its right.
        val last = layout.lineCount - 1
        for (line in 0..last) assertTrue("line $line starts at ${layout.getLineLeft(line)}", layout.getLineLeft(line) < 1f)
        val mark = layout.getBoundingBox(text.lastIndex)
        assertEquals(last, layout.getLineForOffset(text.lastIndex))
        assertTrue("? at ${mark.right}, line ends at ${layout.getLineRight(last)}", mark.right >= layout.getLineRight(last) - 1f)
    }

    @Composable
    private fun Backdrop(content: @Composable () -> Unit) = Column(
        Modifier.fillMaxWidth().background(EchoV2.colors.bgCanvas).padding(EchoTokens.Space.s16).testTag("shot"),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s16)
    ) { content() }

    @Test
    fun answerControlScreenshots() {
        var dark by mutableStateOf(false)
        var language by mutableStateOf(EchoLanguage.English)
        val writing = AssistCard.reduce(
            listOf(
                AssistMessage.SuggestionStart("s-2", null, SuggestionKind.Detailed, false, "s-1", LiveMode.Balanced, false),
                AssistMessage.Token("s-2", "Yes, 4,200 holds for sixty cartons if payment stays at 45 days.")
            ),
            AssistCard.reduce(AssistFixtures.clientCall)
        )
        compose.setContent {
            EchoV2Theme(darkTheme = dark, language = language) {
                Backdrop {
                    V2AssistCard(AssistCard.reduce(AssistFixtures.clientCall).copy(meetingType = null), true, {}, {}, {})
                    V2AssistCard(writing.copy(meetingType = null), true, {}, {}, {})
                }
            }
        }
        for (d in listOf(false, true)) {
            for (l in EchoLanguage.entries) {
                dark = d
                language = l
                compose.waitForIdle()
                // The first card with its More rewrites open.
                val more = if (l == EchoLanguage.Urdu) "مزید انداز" else "More rewrites"
                compose.onAllNodesWithText(more)[0].performClick()
                compose.waitForIdle()
                val file = "assist-controls-${if (d) "dark" else "light"}-${if (l == EchoLanguage.Urdu) "ur" else "en"}.png"
                compose.onNodeWithTag("shot").captureRoboImage(File(outDir, file))
                val fewer = if (l == EchoLanguage.Urdu) "کم انداز" else "Fewer rewrites"
                compose.onNodeWithText(fewer).performClick()
            }
        }
    }

    @Test
    fun screenshots() {
        var language by mutableStateOf(EchoLanguage.English)
        var which by mutableStateOf("assist")
        compose.setContent {
            EchoV2Theme(darkTheme = false, language = language) {
                val ready = AssistCard.reduce(AssistFixtures.clientCall)
                Backdrop {
                    when (which) {
                        "assist" -> {
                            V2AssistCard(ready, false, {}, {}, {})
                            V2AssistCard(ready.copy(sessionId = "x", meetingType = MeetingType.Boss), true, {}, {}, {})
                        }

                        "assist-states" -> {
                            V2AssistCard(ready.copy(meetingType = MeetingType.Interview), true, {}, {}, {})
                            V2AssistCard(
                                AssistCard.reduce(
                                    listOf(
                                        AssistMessage.ModeChanged(LiveMode.Fast, ModeReason.Budget),
                                        AssistMessage.Error("provider_timeout", "x", true, null, false)
                                    )
                                ),
                                true,
                                {},
                                {},
                                {}
                            )
                        }

                        else -> V2LiveTab(liveAssist = true, liveTranslate = true, onOpen = {})
                    }
                }
            }
        }
        for (name in listOf("assist", "assist-states", "live-tab")) {
            for (l in EchoLanguage.entries) {
                which = name
                language = l
                compose.waitForIdle()
                val file = "$name-${if (l == EchoLanguage.Urdu) "ur" else "en"}.png"
                if (name ==
                    "live-tab"
                ) {
                    compose.onRoot().captureRoboImage(File(outDir, file))
                } else {
                    compose.onNodeWithTag("shot").captureRoboImage(File(outDir, file))
                }
            }
        }
    }
}
