package com.echoledger.mobile.ui.v2

import android.app.Application
import android.content.res.Configuration
import android.view.ViewGroup
import androidx.activity.ComponentActivity
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.statusBars
import androidx.compose.foundation.layout.statusBarsPadding
import androidx.compose.foundation.layout.windowInsetsTopHeight
import androidx.compose.material3.Scaffold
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
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasScrollToIndexAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performScrollToIndex
import androidx.compose.ui.unit.Density
import androidx.core.graphics.Insets
import androidx.core.view.ViewCompat
import androidx.core.view.WindowCompat
import androidx.core.view.WindowInsetsCompat
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.NamedRef
import com.echoledger.mobile.data.SegmentDto
import com.echoledger.mobile.data.SessionMarkerDto
import com.echoledger.mobile.data.TranscriptSummary
import com.echoledger.mobile.data.ViewCheckDto
import com.echoledger.mobile.ui.ScaffoldBody
import com.echoledger.mobile.ui.v2.library.RecordingHead
import com.echoledger.mobile.ui.v2.library.TranscriptState
import com.echoledger.mobile.ui.v2.library.TranscriptTools
import com.echoledger.mobile.ui.v2.library.V2RecordingContent
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.util.FixedClockRule
import com.github.takahirom.roborazzi.captureScreenRoboImage
import java.io.File
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * The phone's recording page (PLAN_BUGS_PILL section 7) in English and Urdu, light and dark, at the phone's text size and
 * the largest: the page as it opens, scrolled into the transcript (the player stays at the bottom), the 1× and Script
 * menus, and the top of the page as the app shows it, under a status bar. Written to
 * docs/design/screens/phone/recording-page when recording; the build before the change writes the before-*.png there,
 * this one the after-*.png.
 */
@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w393dp-h852dp-xhdpi", application = Application::class)
class RecordingPageShotsTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    /** A day in the recording's year: another year's is said with its year, and the top of the page gets higher. */
    @get:Rule
    val clock = FixedClockRule()

    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/recording-page")
    private val record = System.getProperty("roborazzi.test.record") == "true"
    private val stage =
        if (runCatching { Class.forName("com.echoledger.mobile.ui.v2.library.ScriptMenuKt") }.isSuccess) "after" else "before"

    private var scale by mutableFloatStateOf(1f)
    private var dark by mutableStateOf(false)
    private var language by mutableStateOf(EchoLanguage.English)
    private var round by mutableIntStateOf(0)

    private val variants = listOf(
        Triple(false, EchoLanguage.English, 1f),
        Triple(true, EchoLanguage.English, 1f),
        Triple(false, EchoLanguage.Urdu, 1f),
        Triple(true, EchoLanguage.Urdu, 1f),
        Triple(false, EchoLanguage.English, 2f),
        Triple(false, EchoLanguage.Urdu, 2f)
    )

    private fun variantName(d: Boolean, l: EchoLanguage, s: Float) =
        "${if (d) "dark" else "light"}-${if (l == EchoLanguage.Urdu) "ur" else "en"}${if (s > 1f) "-200" else ""}"

    private val item = LibraryItem(
        id = "01JSESSION",
        sourceDevice = "phone",
        sourceApp = "whatsapp",
        title = "Bilal Traders · shipment and prices",
        client = NamedRef("01JCLIENT0000000000000000A", "Acme Holdings"),
        startedAt = "2026-10-20T10:00:00+00:00",
        durationMs = 1_468_000,
        status = "completed",
        transcript = TranscriptSummary(finalStatus = "completed", finalTranscriptId = "01JTRANSCRIPT", finalLanguage = "ur"),
        updatedAt = "2026-10-20T10:05:00+00:00"
    )

    private val words = listOf(
        "Assalam o alaikum, Bilal sahib.",
        "Walaikum assalam. Shipment kab aayegi?",
        "Next Tuesday, by sea. The documents are ready.",
        "Theek hai. Price wohi rahegi jo pichli dafa thi?",
        "Yes, the same price, and two per cent off for cash."
    )

    private val segments = (0 until 30).map { i ->
        SegmentDto(
            channel = 1 + i % 2,
            speaker = if (i % 2 == 0) "Me" else "Client",
            startMs = 12_000L * i,
            endMs = 12_000L * i + 10_000,
            text = words[i % words.size]
        )
    }

    private var tools by mutableStateOf(TranscriptTools(available = listOf("roman", "urdu"), onFind = {}))

    private fun page(frame: @Composable (@Composable () -> Unit) -> Unit = { it() }) = compose.setContent {
        val base = LocalContext.current
        val config = LocalConfiguration.current
        val context = remember(scale) { base.createConfigurationContext(Configuration(config).apply { fontScale = scale }) }
        CompositionLocalProvider(LocalDensity provides Density(context), LocalConfiguration provides context.resources.configuration) {
            key(round) {
                EchoV2Theme(darkTheme = dark, language = language) {
                    frame { Recording() }
                }
            }
        }
    }

    @Composable
    private fun Recording() = V2RecordingContent(
        item = item,
        transcript = TranscriptState.Lines(segments),
        positionMs = 83_000,
        durationMs = 1_468_000,
        playing = false,
        speed = 1f,
        onPlayPause = {},
        onSeek = {},
        onSpeed = {},
        onShare = {},
        onDelete = {},
        onRetry = {},
        onBack = {},
        onCopy = {},
        onMore = {},
        onRename = {},
        tools = tools,
        head = RecordingHead(
            device = "Galaxy S25 Ultra",
            bookmarks = listOf(SessionMarkerDto("m1", 83_000, "Price")),
            onSkipSilence = {}
        ),
        summary = {},
        ask = {}
    )

    private fun each(name: String, step: () -> Unit = {}) {
        variants.forEach { (d, l, s) ->
            dark = d
            language = l
            scale = s
            round++
            compose.waitForIdle()
            step()
            compose.waitForIdle()
            if (record) captureScreenRoboImage(File(out, "$stage-$name-${variantName(d, l, s)}.png"))
        }
    }

    private fun urdu() = language == EchoLanguage.Urdu

    @Test
    fun thePage() {
        page()
        each("page")
    }

    @Test
    fun scrolledIntoTheTranscript() {
        page()
        each("scrolled") {
            compose.onNode(hasScrollToIndexAction()).performScrollToIndex(12)
        }
    }

    /** The English view with three lines to check: an amount with the words said, one the translation added, a date. */
    @Test
    fun aTranslationToCheck() {
        val english = segments.indices.map { i ->
            when (i) {
                0 -> "The price is 50,000 rupees"
                1 -> "The budget is 50,000 riyals"
                2 -> "Yes, 20 of them, on the 5th"
                else -> "Yes, the same price."
            }
        }
        tools = TranscriptTools(
            available = listOf("roman", "english"),
            showAs = com.echoledger.mobile.ui.ShowAs.ENGLISH,
            onFind = {},
            shown = english,
            checks = mapOf(
                0 to listOf(ViewCheckDto("amount", "پندرہ ہزار روپے", "50,000 rupees", listOf(13, 26))),
                1 to listOf(ViewCheckDto("amount", "خمستعش ألف ريال", "50,000 riyals", listOf(14, 27))),
                2 to listOf(ViewCheckDto("number", null, "20", listOf(5, 7)), ViewCheckDto("date", "پندرہ تاریخ", "5th", listOf(24, 27)))
            )
        )
        page()
        each("check") {
            compose.onNode(hasScrollToIndexAction()).performScrollToIndex(2)
        }
        compose.onNode(hasText("The price is 50,000 rupees", substring = true)).assertExists()
    }

    /**
     * The top of the page as the app shows it: under the app's Scaffold and the frame that pads for the status bar (the
     * strip at the top stands for it). Before, the status bar's height came twice, an empty band above the back arrow.
     */
    @Test
    fun theTopUnderTheStatusBar() {
        compose.runOnUiThread { WindowCompat.setDecorFitsSystemWindows(compose.activity.window, false) }
        page { content ->
            Box {
                Scaffold(containerColor = EchoV2.colors.bgCanvas) { padding ->
                    ScaffoldBody(padding) {
                        Box(Modifier.fillMaxSize().background(EchoV2.colors.bgCanvas).statusBarsPadding()) { content() }
                    }
                }
                Box(
                    Modifier
                        .fillMaxWidth()
                        .windowInsetsTopHeight(WindowInsets.statusBars)
                        .background(EchoV2.colors.textSecondary)
                        .testTag("status bar")
                )
            }
        }
        val bars = WindowInsetsCompat.Builder()
            .setInsets(WindowInsetsCompat.Type.statusBars(), Insets.of(0, STATUS_BAR_PX, 0, 0))
            .setInsets(WindowInsetsCompat.Type.navigationBars(), Insets.of(0, 0, 0, NAVIGATION_BAR_PX))
            .build()
        each("top") {
            // Each variant lays the window out again, so the bars are given again before the picture.
            compose.runOnUiThread {
                ViewCompat.dispatchApplyWindowInsets(compose.activity.findViewById<ViewGroup>(android.R.id.content), bars)
            }
            compose.waitForIdle()
            val strip = compose.onNodeWithTag("status bar").fetchSemanticsNode().size.height
            assertEquals("the status bar's strip", STATUS_BAR_PX, strip)
        }
    }

    @Test
    fun theSpeedMenu() {
        // Before, the speed stepped on each tap: there was no menu to picture.
        if (stage == "before") return
        page()
        each("speed-menu") {
            val speed = if (urdu()) "رفتار 1×" else "Playback speed 1×"
            compose.onAllNodes(hasContentDescription(speed)).onFirst().performClick()
        }
    }

    @Test
    fun theScriptMenu() {
        page()
        each("script-menu") {
            // Before, the views were a segmented switch: it is scrolled into view, as the menu is.
            val words = if (stage == "before") {
                if (urdu()) "اصل" else "Original"
            } else if (urdu()) {
                "رسم الخط: اصل"
            } else {
                "Script: Original"
            }
            val node = compose.onAllNodes(hasText(words)).onFirst()
            node.performScrollTo()
            if (stage == "after") node.performClick()
        }
    }

    private companion object {
        // A phone's status and gesture bars, 24 dp at this density.
        const val STATUS_BAR_PX = 48
        const val NAVIGATION_BAR_PX = 48
    }
}
