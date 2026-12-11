package com.echoledger.mobile.ui.v2

import android.os.Looper
import android.view.WindowManager
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.test.onRoot
import com.echoledger.mobile.core.ShareGuard
import com.echoledger.mobile.data.CaptionStyle
import com.echoledger.mobile.overlay.CaptionFeed
import com.echoledger.mobile.overlay.CaptionLine
import com.echoledger.mobile.overlay.CaptionPanel
import com.echoledger.mobile.overlay.FloatingWindow
import com.echoledger.mobile.recording.PillState
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.settings.PrivacyPage
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.github.takahirom.roborazzi.captureRoboImage
import com.github.takahirom.roborazzi.captureScreenRoboImage
import java.io.File
import kotlinx.coroutines.flow.MutableStateFlow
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
 * MOM-02's pictures (docs/design/screens/phone/mom-02), at the S25's size: Privacy & data as Android 15 shows it, the
 * line the 2.1 update adds on Android 14 and older where it turned Hide live words off, and the captions panel with its
 * "Screenshots are blocked" note (Android 14, the switch on), each light and dark in English, and in Urdu.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w411dp-h891dp-420dpi")
class ScreenSharePrivacyShotsTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/mom-02")
    private var language by mutableStateOf(EchoLanguage.English)
    private var dark by mutableStateOf(false)

    @After
    fun forget() = ShareGuard.resetForTest()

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

    /** What the S25 shows: Hide live words on, with the line that says screenshots keep working. */
    @Test
    @Config(sdk = [35])
    fun privacyOnAndroid15() {
        vm.updateSettings { it.copy(consentAcknowledged = true) }
        pumpUntil("stored") { vm.settings.value.consentAcknowledged }
        privacy("privacy-android15")
    }

    /** Android 14 after the update turned the switch off: the line that says so, under the switch. */
    @Test
    fun privacyOnAndroid14AfterTheUpdate() {
        vm.updateSettings { it.copy(consentAcknowledged = true, liveWordsTurnedOff = true) }
        pumpUntil("stored") { vm.settings.value.liveWordsTurnedOff }
        privacy("privacy-android14-turned-off")
    }

    /** The captions panel over an app, on Android 14 with Hide live words on: its note says screenshots are blocked. */
    private fun captions(name: String, backdrop: Color, lines: List<CaptionLine>) {
        // The setting itself: the stored one (off by default on Android 14) would put the switch back as the app starts.
        vm.updateSettings { it.copy(hideLiveWords = true) }
        pumpUntil("Hide live words on") { vm.settings.value.hideLiveWords }
        ShareGuard.setHideLive(true)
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
            assertTrue("its note is shown", ShareGuard.blocksScreenshots(ShareGuard.hideLive.value, ShareGuard.detectsShares()))
            captureScreenRoboImage(File(out, "$name.png"))
        } finally {
            panel.hide()
        }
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
