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
import androidx.compose.ui.test.performClick
import androidx.compose.ui.unit.dp
import com.echoledger.mobile.R
import com.echoledger.mobile.assist.ScreenLooks
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.ui.v2.assist.AssistCard
import com.echoledger.mobile.ui.v2.assist.AssistMessage
import com.echoledger.mobile.ui.v2.assist.CardState
import com.echoledger.mobile.ui.v2.assist.CodeBlock
import com.echoledger.mobile.ui.v2.assist.EndStatus
import com.echoledger.mobile.ui.v2.assist.LiveMode
import com.echoledger.mobile.ui.v2.assist.PlanItem
import com.echoledger.mobile.ui.v2.assist.ScreenAnswer
import com.echoledger.mobile.ui.v2.assist.ScreenAsk
import com.echoledger.mobile.ui.v2.assist.ScreenError
import com.echoledger.mobile.ui.v2.assist.ScreenHelpUi
import com.echoledger.mobile.ui.v2.assist.ScreenState
import com.echoledger.mobile.ui.v2.assist.SuggestionKind
import com.echoledger.mobile.ui.v2.assist.V2AssistCardV2
import com.echoledger.mobile.ui.v2.components.ShareCapture
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.github.takahirom.roborazzi.captureRoboImage
import java.io.File
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * Screen help on the phone's card in pictures (docs/design/screens/phone/v23-28), at the S25's size over a light and a
 * dark app, in English and Urdu: the first-time sheet, an answer with its last look's line and chips, the Code view
 * laid out as steps, the line to say while it looks, the question before an unchecked picture goes, a test page
 * refused, a private app refused, the plan's limit with See plans, and the answers after the call.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w411dp-h891dp-420dpi")
class ScreenHelpShotsTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/v23-28")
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

    /** 14:05 today, wherever the test runs. */
    private val at by lazy { java.time.LocalDate.now().atTime(14, 5).atZone(java.time.ZoneId.systemDefault()).toInstant().toEpochMilli() }

    private fun call(urdu: Boolean): CardState = AssistCard.reduce(
        listOf(
            ready,
            AssistMessage.Turn(
                "t1",
                other = true,
                text = if (urdu) {
                    "یہ ایرر کیوں آ رہا ہے؟ آپ اسکرین پر دیکھ سکتے ہیں؟"
                } else {
                    "Why is the build failing? Can you see it on your screen?"
                },
                final = true
            ),
            AssistMessage.SuggestionStart("g1", "t1", SuggestionKind.Answer, false, null, LiveMode.Balanced, false),
            AssistMessage.Token("g1", if (urdu) "جی، میں ⟦ایک نظر⟧ ڈال لیتا ہوں۔" else "Sure, let me ⟦check the log⟧ quickly."),
            AssistMessage.SuggestionEnd("g1", EndStatus.Done)
        ),
        CardState(cardV2 = true)
    )

    private fun say(urdu: Boolean) = if (urdu) {
        "بلڈ اس لیے رک رہا ہے کہ ⟦پورٹ 8080⟧ پہلے سے استعمال میں ہے۔ میں پرانا پراسیس بند کر کے دوبارہ چلاتا ہوں۔"
    } else {
        "The build stops because ⟦port 8080⟧ is already in use. I'll stop the old process and run it again."
    }

    private val code = "lsof -ti :8080 | xargs kill\nnpm run dev"

    private fun answer(urdu: Boolean) = ScreenAnswer(
        "sh1",
        intent = "code",
        say = say(urdu),
        where = "package.json, the dev script",
        plan = listOf(PlanItem("package.json", "edit"), PlanItem("scripts/free-port.sh", "new")),
        code = listOf(CodeBlock("bash", code, "scripts/free-port.sh", null)),
        looksLeft = 4,
        atMs = at,
        looked = true
    )

    /** The call with screen help's answer after the card's, as the host has it (the card's own screen answers). */
    private fun answered(urdu: Boolean) = AssistCard.reduce(call(urdu), AssistMessage.ScreenAnswered(answer(urdu)))

    private val kept get() = ScreenLooks.State(
        on = true,
        looked = ScreenLooks.Looked(at, kept = false, keeping = false, canKeep = true),
        canAgain = true,
        lastAtMs = at
    )

    private fun shots(name: String, state: CardState, ui: ScreenHelpUi, urdu: Boolean, then: () -> Unit = {}) {
        show {
            Box(Modifier.fillMaxSize().background(backdrop)) {
                Box(Modifier.testTag("shot").widthIn(max = 411.dp).fillMaxWidth().padding(12.dp)) {
                    EchoV2Theme(darkTheme = true, language = if (urdu) EchoLanguage.Urdu else EchoLanguage.English) {
                        V2AssistCardV2(state, {}, {}, {}, {}, {}, share = ShareCapture(hidden = true) {}, screenHelp = ui)
                    }
                }
            }
        }
        compose.waitForIdle()
        then()
        val suffix = if (urdu) "ur" else "en"
        for ((app, colour) in listOf("light" to Color(0xFFF4F4F2), "dark" to Color(0xFF141416))) {
            backdrop = colour
            compose.waitForIdle()
            compose.onNodeWithTag("shot").captureRoboImage(File(out, "$name-$suffix-$app.png"))
        }
    }

    private fun sheet(urdu: Boolean) = shots("sheet", call(urdu), ScreenHelpUi(ScreenLooks.State(), ScreenState(), sheet = true), urdu)

    private fun ready(urdu: Boolean) = shots("on", call(urdu), ScreenHelpUi(ScreenLooks.State(on = true), ScreenState()), urdu)

    private fun looking(urdu: Boolean) = shots(
        "looking",
        call(urdu),
        ScreenHelpUi(ScreenLooks.State(on = true), ScreenState(asked = ScreenAsk(looked = true, atMs = at))),
        urdu
    )

    private fun askFirst(urdu: Boolean) =
        shots("ask-first", call(urdu), ScreenHelpUi(ScreenLooks.State(on = true, ask = ScreenLooks.Ask.Unread), ScreenState()), urdu)

    private fun answerSay(urdu: Boolean) =
        shots("answer", answered(urdu), ScreenHelpUi(kept, answered(urdu).screen), urdu)

    private fun answerCode(urdu: Boolean) =
        shots("answer-code", answered(urdu), ScreenHelpUi(kept, answered(urdu).screen), urdu) {
            compose.onNodeWithText(app.getString(R.string.sh_code)).performClick()
        }

    private fun testPage(urdu: Boolean) = shots(
        "refused-test-page",
        call(urdu),
        ScreenHelpUi(ScreenLooks.State(on = true, line = ScreenLooks.Line.TestPage), ScreenState()),
        urdu
    )

    private fun privateApp(urdu: Boolean) = shots(
        "refused-private-app",
        call(urdu),
        ScreenHelpUi(ScreenLooks.State(on = true, line = ScreenLooks.Line.PrivateApp), ScreenState()),
        urdu
    )

    private fun limit(urdu: Boolean) = shots(
        "limit",
        call(urdu),
        ScreenHelpUi(ScreenLooks.State(on = true), ScreenState(error = ScreenError("screen_help_limit", ""))),
        urdu
    )

    private fun afterCall(urdu: Boolean) {
        val second = ScreenAnswer(
            "sh2",
            say = if (urdu) "جی، اب ⟦بلڈ⟧ ٹھیک چل رہا ہے۔" else "Yes, the ⟦build⟧ runs now.",
            atMs =
                at + 240_000
        )
        val ended = AssistCard.reduce(call(urdu), AssistMessage.Ended).copy(screen = ScreenState(answers = listOf(answer(urdu), second)))
        shots("after-call", ended, ScreenHelpUi(ScreenLooks.State(), ended.screen), urdu)
    }

    @Test fun sheet() = sheet(urdu = false)

    @Test
    @Config(qualifiers = "ur-ldrtl-w411dp-h891dp-420dpi")
    fun sheetUrdu() = sheet(urdu = true)

    @Test fun on() = ready(urdu = false)

    @Test
    @Config(qualifiers = "ur-ldrtl-w411dp-h891dp-420dpi")
    fun onUrdu() = ready(urdu = true)

    @Test fun looking() = looking(urdu = false)

    @Test
    @Config(qualifiers = "ur-ldrtl-w411dp-h891dp-420dpi")
    fun lookingUrdu() = looking(urdu = true)

    @Test fun askFirst() = askFirst(urdu = false)

    @Test
    @Config(qualifiers = "ur-ldrtl-w411dp-h891dp-420dpi")
    fun askFirstUrdu() = askFirst(urdu = true)

    @Test fun answer() = answerSay(urdu = false)

    @Test
    @Config(qualifiers = "ur-ldrtl-w411dp-h891dp-420dpi")
    fun answerUrdu() = answerSay(urdu = true)

    @Test fun answerCode() = answerCode(urdu = false)

    @Test
    @Config(qualifiers = "ur-ldrtl-w411dp-h891dp-420dpi")
    fun answerCodeUrdu() = answerCode(urdu = true)

    @Test fun testPage() = testPage(urdu = false)

    @Test
    @Config(qualifiers = "ur-ldrtl-w411dp-h891dp-420dpi")
    fun testPageUrdu() = testPage(urdu = true)

    @Test fun privateApp() = privateApp(urdu = false)

    @Test
    @Config(qualifiers = "ur-ldrtl-w411dp-h891dp-420dpi")
    fun privateAppUrdu() = privateApp(urdu = true)

    @Test fun limit() = limit(urdu = false)

    @Test
    @Config(qualifiers = "ur-ldrtl-w411dp-h891dp-420dpi")
    fun limitUrdu() = limit(urdu = true)

    @Test fun afterCall() = afterCall(urdu = false)

    @Test
    @Config(qualifiers = "ur-ldrtl-w411dp-h891dp-420dpi")
    fun afterCallUrdu() = afterCall(urdu = true)
}
