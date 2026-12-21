package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.unit.dp
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.ui.v2.assist.AssistCard
import com.echoledger.mobile.ui.v2.assist.AssistMessage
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
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.RuntimeEnvironment
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * Card v2's part 2 in pictures (docs/design/screens/phone/v23-10), at the S25's size over a light and a dark app, in
 * English and Urdu: a one-click start's kind of call (Client meeting with its notice), Go deeper on Free with the plan's
 * line, "Better answer ready" and "New question", and a small phone at large text. The three chips share one row beside
 * Help me now.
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

    private fun answered(question: String, answer: String, from: CardState = CardState()) = AssistCard.reduce(
        listOf(
            ready,
            AssistMessage.Turn("t1", other = true, text = question, final = true),
            start("g1", "t1"),
            AssistMessage.Token("g1", answer),
            AssistMessage.SuggestionEnd("g1", EndStatus.Done)
        ),
        from
    )

    private fun en() = answered(
        "Can you hold the rate at 4,200 per carton if we order sixty?",
        "Yes, ⟦4,200⟧ holds for ⟦sixty cartons⟧ if payment stays at 45 days."
    )

    private fun ur() = answered(
        "کیا آپ ساٹھ کارٹن پر 4,200 کا ریٹ رکھ سکتے ہیں؟",
        "جی، ⟦4,200⟧ کا ریٹ ⟦ساٹھ کارٹن⟧ پر برقرار ہے اگر ادائیگی 45 دن میں ہو۔"
    )

    private fun language(urdu: Boolean) = if (urdu) EchoLanguage.Urdu else EchoLanguage.English

    private fun shots(name: String, state: CardState, urdu: Boolean, width: Int = 411) {
        show {
            Box(Modifier.fillMaxSize().background(backdrop)) {
                Box(Modifier.testTag("shot").widthIn(max = width.dp).fillMaxWidth().padding(12.dp)) {
                    EchoV2Theme(darkTheme = true, language = language(urdu)) {
                        V2AssistCardV2(state, {}, {}, {}, {}, {}, share = ShareCapture(hidden = true) {})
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

    @Test
    fun goDeeperOnFree() =
        shots("go-deeper-free", AssistCard.reduce(en(), AssistMessage.UpgradeHint("tier_locked", "standard", null)), urdu = false)

    @Test
    @Config(qualifiers = "ur-ldrtl-w411dp-h891dp-420dpi")
    fun goDeeperOnFreeUrdu() =
        shots("go-deeper-free", AssistCard.reduce(ur(), AssistMessage.UpgradeHint("tier_locked", "standard", null)), urdu = true)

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

    @Test
    fun theThreeChipsShareOneRowBesideHelpMeNow() = rowOfChips(urdu = false)

    @Test
    @Config(qualifiers = "ur-ldrtl-w411dp-h891dp-420dpi")
    fun theThreeChipsShareOneRowBesideHelpMeNowInUrdu() = rowOfChips(urdu = true)
}
