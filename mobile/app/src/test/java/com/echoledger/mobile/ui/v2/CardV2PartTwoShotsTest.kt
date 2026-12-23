package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasStateDescription
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.text.TextLayoutResult
import androidx.compose.ui.unit.dp
import com.echoledger.mobile.R
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.ui.v2.assist.AssistCard
import com.echoledger.mobile.ui.v2.assist.AssistMessage
import com.echoledger.mobile.ui.v2.assist.CARD_V2_CHIPS_TAG
import com.echoledger.mobile.ui.v2.assist.CARD_V2_CONSENT_TAG
import com.echoledger.mobile.ui.v2.assist.CARD_V2_TAG
import com.echoledger.mobile.ui.v2.assist.CardCall
import com.echoledger.mobile.ui.v2.assist.CardState
import com.echoledger.mobile.ui.v2.assist.EndStatus
import com.echoledger.mobile.ui.v2.assist.LiveMode
import com.echoledger.mobile.ui.v2.assist.MeetingType
import com.echoledger.mobile.ui.v2.assist.SuggestionKind
import com.echoledger.mobile.ui.v2.assist.V2AssistCardV2
import com.echoledger.mobile.ui.v2.components.ShareCapture
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.github.takahirom.roborazzi.captureRoboImage
import java.io.File
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.RuntimeEnvironment
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * Card v2's part 2 in pictures (docs/design/screens/phone/v23-10), at the S25's size over a light and a dark app, in
 * English and Urdu: a one-click start's kind of call (Client or boss meeting with its notice, and at 130% text, where
 * the names wrap rather than shorten), Go deeper on Free and on Best with the plan's line (See plans, Keep fast answers),
 * the minutes line in captions only, "Better answer ready" and "New question", and a small phone at large text. The
 * three chips share one row beside Help me now.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w411dp-h891dp-420dpi")
class CardV2PartTwoShotsTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/v23-10")
    private var backdrop by mutableStateOf(Color(0xFFF4F4F2))

    private val ready = AssistMessage.Ready(
        "s1",
        LiveMode.Balanced,
        emptyList(),
        false,
        null,
        rewrites = listOf("shorter", "detailed", "deeper"),
        keyWords = true
    )

    private fun start(id: String, turn: String) = AssistMessage.SuggestionStart(
        id,
        turn,
        SuggestionKind.Answer,
        speculative = false,
        replaces = null,
        mode = LiveMode.Balanced,
        draft = false
    )

    /** Free: the relay takes Shorter and More detail; Go deeper stays, locked, for the plan's line. */
    private val readyOnFree = ready.copy(rewrites = listOf("shorter", "detailed"), upgradeHint = true)

    private fun answered(question: String, answer: String, from: CardState = CardState(), start: AssistMessage.Ready = ready) =
        AssistCard.reduce(
            listOf(
                start,
                AssistMessage.Turn("t1", other = true, text = question, final = true),
                start("g1", "t1"),
                AssistMessage.Token("g1", answer),
                AssistMessage.SuggestionEnd("g1", EndStatus.Done)
            ),
            from
        )

    private fun en(start: AssistMessage.Ready = ready) = answered(
        "Can you hold the rate at 4,200 per carton if we order sixty?",
        "Yes, ⟦4,200⟧ holds for ⟦sixty cartons⟧ if payment stays at 45 days.",
        start = start
    )

    private fun ur(start: AssistMessage.Ready = ready) = answered(
        "کیا آپ ساٹھ کارٹن پر 4,200 کا ریٹ رکھ سکتے ہیں؟",
        "جی، ⟦4,200⟧ کا ریٹ ⟦ساٹھ کارٹن⟧ پر برقرار ہے اگر ادائیگی 45 دن میں ہو۔",
        start = start
    )

    private fun language(urdu: Boolean) = if (urdu) EchoLanguage.Urdu else EchoLanguage.English

    private fun shots(name: String, state: CardState, urdu: Boolean, width: Int = 411, call: CardCall? = null) {
        show {
            Box(Modifier.fillMaxSize().background(backdrop)) {
                Box(Modifier.testTag("shot").widthIn(max = width.dp).fillMaxWidth().padding(12.dp)) {
                    EchoV2Theme(darkTheme = true, language = language(urdu)) {
                        V2AssistCardV2(state, {}, {}, {}, {}, {}, share = ShareCapture(hidden = true) {}, call = { call })
                    }
                }
            }
        }
        val suffix = if (urdu) "ur" else "en"
        for ((app, colour) in listOf("light" to Color(0xFFF4F4F2), "dark" to Color(0xFF141416))) {
            backdrop = colour
            compose.waitForIdle()
            compose.onNodeWithTag("shot").captureRoboImage(File(out, "$name-$suffix-$app.png"))
        }
    }

    private fun chooser() = AssistCard.reduce(
        listOf(ready, AssistMessage.MeetingChosen(MeetingType.ExistingClient)),
        CardState(oneClick = true)
    )

    @Test
    fun typeOfCall() = shots("type-of-call", chooser(), urdu = false)

    @Test
    @Config(qualifiers = "ur-ldrtl-w411dp-h891dp-420dpi")
    fun typeOfCallUrdu() = shots("type-of-call", chooser(), urdu = true)

    /** The S25 at 130% text: D4's names wrap to two lines, never cut. */
    @Test
    fun typeOfCallLargeText() {
        RuntimeEnvironment.setFontScale(1.3f)
        shots("type-of-call-large-text", chooser(), urdu = false)
        compose.onNodeWithText("Client or boss meeting").assertExists()
    }

    @Test
    @Config(qualifiers = "ur-ldrtl-w411dp-h891dp-420dpi")
    fun typeOfCallLargeTextUrdu() {
        RuntimeEnvironment.setFontScale(1.3f)
        shots("type-of-call-large-text", chooser(), urdu = true)
        compose.onNodeWithText("کلائنٹ یا باس سے میٹنگ").assertExists()
    }

    /**
     * V23-21: at 200% text on a small phone, in the card's window (the screen's height less 48 dp above and below, as
     * AssistCardWindow caps it), the call's type and its consent sentence are never cut: the card's body scrolls as one
     * and the consent sentence shows whole. Written to type-of-call-200-<lang>-<theme>.png when recording.
     */
    private fun typeOfCallWholeAt200(urdu: Boolean) {
        RuntimeEnvironment.setFontScale(2f)
        show {
            val high = (LocalConfiguration.current.screenHeightDp - 2 * 48).dp
            Box(Modifier.fillMaxSize().background(backdrop)) {
                Box(Modifier.testTag("shot").widthIn(max = 360.dp).fillMaxWidth().heightIn(max = high).padding(horizontal = 12.dp)) {
                    EchoV2Theme(darkTheme = true, language = language(urdu)) {
                        V2AssistCardV2(chooser(), {}, {}, {}, {}, {}, share = ShareCapture(hidden = true) {})
                    }
                }
            }
        }
        // Whole: each line of the sentence and of its label laid out (a column too short for them squeezes the text,
        // which then cuts its last lines), inside the window and above the chips; the body scrolls to the chips.
        val window = compose.onNodeWithTag("shot").fetchSemanticsNode().boundsInRoot
        val chips = compose.onNodeWithTag(CARD_V2_CHIPS_TAG).fetchSemanticsNode().boundsInRoot
        val labelWords = V2Testing.resources(language(urdu)).getString(R.string.v2_assist_consent_label)
        val label = compose.onNodeWithText(labelWords).fetchSemanticsNode()
        val sentence = compose.onNodeWithTag(CARD_V2_CONSENT_TAG).fetchSemanticsNode()
        for ((name, node) in listOf("the consent sentence" to sentence, "its label" to label)) {
            val laid = mutableListOf<TextLayoutResult>()
            node.config[SemanticsActions.GetTextLayoutResult].action?.invoke(laid)
            val shown = node.boundsInRoot
            val cut = laid.isEmpty() || laid.first().didOverflowHeight || shown.height < 1
            assertFalse("$name is cut: ${laid.firstOrNull()?.size} in $shown", cut)
            assertTrue("$name is in the window: $shown in $window", shown.top >= window.top - 1 && shown.bottom <= window.bottom + 1)
            // The chips under it, when not scrolled out of the window below (then nothing is shown of them).
            assertTrue("$name is above the chips: $shown, chips $chips", chips.height < 1 || shown.bottom <= chips.top + 1)
        }
        val suffix = if (urdu) "ur" else "en"
        for ((app, colour) in listOf("light" to Color(0xFFF4F4F2), "dark" to Color(0xFF141416))) {
            backdrop = colour
            compose.waitForIdle()
            compose.onNodeWithTag("shot").captureRoboImage(File(out, "type-of-call-200-$suffix-$app.png"))
        }
    }

    @Test
    @Config(qualifiers = "w360dp-h740dp-xhdpi")
    fun theTypeOfCallAndItsConsentAreWholeAt200PercentOnASmallPhone() = typeOfCallWholeAt200(urdu = false)

    @Test
    @Config(qualifiers = "ur-ldrtl-w360dp-h740dp-xhdpi")
    fun theTypeOfCallAndItsConsentAreWholeAt200PercentOnASmallPhoneUrdu() = typeOfCallWholeAt200(urdu = true)

    @Test
    fun goDeeperOnBest() =
        shots("go-deeper-best", AssistCard.reduce(en(), AssistMessage.UpgradeHint("tier_locked", "best", null)), urdu = false)

    @Test
    @Config(qualifiers = "ur-ldrtl-w411dp-h891dp-420dpi")
    fun goDeeperOnBestUrdu() =
        shots("go-deeper-best", AssistCard.reduce(ur(), AssistMessage.UpgradeHint("tier_locked", "best", null)), urdu = true)

    private fun minutesUsed(state: CardState) = AssistCard.reduce(
        listOf(
            AssistMessage.Notice("live_minutes_used"),
            AssistMessage.ModeChanged(LiveMode.CaptionsOnly, com.echoledger.mobile.ui.v2.assist.ModeReason.AssistTime)
        ),
        state
    )

    @Test
    fun minutesUsedInCaptionsOnly() = shots("minutes-used", minutesUsed(en()), urdu = false)

    @Test
    @Config(qualifiers = "ur-ldrtl-w411dp-h891dp-420dpi")
    fun minutesUsedInCaptionsOnlyUrdu() = shots("minutes-used", minutesUsed(ur()), urdu = true)

    /** Free: Go deeper carries its lock (and says "Not in your plan"), and its press brought the plan's line. */
    @Test
    fun goDeeperOnFree() {
        shots(
            "go-deeper-free",
            AssistCard.reduce(en(readyOnFree), AssistMessage.UpgradeHint("tier_locked", "standard", null)),
            urdu = false
        )
        compose.onNode(hasText("Go deeper") and hasStateDescription("Not in your plan")).assertExists()
    }

    @Test
    @Config(qualifiers = "ur-ldrtl-w411dp-h891dp-420dpi")
    fun goDeeperOnFreeUrdu() {
        shots("go-deeper-free", AssistCard.reduce(ur(readyOnFree), AssistMessage.UpgradeHint("tier_locked", "standard", null)), urdu = true)
        compose.onNode(hasText("گہرائی میں") and hasStateDescription("آپ کے پلان میں شامل نہیں")).assertExists()
    }

    @Test
    fun betterAnswer() =
        shots("better-answer", AssistCard.reduce(en(), AssistMessage.BetterReady("g2", "g1", "Yes, 4,200 holds for sixty.")), urdu = false)

    @Test
    @Config(qualifiers = "ur-ldrtl-w411dp-h891dp-420dpi")
    fun betterAnswerUrdu() = shots("better-answer", AssistCard.reduce(ur(), AssistMessage.BetterReady("g2", "g1", "جی۔")), urdu = true)

    private fun asked(state: CardState, question: String) = AssistCard.reduce(
        listOf(
            AssistMessage.Turn("t2", other = true, text = question, final = true),
            AssistMessage.NewQuestion("g2", "t2"),
            start("g2", "t2"),
            AssistMessage.Token("g2", "Thursday.")
        ),
        state
    )

    @Test
    fun newQuestion() = shots("new-question", asked(en(), "And when can it reach the Hyderabad godown?"), urdu = false)

    @Test
    @Config(qualifiers = "ur-ldrtl-w411dp-h891dp-420dpi")
    fun newQuestionUrdu() = shots("new-question", asked(ur(), "اور حیدرآباد گودام تک کب پہنچے گا؟"), urdu = true)

    /** A small phone at a large font: the chips wrap, nothing is cut, Help me now keeps its place. */
    @Test
    @Config(qualifiers = "w360dp-h740dp-xhdpi")
    fun smallPhoneLargeText() {
        RuntimeEnvironment.setFontScale(1.3f)
        shots(
            "small-large-text",
            AssistCard.reduce(en(), AssistMessage.UpgradeHint("tier_locked", "standard", null)),
            urdu = false,
            width = 360
        )
    }

    @Test
    @Config(qualifiers = "ur-ldrtl-w360dp-h740dp-xhdpi")
    fun smallPhoneLargeTextUrdu() {
        RuntimeEnvironment.setFontScale(1.3f)
        shots(
            "small-large-text",
            AssistCard.reduce(ur(), AssistMessage.UpgradeHint("tier_locked", "standard", null)),
            urdu = true,
            width = 360
        )
    }

    private fun rowOfChips(urdu: Boolean) {
        show {
            Box(Modifier.widthIn(max = 411.dp).fillMaxWidth().padding(12.dp)) {
                EchoV2Theme(darkTheme = true, language = language(urdu)) { V2AssistCardV2(if (urdu) ur() else en(), {}, {}, {}, {}, {}) }
            }
        }
        val words = if (urdu) {
            listOf(
                "مختصر",
                "مزید تفصیل",
                "گہرائی میں",
                "ابھی مدد کریں"
            )
        } else {
            listOf("Shorter", "More detail", "Go deeper", "Help me now")
        }
        val tops = words.map { compose.onNodeWithText(it).fetchSemanticsNode().boundsInRoot.top }
        assertEquals("one row on the S25: $tops", 1, tops.toSet().size)
        val heights = words.map { compose.onNodeWithText(it).fetchSemanticsNode().boundsInRoot.height }
        assertTrue("48 dp to press: $heights", heights.all { it >= 48 * compose.density.density - 1 })
    }

    /** A small phone at large text: the chips share one row in equal widths, and Help me now takes the width under them. */
    @Test
    @Config(qualifiers = "w360dp-h740dp-xhdpi")
    fun onASmallPhoneAtLargeTextTheChipsShareARowAndHelpMeNowGoesUnder() {
        RuntimeEnvironment.setFontScale(1.3f)
        show {
            Box(Modifier.widthIn(max = 360.dp).fillMaxWidth().padding(12.dp)) {
                EchoV2Theme(darkTheme = true, language = EchoLanguage.English) { V2AssistCardV2(en(), {}, {}, {}, {}, {}) }
            }
        }
        val chips = listOf("Shorter", "More detail", "Go deeper").map { compose.onNodeWithText(it).fetchSemanticsNode().boundsInRoot }
        val help = compose.onNodeWithText("Help me now").fetchSemanticsNode().boundsInRoot
        val row = compose.onNodeWithTag(CARD_V2_CHIPS_TAG).fetchSemanticsNode().boundsInRoot
        assertEquals("one row: $chips", 1, chips.map { it.top }.toSet().size)
        assertEquals("equal widths: $chips", 1, chips.map { Math.round(it.width) }.toSet().size)
        assertTrue("Help me now under them: $help", help.top >= chips.first().bottom)
        assertEquals("the whole width", row.width, help.width, 1f)
    }

    /**
     * At [scale] text on a small phone the chips are stacked over Help me now, and each chip's words keep [inset] from its
     * edges (s8, and s4 more for Nastaliq's strokes in Urdu): the words never touch the border, and no word is broken.
     */
    private fun stackedWordsInside(urdu: Boolean, scale: Float) {
        RuntimeEnvironment.setFontScale(scale)
        show {
            Box(Modifier.widthIn(max = 360.dp).fillMaxWidth().padding(12.dp)) {
                EchoV2Theme(darkTheme = true, language = language(urdu)) { V2AssistCardV2(if (urdu) ur() else en(), {}, {}, {}, {}, {}) }
            }
        }
        val words = if (urdu) {
            listOf(
                "مختصر",
                "مزید تفصیل",
                "گہرائی میں",
                "ابھی مدد کریں"
            )
        } else {
            listOf("Shorter", "More detail", "Go deeper", "Help me now")
        }
        val inset = (if (urdu) 12 else 8) * compose.density.density - 1
        val chips = words.map { compose.onNodeWithText(it).fetchSemanticsNode().boundsInRoot }
        val labels = words.map { compose.onNodeWithText(it, useUnmergedTree = true).fetchSemanticsNode().boundsInRoot }
        assertTrue("Help me now under the chips: $chips", chips.last().top >= chips.dropLast(1).maxOf { it.bottom })
        chips.zip(labels).forEachIndexed { i, (chip, label) ->
            assertTrue(
                "${words[i]}'s words inside its chip: $label in $chip",
                label.left >= chip.left + inset && label.right <= chip.right - inset
            )
            // s8 above and below the words, on one line or two.
            val above = 8 * compose.density.density - 1
            assertTrue(
                "${words[i]}'s words s8 inside its chip's top and bottom: $label in $chip",
                label.top >= chip.top + above && label.bottom <= chip.bottom - above
            )
        }
        // In English and Urdu alike: a chip's words would take two lines in a third of the row, so one chip a line.
        assertEquals("one chip a line: $chips", 3, chips.dropLast(1).map { it.top }.toSet().size)
        // The card's name whole (a second line rather than "Call Assist…").
        val title = V2Testing.resources(language(urdu)).getString(com.echoledger.mobile.R.string.v2_assist_title)
        val heading = mutableListOf<androidx.compose.ui.text.TextLayoutResult>()
        compose.onNodeWithText(title, useUnmergedTree = true).fetchSemanticsNode()
            .config[androidx.compose.ui.semantics.SemanticsActions.GetTextLayoutResult].action?.invoke(heading)
        assertTrue("$title whole", !heading.first().hasVisualOverflow)
        // No word broken: each line ends where a word does.
        words.forEach { w ->
            val node = compose.onNodeWithText(w, useUnmergedTree = true).fetchSemanticsNode()
            val layouts = mutableListOf<androidx.compose.ui.text.TextLayoutResult>()
            node.config[androidx.compose.ui.semantics.SemanticsActions.GetTextLayoutResult].action?.invoke(layouts)
            val layout = layouts.first()
            val text = layout.layoutInput.text.text
            for (line in 0 until layout.lineCount - 1) {
                val end = layout.getLineEnd(line, visibleEnd = true)
                assertTrue(
                    "$w broken after \"${text.take(end)}\"",
                    end >= text.length || !text[end].isLetter() || !text[end - 1].isLetter()
                )
            }
        }
    }

    @Test
    @Config(qualifiers = "w360dp-h740dp-xhdpi")
    fun atTwiceTheTextSizeTheStackedChipsKeepTheirWordsInside() = stackedWordsInside(urdu = false, scale = 2f)

    @Test
    @Config(qualifiers = "ur-ldrtl-w360dp-h740dp-xhdpi")
    fun inUrduAtLargeTextTheChipsAreStackedWithTheirWordsInside() = stackedWordsInside(urdu = true, scale = 1.5f)

    @Test
    @Config(qualifiers = "ur-ldrtl-w360dp-h740dp-xhdpi")
    fun inUrduAtTwiceTheTextSizeTheChipsAreStackedWithTheirWordsInside() = stackedWordsInside(urdu = true, scale = 2f)

    /** Urdu at large text: the header's switch is its icon alone, inside the card under its top edge, beside the name. */
    @Test
    @Config(qualifiers = "ur-ldrtl-w360dp-h740dp-xhdpi")
    fun inUrduAtLargeTextTheSwitchIsItsIconAloneInsideTheCard() {
        RuntimeEnvironment.setFontScale(1.5f)
        show {
            Box(Modifier.widthIn(max = 360.dp).fillMaxWidth().padding(12.dp)) {
                EchoV2Theme(darkTheme = true, language = EchoLanguage.Urdu) {
                    V2AssistCardV2(ur(), {}, {}, {}, {}, {}, share = ShareCapture(hidden = true) {})
                }
            }
        }
        compose.onNodeWithText("نجی", useUnmergedTree = true).assertDoesNotExist()
        val card = compose.onNodeWithTag(CARD_V2_TAG).fetchSemanticsNode().boundsInRoot
        val switch = compose.onNode(hasStateDescription("نجی")).fetchSemanticsNode().boundsInRoot
        assertTrue("under the card's top edge: $switch in $card", switch.top >= card.top)
    }

    /**
     * At 200 % on a small phone, English and Urdu: the chips stacked, the switch its icon alone in Urdu, and the plan's
     * line with both its buttons whole on the card and on the screen (the answer scrolls in what is left).
     */
    @Test
    @Config(qualifiers = "w360dp-h740dp-xhdpi")
    fun smallPhoneLargestText() {
        RuntimeEnvironment.setFontScale(2f)
        shots(
            "small-largest-text",
            AssistCard.reduce(en(readyOnFree), AssistMessage.UpgradeHint("tier_locked", "standard", null)),
            urdu = false,
            width = 360
        )
        planButtonsWhole(urdu = false)
    }

    @Test
    @Config(qualifiers = "ur-ldrtl-w360dp-h740dp-xhdpi")
    fun smallPhoneLargestTextUrdu() {
        RuntimeEnvironment.setFontScale(2f)
        shots(
            "small-largest-text",
            AssistCard.reduce(ur(readyOnFree), AssistMessage.UpgradeHint("tier_locked", "standard", null)),
            urdu = true,
            width = 360
        )
        planButtonsWhole(urdu = true)
    }

    /**
     * See plans and Keep fast answers: each inside the card, the card inside the screen, and neither's words cut; where
     * even the least room for the answer leaves too little for them (Urdu), the card's body scrolls to them. The answer
     * keeps room for a few lines.
     */
    private fun planButtonsWhole(urdu: Boolean) {
        val res = V2Testing.resources(language(urdu))
        val card = compose.onNodeWithTag(CARD_V2_TAG).fetchSemanticsNode().boundsInRoot
        val screen = compose.onRoot().fetchSemanticsNode().boundsInRoot
        assertTrue("the card on the screen: $card in $screen", card.top >= screen.top && card.bottom <= screen.bottom)
        val answer = compose.onNodeWithTag(com.echoledger.mobile.ui.v2.assist.CARD_V2_ANSWER_TAG).fetchSemanticsNode().boundsInRoot
        assertTrue("room for the answer: $answer", answer.height >= 120 * compose.density.density)
        for (id in listOf(com.echoledger.mobile.R.string.cv2_see_plans, com.echoledger.mobile.R.string.cv2_keep_fast)) {
            val words = res.getString(id)
            compose.onNode(hasText(words) and hasClickAction()).performScrollTo()
            val button = compose.onNode(hasText(words) and hasClickAction()).fetchSemanticsNode().boundsInRoot
            assertTrue(
                "$words on the card: $button in $card",
                button.top >= card.top && button.bottom <= card.bottom && button.left >= card.left && button.right <= card.right
            )
            // Its words on one line, as wide as they are, and inside the button.
            val label = compose.onNodeWithText(words, useUnmergedTree = true).fetchSemanticsNode()
            val layouts = mutableListOf<androidx.compose.ui.text.TextLayoutResult>()
            label.config[androidx.compose.ui.semantics.SemanticsActions.GetTextLayoutResult].action?.invoke(layouts)
            val natural = layouts.first().multiParagraph.intrinsics.maxIntrinsicWidth
            val box = label.boundsInRoot
            assertTrue("$words whole: $natural in $box", box.width >= natural - 1 && !layouts.first().didOverflowHeight)
            assertTrue("$words inside its button: $box in $button", box.left >= button.left && box.right <= button.right)
        }
    }

    private fun bilal(urdu: Boolean) = CardCall(724_000, who = if (urdu) "بلال ٹریڈرز" else "Bilal Traders", source = "whatsapp")

    /** A recording runs, on a small phone at 130 % and 200 %: the time and the name whole, the switch its icon where tight. */
    @Test
    @Config(qualifiers = "w360dp-h740dp-xhdpi")
    fun recordingLargeText() {
        RuntimeEnvironment.setFontScale(1.3f)
        shots("recording-large-text", en(), urdu = false, width = 360, call = bilal(false))
        compose.onNodeWithText("12:04 · Bilal Traders", useUnmergedTree = true).assertExists()
    }

    @Test
    @Config(qualifiers = "ur-ldrtl-w360dp-h740dp-xhdpi")
    fun recordingLargeTextUrdu() {
        RuntimeEnvironment.setFontScale(1.3f)
        shots("recording-large-text", ur(), urdu = true, width = 360, call = bilal(true))
        compose.onNodeWithText("12:04 · بلال ٹریڈرز", useUnmergedTree = true).assertExists()
    }

    @Test
    @Config(qualifiers = "w360dp-h740dp-xhdpi")
    fun recordingLargestText() {
        RuntimeEnvironment.setFontScale(2f)
        shots("recording-largest-text", en(), urdu = false, width = 360, call = bilal(false))
        helpMeNowWhole(urdu = false)
    }

    @Test
    @Config(qualifiers = "ur-ldrtl-w360dp-h740dp-xhdpi")
    fun recordingLargestTextUrdu() {
        RuntimeEnvironment.setFontScale(2f)
        shots("recording-largest-text", ur(), urdu = true, width = 360, call = bilal(true))
        helpMeNowWhole(urdu = true)
    }

    /** Help me now whole where the card first shows (never cut at its foot), and the answer's first line with it. */
    private fun helpMeNowWhole(urdu: Boolean) {
        val words = V2Testing.resources(language(urdu)).getString(R.string.v2_assist_help_now)
        val button = compose.onNode(hasText(words) and hasClickAction()).fetchSemanticsNode()
        val card = compose.onNodeWithTag(CARD_V2_TAG).fetchSemanticsNode().boundsInRoot
        val shown = button.boundsInRoot
        assertTrue("$words whole: $shown of ${button.size} in $card", shown.height >= button.size.height - 1 && shown.bottom <= card.bottom)
        val answer = compose.onNodeWithTag(com.echoledger.mobile.ui.v2.assist.CARD_V2_ANSWER_TAG).fetchSemanticsNode().boundsInRoot
        assertTrue("room for the answer: $answer", answer.height >= 80 * compose.density.density)
    }

    @Test
    fun theThreeChipsShareOneRowBesideHelpMeNow() = rowOfChips(urdu = false)

    @Test
    @Config(qualifiers = "ur-ldrtl-w411dp-h891dp-420dpi")
    fun theThreeChipsShareOneRowBesideHelpMeNowInUrdu() = rowOfChips(urdu = true)
}
