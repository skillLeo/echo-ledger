package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.unit.dp
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.ui.v2.assist.AssistCard
import com.echoledger.mobile.ui.v2.assist.AssistMessage
import com.echoledger.mobile.ui.v2.assist.CardState
import com.echoledger.mobile.ui.v2.assist.EndStatus
import com.echoledger.mobile.ui.v2.assist.LiveMode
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
 * Call Assistant's card v2 on the phone in pictures (docs/design/screens/phone/card-v2), at the S25's size: an answer
 * with its key words tinted and the three chips, the card waiting for a question, and a mono recording's line, over a
 * light and a dark app, in English and in Urdu.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w411dp-h891dp-420dpi")
class CardV2ShotsTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/card-v2")
    private var backdrop by mutableStateOf(Color(0xFFF4F4F2))

    private fun answered(question: String, answer: String) = AssistCard.reduce(
        listOf(
            AssistMessage.Ready(
                "s1",
                LiveMode.Balanced,
                emptyList(),
                false,
                null,
                rewrites = listOf("shorter", "detailed", "deeper"),
                keyWords = true
            ),
            AssistMessage.Turn("t1", other = true, text = question, final = true),
            AssistMessage.SuggestionStart(
                "g1",
                "t1",
                SuggestionKind.Answer,
                speculative = false,
                replaces = null,
                mode = LiveMode.Balanced,
                draft = false
            ),
            AssistMessage.Token("g1", answer),
            AssistMessage.SuggestionEnd("g1", EndStatus.Done)
        )
    )

    private fun shots(name: String, state: CardState, language: EchoLanguage, suffix: String, firstUse: Boolean = false) {
        show {
            Box(Modifier.fillMaxSize().background(backdrop)) {
                Box(Modifier.testTag("shot").width(411.dp).padding(12.dp)) {
                    EchoV2Theme(darkTheme = true, language = language) {
                        V2AssistCardV2(state, {}, {}, {}, {}, {}, share = ShareCapture(hidden = true) {}, firstUse = firstUse)
                    }
                }
            }
        }
        for ((app, colour) in listOf("light-app" to Color(0xFFF4F4F2), "dark-app" to Color(0xFF141416))) {
            backdrop = colour
            compose.waitForIdle()
            compose.onNodeWithTag("shot").captureRoboImage(File(out, "$name-$app$suffix.png"))
        }
    }

    @Test
    fun answer() = shots(
        "answer",
        answered(
            "Can you hold the rate at 4,200 per carton if we order sixty?",
            "Yes, ⟦4,200⟧ holds for ⟦sixty cartons⟧ if payment stays at 45 days.\nDelivery to the Hyderabad godown by Thursday."
        ),
        EchoLanguage.English,
        "-en"
    )

    @Test
    @Config(qualifiers = "ur-ldrtl-w411dp-h891dp-420dpi")
    fun answerUrdu() = shots(
        "answer",
        answered(
            "کیا آپ ساٹھ کارٹن پر 4,200 کا ریٹ رکھ سکتے ہیں؟",
            "جی، ⟦4,200⟧ کا ریٹ ⟦ساٹھ کارٹن⟧ پر برقرار ہے اگر ادائیگی 45 دن میں ہو۔"
        ),
        EchoLanguage.Urdu,
        "-ur"
    )

    /** The card's first use: each chip's one line under the chips. */
    @Test
    fun firstUse() = shots(
        "first-use",
        answered("Can you hold the rate at 4,200?", "Yes, ⟦4,200⟧ holds if payment stays at 45 days."),
        EchoLanguage.English,
        "-en",
        firstUse = true
    )

    @Test
    @Config(qualifiers = "ur-ldrtl-w411dp-h891dp-420dpi")
    fun firstUseUrdu() = shots(
        "first-use",
        answered("کیا آپ 4,200 کا ریٹ رکھ سکتے ہیں؟", "جی، ⟦4,200⟧ کا ریٹ برقرار ہے۔"),
        EchoLanguage.Urdu,
        "-ur",
        firstUse = true
    )

    @Test
    fun waiting() = shots(
        "waiting",
        AssistCard.reduce(
            listOf(
                AssistMessage.Ready("s1", LiveMode.Balanced, emptyList(), false, null, rewrites = listOf("shorter", "detailed", "deeper"))
            )
        ),
        EchoLanguage.English,
        "-en"
    )

    @Test
    fun mono() = shots(
        "mono",
        AssistCard.reduce(
            listOf(AssistMessage.Ready("s1", LiveMode.Balanced, emptyList(), false, null, rewrites = listOf("shorter")))
        ).copy(autoPaused = true),
        EchoLanguage.English,
        "-en"
    )
}
