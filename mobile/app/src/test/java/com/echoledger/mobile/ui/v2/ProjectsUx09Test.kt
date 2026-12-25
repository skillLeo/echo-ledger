package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.layout.Box
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.test.performTextReplacement
import com.echoledger.mobile.core.Owner
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.EchoToastHost
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.workspace.ProjectList
import com.echoledger.mobile.ui.v2.workspace.ProjectSort
import com.echoledger.mobile.ui.v2.workspace.V2WorkspaceScreen
import com.echoledger.mobile.ui.v2.workspace.V2WorkspacesContent
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * UX-09 on the phone: the Projects tab (All projects; one empty state with New project and Request files from a client;
 * Pinned, Projects with its sort, Archived folded at the end; a search box from 11), each account's sort and Recent, and
 * a project's page (Recordings · Files · Memory & instructions · Ask · Members, Request files in its header).
 */
class ProjectsUx09Test : ScreenTest() {
    private val archivedAt = "2026-12-01T10:00:00Z"

    private fun has(text: String) = compose.onAllNodes(hasText(text, substring = true)).fetchSemanticsNodes().isNotEmpty()

    private fun none(text: String, substring: Boolean = false) = compose.onAllNodes(hasText(text, substring)).assertCountEquals(0)

    private fun shown(text: String) = assertTrue(text, compose.onAllNodes(hasText(text)).fetchSemanticsNodes().isNotEmpty())

    /** Where [text] starts down the page (its place in the list, wherever it is scrolled). */
    private fun top(text: String): Float = compose.onAllNodes(hasText(text)).fetchSemanticsNodes().first().positionInRoot.y

    private fun inOrder(vararg texts: String) {
        val tops = texts.map { top(it) }
        assertEquals("${texts.toList()} at $tops", tops.sorted(), tops)
        assertEquals("one place each: ${texts.toList()} at $tops", tops.size, tops.toSet().size)
    }

    private fun clickLabel(label: String) = SemanticsMatcher("onClickLabel $label") {
        it.config.getOrNull(SemanticsActions.OnClick)?.label == label
    }

    private fun press(text: String) {
        val node = compose.onAllNodes(hasText(text) and hasClickAction()).onFirst()
        // A sheet's choice has no page to scroll.
        runCatching { node.performScrollTo() }
        node.performClick()
        compose.waitForIdle()
    }

    private fun list(
        live: () -> List<ClientDto>,
        archived: () -> List<ClientDto> = { emptyList() },
        sort: () -> ProjectSort = { ProjectSort.Name },
        recent: List<String> = emptyList(),
        onSort: (ProjectSort) -> Unit = {},
        onNew: () -> Unit = {},
        onRequests: () -> Unit = {},
        onRequestNew: () -> Unit = {}
    ) = show {
        EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
            V2WorkspacesContent(
                live(),
                emptyList(),
                onOpen = {},
                onNew = onNew,
                onBack = null,
                onRequests = onRequests,
                archived = archived(),
                sort = sort(),
                recent = recent,
                onSort = onSort,
                onRequestNew = onRequestNew
            )
        }
    }

    @Test
    fun noProjectsIsOneEmptyStateWithTheTwoWaysToStart() {
        var made = 0
        var asked = 0
        var listed = 0
        list({ emptyList() }, onNew = { made++ }, onRequests = { listed++ }, onRequestNew = { asked++ })
        compose.onNodeWithText("All projects").assertExists()
        compose.onNodeWithText("Keep each client's calls, files and notes together").assertExists()
        compose.onNode(hasText("New project") and hasClickAction()).performClick()
        compose.onNode(hasText("Request files from a client") and hasClickAction()).performClick()
        assertEquals(1, made)
        assertEquals(1, asked)
        assertEquals(0, listed)
        // The two ways to start are said once, in the empty state: not again in the top bar.
        compose.onAllNodes(hasContentDescription("New project")).assertCountEquals(0)
        compose.onAllNodes(hasContentDescription("Request files")).assertCountEquals(0)
        // Nothing to sort, search or fold yet; the smart folders stay under it.
        compose.onAllNodes(hasSetTextAction()).assertCountEquals(0)
        listOf("Sort: Name", "Pinned", "Projects").forEach { none(it) }
        compose.onAllNodes(hasText("Archived", substring = true)).assertCountEquals(0)
        inOrder("Keep each client's calls, files and notes together", "Folders")
    }

    @Test
    fun withEveryProjectPinnedThereIsNoEmptyProjectsHeading() {
        list({ listOf(ClientDto("b", "Bilal Traders", pinned = true), ClientDto("a", "Acme", pinned = true)) })
        inOrder("Pinned", "Bilal Traders", "Folders")
        // Nothing is left under Projects, so neither its heading nor its sort is shown.
        listOf("Projects", "Sort: Name").forEach { none(it) }
    }

    @Test
    fun theListIsPinnedThenProjectsThenArchivedFoldedAtTheEnd() {
        val live = listOf(
            ClientDto("b", "Bilal Traders", pinned = true),
            ClientDto("a", "Acme"),
            ClientDto("z", "Zed Exports"),
            ClientDto("m", "March order", parentId = "a", pinned = true),
            ClientDto("o", "April order", parentId = "a")
        )
        val archived = listOf(
            ClientDto("g", "Gone Co", archivedAt = archivedAt),
            ClientDto("gs", "Gone sub", parentId = "g", archivedAt = archivedAt)
        )
        list({ live }, { archived })
        compose.onNodeWithText("All projects").assertExists()
        inOrder("Pinned", "Bilal Traders", "March order", "Projects", "Acme", "Zed Exports", "Archived · 2", "Folders")
        // With a project, New project and Request files are in the top bar.
        compose.onAllNodes(hasContentDescription("New project") and hasClickAction()).assertCountEquals(1)
        compose.onAllNodes(hasContentDescription("Request files") and hasClickAction()).assertCountEquals(1)
        // A pinned folder is under Pinned only, a folder that isn't is inside its project; Archived is folded.
        compose.onAllNodes(hasText("March order")).assertCountEquals(1)
        listOf("April order", "Gone Co", "Gone sub").forEach { none(it) }
        compose.onNode(hasText("Archived · 2") and clickLabel("Show the archived projects")).performScrollTo().performClick()
        // Its row is the top-level one; the count is every archived project, its subfolder too (as on the desktop).
        inOrder("Archived · 2", "Gone Co", "Folders")
        none("Gone sub")
        compose.onNode(hasText("Archived · 2") and clickLabel("Hide the archived projects")).performClick()
        none("Gone Co")
    }

    @Test
    fun theSearchBoxComesFromElevenProjectsAndFindsFoldersAndArchivedOnes() {
        var archived by mutableStateOf(emptyList<ClientDto>())
        val live = (1..9).map { ClientDto("p$it", "Project $it") } + ClientDto("f", "Acme March", parentId = "p1")
        list({ live }, { archived })
        compose.onAllNodes(hasSetTextAction()).assertCountEquals(0)
        archived = listOf(ClientDto("old", "Old acme", archivedAt = archivedAt))
        compose.waitForIdle()
        compose.onNodeWithText("Search projects").assertExists()
        compose.onNode(hasSetTextAction()).performTextInput("ACME")
        compose.waitForIdle()
        compose.onNodeWithText("Acme March").assertExists()
        compose.onNodeWithText("Old acme").assertExists()
        listOf("Project 2", "Pinned", "Folders").forEach { none(it) }
        compose.onNode(hasSetTextAction()).performTextReplacement("zzz")
        compose.waitForIdle()
        compose.onNodeWithText("No project matches").assertExists()
        compose.onNode(hasSetTextAction()).performTextReplacement("")
        compose.waitForIdle()
        inOrder("Projects", "Project 1", "Project 9", "Archived · 1")
    }

    @Test
    fun sortIsNameOrRecentAndPinnedOnesStayFirst() {
        var sort by mutableStateOf(ProjectSort.Name)
        val picked = mutableListOf<ProjectSort>()
        val live = listOf(ClientDto("a", "Acme"), ClientDto("z", "Zed Exports"), ClientDto("b", "Bilal Traders", pinned = true))
        list(
            { live },
            sort = { sort },
            recent = listOf("z", "b"),
            onSort = {
                picked += it
                sort = it
            }
        )
        inOrder("Bilal Traders", "Acme", "Zed Exports")
        press("Sort: Name")
        compose.onNodeWithText("Sort projects").assertExists()
        press("Recent")
        assertEquals(listOf(ProjectSort.Recent), picked)
        compose.onNode(hasText("Sort: Recent") and hasClickAction()).assertExists()
        inOrder("Bilal Traders", "Zed Exports", "Acme")
        none("Sort projects")
    }

    @Test
    fun theSortAndRecentAreKeptForEachAccountAndForTheSessionBeforeOneIsKnown() {
        runBlocking { app.pairLocally(server) }
        pumpUntil("the pairing") { vm.settings.value.serverUrl == server.baseUrl }
        // No account known yet: kept for this session only.
        vm.setProjectSort(ProjectSort.Recent)
        vm.noteRecentProject("p1")
        pumpUntil("the session's") { vm.projectSortNow.value == ProjectSort.Recent && vm.recentProjectsNow.value == listOf("p1") }
        assertTrue(vm.settings.value.projectSorts.isEmpty() && vm.settings.value.recentProjects.isEmpty())

        val ayesha = Owner(server.baseUrl, "ayesha@bilal.pk")
        vm.updateSettings { it.copy(account = ayesha) }
        pumpUntil("Ayesha") { vm.settings.value.account == ayesha }
        assertEquals(ProjectSort.Name, ProjectList.sort(vm.settings.value))
        vm.setProjectSort(ProjectSort.Recent)
        vm.noteRecentProject("p2")
        vm.noteRecentProject("p3")
        pumpUntil("Ayesha's") { ProjectList.recent(vm.settings.value) == listOf("p3", "p2") }
        assertEquals(ProjectSort.Recent, ProjectList.sort(vm.settings.value))

        vm.updateSettings { it.copy(account = Owner(server.baseUrl, "omar@bilal.pk")) }
        pumpUntil("Omar") { vm.settings.value.account?.email == "omar@bilal.pk" }
        assertEquals(ProjectSort.Name, ProjectList.sort(vm.settings.value))
        assertEquals(emptyList<String>(), ProjectList.recent(vm.settings.value))

        vm.updateSettings { it.copy(account = ayesha) }
        pumpUntil("Ayesha again") { vm.settings.value.account == ayesha }
        assertEquals(ProjectSort.Recent, ProjectList.sort(vm.settings.value))
        assertEquals(listOf("p3", "p2"), ProjectList.recent(vm.settings.value))
    }

    private fun page(id: String, onRequest: (String) -> Unit = {}) = show {
        EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
            val toasts = rememberEchoToastState()
            CompositionLocalProvider(LocalEchoToasts provides toasts) {
                Box {
                    V2WorkspaceScreen(
                        vm,
                        id,
                        onBack = {},
                        onOpenProject = {},
                        onOpenRecording = {},
                        onOpenAt = { _, _ -> },
                        onRequest = onRequest
                    )
                    EchoToastHost(toasts, Modifier.align(Alignment.BottomCenter))
                }
            }
        }
    }

    private fun tabs() = compose.onAllNodes(SemanticsMatcher.expectValue(SemanticsProperties.Role, Role.Tab))
        .fetchSemanticsNodes().map { ParityKit.name(it) }

    @Test
    fun aProjectsPageHasUx09sTabsAndRequestFilesInItsHeader() {
        WorkspaceFixtures.serve(server, vm, app)
        val requested = mutableListOf<String>()
        page(WorkspaceFixtures.PROJECT) { requested += it }
        pumpUntil("the page") { has("Payment terms for the March shipment") }
        assertEquals(listOf("Recordings", "Files", "Memory & instructions", "Ask", "Members"), tabs())
        press("Request files")
        assertEquals(listOf(WorkspaceFixtures.PROJECT), requested)
        // The screens kept in its meetings are under Files, its call notes under Memory & instructions.
        press("Files")
        pumpUntil("the screens") { has("Kick-off") }
        shown("Screens")
        press("Memory & instructions")
        pumpUntil("the call notes") { has("40% advance") }
        shown("Call notes")
        // The opened project is first in Recent (the account's, or this session's while it isn't known).
        assertEquals(listOf(WorkspaceFixtures.PROJECT), ProjectList.recent(vm.settings.value) ?: vm.recentProjectsNow.value)
    }

    @Test
    fun aProjectsRecordingsCanBeSearchedAndSortedAsOnTheDesktop() {
        WorkspaceFixtures.serve(server, vm, app)
        fun item(id: String, title: String, day: Int) =
            ServerFixtures.libraryItem(id, title = title, startedAt = "2026-11-${day}T06:42:00+00:00", client = "Qureshi Textiles")
        val items = listOf(
            item("s1", "Payment terms for the March shipment", 17),
            item("s3", "Advance invoice", 10),
            item("s4", "Shipping dates", 20)
        )
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(items)))
        vm.refresh()
        pumpUntil("three recordings") { vm.library.value.count { it.client?.id == WorkspaceFixtures.PROJECT } == 3 }
        page(WorkspaceFixtures.PROJECT)
        pumpUntil("the page") { has("Advance invoice") }
        // Newest first, as the Library; then the desktop's other orders.
        inOrder("Shipping dates", "Payment terms for the March shipment", "Advance invoice")
        press("Name A–Z")
        inOrder("Advance invoice", "Payment terms for the March shipment", "Shipping dates")
        press("Oldest")
        inOrder("Advance invoice", "Payment terms for the March shipment", "Shipping dates")
        press("Newest")
        inOrder("Shipping dates", "Payment terms for the March shipment", "Advance invoice")
        // The search box (the first field on the tab, before the filing rules) keeps only what matches; nothing says so.
        shown("Search Qureshi Textiles")
        compose.onAllNodes(hasSetTextAction()).onFirst().performTextInput("shipping")
        compose.waitForIdle()
        shown("Shipping dates")
        listOf("Advance invoice", "Payment terms for the March shipment").forEach { none(it) }
        compose.onAllNodes(hasSetTextAction()).onFirst().performTextReplacement("zzz")
        compose.waitForIdle()
        shown("No recordings match")
    }

    @Test
    fun aPlanWithoutAiNotesHasNoAskTab() {
        WorkspaceFixtures.serve(server, vm, app)
        vm.updateSettings { it.copy(plan = it.plan.copy(aiNotes = false)) }
        pumpUntil("the plan") { !vm.settings.value.plan.aiNotes }
        page(WorkspaceFixtures.PROJECT)
        pumpUntil("the page") { has("Payment terms for the March shipment") }
        assertEquals(listOf("Recordings", "Files", "Memory & instructions", "Members"), tabs())
    }

    private fun serveMembers() {
        server.on(
            "GET",
            "/api/shares",
            FakeServer.json(
                200,
                """{"data":[{"id":"l1","active":true,"kind":"client","audience":"people","people":["sara@bilal.pk"],"view_count":2},
                {"id":"l2","active":true,"kind":"client","audience":"public","view_count":0},
                {"id":"l3","active":false,"kind":"client","audience":"people","people":["gone@bilal.pk"],
                "revoked_at":"2026-12-01T10:00:00Z"}]}"""
            )
        )
        server.on("GET", "/api/sent") { request ->
            if (request.url.queryParameter("client_id") == WorkspaceFixtures.PROJECT) {
                FakeServer.json(
                    200,
                    """{"data":[{"id":"t1","kind":"client","to":{"name":"Omar Rehman","email":"omar@bilal.pk"},
                    "sent_at":"2026-12-02T09:00:00Z"}]}"""
                )
            } else {
                FakeServer.json(200, """{"data":[]}""")
            }
        }
    }

    @Test
    fun membersAreYouTheTeammatesItWasSentToWithItsProjectAndWhoeverItsLinksLetIn() {
        WorkspaceFixtures.serve(server, vm, app)
        serveMembers()
        page(WorkspaceFixtures.FOLDER)
        pumpUntil("the folder") { has("Cutting schedule") }
        press("Members")
        pumpUntil("the members") { has("Omar Rehman") }
        compose.onNodeWithText("Who can open it").assertExists()
        compose.onNodeWithText("You").assertExists()
        compose.onNodeWithText("Created by you").assertExists()
        // Sent with the project it sits in, and both its sends asked for.
        compose.onNodeWithText("omar@bilal.pk · Sent with Qureshi Textiles · can open it until you stop sharing").assertExists()
        assertEquals(
            setOf(WorkspaceFixtures.FOLDER, WorkspaceFixtures.PROJECT),
            server.requestsTo("GET", "/api/sent").map { it.url.queryParameter("client_id") }.toSet()
        )
        assertTrue(compose.onAllNodes(hasText("sara@bilal.pk") and hasText("Through a share link")).fetchSemanticsNodes().isNotEmpty())
        none("gone@", substring = true)
        compose.onNodeWithText("Only you and these can open March order. Change who can from Share.").assertExists()
        // The open links under Share links (the revoked one is not), then Share and Send to a teammate….
        inOrder("Who can open it", "Share links", "Only sara@bilal.pk")
        compose.onAllNodes(hasText("Anyone with the link")).assertCountEquals(2)
        compose.onNode(hasText("Share") and hasClickAction()).assertExists()
        compose.onNode(hasText("Send to a teammate…") and hasClickAction()).assertExists()
    }

    @Test
    fun membersFromTheServerCountTheSendsAndLinksOfTheProjectItSitsIn() {
        WorkspaceFixtures.serve(server, vm, app)
        val parent = """{"id":"${WorkspaceFixtures.PROJECT}","name":"Qureshi Textiles"}"""
        server.on(
            "GET",
            "/api/clients/${WorkspaceFixtures.FOLDER}/members",
            FakeServer.json(
                200,
                """{"people":[{"name":"Omar Rehman","email":"omar@bilal.pk","avatar_url":null,"avatar_version":null,"avatar_color":2,
                "ways":[{"via":"sent","project":null},{"via":"link","project":$parent}]},
                {"name":null,"email":"sara@bilal.pk","avatar_url":null,"avatar_version":null,"avatar_color":null,
                "ways":[{"via":"link","project":$parent}]}],
                "links":[{"id":"l1","active":true,"kind":"project","client_id":"${WorkspaceFixtures.PROJECT}","audience":"public",
                "view_count":2,
                "project":$parent}]}"""
            )
        )
        page(WorkspaceFixtures.FOLDER)
        pumpUntil("the folder") { has("Cutting schedule") }
        press("Members")
        pumpUntil("the members") { has("Omar Rehman") }
        // One read: the server counts the project it sits in, as the web's Members tab does.
        assertEquals(0, server.requestsTo("GET", "/api/shares").size + server.requestsTo("GET", "/api/sent").size)
        compose.onNodeWithText(
            "omar@bilal.pk · Sent to them · can open it until you stop sharing; Through a share link of Qureshi Textiles"
        ).assertExists()
        assertTrue(
            compose.onAllNodes(hasText("sara@bilal.pk") and hasText("Through a share link of Qureshi Textiles"))
                .fetchSemanticsNodes().isNotEmpty()
        )
        // Anyone with its link, said as that project's, and the link itself under Share links.
        assertTrue(
            compose.onAllNodes(hasText("Anyone with the link") and hasText("Through a share link of Qureshi Textiles"))
                .fetchSemanticsNodes().isNotEmpty()
        )
        assertTrue(compose.onAllNodes(hasText("A link of Qureshi Textiles", substring = true)).fetchSemanticsNodes().isNotEmpty())
        compose.onNodeWithText("Only you and these can open March order. Change who can from Share.").assertExists()
    }

    @Test
    fun aServerWithoutAProjectsLinksSaysSharingNeedsANewerOne() {
        WorkspaceFixtures.serve(server, vm, app)
        vm.updateSettings { it.copy(account = Owner(server.baseUrl, "ayesha@bilal.pk")) }
        pumpUntil("the account") { vm.settings.value.account != null }
        page(WorkspaceFixtures.PROJECT)
        pumpUntil("the page") { has("Payment terms for the March shipment") }
        press("Members")
        pumpUntil("the note") { has("Sharing a project needs a newer EchoLedger server.") }
        // The account's own name (here its email) when it is known.
        compose.onNodeWithText("ayesha@bilal.pk (you)").assertExists()
        compose.onAllNodes(hasText("Send to a teammate…") and hasClickAction()).assertCountEquals(0)
        none("Share links")
    }

    @Test
    fun membersThatDidntLoadOfferTryAgain() {
        WorkspaceFixtures.serve(server, vm, app)
        server.on("GET", "/api/shares", FakeServer.json(500, """{"message":"down"}"""))
        page(WorkspaceFixtures.PROJECT)
        pumpUntil("the page") { has("Payment terms for the March shipment") }
        press("Members")
        pumpUntil("the error") { has("Who can open it didn't load") }
        server.on("GET", "/api/shares", FakeServer.json(200, """{"data":[]}"""))
        server.on("GET", "/api/sent", FakeServer.json(200, """{"data":[]}"""))
        press("Try again")
        pumpUntil("the members") {
            has("Only you can open Qureshi Textiles: a project is private until you share it, even in a team.")
        }
        compose.onNode(hasText("Send to a teammate…") and hasClickAction()).assertExists()
    }
}
