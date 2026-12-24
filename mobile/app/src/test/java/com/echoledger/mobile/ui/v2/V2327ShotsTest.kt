package com.echoledger.mobile.ui.v2

import android.Manifest
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.unit.dp
import com.echoledger.mobile.R
import com.echoledger.mobile.assist.CallCapture
import com.echoledger.mobile.assist.CallNotes
import com.echoledger.mobile.assist.SetupResult
import com.echoledger.mobile.assist.SetupSide
import com.echoledger.mobile.assist.SpeechConfig
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.assist.AssistCard
import com.echoledger.mobile.ui.v2.assist.AssistMessage
import com.echoledger.mobile.ui.v2.assist.CARD_V2_NOTES_TAG
import com.echoledger.mobile.ui.v2.assist.CARD_V2_OFFLINE_TAG
import com.echoledger.mobile.ui.v2.assist.CARD_V2_OTHER_SILENT_TAG
import com.echoledger.mobile.ui.v2.assist.CardState
import com.echoledger.mobile.ui.v2.assist.EndStatus
import com.echoledger.mobile.ui.v2.assist.LiveMode
import com.echoledger.mobile.ui.v2.assist.SuggestionKind
import com.echoledger.mobile.ui.v2.assist.V2AssistCardV2
import com.echoledger.mobile.ui.v2.assistant.AssistantHub
import com.echoledger.mobile.ui.v2.assistant.CallKind
import com.echoledger.mobile.ui.v2.assistant.CheckStep
import com.echoledger.mobile.ui.v2.assistant.HubActions
import com.echoledger.mobile.ui.v2.assistant.HubUi
import com.echoledger.mobile.ui.v2.assistant.Prep
import com.echoledger.mobile.ui.v2.assistant.SETUP_CHECK_BUTTON_TAG
import com.echoledger.mobile.ui.v2.assistant.SetupCheckScreen
import com.echoledger.mobile.ui.v2.assistant.YOUR_SETUP_TAG
import com.echoledger.mobile.ui.v2.components.EchoTopBar
import com.echoledger.mobile.ui.v2.components.ShareCapture
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.github.takahirom.roborazzi.captureRoboImage
import java.io.File
import kotlinx.coroutines.delay
import kotlinx.coroutines.yield
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * V23-27 on the phone in pictures (docs/design/screens/phone/v23-27), light and dark, English and Urdu: card v2's
 * "I can't hear the other person yet" with Fix it, Reconnecting with Your notes (closed and open), Check my setup (before
 * it runs, running, ready, a fix to make, one track, while something records) and the hub's Your setup with How it
 * works' Check my setup. With what the lines and the page do.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w411dp-h891dp-420dpi")
class V2327ShotsTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/v23-27")
    private val record = System.getProperty("roborazzi.test.record") == "true"

    private var dark by mutableStateOf(false)
    private var language by mutableStateOf(EchoLanguage.English)
    private var round by mutableIntStateOf(0)
    private val urdu get() = language == EchoLanguage.Urdu

    private val variants = listOf(
        false to EchoLanguage.English,
        true to EchoLanguage.English,
        false to EchoLanguage.Urdu,
        true to EchoLanguage.Urdu
    )

    private fun screen(content: @Composable ColumnScope.() -> Unit) = show {
        key(round) {
            EchoV2Theme(darkTheme = dark, language = language) {
                Column(Modifier.fillMaxSize().background(EchoV2.colors.bgCanvas)) { content() }
            }
        }
    }

    private fun capture(name: String) {
        if (record) compose.onRoot().captureRoboImage(File(out, "$name.png").path)
    }

    /** [name] light and dark, in English and Urdu; [before] runs on each before it is taken. */
    private fun shots(name: String, before: () -> Unit = {}, content: @Composable ColumnScope.() -> Unit) {
        screen(content)
        variants.forEach { (d, l) ->
            dark = d
            language = l
            round++
            compose.waitForIdle()
            before()
            compose.waitForIdle()
            capture("$name-${if (d) "dark" else "light"}-${if (l == EchoLanguage.Urdu) "ur" else "en"}")
        }
    }

    // ---- the card ---------------------------------------------------------------------------------------------------

    private companion object {
        const val QUESTION_EN = "What salary are you expecting?"
        const val QUESTION_UR = "آپ کی تنخواہ کی توقع کیا ہے؟"
        const val ANSWER_EN = "In line with the market for this role: 18 to 20 lakh a year."
        const val ANSWER_UR = "اس کردار کے لیے بازار کی شرح کے مطابق، 18 سے 20 لاکھ سالانہ۔"
    }

    private val ready = AssistMessage.Ready("s1", LiveMode.Balanced, emptyList(), false, null, rewrites = listOf("shorter", "detailed"))

    private fun answered(urdu: Boolean, vararg more: AssistMessage) = AssistCard.reduce(
        listOf(
            ready,
            AssistMessage.Turn("t1", other = true, text = if (urdu) QUESTION_UR else QUESTION_EN, final = true),
            AssistMessage.SuggestionStart(
                "g1",
                "t1",
                SuggestionKind.Answer,
                speculative = false,
                replaces = null,
                mode = LiveMode.Balanced,
                draft = false
            ),
            AssistMessage.Token("g1", if (urdu) ANSWER_UR else ANSWER_EN),
            AssistMessage.SuggestionEnd("g1", EndStatus.Done)
        ) + more,
        CardState(cardV2 = true)
    )

    private fun notes(urdu: Boolean) = if (urdu) {
        CallNotes(
            null,
            "میں پانچ سال سے ادائیگی کے نظام بنا رہا ہوں۔",
            listOf(CallNotes.Story("چیک آؤٹ تیز کیا", "صفحہ دو سیکنڈ تیز ہو گیا۔"), CallNotes.Story("ٹیم بنائی", "چھ لوگ بھرتی کیے۔")),
            listOf("اس کردار میں کامیابی کیسی دکھتی ہے؟", "ٹیم میں کون کون ہے؟")
        )
    } else {
        CallNotes(
            null,
            "I've built payment systems for five years.",
            listOf(
                CallNotes.Story("Cut checkout time", "The page got two seconds faster."),
                CallNotes.Story("Built a team", "Hired six people.")
            ),
            listOf("What does success look like in this role?", "Who is on the team?")
        )
    }

    @Composable
    private fun Card(state: CardState, onFix: () -> Unit = {}) {
        val backdrop = if (dark) Color(0xFF141416) else Color(0xFFF4F4F2)
        Box(Modifier.fillMaxSize().background(backdrop)) {
            Box(Modifier.fillMaxWidth().padding(12.dp)) {
                V2AssistCardV2(state, {}, {}, {}, {}, {}, share = ShareCapture(hidden = true) {}, onFixAudio = onFix)
            }
        }
    }

    @Test
    fun otherSideUnheard() = shots("card-other-silent") { Card(answered(urdu, AssistMessage.OtherSilent(true))) }

    @Test
    fun reconnectingWithNotes() = shots("card-reconnecting") {
        Card(answered(urdu, AssistMessage.Notes(notes(urdu)), AssistMessage.Offline(true)))
    }

    @Test
    fun notesOpen() = shots(
        "card-notes",
        before = { compose.onNodeWithText(V2Testing.resources(language).getString(R.string.cv2_your_notes)).performClick() }
    ) { Card(answered(urdu, AssistMessage.Notes(notes(urdu)), AssistMessage.Offline(true))) }

    @Test
    fun `fix it opens call capture's setup, and the line goes when they are heard or the call ends`() {
        var fixed = 0
        var state by mutableStateOf(answered(false, AssistMessage.OtherSilent(true)))
        screen { Card(state) { fixed++ } }
        compose.onNodeWithText("I can't hear the other person yet.").assertExists()
        compose.onNodeWithText("Fix it").performClick()
        assertEquals(1, fixed)
        state = AssistCard.reduce(state, AssistMessage.OtherSilent(false))
        compose.waitForIdle()
        compose.onNodeWithTag(CARD_V2_OTHER_SILENT_TAG).assertDoesNotExist()
        state = AssistCard.reduce(AssistCard.reduce(state, AssistMessage.OtherSilent(true)), AssistMessage.Ended)
        compose.waitForIdle()
        compose.onNodeWithTag(CARD_V2_OTHER_SILENT_TAG).assertDoesNotExist()
        assertFalse("the end clears it", state.otherSilent)
        assertFalse("never said after the end", AssistCard.reduce(state, AssistMessage.OtherSilent(true)).otherSilent)
    }

    @Test
    fun `your notes open and close, and stay open with connected again until hidden`() {
        var state by mutableStateOf(answered(false, AssistMessage.Notes(notes(false)), AssistMessage.Offline(true)))
        screen { Card(state) }
        compose.onNodeWithText("Reconnecting. Your notes work offline.").assertExists()
        compose.onNodeWithTag(CARD_V2_NOTES_TAG).assertDoesNotExist()
        compose.onNodeWithText("Your notes").performClick()
        compose.onNodeWithTag(CARD_V2_NOTES_TAG).assertExists()
        compose.onNodeWithText("Cut checkout time").assertExists()
        compose.onNodeWithText("• Who is on the team?").assertExists()
        // Back: the line says so and its button stays where it was, until the notes are hidden.
        state = AssistCard.reduce(state, AssistMessage.Offline(false))
        compose.waitForIdle()
        compose.onNodeWithText("Connected again.").assertExists()
        compose.onNodeWithText("Hide your notes").performClick()
        compose.onNodeWithTag(CARD_V2_OFFLINE_TAG).assertDoesNotExist()
        compose.onNodeWithTag(CARD_V2_NOTES_TAG).assertDoesNotExist()
    }

    @Test
    fun `without notes the line only says it reconnects`() {
        screen { Card(answered(false, AssistMessage.Offline(true))) }
        compose.onNodeWithText("Reconnecting…").assertExists()
        compose.onNodeWithText("Your notes").assertDoesNotExist()
    }

    // ---- Check my setup ---------------------------------------------------------------------------------------------

    @Composable
    private fun Check(step: CheckStep, capture: CallCapture = CallCapture.Ready, recording: Boolean = false, level: Float = 0f) =
        SetupCheckScreen(capture, recording, {}, {}, first = step, firstLevel = level, record = { awaitForever() })

    private suspend fun awaitForever() {
        while (true) delay(60_000)
    }

    @Test
    fun checkBefore() = shots("setup-before") { Check(CheckStep.Idle) }

    @Test
    fun checkRunning() = shots("setup-running") { Check(CheckStep.Running, level = 0.12f) }

    @Test
    fun checkReady() = shots("setup-ready") { Check(CheckStep.Done(SetupResult(SetupSide.Heard, CallCapture.Ready))) }

    @Test
    fun checkNeedsFix() = shots("setup-fix") {
        Check(CheckStep.Done(SetupResult(SetupSide.Quiet, CallCapture.NeedsSetup, stopped = true)), CallCapture.NeedsSetup)
    }

    @Test
    fun checkNotAllowed() = shots("setup-no-sound") { Check(CheckStep.Done(SetupResult(SetupSide.Nothing, CallCapture.Ready))) }

    @Test
    fun checkOneTrack() = shots("setup-one-track") {
        Check(CheckStep.Done(SetupResult(SetupSide.Heard, CallCapture.OneTrack)), CallCapture.OneTrack)
    }

    @Test
    fun checkWhileRecording() = shots("setup-recording") { Check(CheckStep.Idle, recording = true) }

    @Test
    fun `the check hears a few words, ends early and says what it found`() {
        shadowOf(app).grantPermissions(Manifest.permission.RECORD_AUDIO)
        val voice = SpeechConfig().voiceRms
        var looks = 0
        screen {
            SetupCheckScreen(CallCapture.Ready, recording = false, onBack = {}, onOpenSetup = {}, record = { onLevel ->
                // 3 s of speech at most; the check ends itself once it heard enough (1.2 s).
                repeat(30) {
                    looks++
                    onLevel(voice * 2)
                    yield()
                }
            })
        }
        compose.onNodeWithTag(SETUP_CHECK_BUTTON_TAG).performClick()
        pumpUntil("heard") { runCatching { compose.onNodeWithText("You: heard").assertExists() }.isSuccess }
        compose.onNodeWithText("You're ready. You're heard, and calls record the other side.").assertExists()
        assertTrue("ended once it heard enough: $looks looks", looks < 30)
        compose.onNodeWithText("Check again").assertExists()
    }

    @Test
    fun `stop ends it and says it stopped before the end`() {
        shadowOf(app).grantPermissions(Manifest.permission.RECORD_AUDIO)
        screen { SetupCheckScreen(CallCapture.NeedsSetup, recording = false, onBack = {}, onOpenSetup = {}, record = { awaitForever() }) }
        compose.onNodeWithTag(SETUP_CHECK_BUTTON_TAG).performClick()
        compose.onNodeWithText("Checking…").assertExists()
        compose.onNodeWithText("Stop").performClick()
        val stopped = "Stopped before the end. Here is what was heard."
        pumpUntil("stopped") { runCatching { compose.onNodeWithText(stopped).assertExists() }.isSuccess }
        compose.onNodeWithText("You: not heard").assertExists()
        compose.onNodeWithText("Set up call capture").assertExists()
    }

    @Test
    fun `before a check the meter and what to say are there`() {
        screen { Check(CheckStep.Idle) }
        compose.onNodeWithText("Say a few words while the check runs.").assertExists()
        compose.onNodeWithContentDescription("Your microphone's level").assertExists()
    }

    @Test
    fun `the check waits while something records`() {
        screen { Check(CheckStep.Idle, recording = true) }
        compose.onNodeWithText("You can check your setup once this recording ends.").assertExists()
        compose.onNodeWithTag(SETUP_CHECK_BUTTON_TAG).assertIsNotEnabled()
        // Nothing to ask yet: no meter and no "say a few words" while the check can't run.
        compose.onNodeWithText("Say a few words while the check runs.").assertDoesNotExist()
        compose.onNodeWithContentDescription("Your microphone's level").assertDoesNotExist()
    }

    // ---- the hub ----------------------------------------------------------------------------------------------------

    private var checks = 0

    private val hubActions = object : HubActions {
        override fun choose(kind: CallKind) = Unit
        override fun open(prep: Prep) = Unit
        override fun start(prep: Prep) = Unit
        override fun helpNow(endOther: Boolean) = Unit
        override fun howSeen(practice: Boolean) = Unit
        override fun retry() = Unit
        override fun checkSetup() {
            checks++
        }
    }

    @Composable
    private fun ColumnScope.Hub(ui: HubUi) {
        EchoTopBar(stringResource(R.string.v2_livetab_title), large = true)
        Column(Modifier.weight(1f).verticalScroll(rememberScrollState())) { AssistantHub(ui, hubActions) }
    }

    @Test
    @Config(qualifiers = "w411dp-h2000dp-420dpi")
    fun hubYourSetup() = shots("hub-your-setup") {
        Hub(HubUi(howSeen = false, comingUp = emptyList(), past = emptyList(), everyCall = false))
    }

    @Test
    fun `the hub opens check my setup from how it works and from your setup, which waits while something records`() {
        var recording by mutableStateOf(false)
        screen { Hub(HubUi(howSeen = false, comingUp = emptyList(), past = emptyList(), recording = recording)) }
        // How it works' button first; Your setup's row has the same name above its Check.
        compose.onAllNodesWithText("Check my setup")[0].performScrollTo().performClick()
        assertEquals(1, checks)
        compose.onNodeWithTag(YOUR_SETUP_TAG).performScrollTo()
        compose.onNodeWithText("Check").assertIsEnabled().performClick()
        assertEquals(2, checks)
        recording = true
        compose.waitForIdle()
        compose.onNodeWithText("You can check your setup once this recording ends.").assertExists()
        compose.onNodeWithText("Check").assertIsNotEnabled()
    }
}
