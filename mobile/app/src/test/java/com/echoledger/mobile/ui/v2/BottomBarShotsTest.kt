package com.echoledger.mobile.ui.v2

import android.content.res.Configuration
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.unit.Density
import com.echoledger.mobile.R
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.awaitAppIcons
import com.echoledger.mobile.ui.v2.components.EchoBottomBar
import com.echoledger.mobile.ui.v2.components.EchoSheetContent
import com.echoledger.mobile.ui.v2.components.EchoTopBar
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.settings.BottomBarPage
import com.echoledger.mobile.ui.v2.shell.AccountButton
import com.echoledger.mobile.ui.v2.shell.AccountEntry
import com.echoledger.mobile.ui.v2.shell.BarCount
import com.echoledger.mobile.ui.v2.shell.BottomBar
import com.echoledger.mobile.ui.v2.shell.BottomBarMoreRows
import com.echoledger.mobile.ui.v2.shell.EchoRecordButton
import com.echoledger.mobile.ui.v2.shell.LocalAccountEntry
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.LocalMoreEntry
import com.echoledger.mobile.ui.v2.shell.MoreEntry
import com.echoledger.mobile.ui.v2.shell.V2Tab
import com.echoledger.mobile.ui.v2.shell.barDestination
import com.echoledger.mobile.ui.v2.shell.barWords
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import com.github.takahirom.roborazzi.captureScreenRoboImage
import java.io.File
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * Pictures of the phone's bottom bar with `sidebar_custom` (2.0.0-cg): Settings › Bottom bar with today's four tabs and
 * with the person's own three; the bar with four, three (Activity's number on its tab) and one tab, Record always in the
 * middle; a main screen's top bar with More's dots carrying Activity's number; and More's sheet opened from them. In
 * English and Urdu, light and dark, and at the largest text. Written to docs/design/screens/phone/bottom-bar when
 * recording.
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

    /** The bar at the foot of a blank page, as the shell draws it; Activity's tab with its number, red when [failed]. */
    @Composable
    private fun bar(tabs: List<V2Tab>, selected: V2Tab, failed: Boolean = false) {
        val words = barWords()
        Column(Modifier.fillMaxSize(), verticalArrangement = Arrangement.Bottom) {
            EchoBottomBar(
                destinations = tabs.map { t ->
                    val d = barDestination(t, words)
                    if (t == V2Tab.Activity) d.copy(badge = 6, badgeName = "Activity, 6", badgeFailed = failed) else d
                },
                selectedKey = selected.name,
                onSelect = {},
                centreAt = (tabs.size + 1) / 2,
                centre = { EchoRecordButton(recording = false, onTap = {}, onLongPress = {}) }
            )
        }
    }

    /** A main screen's top bar (Projects) with More's dots carrying Activity's number, then the avatar; the bar below. */
    @Composable
    private fun mainScreen(failed: Boolean = false) {
        val r = V2Testing.resources(language)
        val counted = r.getString(R.string.v2_bar_more_counted, r.getQuantityString(R.plurals.v2_nav_activity_n, 6, 6))
        CompositionLocalProvider(
            LocalMoreEntry provides MoreEntry(6, counted, failed) {},
            LocalAccountEntry provides AccountEntry("SK", "Sam Khan") {}
        ) {
            Column(Modifier.fillMaxSize()) {
                EchoTopBar(r.getString(R.string.v2_nav_projects), large = true) { AccountButton() }
                Box(Modifier.weight(1f)) { bar(V2Tab.Bar, V2Tab.Projects) }
            }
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

    /** More's sheet as it opens from the dots: the window's scrim, and the sheet's own surface (EchoBottomSheet's). */
    @Test
    fun moreSheet() {
        page {
            mainScreen()
            Box(Modifier.fillMaxSize().background(Color.Black.copy(alpha = 0.32f)))
            Box(Modifier.fillMaxSize(), contentAlignment = Alignment.BottomCenter) {
                EchoSheetContent(V2Testing.resources(language).getString(R.string.v2_bar_more), onClose = {}) {
                    Column(Modifier.padding(bottom = EchoTokens.Space.s8)) {
                        BottomBarMoreRows(listOf(V2Tab.Activity), barWords(), BarCount(6, "Activity, 6"), onOpen = {}, onEdit = {})
                    }
                }
            }
        }
        each("more-rows")
    }

    @Test
    fun theDots() {
        page { mainScreen() }
        each("top-dots", variants + Triple(false, EchoLanguage.English, 2f) + Triple(false, EchoLanguage.Urdu, 2f))
    }

    /** Something failed: the number is red, as the bell's, on the dots and on Activity's tab. */
    @Test
    fun theDotsWhenSomethingFailed() {
        page { mainScreen(failed = true) }
        each("top-dots-failed", variants.take(2))
    }

    @Test
    fun theBarWhenSomethingFailed() {
        page { bar(listOf(V2Tab.Library, V2Tab.Activity, V2Tab.Projects), V2Tab.Library, failed = true) }
        each("bar-failed", variants.take(2))
    }

    @Test
    fun theBar() {
        page { bar(V2Tab.Bar, V2Tab.Library) }
        each("bar-four", variants + Triple(false, EchoLanguage.English, 2f) + Triple(false, EchoLanguage.Urdu, 2f))
    }

    @Test
    fun theBarWithThree() {
        page { bar(listOf(V2Tab.Ask, V2Tab.Activity, V2Tab.Projects), V2Tab.Ask) }
        each("bar-three", variants + Triple(false, EchoLanguage.English, 2f) + Triple(false, EchoLanguage.Urdu, 2f))
    }

    @Test
    fun theBarWithOne() {
        page { bar(listOf(V2Tab.Library), V2Tab.Library) }
        each("bar-one")
    }
}
