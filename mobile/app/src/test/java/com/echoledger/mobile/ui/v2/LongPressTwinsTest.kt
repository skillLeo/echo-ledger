package com.echoledger.mobile.ui.v2

import android.content.ClipboardManager
import androidx.compose.foundation.ExperimentalFoundationApi
import androidx.compose.foundation.clickable
import androidx.compose.foundation.text.contextmenu.data.TextContextMenuItem
import androidx.compose.foundation.text.contextmenu.data.TextContextMenuKeys
import androidx.compose.foundation.text.contextmenu.data.TextContextMenuSession
import androidx.compose.foundation.text.contextmenu.provider.LocalTextContextMenuToolbarProvider
import androidx.compose.foundation.text.contextmenu.provider.TextContextMenuDataProvider
import androidx.compose.foundation.text.contextmenu.provider.TextContextMenuProvider
import androidx.compose.material3.Text
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.Modifier
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assertHeightIsAtLeast
import androidx.compose.ui.test.assertWidthIsAtLeast
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.longClick
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performTextReplacement
import androidx.compose.ui.test.performTouchInput
import androidx.compose.ui.unit.dp
import com.echoledger.mobile.R
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.NamedRef
import com.echoledger.mobile.data.SegmentDto
import com.echoledger.mobile.data.TranscriptSummary
import com.echoledger.mobile.data.WordDto
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.QuietMagnifier
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.EchoToastHost
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.library.LineMenu
import com.echoledger.mobile.ui.v2.library.RowMenuContent
import com.echoledger.mobile.ui.v2.library.RowMenuSheet
import com.echoledger.mobile.ui.v2.library.TranscriptState
import com.echoledger.mobile.ui.v2.library.TranscriptTools
import com.echoledger.mobile.ui.v2.library.V2LibraryScreen
import com.echoledger.mobile.ui.v2.library.V2RecordingContent
import com.echoledger.mobile.ui.v2.library.V2RecordingScreen
import com.echoledger.mobile.ui.v2.library.WordsKey
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.workspace.V2WorkspacesContent
import kotlinx.coroutines.awaitCancellation
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.annotation.Config

/**
 * UX-23: every long press has a visible twin. A recording row's ⋮ opens the one-recording menu in the desktop's order;
 * a project's ⋮ and long press open its menu; a transcript line's speaker and time (and the turn's ⋮) open the line's
 * menu (Play from here · Copy paragraph · Rename speaker… · Copy line · Share line), while a long press on the words
 * selects them with the text toolbar's Copy · Share · Ask about this · Play from here · Select all. Screen readers hear
 * "Actions available" on rows, projects and lines.
 */
@OptIn(ExperimentalFoundationApi::class)
@Config(shadows = [QuietMagnifier::class])
class LongPressTwinsTest : ScreenTest() {
    private fun s(id: Int) = app.getString(id)

    private fun item(audioOnly: Boolean = false) = LibraryItem(
        id = ServerFixtures.SESSION_ID,
        sourceDevice = "phone",
        sourceApp = "whatsapp",
        title = "Bilal Traders",
        client = NamedRef("01JCLIENT0000000000000000A", "Acme Holdings"),
        startedAt = "2026-10-20T10:00:00+00:00",
        durationMs = 60_000,
        status = "completed",
        transcript = if (audioOnly) {
            null
        } else {
            TranscriptSummary(finalStatus = "completed", finalTranscriptId = ServerFixtures.TRANSCRIPT_ID, finalLanguage = "en")
        },
        updatedAt = "2026-10-20T10:05:00+00:00"
    )

    /** The clickable lines on screen, top to bottom, by their words. */
    private fun clickable(): List<String> = compose.onAllNodes(hasClickAction()).fetchSemanticsNodes()
        .sortedBy { it.boundsInRoot.top }
        .mapNotNull { node -> node.config.getOrNull(SemanticsProperties.Text)?.joinToString(" ") { it.text } }

    private fun customActions(matcher: SemanticsMatcher) = compose.onAllNodes(matcher).fetchSemanticsNodes()
        .flatMap { it.config.getOrNull(SemanticsActions.CustomActions).orEmpty() }.map { it.label }

    private fun press(words: String) {
        val node = compose.onAllNodes((hasText(words) or hasContentDescription(words)) and hasClickAction()).onFirst()
        runCatching { node.performScrollTo() }
        node.performClick()
        compose.waitForIdle()
    }

    private fun awaitText(words: String) = pumpUntil("\"$words\"", 20_000) {
        compose.onAllNodesWithText(words, substring = true).fetchSemanticsNodes().isNotEmpty()
    }

    // ---- A recording row's ⋮ -----------------------------------------------------------------------------------------

    @Test
    fun aRowsMenuHasTheDesktopsItemsInTheDesktopsOrder() {
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                RowMenuContent(item(), canTranscribe = false, onOpen = {}, onAction = {}, onPage = {}, onAsk = {})
            }
        }
        assertEquals(
            listOf(
                "Open",
                "Ask about this recording",
                "Pin",
                "Mark as important",
                "Mark as unread",
                "Labels",
                "Move to project",
                "Rename…",
                "Share",
                "Export",
                "Move to Trash…"
            ),
            clickable()
        )
    }

    /**
     * Share is the recording's own share sheet (the transcript as text, a link, Send), never the file
     * formats, which stay under Export.
     */
    @Test
    fun shareOpensTheShareSheetAndExportTheFormats() {
        var closed = 0
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                RowMenuSheet(
                    item(),
                    "Bilal Traders",
                    folders = emptyList(),
                    labels = emptyList(),
                    canTranscribe = false,
                    onOpen = {},
                    onAction = {},
                    onDismiss = { closed++ },
                    share = { dismiss -> androidx.compose.material3.Text("The share sheet", Modifier.clickable(onClick = dismiss)) }
                )
            }
        }
        press("Share")
        awaitText("The share sheet")
        assertTrue("no formats under Share", compose.onAllNodesWithText("Copy for AI").fetchSemanticsNodes().isEmpty())
        press("The share sheet")
        assertEquals(1, closed)
    }

    @Test
    fun exportOffersTheFormatsNotTheShareSheet() {
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                RowMenuSheet(
                    item(),
                    "Bilal Traders",
                    folders = emptyList(),
                    labels = emptyList(),
                    canTranscribe = false,
                    onOpen = {},
                    onAction = {},
                    onDismiss = {},
                    share = { androidx.compose.material3.Text("The share sheet") }
                )
            }
        }
        press("Export")
        awaitText("Copy for AI")
        assertTrue(compose.onAllNodesWithText("The share sheet").fetchSemanticsNodes().isEmpty())
    }

    @Test
    fun audioOnlyOffersTranscribeRightAfterOpenInAsksPlace() {
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                RowMenuContent(item(audioOnly = true), canTranscribe = true, onOpen = {}, onAction = {}, onPage = {}, onAsk = {})
            }
        }
        assertEquals(listOf("Open", "Transcribe…", "Pin"), clickable().take(3))
    }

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
                        ServerFixtures.libraryItem("01JB", title = "Rehman and Sons Textiles")
                    )
                )
            )
        )
        server.on("POST", "/api/sessions/bulk", FakeServer.json(200, """{"changed": 1}"""))
        runBlocking { app.graph.library.refresh() }
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                val toasts = rememberEchoToastState()
                CompositionLocalProvider(LocalEchoToasts provides toasts) {
                    V2LibraryScreen(vm, initials = "AS", onOpen = {}, onTrash = {}, onAccount = {}, onOpenAt = { _, _ -> })
                }
            }
        }
        awaitText("Bilal Traders")
    }

    @Test
    fun eachRowHasAMenuButtonThatActsOnThatRowOnly() {
        library()
        compose.onNode(hasContentDescription("Options for Bilal Traders")).performClick()
        compose.waitForIdle()
        awaitText("Move to project")
        compose.onAllNodes(hasText("Pin") and hasClickAction()).onFirst().performClick()
        pumpUntil("pinned") { server.requestsTo("POST", "/api/sessions/bulk").isNotEmpty() }
        val body = server.requestsTo("POST", "/api/sessions/bulk").last().bodyText()
        assertTrue(body, body.contains("\"pin\"") && body.contains("01JA") && !body.contains("01JB"))
    }

    /**
     * A row's Share › Share the transcript sends the transcript as Copy gives it; one that cannot be read is said, the
     * sheet stays, and nothing is shared (never the title alone).
     */
    @Test
    fun aRowsShareSendsTheTranscriptAndSaysSoWhenItCannotBeRead() {
        library()
        server.on("GET", "/api/transcripts/.+", FakeServer.json(500, """{"message":"Server error","code":"server_error"}"""))
        compose.onNode(hasContentDescription("Options for Bilal Traders")).performClick()
        compose.waitForIdle()
        press("Share")
        press("Share the transcript")
        pumpUntil("said") { vm.message.value == "The transcript could not be read. Try again." }
        assertNull("nothing shared", org.robolectric.Shadows.shadowOf(app).nextStartedActivity)
        server.on("GET", "/api/transcripts/.+", FakeServer.json(200, ServerFixtures.transcript()))
        press("Share the transcript")
        pumpUntil("shared") { org.robolectric.Shadows.shadowOf(app).peekNextStartedActivity() != null }
        val chooser = org.robolectric.Shadows.shadowOf(app).nextStartedActivity
        val sent = chooser.getParcelableExtra(android.content.Intent.EXTRA_INTENT, android.content.Intent::class.java)!!
        val text = sent.getStringExtra(android.content.Intent.EXTRA_TEXT).orEmpty()
        assertTrue(text, text.contains("Hello there.") && text.contains("Hi, thanks for calling."))
    }

    @Test
    fun talkBackHearsARowsActionsWithItsMenuAmongThem() {
        library()
        val actions = customActions(hasText("Bilal Traders", substring = true) and hasClickAction())
        assertTrue(actions.toString(), actions.containsAll(listOf("Pin", "Mark as important", "Options for Bilal Traders")))
    }

    /** TalkBack's Move to Trash… asks first, the same question as the ⋮'s Move to Trash…: one name, one behaviour. */
    @Test
    fun talkBacksDeleteAsksFirstAsTheMenusDoes() {
        library()
        val row = compose.onAllNodes(hasText("Bilal Traders", substring = true) and hasClickAction()).onFirst().fetchSemanticsNode()
        val delete = row.config[SemanticsActions.CustomActions].single { it.label == "Move to Trash…" }
        compose.runOnIdle { delete.action() }
        awaitText("Move this recording to Trash?")
        fun deletes() = server.requestsTo("POST", "/api/sessions/bulk").filter { it.bodyText().contains("\"delete\"") }
        assertTrue("nothing deleted before the answer", deletes().isEmpty())
        compose.onAllNodes(hasText("Move to Trash") and hasClickAction()).onFirst().performClick()
        pumpUntil("deleted") { deletes().isNotEmpty() }
        assertTrue(deletes().single().bodyText().contains("01JA"))
    }

    // ---- A project's ⋮ and long press ---------------------------------------------------------------------------------

    @Test
    fun aProjectsMenuButtonAndLongPressBothOpenItsMenu() {
        val asked = mutableListOf<String>()
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                V2WorkspacesContent(
                    listOf(ClientDto("01JP", "Acme Holdings"), ClientDto("01JQ", "Zed Logistics")),
                    emptyList(),
                    onOpen = {},
                    onNew = {},
                    onBack = {},
                    onProjectMenu = { asked += it.name }
                )
            }
        }
        compose.onNode(hasContentDescription("Options for Acme Holdings")).performClick()
        compose.onAllNodes(hasText("Zed Logistics", substring = true) and hasClickAction()).onFirst()
            .performTouchInput { longClick() }
        compose.waitForIdle()
        assertEquals(listOf("Acme Holdings", "Zed Logistics"), asked)
        assertEquals(
            listOf("Options for Zed Logistics"),
            customActions(hasText("Zed Logistics", substring = true) and hasClickAction())
        )
    }

    @Test
    fun pinningAProjectAsksTheServer() {
        runBlocking { app.pairLocally(server) }
        val pinned = """{"data":{"id":"01JCLIENT0000000000000000A","name":"Acme","pinned":true}}"""
        server.on("PATCH", "/api/clients/01JCLIENT0000000000000000A", FakeServer.json(200, pinned))
        server.on("GET", "/api/clients", FakeServer.json(200, ServerFixtures.clients()))
        assertTrue(runBlocking { vm.pinProject("01JCLIENT0000000000000000A", true) })
        val body = server.requestsTo("PATCH", "/api/clients/01JCLIENT0000000000000000A").single().bodyText()
        assertEquals("""{"pinned":true}""", body)
    }

    // ---- A transcript line: the speaker and time, the turn's ⋮ --------------------------------------------------------

    private fun page() {
        runBlocking { app.pairLocally(server) }
        server.on("GET", "/api/transcripts/.+", FakeServer.json(200, ServerFixtures.transcript()))
        server.on(
            "GET",
            "/api/sessions/${ServerFixtures.SESSION_ID}",
            FakeServer.json(
                200,
                ServerFixtures.sessionDetail(playbackUrl = null).trimEnd().removeSuffix("}") + ""","speaker_names":{"Client":"Omar"}}"""
            )
        )
        // In the person's own Library: Rename speaker… is theirs to use.
        val own = ServerFixtures.libraryPage(listOf(ServerFixtures.libraryItem(ServerFixtures.SESSION_ID)))
        server.on("GET", "/api/library", FakeServer.json(200, own))
        server.on("GET", "/api/clients", FakeServer.json(200, ServerFixtures.clients()))
        server.on("PUT", "/api/sessions/.+/speakers", FakeServer.json(200, """{"speaker_names":{"Client":"Omar Farooq"}}"""))
        runBlocking { app.graph.library.refresh() }
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                val toasts = rememberEchoToastState()
                CompositionLocalProvider(LocalEchoToasts provides toasts) {
                    androidx.compose.foundation.layout.Box {
                        V2RecordingScreen(vm, item(), onBack = {})
                        EchoToastHost(toasts)
                    }
                }
            }
        }
        awaitText("Hi, thanks for calling.")
        // The speakers' names come with the session, apart from the transcript's words: waited for as well.
        pumpUntil("\"Omar\"") { compose.onAllNodesWithText("Omar").fetchSemanticsNodes().isNotEmpty() }
    }

    private fun clipboard(): String? = app.getSystemService(ClipboardManager::class.java).primaryClip?.getItemAt(0)?.text?.toString()

    @Test
    fun aLongPressOnTheSpeakerOpensTheLinesMenuWithCopyParagraphAndRenameSpeaker() {
        page()
        compose.onAllNodesWithText("Omar").onFirst().performTouchInput { longClick() }
        compose.waitForIdle()
        awaitText("Copy paragraph")
        // In order, Share last: found by its id (actions.json's text.share), as the page behind the sheet has a Share of
        // its own. Rename speaker… is actions.json's too; the copies are the phone's own.
        val share = "action:text.share"
        val lines = compose.onAllNodes(hasClickAction()).fetchSemanticsNodes()
            .sortedBy { it.boundsInRoot.top }
            .mapNotNull { node ->
                if (node.config.getOrNull(SemanticsProperties.TestTag) == share) {
                    share
                } else {
                    node.config.getOrNull(SemanticsProperties.Text)?.joinToString(" ") { it.text }
                }
            }
        assertEquals(
            listOf("Copy paragraph", "Rename speaker…", "Copy line", share),
            lines.filter { it in setOf("Play from here", "Copy paragraph", "Rename speaker…", "Copy line", share) }
        )
        compose.onNode(androidx.compose.ui.test.hasTestTag("action:speaker.rename"), useUnmergedTree = true).assertExists()
        press("Copy paragraph")
        pumpUntil("paragraph copied") { clipboard() == "Omar: Hi, thanks for calling." }
    }

    /** Each turn's ⋮ is a full 48 dp touch target, not its 20 dp icon. */
    @Test
    fun aTurnsMenuButtonIsFortyEightDpSquare() {
        page()
        compose.onAllNodes(hasContentDescription("Line actions") and hasClickAction()).onFirst()
            .assertWidthIsAtLeast(48.dp)
            .assertHeightIsAtLeast(48.dp)
    }

    @Test
    fun theTurnsMenuButtonIsTheSameMenuAndRenameSpeakerAsksTheServer() {
        page()
        // The second turn's ⋮: the client's ("Omar").
        compose.onAllNodes(hasContentDescription("Line actions") and hasClickAction())[1].performClick()
        compose.waitForIdle()
        press("Rename speaker…")
        compose.onNode(hasSetTextAction()).performTextReplacement("Omar Farooq")
        press("Save")
        pumpUntil("renamed") { server.requestsTo("PUT", "/api/sessions/${ServerFixtures.SESSION_ID}/speakers").isNotEmpty() }
        val body = server.requestsTo("PUT", "/api/sessions/${ServerFixtures.SESSION_ID}/speakers").single().bodyText()
        assertEquals("""{"names":{"Client":"Omar Farooq"}}""", body)
        awaitText("Omar Farooq")
    }

    @Test
    fun talkBackHearsTheLinesMenuAsAnActionOfTheLine() {
        page()
        val line = hasText("Hi, thanks for calling.", substring = true) and hasClickAction()
        assertEquals(listOf("Line actions"), customActions(line))
    }

    @Test
    fun aParagraphIsTheSpeakersWholeTurn() {
        fun line(who: String, at: Long, words: String) = SegmentDto(1, who, at, at + 900, words)
        val lines = listOf(
            line("Me", 0, "Hello."),
            line("Client", 1_000, "Hi."),
            line("Client", 2_000, "The rate is up."),
            line("Me", 3_000, "OK.")
        )
        assertEquals(1..2, LineMenu.turnOf(lines, 2))
        assertEquals("Ali: Hi. The rate is up.", LineMenu.turnText(lines, null, 1, "Ali"))
        assertEquals("Ali: Hi. Rate up.", LineMenu.turnText(lines, listOf(null, null, "Rate up.", null), 2, "Ali"))
        assertEquals(IntRange.EMPTY, LineMenu.turnOf(lines, 9))
    }

    // ---- Selected words and the text toolbar --------------------------------------------------------------------------

    private var menu: TextContextMenuDataProvider? = null
    private val session = object : TextContextMenuSession {
        override fun close() = Unit
    }
    private val toolbar = object : TextContextMenuProvider {
        override suspend fun showTextContextMenu(dataProvider: TextContextMenuDataProvider) {
            menu = dataProvider
            try {
                awaitCancellation()
            } finally {
                menu = null
            }
        }
    }

    private val segments = listOf(
        SegmentDto(
            channel = 2,
            speaker = "Client",
            startMs = 12_000,
            endMs = 16_000,
            text = "The new rate is ninety rupees",
            words = listOf(
                WordDto("The", 12_000, 12_200),
                WordDto("new", 12_300, 12_600),
                WordDto("rate", 12_700, 13_000),
                WordDto("is", 13_100, 13_200),
                WordDto("ninety", 13_300, 13_800),
                WordDto("rupees", 13_900, 14_400)
            )
        )
    )

    private val shared = mutableListOf<String>()
    private val asked = mutableListOf<String>()
    private val played = mutableListOf<Long>()

    private fun words(lines: List<SegmentDto> = segments, select: () -> Unit = ::selectAWord) {
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                CompositionLocalProvider(LocalTextContextMenuToolbarProvider provides toolbar) {
                    V2RecordingContent(
                        item = item(),
                        transcript = TranscriptState.Lines(lines),
                        positionMs = 0,
                        durationMs = 60_000,
                        playing = false,
                        speed = 1f,
                        onPlayPause = {},
                        onSeek = {},
                        onSpeed = {},
                        onShare = {},
                        onDelete = {},
                        onRetry = {},
                        onBack = {},
                        tools = TranscriptTools(
                            canPlay = true,
                            onPlay = { played += it },
                            onShareWords = { shared += it },
                            onAskAbout = { asked += it }
                        ),
                        ask = { Text("Ask about this recording here") }
                    )
                }
            }
        }
        awaitText("ninety")
        select()
        pumpUntil("the text toolbar") { menu != null }
    }

    /** A long press on the words, three quarters along ("ninety" or "rupees"). */
    private fun selectAWord() = compose.onAllNodesWithText("The new rate is ninety rupees", useUnmergedTree = true).onFirst()
        .performTouchInput { longClick(percentOffset(0.75f, 0.5f)) }

    private fun items() = menu!!.data().components.filterIsInstance<TextContextMenuItem>()

    private fun tap(key: Any) = compose.runOnIdle { items().first { it.key == key }.onClick(session) }

    @Test
    fun aRowsAskOpensTheRecordingOnItsAskTab() {
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                V2RecordingContent(
                    item = item(),
                    transcript = TranscriptState.Lines(segments),
                    positionMs = 0,
                    durationMs = 60_000,
                    playing = false,
                    speed = 1f,
                    onPlayPause = {},
                    onSeek = {},
                    onSpeed = {},
                    onShare = {},
                    onDelete = {},
                    onRetry = {},
                    onBack = {},
                    ask = { Text("Ask about this recording here") },
                    startOnAsk = true
                )
            }
        }
        awaitText("Ask about this recording here")
    }

    @Test
    fun aLongPressOnTheWordsSelectsThemWithCopyShareAskPlayAndSelectAll() {
        words()
        val keys = items().map { it.key }
        assertTrue(keys.toString(), keys.containsAll(listOf(TextContextMenuKeys.CopyKey, TextContextMenuKeys.SelectAllKey)))
        assertEquals(
            listOf("Share", "Ask about this", "Play from here"),
            items().filter { it.key is WordsKey }.map { it.label }
        )
    }

    @Test
    fun shareAskAndPlayActOnTheSelectedWordsWithoutTouchingTheClipboard() {
        val clip = app.getSystemService(ClipboardManager::class.java)
        clip.setPrimaryClip(android.content.ClipData.newPlainText("before", "kept"))
        words()
        tap(WordsKey.Share)
        pumpUntil("shared") { shared.isNotEmpty() }
        val picked = shared.single()
        assertTrue("a word of the line: $picked", picked.isNotBlank() && "The new rate is ninety rupees".contains(picked))
        assertEquals("the clipboard is left alone", "kept", clipboard())

        pumpUntil("the toolbar closed") { menu == null }
        selectAWord()
        pumpUntil("the text toolbar again") { menu != null }
        tap(WordsKey.Play)
        pumpUntil("played") { played.isNotEmpty() }
        val word = segments[0].words.first { picked.startsWith(it.text) }
        assertEquals("from the first selected word", word.startMs, played.single())

        pumpUntil("the toolbar closed again") { menu == null }
        selectAWord()
        pumpUntil("the text toolbar once more") { menu != null }
        tap(WordsKey.Ask)
        pumpUntil("asked") { asked.isNotEmpty() }
        assertEquals(picked, asked.single())
        awaitText("Ask about this recording here")
    }

    /** Play from here starts at the words pressed, not where the same words first come in the line. */
    @Test
    fun playFromHereStartsAtThePressedWordsNotTheirFirstPlace() {
        val line = "ninety now and later ninety"
        val twice = listOf(
            SegmentDto(
                channel = 2,
                speaker = "Client",
                startMs = 12_000,
                endMs = 16_000,
                text = line,
                words = listOf(
                    WordDto("ninety", 12_000, 12_400),
                    WordDto("now", 12_500, 12_800),
                    WordDto("and", 12_900, 13_000),
                    WordDto("later", 13_100, 13_600),
                    WordDto("ninety", 13_700, 14_200)
                )
            )
        )
        words(twice) {
            // A long press on the line's last word, the second "ninety".
            compose.onAllNodesWithText(line, useUnmergedTree = true).onFirst().performTouchInput { longClick(percentOffset(0.92f, 0.5f)) }
        }
        tap(WordsKey.Play)
        pumpUntil("played") { played.isNotEmpty() }
        assertEquals("the second ninety", 13_700L, played.single())
    }

    /** Once the toolbar has closed, a Copy is a Copy again, even if Share's own copy wrote nothing. */
    @Test
    fun afterTheToolbarClosesCopyCopiesAgain() {
        words()
        val stale = items().first { it.key == WordsKey.Share }
        tap(TextContextMenuKeys.CopyKey)
        pumpUntil("copied") { clipboard()?.let { "The new rate is ninety rupees".contains(it) && it.isNotBlank() } == true }
        pumpUntil("the toolbar closed") { menu == null }
        // Share from the closed toolbar: its copy has no words to write, so nothing comes back for it.
        compose.runOnIdle { stale.onClick(session) }
        compose.waitForIdle()
        compose.mainClock.advanceTimeByFrame()
        val sharedBefore = shared.size
        app.getSystemService(ClipboardManager::class.java).setPrimaryClip(android.content.ClipData.newPlainText("before", "kept"))
        selectAWord()
        pumpUntil("the text toolbar again") { menu != null }
        tap(TextContextMenuKeys.CopyKey)
        pumpUntil("copied again") { clipboard() != "kept" }
        assertEquals("the Copy was a Copy, not a Share: $shared", sharedBefore, shared.size)
    }

    @Test
    fun copyStillCopiesTheSelectedWords() {
        words()
        tap(TextContextMenuKeys.CopyKey)
        pumpUntil("copied") { clipboard()?.let { "The new rate is ninety rupees".contains(it) && it.isNotBlank() } == true }
    }

    @Test
    fun withoutSelectingTheLinesLongPressStillOpensItsMenu() {
        var opened = 0
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                com.echoledger.mobile.ui.v2.library.TranscriptRow(
                    com.echoledger.mobile.ui.v2.library.LineUi(
                        index = 0,
                        segment = segments[0],
                        speaker = "Ali",
                        newTurn = true,
                        words = null,
                        keptOriginal = false,
                        active = false,
                        found = false,
                        spoken = -1
                    ),
                    canPlay = false,
                    onPlay = {},
                    onActions = { opened++ }
                )
            }
        }
        compose.onAllNodesWithText("The new rate is ninety rupees").onFirst().performTouchInput { longClick() }
        compose.waitForIdle()
        assertEquals(1, opened)
        assertNull("nothing is selected", menu)
    }
}
