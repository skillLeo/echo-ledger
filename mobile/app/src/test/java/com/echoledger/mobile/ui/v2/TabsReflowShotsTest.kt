package com.echoledger.mobile.ui.v2

import android.content.res.Configuration
import androidx.compose.foundation.layout.Box
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.test.hasText
import androidx.compose.ui.unit.Density
import com.echoledger.mobile.R
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.awaitAppIcons
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.help.FixtureHelpSource
import com.echoledger.mobile.ui.v2.help.V2HelpScreen
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.workspace.V2WorkspaceScreen
import com.echoledger.mobile.util.FixedClockRule
import com.github.takahirom.roborazzi.captureScreenRoboImage
import java.io.File
import org.junit.Rule
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * The two other pages with the shared tab row (EchoTabs), which the recording page's fit-or-scroll change (S7) also
 * lays out: Help (Guides · What's new · Contact) and a project's page (its five tabs), in English and Urdu, light and
 * dark, and at the largest text. Written to docs/design/screens/phone/tabs-reflow when recording; the build before the
 * change writes the before-*.png there, this one the after-*.png.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w393dp-h852dp-xhdpi")
class TabsReflowShotsTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/tabs-reflow")
    private val record = System.getProperty("roborazzi.test.record") == "true"
    private val stage =
        if (runCatching { Class.forName("com.echoledger.mobile.ui.v2.library.ScriptMenuKt") }.isSuccess) "after" else "before"

    private var scale by mutableFloatStateOf(1f)
    private var dark by mutableStateOf(false)
    private var language by mutableStateOf(EchoLanguage.English)
    private var round by mutableIntStateOf(0)

    /** Dates on the page ("Oct 20", the last report) are the same on every day the test runs. */
    @get:Rule
    val clock = FixedClockRule()

    private val variants = listOf(
        Triple(false, EchoLanguage.English, 1f),
        Triple(true, EchoLanguage.English, 1f),
        Triple(false, EchoLanguage.Urdu, 1f),
        Triple(true, EchoLanguage.Urdu, 1f),
        Triple(false, EchoLanguage.English, 2f),
        Triple(false, EchoLanguage.Urdu, 2f)
    )

    private fun page(content: @Composable () -> Unit) = show {
        val base = LocalContext.current
        val config = LocalConfiguration.current
        val context = remember(scale) { base.createConfigurationContext(Configuration(config).apply { fontScale = scale }) }
        CompositionLocalProvider(LocalDensity provides Density(context), LocalConfiguration provides context.resources.configuration) {
            key(round) {
                EchoV2Theme(darkTheme = dark, language = language) {
                    CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) { Box { content() } }
                }
            }
        }
    }

    private fun each(name: String, ready: () -> Unit = {}) {
        variants.forEach { (d, l, s) ->
            dark = d
            language = l
            scale = s
            round++
            compose.waitForIdle()
            ready()
            awaitAppIcons()
            compose.waitForIdle()
            val variant = "${if (d) "dark" else "light"}-${if (l == EchoLanguage.Urdu) "ur" else "en"}${if (s > 1f) "-200" else ""}"
            if (record) captureScreenRoboImage(File(out, "$stage-$name-$variant.png"))
        }
    }

    @Test
    fun help() {
        val source = FixtureHelpSource(lastReport = "2026-11-17T05:42:00+00:00")
        page { V2HelpScreen(source, onPhoneCheck = {}, onBack = {}) }
        each("help")
    }

    @Test
    fun aProjectsPage() {
        WorkspaceFixtures.serve(server, vm, app)
        page {
            V2WorkspaceScreen(vm, WorkspaceFixtures.PROJECT, onBack = {}, onOpenProject = {}, onOpenRecording = {}, onOpenAt = { _, _ -> })
        }
        each("project") {
            pumpUntil("the project's recordings") {
                compose.onAllNodes(hasText("Payment terms for the March shipment", substring = true)).fetchSemanticsNodes().isNotEmpty()
            }
            // The filing rules load on their own, after the page.
            val rule = V2Testing.resources(language).getString(R.string.v2_ws_rule_label_title, "Qureshi")
            pumpUntil("the filing rule") { compose.onAllNodes(hasText(rule)).fetchSemanticsNodes().isNotEmpty() }
        }
    }
}
