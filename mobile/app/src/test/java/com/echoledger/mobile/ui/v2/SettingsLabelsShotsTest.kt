package com.echoledger.mobile.ui.v2

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.test.performScrollTo
import com.echoledger.mobile.R
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.settings.LabelsPage
import com.echoledger.mobile.ui.v2.settings.V2SettingsRoot
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.ProfileState
import com.echoledger.mobile.ui.v2.shell.UiFlags
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.github.takahirom.roborazzi.captureRoboImage
import java.io.File
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * Settings › Labels (labels_v2) at the S25's size, light and dark, English and Urdu: the Labels row after Appearance on
 * Settings, and its page with Restore default labels and what it does.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w411dp-h891dp-420dpi")
class SettingsLabelsShotsTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/labels")
    private var language by mutableStateOf(EchoLanguage.English)
    private var dark by mutableStateOf(false)
    private var page by mutableStateOf(false)

    @Test
    fun screenshots() {
        val settings = AppSettings(uiFlags = mapOf(UiFlags.LABELS_V2 to true))
        show {
            EchoV2Theme(darkTheme = dark, language = language) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    if (page) {
                        LabelsPage(restore = { emptyList() }, onBack = {})
                    } else {
                        V2SettingsRoot(settings, ProfileState.Loading, true, {}, {}, { _, _ -> }, {}, {})
                    }
                }
            }
        }
        val looks = listOf(EchoLanguage.English, EchoLanguage.Urdu).flatMap { listOf(it to false, it to true) }
        for (p in listOf(false, true)) {
            for ((l, d) in looks) {
                page = p
                language = l
                dark = d
                compose.waitForIdle()
                if (!p) {
                    val labels = V2Testing.resources(l).getString(R.string.v2_set_page_labels)
                    compose.onNode(hasText(labels) and hasClickAction()).performScrollTo()
                    compose.waitForIdle()
                }
                val variant = "${if (d) "dark" else "light"}-${if (l == EchoLanguage.Urdu) "ur" else "en"}"
                compose.onRoot().captureRoboImage(File(out, "settings-labels-${if (p) "page" else "row"}-$variant.png"))
            }
        }
    }
}
