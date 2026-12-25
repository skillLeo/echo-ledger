package com.echoledger.mobile.ui.v2

import android.content.res.Configuration
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.unit.Density
import com.echoledger.mobile.R
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.awaitAppIcons
import com.echoledger.mobile.ui.v2.components.EchoBottomBar
import com.echoledger.mobile.ui.v2.components.EchoDestination
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.settings.BottomBarPage
import com.echoledger.mobile.ui.v2.shell.BarCount
import com.echoledger.mobile.ui.v2.shell.BottomBar
import com.echoledger.mobile.ui.v2.shell.BottomBarMoreRows
import com.echoledger.mobile.ui.v2.shell.EchoRecordButton
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.V2Tab
import com.echoledger.mobile.ui.v2.shell.barDestination
import com.echoledger.mobile.ui.v2.shell.barWords
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.github.takahirom.roborazzi.captureScreenRoboImage
import java.io.File
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * Pictures of the phone's bottom bar with `sidebar_custom` (2.0.0-cg): Settings › Bottom bar with today's four tabs and
 * with the person's own three, More's rows, and the bar itself (four tabs, Record and More; and three tabs with More
 * carrying Activity's number), in English and Urdu, light and dark, and the bar at the largest text. Written to
 * docs/design/screens/phone/bottom-bar when recording.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w393dp-h852dp-xhdpi")
class BottomBarShotsTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/bottom-bar")
    private val record = System.getProperty("roborazzi.test.record") == "true"

    private var scale by mutableFloatStateOf(1f)
    private var dark by mutableStateOf(false)
    private var language by mutableStateOf(EchoLanguage.English)
    private var round by mutableIntStateOf(0)

    private val variants = listOf(
        Triple(false, EchoLanguage.English, 1f),
        Triple(true, EchoLanguage.English, 1f),
        Triple(false, EchoLanguage.Urdu, 1f),
        Triple(true, EchoLanguage.Urdu, 1f)
    )

    private fun page(content: @Composable () -> Unit) = show {
        val base = LocalContext.current
        val config = LocalConfiguration.current
        val context = remember(scale) { base.createConfigurationContext(Configuration(config).apply { fontScale = scale }) }
        CompositionLocalProvider(LocalDensity provides Density(context), LocalConfiguration provides context.resources.configuration) {
            key(round) {
                EchoV2Theme(darkTheme = dark, language = language) {
                    CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                        Box(Modifier.fillMaxSize().background(EchoV2.colors.bgCanvas)) { content() }
                    }
                }
            }
        }
    }

    private fun each(name: String, sizes: List<Triple<Boolean, EchoLanguage, Float>> = variants) {
        sizes.forEach { (d, l, s) ->
            dark = d
            language = l
            scale = s
            round++
            compose.waitForIdle()
            awaitAppIcons()
            compose.waitForIdle()
            val variant = "${if (d) "dark" else "light"}${if (l == EchoLanguage.Urdu) "-ur" else ""}${if (s > 1f) "-200" else ""}"
            if (record) captureScreenRoboImage(File(out, "$name-$variant.png"))
        }
    }

    /** The bar at the foot of a blank page, as the shell draws it. */
    @Composable
    private fun bar(tabs: List<V2Tab>, selected: String, moreCount: Int = 0) {
        val words = barWords()
        val more = V2Testing.resources(language).getString(R.string.v2_bar_more)
        Column(Modifier.fillMaxSize(), verticalArrangement = androidx.compose.foundation.layout.Arrangement.Bottom) {
            EchoBottomBar(
                destinations = tabs.map { barDestination(it, words) } + EchoDestination(
                    BottomBar.MORE,
                    more,
                    EchoIcons.MoreTabs,
                    badge = moreCount,
                    badgeName = "$more, $moreCount"
                ),
                selectedKey = selected,
                onSelect = {},
                centreAt = (tabs.size + 1) / 2,
                centre = { EchoRecordButton(recording = false, onTap = {}, onLongPress = {}) }
            )
        }
    }

    @Test
    fun settingsPage() {
        page { BottomBarPage(BottomBar.DEFAULT, onChoose = {}, onBack = {}) }
        each("settings-default")
    }

    @Test
    fun settingsPageWithOwnTabs() {
        page { BottomBarPage(listOf("ask", "activity", "projects"), onChoose = {}, onBack = {}) }
        each("settings-own")
    }

    @Test
    fun moreSheet() {
        page {
            Column(Modifier.fillMaxSize(), verticalArrangement = androidx.compose.foundation.layout.Arrangement.Bottom) {
                Column(Modifier.fillMaxWidth().background(EchoV2.colors.bgOverlay)) {
                    BottomBarMoreRows(
                        listOf(V2Tab.Library, V2Tab.Live, V2Tab.Activity),
                        barWords(),
                        BarCount(6, "Activity, 6 need you"),
                        onOpen = {},
                        onEdit = {}
                    )
                }
            }
        }
        each("more-rows")
    }

    @Test
    fun theBar() {
        page { bar(V2Tab.Bar, V2Tab.Library.name) }
        each("bar-four", variants + Triple(false, EchoLanguage.English, 2f) + Triple(false, EchoLanguage.Urdu, 2f))
    }

    @Test
    fun theBarWithMoreLit() {
        page { bar(listOf(V2Tab.Ask, V2Tab.Projects, V2Tab.Live), BottomBar.MORE, moreCount = 6) }
        each("bar-three-more")
    }
}
