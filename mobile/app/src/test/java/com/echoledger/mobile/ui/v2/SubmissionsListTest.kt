package com.echoledger.mobile.ui.v2

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.performSemanticsAction
import com.echoledger.mobile.data.ActivityItemDto
import com.echoledger.mobile.data.ActivityResponse
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.activity.ActivityActions
import com.echoledger.mobile.ui.v2.activity.V2ActivityContent
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.requests.V2SubmissionsPage
import com.echoledger.mobile.ui.v2.requests.plainSender
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.UiFlags
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.workspace.V2WorkspacesContent
import com.echoledger.mobile.ui.v2.workspace.V2WorkspacesScreen
import java.time.LocalDate
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Where submissions through request links are found on the phone (plans/REQUEST_MESSAGES.md R4 b, contract 2.0.0-cc):
 * the Library's Submissions under the Projects list's folders (once the server counts one), its list newest first with
 * Show more, and the bell's `request_received` item opening its submission.
 */
class SubmissionsListTest : ScreenTest() {
    private fun row(id: String, name: String?, link: String, counts: String) = """{"id":"$id","request_link_id":"r1",
        "request_link_title":"$link","client_id":null,"sender":{"name":${name?.let { "\"$it\"" } ?: "null"},"email":null},
        "message_html":"","message_text":"","counts":$counts,"parts":[],"created_at":"2026-12-24T10:00:00Z"}"""

    private val opened = mutableListOf<String>()

    private fun has(text: String) = compose.onAllNodesWithText(text, substring = true).fetchSemanticsNodes().isNotEmpty()

    private fun tap(text: String) {
        compose.onAllNodes(hasText(text, substring = true) and hasClickAction()).onFirst().performSemanticsAction(SemanticsActions.OnClick)
        compose.waitForIdle()
    }

    private fun showList(first: String, more: String? = null) {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        server.on("GET", "/api/request-submissions") { req ->
            if (req.url.queryParameter("cursor") == "c2" && more != null) FakeServer.json(200, more) else FakeServer.json(200, first)
        }
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    V2SubmissionsPage(vm, clientId = null, onBack = {}, onOpen = { opened += it })
                }
            }
        }
    }

    @Test
    fun theLibrarysSubmissionsListNewestFirstWithShowMore() {
        val counts = """{"voice_notes":1,"recordings":0,"screenshots":0,"files":2}"""
        showList(
            first = """{"data":[${row("sub1", "Ahmed", "Send me your files", counts)}],"next_cursor":"c2"}""",
            more = """{"data":[${row("sub2", null, "Invoices", """{"voice_notes":0,"recordings":0,"screenshots":0,"files":0}""")}],
                "next_cursor":null}"""
        )
        pumpUntil("the first page") { has("Ahmed") }
        // Only those with no project, newest first.
        assertEquals("none", server.requestsTo("GET", "/api/request-submissions").first().url.queryParameter("client_id"))
        assertTrue(has("Send me your files · 1 voice note, 2 files"))
        tap("Show more")
        pumpUntil("the next page") { has("Someone") }
        // A message alone says so.
        assertTrue(has("Invoices · Message"))
        assertFalse(has("Show more"))
        tap("Ahmed")
        assertEquals(listOf("sub1"), opened)
    }

    /** The server sends no text for a send of files only, and leaves a very long message's HTML out of the list. */
    @Test
    fun aSendWithoutAMessageAndAVeryLongOneListLikeTheOthers() {
        fun sent(id: String, name: String, html: String, text: String, cut: Boolean) = """{"id":"$id","request_link_id":"r1",
            "request_link_title":"Send me your files","client_id":null,"sender":{"name":"$name","email":null},
            "message_html":$html,"message_text":$text,"message_cut":$cut,"message_chars":0,
            "counts":{"voice_notes":0,"recordings":0,"screenshots":0,"files":2},"parts":[],"created_at":"2026-12-24T10:00:00Z"}"""
        val rows = listOf(
            sent("sub1", "Ahmed", "null", "null", cut = false),
            sent("sub2", "Sara", "null", "\"The first words…\"", cut = true),
            sent("sub3", "Bilal", "\"<p>Hi</p>\"", "\"Hi\"", cut = false)
        )
        showList(first = """{"data":[${rows.joinToString(",")}],"next_cursor":null}""")
        pumpUntil("the list") { has("Ahmed") }
        assertTrue(has("Sara"))
        assertTrue(has("Bilal"))
        assertFalse(has("Couldn't load"))
    }

    @Test
    fun noSubmissionsSaysWhereTheyComeFrom() {
        showList(first = """{"data":[],"next_cursor":null}""")
        pumpUntil("the empty state") { has("No submissions yet") }
        assertTrue(has("What people send through your request links without a project shows up here."))
    }

    private fun showProjects(counts: Map<String, Int>?, onSubmissions: (() -> Unit)?) = show {
        EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
            V2WorkspacesContent(
                emptyList(),
                emptyList(),
                onOpen = {},
                onNew = {},
                onBack = null,
                serverCounts = counts,
                onSubmissions = onSubmissions
            )
        }
    }

    @Test
    fun theProjectsListShowsSubmissionsUnderTheFoldersOnceThereIsOne() {
        var opens = 0
        showProjects(mapOf("inbox" to 0, "submissions" to 2)) { opens++ }
        assertTrue(has("2 submissions"))
        tap("Submissions")
        assertEquals(1, opens)
    }

    @Test
    fun noSubmissionsOrNoFlagListsNoRow() {
        var counts by mutableStateOf<Map<String, Int>?>(mapOf("submissions" to 0))
        var open by mutableStateOf<(() -> Unit)?>({})
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                V2WorkspacesContent(
                    emptyList(),
                    emptyList(),
                    onOpen = {},
                    onNew = {},
                    onBack = null,
                    serverCounts = counts,
                    onSubmissions = open
                )
            }
        }
        assertFalse(has("Submissions"))
        // The flag off: the screen gives no way to open them, so no row even with some.
        counts = mapOf("submissions" to 3)
        open = null
        compose.waitForIdle()
        assertFalse(has("Submissions"))
    }

    @Test
    fun theRedesignedProjectsListSubmissionsUnderTheirFoldersToo() {
        WorkspaceFixtures.serve(server, vm, app)
        server.on("GET", "/api/library/views", FakeServer.json(200, """{"folders":{"inbox":0,"submissions":2}}"""))
        val flags = listOf(UiFlags.PROJECTS_V2, UiFlags.REQUEST_MESSAGES)
        vm.updateSettings { it.copy(uiFlags = it.uiFlags + flags.associateWith { true }) }
        pumpUntil("the flags") { flags.all { vm.settings.value.uiFlags[it] == true } }
        var opens = 0
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    V2WorkspacesScreen(vm, onOpen = {}, onFolder = {}, onRequests = {}, onBack = null, onSubmissions = { opens++ })
                }
            }
        }
        // The cards' Your projects tab keeps the smart folders, Submissions among them once one has come in.
        pumpUntil("the row") { has("2 submissions") }
        tap("Submissions")
        assertEquals(1, opens)
    }

    @Test
    fun aProjectsPageOpensItsSubmissionsOnceThereIsOne() {
        WorkspaceFixtures.serve(server, vm, app)
        val counts = """{"voice_notes":0,"recordings":0,"screenshots":0,"files":1}"""
        server.on(
            "GET",
            "/api/request-submissions",
            FakeServer.json(200, """{"data":[${row("sub1", "Ahmed", "Invoices", counts)},${row("sub2", "Sara", "Invoices", counts)}]}""")
        )
        vm.updateSettings { it.copy(uiFlags = it.uiFlags + (com.echoledger.mobile.ui.v2.shell.UiFlags.REQUEST_MESSAGES to true)) }
        pumpUntil("the flag") { vm.settings.value.uiFlags[com.echoledger.mobile.ui.v2.shell.UiFlags.REQUEST_MESSAGES] == true }
        val asked = mutableListOf<String>()
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    com.echoledger.mobile.ui.v2.workspace.V2WorkspaceScreen(
                        vm,
                        WorkspaceFixtures.PROJECT,
                        onBack = {},
                        onOpenProject = {},
                        onOpenRecording = {},
                        onOpenAt = { _, _ -> },
                        onSubmissions = { asked += it }
                    )
                }
            }
        }
        pumpUntil("the button") { has("2 submissions") }
        assertEquals(
            WorkspaceFixtures.PROJECT,
            server.requestsTo("GET", "/api/request-submissions").first().url.queryParameter("client_id")
        )
        tap("2 submissions")
        assertEquals(listOf(WorkspaceFixtures.PROJECT), asked)
    }

    @Test
    fun theBellsRequestReceivedOpensItsSubmission() {
        val submissions = mutableListOf<String>()
        val answer = ActivityResponse(
            listOf(
                ActivityItemDto(
                    id = "a1",
                    kind = "request_received",
                    title = "New message and 2 files from Ahmed",
                    body = "Send me your files",
                    read = true,
                    at = "2026-11-21T09:00:00Z",
                    requestSubmissionId = "sub1"
                )
            ),
            unreadCount = 0
        )
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    V2ActivityContent(
                        load = { answer },
                        markRead = { 0 },
                        waiting = emptyList(),
                        failedUploads = emptyList(),
                        untranscribed = 0,
                        failedTranscripts = 0,
                        skipped = emptyList(),
                        missed = emptyList(),
                        actions = ActivityActions(
                            onOpenRecording = { opened += it },
                            onFix = {},
                            onOpenUntranscribed = {},
                            onOpenSubmission = { submissions += it }
                        ),
                        onKeep = {},
                        onSaveAudio = {},
                        onDiscard = {},
                        onRetryUploads = {},
                        onRestore = {},
                        onMissedRead = {},
                        onMissedDismiss = {},
                        today = LocalDate.parse("2026-11-21")
                    )
                }
            }
        }
        pumpUntil("the item") { has("New message and 2 files from Ahmed") }
        tap("New message and 2 files from Ahmed")
        assertEquals(listOf("sub1"), submissions)
        assertTrue(opened.isEmpty())
    }

    @Test
    fun aSendersNameLosesTheMarksThatWouldTurnItRound() {
        // A stranger types the name: an override would show "Ahmedexe.png" for "Ahmed\u202Egnp.exe".
        assertEquals("Ahmedgnp.exe", plainSender("Ahmed\u202Egnp.exe"))
        assertEquals("Sara", plainSender("\u2067Sara\u2069"))
        assertEquals("", plainSender("\u202E\u2066 "))
        assertEquals("ali@example.com", plainSender(" ali@example.com\u0007"))
        assertEquals("", plainSender(null))
    }
}
