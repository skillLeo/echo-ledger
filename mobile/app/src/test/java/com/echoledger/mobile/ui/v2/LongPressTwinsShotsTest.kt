package com.echoledger.mobile.ui.v2

import android.content.res.Configuration
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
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
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.longClick
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performTouchInput
import androidx.compose.ui.text.TextLayoutResult
import androidx.compose.ui.unit.Density
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.SegmentDto
import com.echoledger.mobile.data.TranscriptSummary
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.library.LineActionsSheet
import com.echoledger.mobile.ui.v2.library.LineUi
import com.echoledger.mobile.ui.v2.library.ROW_START_TAG
import com.echoledger.mobile.ui.v2.library.TranscriptState
import com.echoledger.mobile.ui.v2.library.TranscriptTools
import com.echoledger.mobile.ui.v2.library.V2LibraryScreen
import com.echoledger.mobile.ui.v2.library.V2RecordingContent
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.workspace.ProjectActions
import com.echoledger.mobile.ui.v2.workspace.ProjectMenuSheet
import com.echoledger.mobile.ui.v2.workspace.V2WorkspacesContent
import com.github.takahirom.roborazzi.captureScreenRoboImage
import java.io.File
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * UX-23's pictures, in English and Urdu, light and dark, at the phone's text size and the largest: the Library's rows with
 * their ⋮ and a row's menu, the selection bar, the Projects list with each project's ⋮ and its menu, and a transcript with
 * each turn's ⋮ and a line's menu. Written to docs/design/screens/phone/ux-23 when recording.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w393dp-h852dp-xhdpi")
class LongPressTwinsShotsTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/ux-23")
    private val record = System.getProperty("roborazzi.test.record") == "true"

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

    private fun scaled(content: @Composable () -> Unit) = show {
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

    private fun each(name: String, step: () -> Unit = {}) {
        variants.forEach { (d, l, s) ->
            dark = d
            language = l
            scale = s
            round++
            compose.waitForIdle()
            step()
            compose.waitForIdle()
            val variant = "${if (d) "dark" else "light"}-${if (l == EchoLanguage.Urdu) "ur" else "en"}${if (s > 1f) "-200" else ""}"
            // The whole screen, so a sheet's own window is in the picture too.
            if (record) captureScreenRoboImage(File(out, "$name-$variant.png"))
        }
    }

    private val urdu get() = language == EchoLanguage.Urdu

    private fun library() {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        server.on(
            "GET",
            "/api/library",
            FakeServer.json(
                200,
                ServerFixtures.libraryPage(
                    listOf(
                        ServerFixtures.libraryItem("01JA", title = "Bilal Traders", preview = "New rate for 40 cartons of basmati"),
                        ServerFixtures.libraryItem("01JB", title = "Rehman and Sons Textiles", preview = "The invoice for March"),
                        ServerFixtures.libraryItem("01JC", title = "Karachi Cargo", sourceApp = "phone_call", finalStatus = null)
                    )
                )
            )
        )
        runBlocking { app.graph.library.refresh() }
        scaled { V2LibraryScreen(vm, initials = "AS", onOpen = {}, onTrash = {}, onAccount = {}, onOpenAt = { _, _ -> }, onAsk = {}) }
        pumpUntil("the library") { compose.onAllNodes(hasText("Bilal Traders", substring = true)).fetchSemanticsNodes().isNotEmpty() }
    }

    /** At the largest text a row's status chip takes its own line, so its length beside the ⋮ is whole. */
    @Test
    fun atTheLargestTextARowsLengthIsNeverCut() {
        // The Library as its pictures show it: Karachi Cargo, kept as audio only, last, with its status chip.
        library()
        variants.filter { it.third > 1f }.forEach { (d, l, s) ->
            dark = d
            language = l
            scale = s
            round++
            compose.waitForIdle()
            val chip = if (l == EchoLanguage.Urdu) "بغیر ٹرانسکرپٹ" else "Untranscribed"
            pumpUntil("$l: the status chip") {
                compose.onAllNodesWithText(chip, substring = true, useUnmergedTree = true).fetchSemanticsNodes().isNotEmpty()
            }
            compose.waitForIdle()
            // Karachi Cargo's length: the last row's.
            val length = compose.onAllNodesWithText("42:10", useUnmergedTree = true).fetchSemanticsNodes().maxBy { it.positionInRoot.y }
            val laid = mutableListOf<TextLayoutResult>()
            length.config[SemanticsActions.GetTextLayoutResult].action?.invoke(laid)
            val drawn = laid.single()
            val needs = drawn.getLineRight(0) - drawn.getLineLeft(0)
            val shown = length.boundsInRoot.width
            val menu = compose.onNodeWithContentDescription(
                if (l == EchoLanguage.Urdu) "Karachi Cargo کے اختیارات" else "Options for Karachi Cargo"
            ).fetchSemanticsNode()
            val from = length.positionInRoot.x
            val to = from + length.size.width
            val menuFrom = menu.positionInRoot.x
            val menuTo = menuFrom + menu.size.width
            println("$l: 42:10 needs $needs px, has ${length.size.width} px, shows $shown px, at $from–$to; the ⋮ at $menuFrom–$menuTo")
            // Before, the chip left it too little room: it broke after "42" and its one line hid the rest. Now all of it is
            // on its one line, its box holds that line (a fraction of a pixel of rounding aside), all of it shows, and it
            // stays clear of the ⋮.
            assertEquals("$l: 42:10 on its one line", "42:10".length, drawn.getLineEnd(0))
            assertTrue("$l: 42:10 needs $needs px, has ${length.size.width} px", needs - length.size.width < 1f)
            assertTrue("$l: 42:10 shows $shown of ${length.size.width} px", shown >= length.size.width - 1f)
            assertTrue("$l: 42:10 ($from–$to) runs under the ⋮ ($menuFrom–$menuTo)", to <= menuFrom + 1f || from >= menuTo - 1f)
        }
    }

    /**
     * From 150 % a failed row's red line has a line of its own, so it keeps the whole width (to where the length ends
     * on the line below), never narrowed for a length that is no longer beside it.
     */
    @Test
    fun atTheLargestTextAFailedRowsLineTakesTheWholeWidth() {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        val failed = ServerFixtures.libraryItem("01JD", title = "Mehran Steel", sourceApp = "phone_call", finalStatus = "failed")
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(listOf(failed))))
        runBlocking { app.graph.library.refresh() }
        scale = 2f
        scaled { V2LibraryScreen(vm, initials = "AS", onOpen = {}, onTrash = {}, onAccount = {}, onOpenAt = { _, _ -> }, onAsk = {}) }
        for (l in listOf(EchoLanguage.English, EchoLanguage.Urdu)) {
            language = l
            round++
            pumpUntil("$l: the red line") {
                compose.onAllNodes(hasTestTag(ROW_START_TAG), useUnmergedTree = true).fetchSemanticsNodes().isNotEmpty() &&
                    compose.onAllNodesWithText("42:10", useUnmergedTree = true).fetchSemanticsNodes().isNotEmpty()
            }
            compose.waitForIdle()
            val line = compose.onAllNodes(hasTestTag(ROW_START_TAG), useUnmergedTree = true).fetchSemanticsNodes().single()
            val length = compose.onAllNodesWithText("42:10", useUnmergedTree = true).fetchSemanticsNodes().single()
            val lineFrom = line.positionInRoot.x
            val lineTo = lineFrom + line.size.width
            val lengthFrom = length.positionInRoot.x
            val lengthTo = lengthFrom + length.size.width
            println("$l: the red line at $lineFrom–$lineTo, the length at $lengthFrom–$lengthTo")
            val whole = if (l == EchoLanguage.Urdu) lineFrom <= lengthFrom + 1f else lineTo >= lengthTo - 1f
            assertTrue("$l: the red line ($lineFrom–$lineTo) stops short of where the length ends ($lengthFrom–$lengthTo)", whole)
        }
    }

    @Test
    fun libraryRowsAndARowsMenu() {
        library()
        each("library-rows")
        each("row-menu") {
            val label = if (urdu) "Bilal Traders کے اختیارات" else "Options for Bilal Traders"
            pumpUntil("the rows") { compose.onAllNodes(hasContentDescription(label)).fetchSemanticsNodes().isNotEmpty() }
            compose.onNode(hasContentDescription(label)).performClick()
        }
    }

    @Test
    fun theSelectionBar() {
        library()
        each("selection-bar") {
            pumpUntil("the rows") { compose.onAllNodes(hasText("Bilal Traders", substring = true)).fetchSemanticsNodes().isNotEmpty() }
            compose.onAllNodes(hasText("Bilal Traders", substring = true) and hasClickAction()).onFirst()
                .performTouchInput { longClick() }
        }
    }

    private val projects = listOf(
        ClientDto("01JP", "Acme Holdings"),
        ClientDto("01JQ", "Bilal Traders"),
        ClientDto("01JR", "Zed Logistics")
    )

    @Test
    fun projectsAndAProjectsMenu() {
        var open by mutableStateOf(false)
        scaled {
            V2WorkspacesContent(projects, emptyList(), onOpen = {}, onNew = {}, onBack = null, onProjectMenu = { open = true })
            if (open) {
                ProjectMenuSheet(
                    projects[0],
                    ProjectActions({}, { _, _ -> }, { _, _ -> }, {}),
                    onDismiss = { open = false },
                    pinnable = true
                )
            }
        }
        each("projects") { open = false }
        each("project-menu") { open = true }
    }

    private val item = LibraryItem(
        id = "01JSESSION",
        sourceDevice = "phone",
        sourceApp = "whatsapp",
        title = "Bilal Traders · shipment and prices",
        startedAt = "2026-10-20T10:00:00+00:00",
        durationMs = 468_000,
        status = "completed",
        transcript = TranscriptSummary(finalStatus = "completed", finalTranscriptId = "01JTRANSCRIPT", finalLanguage = "en"),
        updatedAt = "2026-10-20T10:05:00+00:00"
    )

    private val segments = listOf(
        SegmentDto(1, "Me", 0, 4_000, "Assalam o alaikum, I'm calling about the March shipment."),
        SegmentDto(1, "Me", 4_500, 8_000, "Is the new rate final?"),
        SegmentDto(2, "Client", 9_000, 14_000, "Yes, ninety rupees a carton, from the first of April."),
        SegmentDto(1, "Me", 15_000, 18_000, "Send me the invoice, please.")
    )

    @Test
    fun aTranscriptsTurnsAndALinesMenu() {
        var open by mutableStateOf(false)
        scaled {
            V2RecordingContent(
                item = item,
                transcript = TranscriptState.Lines(segments),
                positionMs = 0,
                durationMs = 468_000,
                playing = false,
                speed = 1f,
                onPlayPause = {},
                onSeek = {},
                onSpeed = {},
                onShare = {},
                onDelete = {},
                onRetry = {},
                onBack = {},
                onMore = {},
                tools = TranscriptTools(canPlay = true, onShareWords = {}, onAskAbout = {}, onLineActions = { open = true })
            )
            if (open) {
                LineActionsSheet(
                    LineUi(2, segments[2], "Client", true, words = null, keptOriginal = false, active = false, found = false, spoken = -1),
                    canPlay = true,
                    onCopy = {},
                    onPlay = {},
                    onDismiss = { open = false },
                    onCopyTurn = {},
                    onRenameSpeaker = {}
                )
            }
        }
        each("transcript") { open = false }
        each("line-menu") { open = true }
    }
}
