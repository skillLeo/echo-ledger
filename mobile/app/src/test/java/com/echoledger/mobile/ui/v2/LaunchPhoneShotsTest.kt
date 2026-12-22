package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.performClick
import androidx.compose.ui.unit.dp
import com.echoledger.mobile.R
import com.echoledger.mobile.data.AskAnswerDto
import com.echoledger.mobile.data.CitationDto
import com.echoledger.mobile.overlay.ReminderBannerContent
import com.echoledger.mobile.overlay.StartBannerContent
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.ask.AskState
import com.echoledger.mobile.ui.v2.ask.V2AskContent
import com.echoledger.mobile.ui.v2.assist.AssistCard
import com.echoledger.mobile.ui.v2.assist.AssistMessage
import com.echoledger.mobile.ui.v2.assist.EndStatus
import com.echoledger.mobile.ui.v2.assist.LiveMode
import com.echoledger.mobile.ui.v2.assist.SuggestionKind
import com.echoledger.mobile.ui.v2.assist.V2AssistCardV2
import com.echoledger.mobile.ui.v2.components.ShareCapture
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.live.LiveStatus
import com.echoledger.mobile.ui.v2.live.RecordingNoticeAsk
import com.echoledger.mobile.ui.v2.live.V2LiveTab
import com.echoledger.mobile.ui.v2.settings.PrivacyPage
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.github.takahirom.roborazzi.captureRoboImage
import java.io.File
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * The launch screens on the phone, in English and Urdu, light and dark, at a normal (393 dp) and a narrow (320 dp) width:
 * Ask's answer with 👍, 👎 and Report (and the report open), Call Assistant's card's (and its report), the coach card and
 * the recording notice on Live, the start banner and the reminder banner with "Tell them you're recording", and
 * Recording notice in Privacy & data, and the sign-in's first screen. Written to docs/design/screens/phone/launch when recording.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w393dp-h852dp-xhdpi")
class LaunchPhoneShotsTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/launch")
    private val record = System.getProperty("roborazzi.test.record") == "true"

    private var dark by mutableStateOf(false)
    private var language by mutableStateOf(EchoLanguage.English)
    private var which by mutableStateOf("ask")
    private var round by mutableIntStateOf(0)
    private var narrow by mutableStateOf(false)

    private val answer = AskAnswerDto(
        answer = "Bilal agreed to deliver 4,200 cartons by Thursday, at the price from the last order.",
        citations = listOf(
            CitationDto(
                type = "session",
                sessionId = "01JS",
                title = "Karachi Cargo Services",
                atMs = 754_000,
                quote = "Thursday works for 4,200."
            )
        )
    )

    /** Call Assistant's card (card v2, everyone's from launch): an answer with its key words, the chips, 👍, 👎 and Report. */
    private val card = AssistCard.reduce(
        listOf(
            AssistMessage.Ready(
                "01JS",
                LiveMode.Balanced,
                emptyList(),
                resumed = false,
                meetingType = null,
                rewrites = listOf("shorter", "detailed", "deeper"),
                keyWords = true
            ),
            AssistMessage.Turn("t-1", other = true, text = "Can you hold the rate at 4,200 per carton if we order sixty?", final = true),
            AssistMessage.SuggestionStart("s-1", "t-1", SuggestionKind.Answer, false, null, LiveMode.Balanced, false),
            AssistMessage.Token("s-1", "Yes, ⟦4,200⟧ holds for ⟦sixty cartons⟧ if payment stays at 45 days.\nDelivery by Thursday."),
            AssistMessage.SuggestionEnd("s-1", EndStatus.Done)
        )
    )

    @Composable
    private fun Screen() {
        val settings by vm.settings.collectAsState()
        key(round) {
            EchoV2Theme(darkTheme = dark, language = language) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    val size = if (narrow) Modifier.width(NARROW).fillMaxHeight() else Modifier.fillMaxSize()
                    Box(size.testTag(SHOT).background(EchoV2.colors.bgCanvas)) {
                        when (which) {
                            "ask" -> V2AskContent(
                                projects = emptyList(),
                                selectedId = "",
                                onSelect = {},
                                question = "What did Bilal agree to?",
                                onQuestion = {},
                                state = AskState.Answer(answer),
                                onAsk = {},
                                onOpenAt = { _, _ -> },
                                everywhere = true,
                                onFeedback = { _, _ -> com.echoledger.mobile.core.AiFeedback.Outcome.Sent }
                            )

                            "card" -> Column(Modifier.fillMaxSize().background(Color(0xFF3A4048)).padding(top = 48.dp)) {
                                V2AssistCardV2(
                                    card,
                                    {},
                                    {},
                                    {},
                                    {},
                                    {},
                                    Modifier.padding(horizontal = 12.dp),
                                    onFeedback = { com.echoledger.mobile.core.AiFeedback.Outcome.Sent },
                                    share = ShareCapture(hidden = true) {}
                                )
                            }

                            "live" -> V2LiveTab(
                                liveAssist = true,
                                liveTranslate = true,
                                onOpen = {},
                                status = LiveStatus(
                                    armed = true,
                                    canArm = true,
                                    calls = stringResource(
                                        R.string.v2_rs_calls_armed
                                    ),
                                    onArm = {
                                    }
                                ),
                                notice = RecordingNoticeAsk(onAnswer = {})
                            )

                            "banners" -> Column(Modifier.fillMaxSize().background(Color(0xFF3A4048)).padding(top = 32.dp)) {
                                StartBannerContent(onDontRecord = {}, Modifier.padding(16.dp), remind = true)
                                ReminderBannerContent(Modifier.padding(16.dp))
                            }

                            "signin" -> com.echoledger.mobile.ui.v2.account.V2SignInScreen(vm)

                            else -> PrivacyPage(settings, vm::updateSettings, null, {}, {})
                        }
                    }
                }
            }
        }
    }

    private val variants = listOf(
        false to EchoLanguage.English,
        true to EchoLanguage.English,
        false to EchoLanguage.Urdu,
        true to EchoLanguage.Urdu
    )

    private fun name(d: Boolean, l: EchoLanguage) = "${if (d) "dark" else "light"}-${if (l == EchoLanguage.Urdu) "ur" else "en"}"

    /** [screen] in every variant; [open] (a tap, such as Report) before each picture, [shown] the words then on screen. */
    private fun shoot(width: String, screen: String, file: String, english: String, urdu: String, open: Pair<String, String>? = null) {
        which = screen
        variants.forEach { (d, l) ->
            dark = d
            language = l
            round++
            compose.waitForIdle()
            val ur = l == EchoLanguage.Urdu
            open?.let { (en, u) ->
                val tap = if (ur) u else en
                pumpUntil("\"$tap\"") { compose.onAllNodes(hasText(tap) and hasClickAction()).fetchSemanticsNodes().isNotEmpty() }
                compose.onAllNodes(hasText(tap) and hasClickAction()).onFirst().performClick()
            }
            val words = if (ur) urdu else english
            pumpUntil("\"$words\"") { compose.onAllNodesWithText(words, substring = true).fetchSemanticsNodes().isNotEmpty() }
            if (record) compose.onNodeWithTag(SHOT).captureRoboImage(File(out, "$file-$width-${name(d, l)}.png").path)
        }
    }

    private fun all(width: String) {
        show { Screen() }
        shoot(width, "ask", "ask-feedback", "Report", "رپورٹ کریں")
        shoot(width, "ask", "ask-report", "Send report", "رپورٹ بھیجیں", open = "Report" to "رپورٹ کریں")
        shoot(width, "card", "assist-card-feedback", "Report", "رپورٹ کریں")
        shoot(width, "card", "assist-card-report", "Send report", "رپورٹ بھیجیں", open = "Report" to "رپورٹ کریں")
        shoot(width, "live", "live-coach-notice", "Interview or important meeting", "انٹرویو یا کوئی اہم میٹنگ")
        shoot(width, "banners", "call-start-reminder", "Tell them you're recording", "انہیں بتا دیں")
        shoot(width, "privacy", "privacy-recording-notice", "Recording notice", "ریکارڈنگ کی اطلاع")
        shoot(width, "signin", "sign-in", "Sign in or create your account", "سائن اِن کریں یا اپنا اکاؤنٹ بنائیں")
    }

    @Test
    fun normalWidth() = all("normal")

    @Test
    fun narrowWidth() {
        narrow = true
        all("narrow")
    }

    private companion object {
        const val SHOT = "launch-shot"

        /** A small phone's width (the narrowest the app is checked at). */
        val NARROW = 320.dp
    }
}
