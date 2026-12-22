package com.echoledger.mobile.overlay

import android.os.Looper
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.unit.dp
import com.echoledger.mobile.core.LiveWindow
import com.echoledger.mobile.core.ShareGuard
import com.echoledger.mobile.data.CaptionStyle
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.translate.BoxBackground
import com.echoledger.mobile.translate.TranslateFeed
import com.echoledger.mobile.ui.v2.assist.AssistCard
import com.echoledger.mobile.ui.v2.assist.AssistMessage
import com.echoledger.mobile.ui.v2.assist.EndStatus
import com.echoledger.mobile.ui.v2.assist.LiveMode
import com.echoledger.mobile.ui.v2.assist.SuggestionKind
import com.echoledger.mobile.ui.v2.assist.V2AssistCardV2
import com.echoledger.mobile.ui.v2.components.ShareCapture
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.settings.PrivacyPage
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.github.takahirom.roborazzi.captureRoboImage
import com.github.takahirom.roborazzi.captureScreenRoboImage
import java.io.File
import org.junit.After
import org.junit.Test
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode
import org.robolectric.shadows.ShadowSettings

/**
 * docs/PLAN_CALL_ASSISTANT.md CA-A4 in pictures (docs/design/screens/phone/share-toggles), at the S25's size: each
 * floating window Private (🔒, the quiet hairline border) and Visible (👁, a tinted border, the warning line), over a
 * light and a dark app, in English and in Urdu; Live Translate's box with its toolbar; and Privacy & data's note, light
 * and dark.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w411dp-h891dp-420dpi")
class ShareCaptureShotsTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/share-toggles")
    private var hidden by mutableStateOf(true)
    private var backdrop by mutableStateOf(LIGHT_APP)
    private var language by mutableStateOf(EchoLanguage.English)
    private var dark by mutableStateOf(false)

    @After
    fun forget() = ShareGuard.resetForTest()

    /** [content] over an app's colour, hidden and shown, over a light and a dark app, saved as [name]-…. */
    private fun bothWays(name: String, suffix: String = "-en", content: @androidx.compose.runtime.Composable () -> Unit) {
        show {
            Box(Modifier.fillMaxSize().background(backdrop)) {
                Box(Modifier.testTag("shot").width(411.dp).padding(horizontal = 12.dp, vertical = 24.dp)) { content() }
            }
        }
        for ((app, colour) in listOf("light-app" to LIGHT_APP, "dark-app" to DARK_APP)) {
            for (h in listOf(true, false)) {
                hidden = h
                backdrop = colour
                compose.waitForIdle()
                val state = if (h) "private" else "visible"
                compose.onNodeWithTag("shot").captureRoboImage(File(out, "$name-$state-$app$suffix.png"))
            }
        }
    }

    private val english = listOf(CaptionLine("Omar", "Can you send the proforma today?"), CaptionLine("You", "Yes, before five."))
    private val urdu = listOf(CaptionLine("عمر", "کیا آپ آج پروفارما بھیج سکتے ہیں؟"), CaptionLine("آپ", "جی، پانچ بجے سے پہلے۔"))

    @Test
    fun captions() = bothWays("captions") {
        CaptionPanelBody(CaptionFeed(english), "EN", CaptionStyle(), 300.dp, false, { _, _ -> }, {}, {}, share = ShareCapture(hidden) {})
    }

    @Test
    @Config(qualifiers = "ur-ldrtl-w411dp-h891dp-420dpi")
    fun captionsUrdu() = bothWays("captions", suffix = "-ur") {
        CaptionPanelBody(CaptionFeed(urdu), "UR", CaptionStyle(), 300.dp, false, { _, _ -> }, {}, {}, share = ShareCapture(hidden) {})
    }

    /** Call Assistant's card (card v2) answering [question] with [answer]: its key words, the chips and Help me now. */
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
            AssistMessage.SuggestionStart("g1", "t1", SuggestionKind.Answer, false, null, LiveMode.Balanced, false),
            AssistMessage.Token("g1", answer),
            AssistMessage.SuggestionEnd("g1", EndStatus.Done)
        )
    )

    @Test
    fun liveAssist() = bothWays("live-assist") {
        EchoV2Theme(darkTheme = true) {
            V2AssistCardV2(
                answered(
                    "Can you hold the rate at 4,200 per carton if we order sixty?",
                    "Yes, ⟦4,200⟧ holds for ⟦sixty cartons⟧ if payment stays at 45 days.\nDelivery to the Hyderabad godown by Thursday."
                ),
                {},
                {},
                {},
                {},
                {},
                share = ShareCapture(hidden) {}
            )
        }
    }

    @Test
    @Config(qualifiers = "ur-ldrtl-w411dp-h891dp-420dpi")
    fun liveAssistUrdu() = bothWays("live-assist", suffix = "-ur") {
        EchoV2Theme(darkTheme = true, language = EchoLanguage.Urdu) {
            V2AssistCardV2(
                answered(
                    "کیا آپ ساٹھ کارٹن پر 4,200 کا ریٹ رکھ سکتے ہیں؟",
                    "جی، ⟦4,200⟧ کا ریٹ ⟦ساٹھ کارٹن⟧ پر برقرار ہے اگر ادائیگی 45 دن میں ہو۔"
                ),
                {},
                {},
                {},
                {},
                {},
                share = ShareCapture(hidden) {}
            )
        }
    }

    /** The recording pill open (D2): its 🔒 switch among the buttons and its outline, with the 2 s line after a change. */
    @Test
    fun pill() = bothWays("pill") {
        EchoV2Theme(darkTheme = true) {
            com.echoledger.mobile.ui.v2.live.V2RecordingPill(
                com.echoledger.mobile.recording.PillState(
                    elapsedMs = 100_000,
                    paused = true,
                    mode = com.echoledger.mobile.recording.PillState.Mode.MENU
                ),
                0L,
                title = "Omar · WhatsApp",
                onEvent = {},
                share = ShareCapture(hidden) {}
            )
        }
    }

    @Test
    @Config(qualifiers = "ur-ldrtl-w411dp-h891dp-420dpi")
    fun pillUrdu() = bothWays("pill", suffix = "-ur") {
        EchoV2Theme(darkTheme = true, language = EchoLanguage.Urdu) {
            com.echoledger.mobile.ui.v2.live.V2RecordingPill(
                com.echoledger.mobile.recording.PillState(
                    elapsedMs = 100_000,
                    paused = true,
                    mode = com.echoledger.mobile.recording.PillState.Mode.MENU
                ),
                0L,
                title = "عمر · WhatsApp",
                onEvent = {},
                share = ShareCapture(hidden) {}
            )
        }
    }

    /** The classic design's open pill: the same switch in its header, the line at its bottom, the outline. */
    @Test
    fun classicPill() = bothWays("classic-pill") {
        PillToolbar(
            com.echoledger.mobile.recording.PillState(elapsedMs = 100_000, mode = com.echoledger.mobile.recording.PillState.Mode.MENU),
            share = ShareCapture(hidden) {}
        )
    }

    /** Android 15 and later: the line says only "Private · Change", quietly (until M1 and M2 pass); Change opens Privacy & data. */
    @Test
    @Config(sdk = [35])
    fun captionsAndroid15() = bothWays("captions-android15") {
        CaptionPanelBody(CaptionFeed(english), "EN", CaptionStyle(), 300.dp, false, { _, _ -> }, {}, {}, share = ShareCapture(hidden) {})
    }

    /** Live Translate's box over a game, with its toolbar open, hidden and then shown (the toolbar's own switch). */
    @Test
    fun liveTranslate() {
        ShadowSettings.setCanDrawOverlays(true)
        show { Box(Modifier.fillMaxSize().background(backdrop)) }
        for ((app, colour) in listOf("light-app" to LIGHT_APP, "dark-app" to DARK_APP)) {
            for (h in listOf(true, false)) {
                ShareGuard.setCaptureHidden(LiveWindow.TRANSLATE, h)
                backdrop = colour
                compose.waitForIdle()
                val overlay = openTranslate()
                try {
                    shadowOf(Looper.getMainLooper()).idleFor(java.time.Duration.ofMillis(100))
                    compose.waitForIdle()
                    captureScreenRoboImage(File(out, "live-translate-${if (h) "private" else "visible"}-$app-en.png"))
                } finally {
                    overlay.hideAll()
                }
            }
        }
    }

    /** Live Translate's windows as a game shows them: the box with a line of text, its grip and its toolbar. */
    private fun openTranslate(): TranslateOverlay = TranslateOverlay(app, subtitles = false, actions = Quiet).also {
        check(it.show(null, 0.8f, showGrip = true))
        it.style(16, 2, BoxBackground.DARK, showOriginal = false, language = "en", opacity = 0.8f)
        it.show(TranslateFeed(text = "Hold the bridge, they are coming from the left."), visibleText = true, waiting = false, notice = null)
        it.showToolbar()
    }

    /** Privacy & data: the note on Private windows. */
    private fun privacy(name: String) {
        show {
            val settings by vm.settings.collectAsState()
            EchoV2Theme(darkTheme = dark, language = language) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    PrivacyPage(settings, vm::updateSettings, null, {}, {})
                }
            }
        }
        for ((l, d) in listOf(EchoLanguage.English to false, EchoLanguage.English to true, EchoLanguage.Urdu to false)) {
            language = l
            dark = d
            compose.waitForIdle()
            val variant = "${if (d) "dark" else "light"}-${if (l == EchoLanguage.Urdu) "ur" else "en"}"
            compose.onRoot().captureRoboImage(File(out, "$name-$variant.png"))
        }
    }

    /** Android 15 (the S25): Private windows leave screenshots working. */
    @Test
    @Config(sdk = [35])
    fun privacyOnAndroid15() {
        vm.updateSettings { it.copy(consentAcknowledged = true) }
        pumpUntil("stored") { vm.settings.value.consentAcknowledged }
        privacy("privacy-android15")
    }

    /** Android 14: the note that says Private windows block screenshots. */
    @Test
    fun privacyOnAndroid14() {
        vm.updateSettings { it.copy(consentAcknowledged = true) }
        pumpUntil("stored") { vm.settings.value.consentAcknowledged }
        privacy("privacy-android14")
    }

    private object Quiet : TranslateBoxActions {
        override fun onGripTap() = Unit

        override fun onDone() = Unit

        override fun onTouched() = Unit

        override fun onPause() = Unit

        override fun onResume() = Unit

        override fun onHide() = Unit

        override fun onStop() = Unit

        override fun onTextSize(step: Int) = Unit

        override fun onOpacity(step: Float) = Unit

        override fun onToggleOriginal() = Unit

        override fun onLanguage() = Unit

        override fun onPlaced(placement: com.echoledger.mobile.translate.BoxPlacement) = Unit
    }

    private companion object {
        val LIGHT_APP = Color(0xFFF4F4F2)
        val DARK_APP = Color(0xFF141416)
    }
}
