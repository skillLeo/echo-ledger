package com.echoledger.mobile.ui

import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.test.junit4.createComposeRule
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performSemanticsAction
import androidx.compose.ui.text.TextLayoutResult
import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.testsupport.EndsTheApp
import com.echoledger.mobile.ui.design.Avatar
import com.echoledger.mobile.ui.design.RecordingRow
import com.echoledger.mobile.ui.v2.components.EchoSearchField
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.workspace.ProjectTile
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * P-028 and P-029 at 200 % text: a Library title isn't cut to a few letters (it takes two lines and the time moves
 * under it, giving it the row's width), and a speaker's initials stay inside their avatar circle.
 */
@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w360dp-h800dp")
class LargeTextRowsTest {
    @get:Rule(order = Int.MIN_VALUE)
    val endsTheApp = EndsTheApp()

    @get:Rule
    val compose = createComposeRule()

    /** One 22 sp title line in px at the scale shown (Android 14 scales large text less than linearly). */
    private var titleLine = 0f

    private fun show(fontScale: Float, content: @Composable () -> Unit) {
        compose.setContent {
            val density = LocalDensity.current
            val scaled = Density(density.density, fontScale = fontScale)
            titleLine = with(scaled) { 22.sp.toPx() }
            CompositionLocalProvider(LocalDensity provides scaled) {
                EchoLedgerTheme("light") { Box(Modifier.width(360.dp)) { content() } }
            }
        }
    }

    @Composable
    private fun row(time: String = "Nov 23", meta: String = "WhatsApp · 12 min", metaWhole: Boolean = false) = RecordingRow(
        title = "Weekly sync with Northwind",
        time = time,
        meta = meta,
        metaWhole = metaWhole,
        tile = { Box(Modifier.size(44.dp)) },
        onClick = {},
        onLongClick = {}
    )

    private fun boundsOf(text: String) = compose.onNodeWithText(text, useUnmergedTree = true).fetchSemanticsNode().boundsInRoot

    @Test
    fun `at 200 % text a title takes two lines and the time moves under it`() {
        show(2f) { row() }
        val title = boundsOf("Weekly sync with Northwind")
        val time = boundsOf("Nov 23")
        assertTrue("title is ${title.height} px for a $titleLine px line", title.height >= titleLine * 1.5f)
        assertTrue("time at ${time.top} px, title ends at ${title.bottom} px", time.top >= title.bottom)
    }

    @Test
    fun `at normal text the row is as before, the time beside a one-line title`() {
        show(1f) { row() }
        val title = boundsOf("Weekly sync with Northwind")
        val time = boundsOf("Nov 23")
        assertTrue("time at ${time.top} px, title ends at ${title.bottom} px", time.top < title.bottom)
        assertTrue("time starts at ${time.left} px, title ends at ${title.right} px", time.left >= title.right)
    }

    /** A time with its year is longer: it moves with any text larger than normal, and one of this year as before. */
    @Test
    fun `a time with its year goes under the title from 115 % text on`() {
        show(1.15f) {
            Column {
                row("Nov 23")
                row("Nov 23 2026")
            }
        }
        val titles = compose.onAllNodesWithText("Weekly sync with Northwind", useUnmergedTree = true).fetchSemanticsNodes()
        val (ofThisYear, ofLastYear) = titles.map { it.boundsInRoot }
        assertTrue("beside", boundsOf("Nov 23").top < ofThisYear.bottom)
        assertTrue("under", boundsOf("Nov 23 2026").top >= ofLastYear.bottom)
    }

    @Test
    fun `a last call with its year is read whole at the end of its line`() {
        val long = "12 recordings · 2 folders · Last call Oct 22 2026"
        show(2f) { row("", long, metaWhole = true) }
        val drawn = mutableListOf<TextLayoutResult>()
        compose.onNodeWithText(long, useUnmergedTree = true).performSemanticsAction(SemanticsActions.GetTextLayoutResult) { it(drawn) }
        val lines = drawn.first()
        assertTrue("…", (0 until lines.lineCount).none { lines.isLineEllipsized(it) })
    }

    @Test
    fun `at 200 % text the hint of a search field is read whole, and nothing moves when something is typed`() {
        var query by mutableStateOf("")
        val hint = "Mehmood & Sons Traders میں تلاش کریں"
        show(2f) {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.Urdu) {
                EchoSearchField(query, { query = it }, hint, Modifier.testTag("search"))
            }
        }
        val layout = mutableListOf<TextLayoutResult>()
        val node = compose.onNodeWithText(hint, useUnmergedTree = true)
        node.performSemanticsAction(SemanticsActions.GetTextLayoutResult) { it(layout) }
        val text = layout.first()
        val high = text.multiParagraph.height
        assertTrue("the hint is cut: $high px in ${text.size.height}", !text.hasVisualOverflow && high <= text.size.height + 1)
        assertEquals("the last word is there", hint.length, text.getLineEnd(text.lineCount - 1))
        fun height() = compose.onNodeWithTag("search").fetchSemanticsNode().size.height
        val before = height()
        query = "ا"
        assertEquals(before, height())
        node.assertDoesNotExist()
    }

    @Test
    fun `a search field is as high with something typed as without, wherever its hint just fits, and never takes half the screen`() {
        var query by mutableStateOf("")
        // Beside the button "Sort", and on a project's page.
        val fields = listOf(
            Triple(210.dp, 1f, "پروجیکٹس میں تلاش کریں"),
            Triple(210.dp, 1.3f, "Search projects"),
            Triple(328.dp, 1.3f, "Harbor Foods میں تلاش کریں"),
            Triple(328.dp, 1.3f, "Search in Harbor Foods"),
            Triple(328.dp, 2f, "Mehmood & Sons Traders میں تلاش کریں"),
            Triple(328.dp, 2f, "Mehmood & Sons Traders, Import Export Company of Lahore and Karachi میں تلاش کریں")
        )
        show(1f) {
            val density = LocalDensity.current
            Column {
                for ((n, field) in fields.withIndex()) {
                    val (width, scale, hint) = field
                    CompositionLocalProvider(LocalDensity provides Density(density.density, fontScale = scale)) {
                        EchoV2Theme(darkTheme = false, language = if (n == 1 || n == 3) EchoLanguage.English else EchoLanguage.Urdu) {
                            EchoSearchField(query, { query = it }, hint, Modifier.width(width).testTag("search $n"))
                        }
                    }
                }
            }
        }
        fun heights() = fields.indices.map { compose.onNodeWithTag("search $it").fetchSemanticsNode().size.height }
        val long = mutableListOf<TextLayoutResult>()
        compose.onNodeWithText(fields.last().third, useUnmergedTree = true)
            .performSemanticsAction(SemanticsActions.GetTextLayoutResult) { it(long) }
        assertEquals("a very long name", 3, long.first().lineCount)
        val before = heights()
        query = "ا"
        assertEquals("each field as high as before", before, heights())
    }

    @Test
    fun `at 200 % text a speaker's initials stay inside their 28 dp circle`() {
        show(2f) { Avatar("Maryam Wasim", size = 28.dp) }
        val layout = mutableListOf<TextLayoutResult>()
        compose.onNodeWithText("MW", useUnmergedTree = true).performSemanticsAction(SemanticsActions.GetTextLayoutResult) { it(layout) }
        // The text's own size, not the box it was given (a layout's size is clamped to the circle).
        val text = layout.first().multiParagraph
        val circle = with(compose.density) { 28.dp.toPx() }
        assertTrue("initials broke into ${text.lineCount} lines in a $circle px circle", text.lineCount == 1)
        assertTrue("initials ${text.width} x ${text.height} px in a $circle px circle", text.height <= circle)
    }

    @Test
    fun `at 200 % text a project's letters stay whole inside their tile, in Urdu too`() {
        var name by mutableStateOf("Maryam Wasim")
        show(2f) {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.Urdu) { ProjectTile(ClientDto("p1", name), size = 44.dp) }
        }
        val tile = with(compose.density) { 44.dp.toPx() }
        for ((full, letters) in listOf("Maryam Wasim" to "MW", "علی رضا" to "عر")) {
            name = full
            val node = compose.onNodeWithText(letters, useUnmergedTree = true)
            val layout = mutableListOf<TextLayoutResult>()
            node.performSemanticsAction(SemanticsActions.GetTextLayoutResult) { it(layout) }
            val text = layout.first()
            val wide = text.getLineRight(0) - text.getLineLeft(0)
            assertTrue("$letters is $wide px wide in a $tile px tile", wide <= tile)
            // The room of a tall line may stand over the tile's edge, but it is all there and in the middle.
            val high = text.multiParagraph.height
            assertTrue("$letters is cut: $high px in ${text.size.height}", high <= text.size.height + 1)
            val middle = node.fetchSemanticsNode().let { it.positionInRoot.y + it.size.height / 2f }
            assertEquals("$letters stands in the middle", tile / 2, middle, 1f)
        }
    }
}
