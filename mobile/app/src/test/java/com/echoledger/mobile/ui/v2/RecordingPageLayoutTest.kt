package com.echoledger.mobile.ui.v2

import android.app.Application
import android.content.res.Configuration
import androidx.compose.foundation.layout.Box
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.Rect
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assert
import androidx.compose.ui.test.assertHeightIsAtLeast
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertWidthIsAtLeast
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
import com.echoledger.mobile.ui.v2.components.EchoToastHost
import com.echoledger.mobile.ui.v2.components.EchoToastState
import com.echoledger.mobile.ui.v2.components.TabsMore
import com.echoledger.mobile.ui.v2.components.TabsMoreKey
import com.echoledger.mobile.ui.v2.library.RecordingHead
import com.echoledger.mobile.ui.v2.library.TranscriptState
import com.echoledger.mobile.ui.v2.library.TranscriptTools
import com.echoledger.mobile.ui.v2.library.V2RecordingContent
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import kotlin.math.abs
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.launch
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
    private var playing by mutableStateOf(false)

    /** The app was closed in the middle of this recording. */
    private var afterClose by mutableStateOf(false)

    /** The line being played (the page works it out from the player); -1: the tools' own. */
    private var active by mutableIntStateOf(-1)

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

    private var seeks = mutableListOf<Long>()
    private val toasts = EchoToastState()
    private var scope: CoroutineScope? = null

    private fun page(
        tools: TranscriptTools = TranscriptTools(),
        ask: Boolean = true,
        positionMs: Long = 0,
        durationMs: Long = 1_468_000,
        speed: Float = 1f
    ) = compose.setContent {
        scope = rememberCoroutineScope()
        val base = LocalContext.current
        val config = LocalConfiguration.current
        val scaled = remember(scale) { base.createConfigurationContext(Configuration(config).apply { fontScale = scale }) }
        CompositionLocalProvider(LocalDensity provides Density(scaled), LocalConfiguration provides scaled.resources.configuration) {
            EchoV2Theme(darkTheme = false, language = language) {
                Box {
                    Content(tools, ask, positionMs, durationMs, speed)
                    EchoToastHost(toasts, Modifier.align(Alignment.BottomCenter))
                }
            }
        }
    }

    @Composable
    private fun Content(tools: TranscriptTools, ask: Boolean, positionMs: Long, durationMs: Long, speed: Float) = V2RecordingContent(
        item = item,
        transcript = TranscriptState.Lines(segments),
        positionMs = positionMs,
        durationMs = durationMs,
        playing = playing,
        speed = speed,
        onPlayPause = {},
        onSeek = { seeks += it },
        onSpeed = { speeds += it },
        onShare = {},
        onDelete = {},
        onRetry = {},
        onBack = {},
        onCopy = {},
        onMore = {},
        tools = if (active >= 0) tools.copy(activeIndex = active) else tools,
        head = RecordingHead(onSkipSilence = { skips += it }, savedAfterClose = afterClose),
        ask = if (ask) ({ AskStub() }) else null,
        toasts = toasts
    )

    @Composable
    private fun AskStub() = androidx.compose.material3.Text("Ask about this recording")

    private fun rootHeight() = compose.onAllNodes(isRoot()).onFirst().fetchSemanticsNode().boundsInRoot.height
    private fun rootWidth() = compose.onAllNodes(isRoot()).onFirst().fetchSemanticsNode().boundsInRoot.width

    /** BW-134: one plain line under the actions, on such a recording only, whole at the largest text too. */
    @Test
    fun aRecordingSavedAfterTheAppClosedSaysSoUnderItsActions() {
        page()
        val words = mapOf(
            EchoLanguage.English to "This recording was saved after the app closed.",
            EchoLanguage.Urdu to "یہ ریکارڈنگ ایپ بند ہونے کے بعد محفوظ ہوئی۔"
        )
        words.values.forEach { compose.onNodeWithText(it).assertDoesNotExist() }
        afterClose = true
        for ((shown, text) in words) {
            language = shown
            for (size in listOf(1f, 2f)) {
                scale = size
                compose.waitForIdle()
                val line = compose.onNodeWithText(text).assertIsDisplayed().fetchSemanticsNode().boundsInRoot
                assertTrue("$shown at $size: $line", line.left >= 0f && line.right <= rootWidth())
            }
        }
    }

    @Test
    fun thePlayerIsOneRowThatStaysAtTheBottomWhileTheTranscriptScrolls() {
        page()
        val play = compose.onNodeWithContentDescription("Play").fetchSemanticsNode().boundsInRoot
        val position = compose.onNodeWithContentDescription("Position").fetchSemanticsNode().boundsInRoot
        val speed = compose.onNodeWithContentDescription("Playback speed 1×").fetchSemanticsNode().boundsInRoot
        // One row: the play button, the scrubber and the speed share a line.
        assertTrue("play $play, position $position", abs(play.center.y - position.center.y) < play.height / 2)
        assertTrue("speed $speed, position $position", abs(speed.center.y - position.center.y) < speed.height / 2)
        // Back and forward 10 s are in the 1× menu, not in the compact row.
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
    fun backAndForward10SecondsAreAtTheTopOfThe1xMenu() {
        page(positionMs = 83_000)
        compose.onNodeWithContentDescription("Playback speed 1×").performClick()
        val back = compose.onNode(hasContentDescription("Back 10 seconds") and hasClickAction())
        val forward = compose.onNode(hasContentDescription("Forward 10 seconds") and hasClickAction())
        // Above the speeds, back on the left of forward in every language.
        val first = compose.onNodeWithText("0.75×").fetchSemanticsNode().boundsInRoot
        assertTrue(back.fetchSemanticsNode().boundsInRoot.bottom <= first.top)
        assertTrue(back.fetchSemanticsNode().boundsInRoot.left < forward.fetchSemanticsNode().boundsInRoot.left)
        back.performClick()
        forward.performClick()
        assertEquals(listOf(73_000L, 93_000L), seeks)
    }

    @Test
    fun theSeekButtonsStopAtTheStartAndTheEnd() {
        page(positionMs = 4_000, durationMs = 12_000)
        compose.onNodeWithContentDescription("Playback speed 1×").performClick()
        compose.onNode(hasContentDescription("Back 10 seconds") and hasClickAction()).performClick()
        compose.onNode(hasContentDescription("Forward 10 seconds") and hasClickAction()).performClick()
        assertEquals(listOf(0L, 12_000L), seeks)
    }

    @Test
    fun aToastSitsAbovePlayNotOverIt() {
        page()
        compose.runOnIdle { scope!!.launch { toasts.show("Copied") } }
        compose.waitForIdle()
        val toast = compose.onNodeWithText("Copied").fetchSemanticsNode().boundsInRoot
        val play = compose.onNodeWithContentDescription("Play").fetchSemanticsNode().boundsInRoot
        assertTrue("the toast ends at ${toast.bottom}, Play starts at ${play.top}", toast.bottom <= play.top)
    }

    @Test
    fun atTheLargestTextALongRecordingKeepsRoomFor1x() {
        scale = 2f
        page(positionMs = 83_000, durationMs = 3_868_000, speed = 1.25f)
        val chip = compose.onNodeWithContentDescription("Playback speed 1.25×").fetchSemanticsNode()
        val word = compose.onNodeWithText("1.25×", useUnmergedTree = true).fetchSemanticsNode()
        // The chip shows its whole word, and nothing is pushed off the row.
        assertTrue("1.25× is ${word.size.width} px in a ${chip.size.width} px chip", chip.size.width >= word.size.width)
        assertTrue(chip.boundsInRoot.right <= rootWidth() + 0.5f)
        // The length is left to the scrubber's description at this size.
        assertEquals(0, compose.onAllNodesWithText("1:04:28").fetchSemanticsNodes().size)
        val described = SemanticsMatcher.expectValue(SemanticsProperties.StateDescription, "1:23 / 1:04:28")
        compose.onNodeWithContentDescription("Position").assert(described)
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
    fun whileItPlaysTheLineBeingPlayedStaysInView() {
        page()
        playing = true
        active = 30
        compose.waitForIdle()
        compose.onNodeWithText("Line 30 of the call.").assertIsDisplayed()
        active = 37
        compose.waitForIdle()
        compose.onNodeWithText("Line 37 of the call.").assertIsDisplayed()
    }

    @Test
    fun pausedOrWithFollowOffInThe1xMenuTheLinesStayWhereTheyAre() {
        page()
        active = 30
        compose.waitForIdle()
        assertEquals("paused", 0, compose.onAllNodesWithText("Line 30 of the call.").fetchSemanticsNodes().size)
        compose.onNodeWithContentDescription("Playback speed 1×").performClick()
        compose.onNode(hasText("Follow") and hasClickAction()).performClick()
        playing = true
        compose.waitForIdle()
        assertEquals("Follow off", 0, compose.onAllNodesWithText("Line 30 of the call.").fetchSemanticsNodes().size)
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

    /** Copy is one item, its ⌄ after the word: its two parts side by side, the menu's at the end, and Share · Copy · More evenly spaced. */
    private fun copyIsOneEvenlySpacedItem(names: List<String>, rtl: Boolean) {
        page()
        val (shareName, copyName, moreName, menuName) = names
        val share = action(hasText(shareName))
        val copy = action(hasContentDescription(copyName))
        val menu = action(hasContentDescription(menuName))
        val more = action(hasText(moreName))
        assertEquals("one item: the same top", copy.top, menu.top, 1f)
        assertEquals("one item: the same height", copy.height, menu.height, 1f)
        // The ⌄'s part follows the word's: at its end, the left in right to left.
        if (rtl) assertEquals(copy.left, menu.right, 1f) else assertEquals(copy.right, menu.left, 1f)
        assertTrue("the ⌄'s part is a finger wide ($menu)", menu.width >= copy.height * 0.5f)
        val whole = copy.copy(left = minOf(copy.left, menu.left), right = maxOf(copy.right, menu.right))
        val gaps = listOf(whole.center.x - share.center.x, more.center.x - whole.center.x).map { abs(it) }
        assertEquals("evenly spaced: $share $whole $more", gaps[0], gaps[1], 2f)
        // A tap on the word copies; the ⌄ opens the other ways.
        compose.onNode(hasContentDescription(menuName) and hasClickAction()).performClick()
        compose.waitForIdle()
        assertTrue(compose.onAllNodes(hasClickAction() and isPopupItem()).fetchSemanticsNodes().size >= 3)
    }

    private fun isPopupItem() = androidx.compose.ui.test.hasAnyAncestor(androidx.compose.ui.test.isPopup())

    private fun action(m: SemanticsMatcher) = compose.onNode(m and hasClickAction()).fetchSemanticsNode().boundsInRoot

    @Test
    fun copyIsOneItemWithItsMenuAfterTheWord() =
        copyIsOneEvenlySpacedItem(listOf("Share", "Copy text without timestamps", "More", "More ways to copy"), rtl = false)

    @Test
    fun inUrduCopysMenuFollowsTheWordOnItsLeft() {
        language = EchoLanguage.Urdu
        copyIsOneEvenlySpacedItem(listOf("شیئر", "متن وقت کے بغیر کاپی کریں", "مزید", "کاپی کے مزید طریقے"), rtl = true)
    }

    /** At the largest text the word is wider and the ⌄ further along: the ⌄'s part still stays a finger wide (48 dp). */
    private fun copysMenuIsAFingerWide(menuName: String) {
        scale = 2f
        page()
        compose.onNode(hasContentDescription(menuName) and hasClickAction())
            .assertWidthIsAtLeast(EchoTokens.Layout.controlTouchMin)
            .assertHeightIsAtLeast(EchoTokens.Layout.controlTouchMin)
    }

    @Test
    fun atTheLargestTextCopysMenuIsAFingerWide() = copysMenuIsAFingerWide("More ways to copy")

    @Test
    fun inUrduAtTheLargestTextCopysMenuIsAFingerWide() {
        language = EchoLanguage.Urdu
        copysMenuIsAFingerWide("کاپی کے مزید طریقے")
    }

    /** Where Copy's two parts meet is worked out on every layout: after a text size change and back, it is where it was. */
    @Test
    fun copysPartsMeetWhereTheyDidAfterTheTextSizeChangesAndBack() {
        page()
        val copy = { action(hasContentDescription("Copy text without timestamps")) }
        val before = copy()
        scale = 2f
        compose.waitForIdle()
        scale = 1f
        compose.waitForIdle()
        assertEquals("$before then ${copy()}", before.width, copy().width, 1f)
    }

    /** The 1× chip and Copy's ⌄ open a list: screen readers hear a drop-down, not a plain button. */
    @Test
    fun the1xChipAndCopysMenuAreDropDowns() {
        page()
        val dropDown = SemanticsMatcher.expectValue(SemanticsProperties.Role, Role.DropdownList)
        compose.onNode(hasContentDescription("Playback speed 1×") and hasClickAction()).assert(dropDown)
        compose.onNode(hasContentDescription("More ways to copy") and hasClickAction()).assert(dropDown)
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
    fun theScriptMenuListsArabicOnlyWhereTheServerOffersIt() {
        page(TranscriptTools(available = listOf("urdu", "arabic"), onView = { views += it }))
        compose.onNodeWithText("Script: Original").performClick()
        for (option in listOf("Original", "Urdu", "Arabic")) compose.onNodeWithText(option).assertExists()
        compose.onNodeWithText("Arabic").performClick()
        assertEquals(listOf(ShowAs.ARABIC), views)
    }

    @Test
    fun inUrduTheScriptMenuIsInUrdu() {
        language = EchoLanguage.Urdu
        page(TranscriptTools(available = listOf("roman", "urdu")))
        compose.onNodeWithText("رسم الخط: اصل").performClick()
        for (option in listOf("اصل", "اردو", "رومن اردو")) compose.onNodeWithText(option).assertExists()
    }
}
