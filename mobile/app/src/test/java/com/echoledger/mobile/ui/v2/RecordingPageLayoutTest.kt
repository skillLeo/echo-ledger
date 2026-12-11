package com.echoledger.mobile.ui.v2

import android.app.Application
import android.content.res.Configuration
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.geometry.Rect
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasScrollToIndexAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isRoot
import androidx.compose.ui.test.junit4.createComposeRule
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollToIndex
import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.toSize
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.NamedRef
import com.echoledger.mobile.data.SegmentDto
import com.echoledger.mobile.data.TranscriptSummary
import com.echoledger.mobile.ui.ShowAs
import com.echoledger.mobile.ui.v2.components.TabsMore
import com.echoledger.mobile.ui.v2.components.TabsMoreKey
import com.echoledger.mobile.ui.v2.library.RecordingHead
import com.echoledger.mobile.ui.v2.library.TranscriptState
import com.echoledger.mobile.ui.v2.library.TranscriptTools
import com.echoledger.mobile.ui.v2.library.V2RecordingContent
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import kotlin.math.abs
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * The phone's recording page (PLAN_BUGS_PILL section 7), on a 360 dp phone: the player is one compact row that stays at
 * the bottom while the transcript scrolls, with Skip silence and the speeds in its 1× menu; the action row is one style
 * and has no Ask (the tab has it); the tabs fit or say they scroll; the view switch is a Script menu.
 */
@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w360dp-h780dp-xhdpi", application = Application::class)
class RecordingPageLayoutTest {
    @get:Rule
    val compose = createComposeRule()

    private var scale by mutableFloatStateOf(1f)
    private var language by mutableStateOf(EchoLanguage.English)

    private val item = LibraryItem(
        id = "01JSESSION",
        sourceDevice = "phone",
        sourceApp = "whatsapp",
        title = "Call with Acme",
        client = NamedRef("01JCLIENT0000000000000000A", "Acme Holdings"),
        startedAt = "2026-10-20T10:00:00+00:00",
        durationMs = 1_468_000,
        status = "completed",
        transcript = TranscriptSummary(finalStatus = "completed", finalTranscriptId = "01JTRANSCRIPT", finalLanguage = "ur"),
        updatedAt = "2026-10-20T10:05:00+00:00"
    )

    private val segments = (0 until 40).map { i ->
        SegmentDto(
            channel = 1 + i % 2,
            speaker = if (i % 2 == 0) "Me" else "Client",
            startMs = i * 5_000L,
            endMs = i * 5_000L + 4_000,
            text = "Line $i of the call."
        )
    }

    private var skips = mutableListOf<Boolean>()
    private var speeds = mutableListOf<Float>()
    private var views = mutableListOf<ShowAs>()

    private fun page(tools: TranscriptTools = TranscriptTools(), ask: Boolean = true) = compose.setContent {
        val base = LocalContext.current
        val config = LocalConfiguration.current
        val scaled = remember(scale) { base.createConfigurationContext(Configuration(config).apply { fontScale = scale }) }
        CompositionLocalProvider(LocalDensity provides Density(scaled), LocalConfiguration provides scaled.resources.configuration) {
            EchoV2Theme(darkTheme = false, language = language) {
                V2RecordingContent(
                    item = item,
                    transcript = TranscriptState.Lines(segments),
                    positionMs = 0,
                    durationMs = 1_468_000,
                    playing = false,
                    speed = 1f,
                    onPlayPause = {},
                    onSeek = {},
                    onSpeed = { speeds += it },
                    onShare = {},
                    onDelete = {},
                    onRetry = {},
                    onBack = {},
                    onCopy = {},
                    onMore = {},
                    tools = tools,
                    head = RecordingHead(onSkipSilence = { skips += it }),
                    ask = if (ask) ({ AskStub() }) else null
                )
            }
        }
    }

    @Composable
    private fun AskStub() = androidx.compose.material3.Text("Ask about this recording")

    private fun rootHeight() = compose.onAllNodes(isRoot()).onFirst().fetchSemanticsNode().boundsInRoot.height
    private fun rootWidth() = compose.onAllNodes(isRoot()).onFirst().fetchSemanticsNode().boundsInRoot.width

    @Test
    fun thePlayerIsOneRowThatStaysAtTheBottomWhileTheTranscriptScrolls() {
        page()
        val play = compose.onNodeWithContentDescription("Play").fetchSemanticsNode().boundsInRoot
        val position = compose.onNodeWithContentDescription("Position").fetchSemanticsNode().boundsInRoot
        val speed = compose.onNodeWithContentDescription("Playback speed 1×").fetchSemanticsNode().boundsInRoot
        // One row: the play button, the scrubber and the speed share a line.
        assertTrue("play $play, position $position", abs(play.center.y - position.center.y) < play.height / 2)
        assertTrue("speed $speed, position $position", abs(speed.center.y - position.center.y) < speed.height / 2)
        // No skip-10-seconds buttons in the compact row.
        compose.onAllNodes(hasContentDescription("Back 10 seconds")).fetchSemanticsNodes().let { assertEquals(0, it.size) }
        // At the bottom of the page, and still there once the lines have scrolled.
        assertTrue("play at ${play.bottom} of ${rootHeight()}", play.bottom > rootHeight() * 0.85f)
        compose.onNode(hasScrollToIndexAction()).performScrollToIndex(30)
        compose.waitForIdle()
        compose.onNodeWithContentDescription("Play").assertIsDisplayed()
        val after = compose.onNodeWithContentDescription("Play").fetchSemanticsNode().boundsInRoot
        assertEquals(play.top, after.top, 1f)
    }

    @Test
    fun skipSilenceAndTheSpeedsAreInThe1xMenu() {
        page()
        compose.onAllNodesWithText("Skip silence").fetchSemanticsNodes().let { assertEquals("not on the page itself", 0, it.size) }
        compose.onNodeWithContentDescription("Playback speed 1×").performClick()
        for (s in listOf("0.75×", "1.25×", "1.5×", "2×")) compose.onNodeWithText(s).assertExists()
        compose.onNode(hasText("Skip silence") and hasClickAction()).performClick()
        assertEquals(listOf(true), skips)
        compose.onNodeWithText("1.5×").performClick()
        assertEquals(listOf(1.5f), speeds)
    }

    @Test
    fun theActionRowHasNoAskButtonTheTabHasIt() {
        page()
        val tab = SemanticsMatcher.expectValue(SemanticsProperties.Role, Role.Tab)
        compose.onNode(hasText("Ask") and tab).assertExists()
        assertEquals(0, compose.onAllNodes(hasText("Ask") and hasClickAction() and !tab).fetchSemanticsNodes().size)
    }

    @Test
    fun copyLooksLikeTheOtherActions() {
        page()
        fun action(m: SemanticsMatcher) = compose.onNode(m and hasClickAction()).fetchSemanticsNode().boundsInRoot
        val share = action(hasText("Share"))
        val copy = action(hasContentDescription("Copy text without timestamps"))
        val more = action(hasText("More"))
        // The same item (an icon over its word, no box), on one line across the row.
        for (other in listOf(copy, more)) {
            assertEquals("$other beside $share", share.top, other.top, 1f)
            assertEquals("$other beside $share", share.height, other.height, 1f)
        }
        // Screen readers hear what a tap copies, once ("Copy" itself is not read as well).
        assertEquals(0, compose.onAllNodes(hasText("Copy") and hasClickAction()).fetchSemanticsNodes().size)
    }

    private val tab = SemanticsMatcher.expectValue(SemanticsProperties.Role, Role.Tab)

    /** Where the tab is, past the page's edge too (boundsInRoot stops at the edge, so a cut tab would look whole). */
    private fun tabBounds(name: String) =
        compose.onNode(hasText(name) and tab).fetchSemanticsNode().let { Rect(it.positionInRoot, it.size.toSize()) }

    private fun onScreen(b: Rect) = b.left >= -0.5f && b.right <= rootWidth() + 0.5f

    @Test
    fun theTabsFitOnTheScreen() {
        page()
        for (name in listOf("Transcript", "Summary", "Ask", "Moments", "Details")) {
            assertTrue("$name at ${tabBounds(name)} in ${rootWidth()}", onScreen(tabBounds(name)))
        }
        // They share the whole width: no gap after the last one.
        val last = tabBounds("Details")
        assertTrue("Details ends at ${last.right} of ${rootWidth()}", last.right > rootWidth() * 0.9f)
        val row = compose.onNode(SemanticsMatcher.keyIsDefined(TabsMoreKey)).fetchSemanticsNode()
        assertEquals(emptySet<TabsMore>(), row.config[TabsMoreKey])
    }

    /** At [l] and [s] some tab is cut: the row fades where it goes on, and tapping the first cut tab brings it in. */
    private fun cutTabsFadeAndScrollIntoView(l: EchoLanguage, s: Float, names: List<String>) {
        language = l
        scale = s
        page()
        val cut = names.filterNot { onScreen(tabBounds(it)) }
        assertTrue("$l at $s: some tab is cut, so this checks the scrolling row", cut.isNotEmpty())
        val row = SemanticsMatcher.keyIsDefined(TabsMoreKey)
        assertEquals("$l at $s", setOf(TabsMore.END), compose.onNode(row).fetchSemanticsNode().config[TabsMoreKey])
        compose.onNode(hasText(cut.first()) and tab).performClick()
        compose.waitForIdle()
        assertTrue("${cut.first()} at ${tabBounds(cut.first())}", onScreen(tabBounds(cut.first())))
        assertTrue(TabsMore.START in compose.onNode(row).fetchSemanticsNode().config[TabsMoreKey])
    }

    @Test
    fun atTheLargestTextTheTabsScrollAndFadeWhereTheyGoOn() =
        cutTabsFadeAndScrollIntoView(EchoLanguage.English, 2f, listOf("Transcript", "Summary", "Ask", "Moments", "Details"))

    @Test
    fun inUrduAtLargeTextTheTabsScrollAndFadeWhereTheyGoOn() =
        cutTabsFadeAndScrollIntoView(EchoLanguage.Urdu, 1.5f, listOf("ٹرانسکرپٹ", "خلاصہ", "پوچھیں", "لمحات", "تفصیلات"))

    @Test
    fun theViewSwitchIsAScriptMenu() {
        page(TranscriptTools(available = listOf("roman", "urdu", "english"), onView = { views += it }))
        compose.onNodeWithText("Script: Original").performClick()
        for (option in listOf("Original", "Urdu", "Roman Urdu", "English")) compose.onNodeWithText(option).assertExists()
        compose.onNodeWithText("Roman Urdu").performClick()
        assertEquals(listOf(ShowAs.ROMAN), views)
    }

    @Test
    fun inUrduTheScriptMenuIsInUrdu() {
        language = EchoLanguage.Urdu
        page(TranscriptTools(available = listOf("roman", "urdu")))
        compose.onNodeWithText("رسم الخط: اصل").performClick()
        for (option in listOf("اصل", "اردو", "رومن اردو")) compose.onNodeWithText(option).assertExists()
    }
}
