package com.echoledger.mobile.ui.v2

import android.os.Looper
import android.view.WindowManager
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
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
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.dp
import com.echoledger.mobile.R
import com.echoledger.mobile.core.LiveWindow
import com.echoledger.mobile.core.ShareGuard
import com.echoledger.mobile.data.CaptionStyle
import com.echoledger.mobile.overlay.CaptionFeed
import com.echoledger.mobile.overlay.CaptionLine
import com.echoledger.mobile.overlay.CaptionPanel
import com.echoledger.mobile.overlay.FloatingWindow
import com.echoledger.mobile.recording.PillState
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.assist.AssistCard
import com.echoledger.mobile.ui.v2.assist.AssistMessage
import com.echoledger.mobile.ui.v2.assist.LiveMode
import com.echoledger.mobile.ui.v2.assist.V2AssistCardV2
import com.echoledger.mobile.ui.v2.components.ShareCapture
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.settings.PrivacyPage
import com.echoledger.mobile.ui.v2.settings.SHARE_DECIDES_TAG
import com.echoledger.mobile.ui.v2.settings.shareRowTag
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.github.takahirom.roborazzi.captureRoboImage
import com.github.takahirom.roborazzi.captureScreenRoboImage
import java.io.File
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.runBlocking
import org.junit.After
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode
import org.robolectric.shadow.api.Shadow
import org.robolectric.shadows.ShadowSettings
import org.robolectric.shadows.ShadowWindowManagerImpl

/**
 * MOM-02's pictures (docs/design/screens/phone/mom-02), at the S25's size: Privacy & data as Android 15 shows it (the note
 * on Private windows, CA-A4), and the captions panel with its "Screenshots are blocked" note (Android 14, Private by
 * default), each light and dark in English, and in Urdu. V23-12's (phone/v23-12): with `ca_privacy_v2`, the account's
 * switch with its one short line ("Applies from your next call." under it during a call) and the windows' rows, Learn
 * more under them, and the Assistant card Private by the account's switch ("Private · set for your account · Change"),
 * light and dark, English and Urdu.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w411dp-h891dp-420dpi")
class ScreenSharePrivacyShotsTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/mom-02")
    private var language by mutableStateOf(EchoLanguage.English)
    private var dark by mutableStateOf(false)

    @After
    fun forget() = ShareGuard.resetForTest()

    private val v2312 = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/v23-12")

    private fun privacy(name: String, dir: File = out, scrollTo: String? = null, all: Boolean = false, scale: Float = 1f) {
        show {
            val settings by vm.settings.collectAsState()
            val density = LocalDensity.current
            CompositionLocalProvider(LocalDensity provides Density(density.density, fontScale = density.fontScale * scale)) {
                EchoV2Theme(darkTheme = dark, language = language) {
                    CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                        PrivacyPage(settings, vm::updateSettings, null, {}, {}, onLearnMore = {})
                    }
                }
            }
        }
        val variants = listOf(EchoLanguage.English to false, EchoLanguage.English to true, EchoLanguage.Urdu to false) +
            if (all) listOf(EchoLanguage.Urdu to true) else emptyList()
        for ((l, d) in variants) {
            language = l
            dark = d
            compose.waitForIdle()
            scrollTo?.let { compose.onNodeWithTag(it).performScrollTo() }
            compose.waitForIdle()
            val variant = "${if (d) "dark" else "light"}-${if (l == EchoLanguage.Urdu) "ur" else "en"}"
            compose.onRoot().captureRoboImage(File(dir, "$name-$variant.png"))
        }
    }

    /**
     * V23-12: in a call, the account's switch on, the recording controls open as the account set them and the captions
     * shown by the person; the card is not open. Android 14, so the line that the switch decides shows.
     */
    @Test
    fun privacyAccountRows() {
        vm.updateSettings { it.copy(consentAcknowledged = true, accountPrivateCalls = true, privateCallsMigrated = true) }
        pumpUntil("stored") { vm.settings.value.accountPrivateCalls == true }
        ShareGuard.setAccountDefault(private = true, kept = true)
        inCall()
        privacy("privacy-account-rows", v2312, scrollTo = shareRowTag(LiveWindow.ASSIST), all = true)
    }

    /** A call with the recording controls open as the account set them and the captions shown by the person. */
    private fun inCall() {
        ShareGuard.setCall(true)
        ShareGuard.opened(LiveWindow.PILL)
        ShareGuard.opened(LiveWindow.CAPTIONS)
        ShareGuard.toggleCapture(LiveWindow.CAPTIONS)
    }

    /** V23-12, Android 14: under the rows, the line that the switch decides there (screenshots blocked while one is open). */
    @Test
    fun privacyAndroid14Line() {
        vm.updateSettings { it.copy(consentAcknowledged = true, accountPrivateCalls = true, privateCallsMigrated = true) }
        pumpUntil("stored") { vm.settings.value.accountPrivateCalls == true }
        ShareGuard.setAccountDefault(private = true, kept = true)
        privacy("privacy-android14-line", v2312, scrollTo = SHARE_DECIDES_TAG, all = true)
    }

    /** V23-12: a small phone (320 dp) at the largest text, the rows during a call. */
    @Test
    @Config(qualifiers = "w320dp-h640dp-320dpi")
    fun privacyAccountRowsSmallLargeText() {
        vm.updateSettings { it.copy(consentAcknowledged = true, accountPrivateCalls = true, privateCallsMigrated = true) }
        pumpUntil("stored") { vm.settings.value.accountPrivateCalls == true }
        ShareGuard.setAccountDefault(private = true, kept = true)
        inCall()
        privacy("privacy-account-rows-small-200", v2312, scrollTo = shareRowTag(LiveWindow.ASSIST), all = true, scale = 2f)
        // Under its name (the card isn't open), its state starts where the name does (the last picture is Urdu's).
        val title = V2Testing.resources(EchoLanguage.Urdu).getString(com.echoledger.mobile.R.string.share_row_card)
        val name = compose.onNode(
            androidx.compose.ui.test.hasText(title) and
                androidx.compose.ui.test.hasAnyAncestor(androidx.compose.ui.test.hasTestTag(shareRowTag(LiveWindow.ASSIST))),
            useUnmergedTree = true
        ).fetchSemanticsNode().boundsInRoot
        val value = compose.onNodeWithTag(com.echoledger.mobile.ui.v2.settings.shareValueTag(LiveWindow.ASSIST), useUnmergedTree = true)
            .fetchSemanticsNode().boundsInRoot
        // Urdu reads from the right: there the two start at the right.
        assertTrue("\"Private\" in line with the name: $value under $name", kotlin.math.abs(value.right - name.right) <= 1f)
    }

    /**
     * V23-12, Android 15 and later: the recording pill's line, for 2 s after its switch changes: only "Private · Change"
     * until the phone is checked there (Privacy & data says the rest), over a light and a dark app.
     */
    private fun pillLine(suffix: String, language: EchoLanguage) {
        ShareGuard.setAccountDefault(private = true, kept = true)
        var hidden by mutableStateOf(false)
        var backdrop by mutableStateOf(Color(0xFFF4F4F2))
        show {
            Box(Modifier.fillMaxSize().background(backdrop)) {
                Box(Modifier.testTag("shot").padding(12.dp)) {
                    EchoV2Theme(darkTheme = true, language = language) {
                        com.echoledger.mobile.ui.v2.live.V2RecordingPill(
                            PillState(mode = PillState.Mode.PILL, elapsedMs = 754_000, call = true, who = "Omar"),
                            0,
                            null,
                            {},
                            share = ShareCapture(hidden, LiveWindow.PILL) {}
                        )
                    }
                }
            }
        }
        compose.waitForIdle()
        compose.mainClock.autoAdvance = false
        hidden = true
        // The flip reaches composition now; the clock stays still, so the 2 s line stays.
        androidx.compose.runtime.snapshots.Snapshot.sendApplyNotifications()
        compose.mainClock.advanceTimeBy(300)
        compose.onNodeWithText(app.getString(R.string.share_change)).assertExists()
        compose.onAllNodesWithText(app.getString(R.string.share_set_for_account), substring = true).assertCountEquals(0)
        for ((name, colour) in listOf("light-app" to Color(0xFFF4F4F2), "dark-app" to Color(0xFF141416))) {
            backdrop = colour
            compose.mainClock.advanceTimeBy(100)
            compose.onNodeWithTag("shot").captureRoboImage(File(v2312, "pill-line-android15-$name$suffix.png"))
        }
    }

    @Test
    @Config(sdk = [35])
    fun pillLineAndroid15() = pillLine("-en", EchoLanguage.English)

    @Test
    @Config(sdk = [35], qualifiers = "ur-ldrtl-w411dp-h891dp-420dpi")
    fun pillLineAndroid15Urdu() = pillLine("-ur", EchoLanguage.Urdu)

    /**
     * V23-12, Android 15: the switch turned on for the person (its one-time notice is Library's, not repeated over the
     * switch here), what isn't checked on this phone yet, and Learn more under it.
     */
    @Test
    @Config(sdk = [35])
    fun privacyLearnMore() {
        vm.updateSettings {
            it.copy(consentAcknowledged = true, accountPrivateCalls = true, privateCallsMigrated = true, privateCallsNotice = true)
        }
        pumpUntil("stored") { vm.settings.value.privateCallsNotice }
        ShareGuard.setAccountDefault(private = true, kept = true)
        privacy("privacy-learn-more", v2312, scrollTo = com.echoledger.mobile.ui.v2.settings.PRIVACY_LEARN_MORE_TAG, all = true)
    }

    /** V23-12: the Assistant card, Private by the account's switch, over a light and a dark app. */
    private fun accountCard(suffix: String, language: EchoLanguage, question: String, answer: String) {
        ShareGuard.setAccountDefault(private = true, kept = true)
        val state = AssistCard.reduce(
            listOf(
                AssistMessage.Ready("s1", LiveMode.Balanced, emptyList(), false, null, rewrites = listOf("shorter", "detailed", "deeper")),
                AssistMessage.Turn("t1", other = true, text = question, final = true),
                AssistMessage.SuggestionStart(
                    "g1",
                    "t1",
                    com.echoledger.mobile.ui.v2.assist.SuggestionKind.Answer,
                    speculative = false,
                    replaces = null,
                    mode = LiveMode.Balanced,
                    draft = false
                ),
                AssistMessage.Token("g1", answer),
                AssistMessage.SuggestionEnd("g1", com.echoledger.mobile.ui.v2.assist.EndStatus.Done)
            )
        )
        var backdrop by mutableStateOf(Color(0xFFF4F4F2))
        show {
            Box(Modifier.fillMaxSize().background(backdrop)) {
                Box(Modifier.testTag("shot").width(411.dp).padding(12.dp)) {
                    EchoV2Theme(darkTheme = true, language = language) {
                        V2AssistCardV2(state, {}, {}, {}, {}, {}, share = ShareCapture(hidden = true, LiveWindow.ASSIST) {})
                    }
                }
            }
        }
        val reason = app.getString(R.string.share_private_for_account)
        compose.onNodeWithText(reason, substring = true).assertExists()
        for ((name, colour) in listOf("light-app" to Color(0xFFF4F4F2), "dark-app" to Color(0xFF141416))) {
            backdrop = colour
            compose.waitForIdle()
            compose.onNodeWithTag("shot").captureRoboImage(File(v2312, "card-account-$name$suffix.png"))
        }
    }

    @Test
    fun cardAccount() = accountCard(
        "-en",
        EchoLanguage.English,
        "Can you hold the rate at 4,200 per carton?",
        "Yes, 4,200 holds for sixty cartons if payment stays at 45 days."
    )

    @Test
    @Config(qualifiers = "ur-ldrtl-w411dp-h891dp-420dpi")
    fun cardAccountUrdu() = accountCard(
        "-ur",
        EchoLanguage.Urdu,
        "کیا آپ 4,200 کا ریٹ رکھ سکتے ہیں؟",
        "جی، 4,200 کا ریٹ ساٹھ کارٹن پر برقرار ہے اگر ادائیگی 45 دن میں ہو۔"
    )

    /** What the S25 shows: the note that says Private windows leave screenshots working. */
    @Test
    @Config(sdk = [35])
    fun privacyOnAndroid15() {
        vm.updateSettings { it.copy(consentAcknowledged = true) }
        pumpUntil("stored") { vm.settings.value.consentAcknowledged }
        privacy("privacy-android15")
    }

    /** The captions panel over an app, on Android 14, Private (as every call starts): its note says screenshots are blocked. */
    private fun captions(name: String, backdrop: Color, lines: List<CaptionLine>) {
        // The panel opens only with "Display over other apps" allowed (Robolectric's default is not).
        ShadowSettings.setCanDrawOverlays(true)
        show { Box(Modifier.fillMaxSize().background(backdrop)) }
        val panel = CaptionPanel(app, MutableStateFlow(CaptionFeed(lines)), MutableStateFlow(PillState()), CaptionStyle(), {}, {}, {})
        panel.show()
        try {
            shadowOf(Looper.getMainLooper()).idleFor(java.time.Duration.ofMillis(200))
            compose.waitForIdle()
            // The panel's own window must be on screen, or the picture is only the backdrop.
            val windows = Shadow.extract<ShadowWindowManagerImpl>(app.getSystemService(WindowManager::class.java)).views
            val titles = windows.map { (it.layoutParams as? WindowManager.LayoutParams)?.title?.toString() }
            assertTrue("the captions panel is on screen: $titles", FloatingWindow.CAPTIONS.title in titles)
            val panelWindow = windows.first { window ->
                (window.layoutParams as? WindowManager.LayoutParams)?.title?.toString() == FloatingWindow.CAPTIONS.title
            }
            val words = texts(panelWindow)
            assertTrue("its note is on screen: $words", app.getString(R.string.cc_captions_no_screenshots) in words)
            captureScreenRoboImage(File(out, "$name.png"))
        } finally {
            panel.hide()
        }
    }

    /** The words a floating window shows (as PrivateWindowsTest's captionTexts). */
    private fun texts(window: android.view.View): List<String> {
        val root = (window as android.view.ViewGroup).getChildAt(0) as androidx.compose.ui.node.RootForTest
        val texts = mutableListOf<String>()
        fun walk(node: androidx.compose.ui.semantics.SemanticsNode) {
            val key = androidx.compose.ui.semantics.SemanticsProperties.Text
            if (key in node.config) node.config[key].forEach { texts += it.text }
            node.children.forEach(::walk)
        }
        walk(root.semanticsOwner.unmergedRootSemanticsNode)
        return texts
    }

    private val english = listOf(CaptionLine("Omar", "Can you send the proforma today?"), CaptionLine("You", "Yes, before five."))

    @Test
    fun captionsNoteLight() = captions("captions-note-light-en", Color(0xFFF4F4F2), english)

    @Test
    fun captionsNoteDark() = captions("captions-note-dark-en", Color(0xFF141416), english)

    @Test
    @Config(qualifiers = "ur-ldrtl-w411dp-h891dp-420dpi")
    fun captionsNoteUrdu() = captions(
        "captions-note-dark-ur",
        Color(0xFF141416),
        listOf(CaptionLine("عمر", "کیا آپ آج پروفارما بھیج سکتے ہیں؟"), CaptionLine("آپ", "جی، پانچ بجے سے پہلے۔"))
    )
}
