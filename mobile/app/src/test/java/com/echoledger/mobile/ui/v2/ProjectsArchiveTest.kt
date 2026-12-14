package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.layout.Box
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import com.echoledger.mobile.core.PlanState
import com.echoledger.mobile.core.Problems
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.settle
import com.echoledger.mobile.ui.v2.components.EchoToastHost
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.VmMessages
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.workspace.V2RequestsPage
import com.echoledger.mobile.ui.v2.workspace.V2WorkspaceScreen
import com.echoledger.mobile.ui.v2.workspace.V2WorkspacesScreen
import java.util.concurrent.CopyOnWriteArraySet
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Pinned and archived projects (UX-09) on the phone. Pin or Unpin in a project's menu (`PATCH /api/clients/{id}` with
 * `pinned`, on every server) moves it under Pinned. Archived projects (contract 2.0.0-ai): with a server that can
 * archive, the list asks for `?archived=1`, keeps the archived ones under Archived at its end, and a project's menu has
 * Archive or Unarchive (`POST /api/clients/{id}/archive|unarchive`); a server without `archived_at` has neither, and
 * nothing breaks. A refused change says why (403 not_allowed, 404 client_not_found, 409 project_archived), in English
 * and Urdu. A viewer has neither Pin nor Archive; a request link into an archived project still names it.
 */
class ProjectsArchiveTest : ScreenTest() {
    private companion object {
        const val ACME = "01JACME0000000000000000000"
        const val ZED = "01JZED00000000000000000000"
        const val OLD = "01JOLD00000000000000000000"
        const val OLD_SUB = "01JOLDSUB00000000000000000"
        const val AT = "2026-12-01T10:00:00Z"
    }

    private class Project(val id: String, val name: String, val parent: String? = null)

    private val projects = listOf(
        Project(ACME, "Acme"),
        Project(ZED, "Zed Exports"),
        Project(OLD, "Old Co"),
        Project(OLD_SUB, "Old sub", OLD)
    )

    /** What the server has archived: the project and every one below it. */
    private val archived = CopyOnWriteArraySet(listOf(OLD, OLD_SUB))

    /** What the server has pinned. */
    private val pinned = CopyOnWriteArraySet<String>()

    private fun below(id: String): List<String> = listOf(id) + projects.filter { it.parent == id }.flatMap { below(it.id) }

    private fun json(p: Project, canArchive: Boolean): String = buildString {
        append("""{"id":"${p.id}","name":"${p.name}","session_count":0,"pinned":${p.id in pinned}""")
        p.parent?.let { append(""","parent_id":"$it"""") }
        if (canArchive) append(""","archived_at":${if (p.id in archived) "\"$AT\"" else "null"}""")
        append("}")
    }

    /** A server of 2.0.0-ai ([canArchive]: `archived_at` on every project, `?archived=1` read) or an older one. */
    private fun serve(canArchive: Boolean) {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(emptyList())))
        server.on("GET", "/api/clients") { request ->
            val all = !canArchive || request.url.queryParameter("archived") == "1"
            val listed = projects.filter { all || it.id !in archived }
            FakeServer.json(200, """{"data":[${listed.joinToString(",") { json(it, canArchive) }}]}""")
        }
        // Pin and Unpin, on every server.
        server.on("PATCH", "/api/clients/[^/]+") { request ->
            val id = request.url.encodedPath.substringAfterLast("/")
            if (request.bodyText().contains("\"pinned\":true")) pinned += id else pinned -= id
            FakeServer.json(200, """{"data":${json(projects.first { it.id == id }, canArchive)}}""")
        }
        if (canArchive) {
            server.on("POST", "/api/clients/[^/]+/(archive|unarchive)") { request ->
                val parts = request.url.encodedPath.split("/")
                val id = parts[parts.size - 2]
                if (parts.last() == "archive") {
                    archived += below(id)
                } else {
                    archived -= below(id).toSet()
                    var up = projects.first { it.id == id }.parent
                    while (up != null) {
                        archived -= up
                        up = projects.first { it.id == up }.parent
                    }
                }
                FakeServer.json(200, """{"data":${json(projects.first { it.id == id }, true)}}""")
            }
        }
        vm.refresh()
    }

    private fun has(text: String) = compose.onAllNodes(hasText(text, substring = true)).fetchSemanticsNodes().isNotEmpty()

    private fun press(text: String) {
        val node = compose.onAllNodes(hasText(text) and hasClickAction()).onFirst()
        runCatching { node.performScrollTo() }
        node.performClick()
        compose.waitForIdle()
    }

    private fun menu() {
        compose.onNode(hasContentDescription("Project menu")).performClick()
        compose.waitForIdle()
    }

    private var page by mutableStateOf<String?>(null)

    /** The Projects tab, and a project's page once one is opened (Back to the list). */
    private fun showProjects() = show {
        EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
            val toasts = rememberEchoToastState()
            CompositionLocalProvider(LocalEchoToasts provides toasts) {
                Box {
                    val open = page
                    if (open == null) {
                        V2WorkspacesScreen(vm, onOpen = { page = it }, onFolder = {}, onRequests = {}, onBack = null)
                    } else {
                        V2WorkspaceScreen(
                            vm,
                            open,
                            onBack = { page = null },
                            onOpenProject = {},
                            onOpenRecording = {},
                            onOpenAt = { _, _ -> },
                            onRequest = {}
                        )
                    }
                    EchoToastHost(toasts, Modifier.align(Alignment.BottomCenter))
                }
            }
        }
    }

    @Test
    fun aServerThatCanArchiveHasArchivedLastAndArchiveAndUnarchiveInTheMenu() {
        serve(canArchive = true)
        pumpUntil("the projects") { vm.clients.value.size == 2 && vm.archivedClients.value.size == 2 && vm.archiveSupported.value }
        assertTrue(server.requestsTo("GET", "/api/clients").all { it.url.queryParameter("archived") == "1" })
        assertEquals(listOf("Acme", "Zed Exports"), vm.clients.value.map { it.name })
        showProjects()
        pumpUntil("Archived") { has("Archived · 2") }
        assertFalse(has("Old Co"))
        press("Archived · 2")
        assertTrue(has("Old Co"))
        // Its folder is inside it, not a row of its own.
        assertFalse(has("Old sub"))

        press("Acme")
        pumpUntil("Acme's page") { compose.onAllNodes(hasContentDescription("Project menu")).fetchSemanticsNodes().isNotEmpty() }
        compose.onAllNodes(hasText("Request files") and hasClickAction()).assertCountEquals(1)
        menu()
        compose.onAllNodes(hasText("Unarchive")).assertCountEquals(0)
        compose.onAllNodes(hasText("New folder inside")).assertCountEquals(1)
        press("Archive")
        pumpUntil("the archive") { server.requestsTo("POST", "/api/clients/$ACME/archive").isNotEmpty() }
        // The name kept in its own direction (isolated), as the web says it.
        pumpUntil("the toast") { has("“\u2068Acme\u2069” and its subfolders are under Archived, at the end of Projects.") }
        pumpUntil("the lists read again") { vm.archivedClients.value.any { it.id == ACME } && vm.clients.value.none { it.id == ACME } }
        // It stays open, says it is archived, and takes no requested files.
        assertTrue(has("· Archived"))
        compose.onAllNodes(hasText("Request files") and hasClickAction()).assertCountEquals(0)
        // The first toast's time runs out, so the next one shows.
        compose.mainClock.advanceTimeBy(6_000)
        pumpUntil("the first toast gone") { !has("and its subfolders are under Archived") }

        menu()
        compose.onAllNodes(hasText("Archive")).assertCountEquals(0)
        // An archived project takes nothing new: no folder inside it, and no Pin, until it is unarchived.
        compose.onAllNodes(hasText("New folder inside")).assertCountEquals(0)
        compose.onAllNodes(hasText("Pin")).assertCountEquals(0)
        press("Unarchive")
        pumpUntil("the unarchive") { server.requestsTo("POST", "/api/clients/$ACME/unarchive").isNotEmpty() }
        pumpUntil("the toast") { has("Project unarchived") }
        pumpUntil("the lists read again") { vm.clients.value.any { it.id == ACME } }
        // Both without a body.
        assertTrue(server.requestsTo("POST", "/api/clients/$ACME/.*").all { it.bodyText().isEmpty() })

        page = null
        compose.waitForIdle()
        pumpUntil("the list") { has("Archived · 2") }
    }

    @Test
    fun anOlderServerHasNoArchivedSectionAndNoArchiveAndNothingBreaks() {
        serve(canArchive = false)
        pumpUntil("the projects") { vm.clients.value.size == 4 }
        assertFalse(vm.archiveSupported.value)
        assertTrue(vm.archivedClients.value.isEmpty())
        showProjects()
        pumpUntil("the list") { has("Zed Exports") }
        // Every project of the older server is in use; none is under an Archived heading.
        assertTrue(has("Old Co"))
        compose.onAllNodes(hasText("Archived", substring = true)).assertCountEquals(0)
        press("Acme")
        pumpUntil("Acme's page") { compose.onAllNodes(hasContentDescription("Project menu")).fetchSemanticsNodes().isNotEmpty() }
        menu()
        assertTrue(has("Delete project"))
        compose.onAllNodes(hasText("Archive")).assertCountEquals(0)
        compose.onAllNodes(hasText("Unarchive")).assertCountEquals(0)
        // Pinning is older than archiving: there either way.
        compose.onAllNodes(hasText("Pin") and hasClickAction()).assertCountEquals(1)
    }

    private fun top(text: String): Float = compose.onAllNodes(hasText(text)).fetchSemanticsNodes().first().positionInRoot.y

    private fun openPage(name: String) {
        press(name)
        pumpUntil("$name's page") { compose.onAllNodes(hasContentDescription("Project menu")).fetchSemanticsNodes().isNotEmpty() }
    }

    @Test
    fun pinAndUnpinAreInTheProjectMenuAndPinnedIsListedFirst() {
        serve(canArchive = true)
        pumpUntil("the projects") { vm.clients.value.size == 2 && vm.archiveSupported.value }
        showProjects()
        pumpUntil("the list") { has("Zed Exports") }
        compose.onAllNodes(hasText("Pinned")).assertCountEquals(0)

        openPage("Zed Exports")
        menu()
        compose.onAllNodes(hasText("Unpin")).assertCountEquals(0)
        press("Pin")
        val path = "/api/clients/$ZED"
        pumpUntil("the pin") { server.requestsTo("PATCH", path).isNotEmpty() }
        assertEquals("""{"pinned":true}""", server.requestsTo("PATCH", path).last().bodyText())
        // Said at once, the name kept in its own direction: the list it changes is not on this page.
        pumpUntil("the toast") { has("“\u2068Zed Exports\u2069” is pinned at the top of Projects.") }
        pumpUntil("the lists read again") { vm.clients.value.first { it.id == ZED }.pinned }

        page = null
        compose.waitForIdle()
        pumpUntil("Pinned") { compose.onAllNodes(hasText("Pinned")).fetchSemanticsNodes().isNotEmpty() }
        assertTrue("Zed Exports under Pinned, before Acme", top("Pinned") < top("Zed Exports") && top("Zed Exports") < top("Acme"))

        openPage("Zed Exports")
        menu()
        compose.onAllNodes(hasText("Pin")).assertCountEquals(0)
        press("Unpin")
        pumpUntil("the unpin") { server.requestsTo("PATCH", path).size == 2 }
        assertEquals("""{"pinned":false}""", server.requestsTo("PATCH", path).last().bodyText())
        pumpUntil("the lists read again") { !vm.clients.value.first { it.id == ZED }.pinned }
    }

    @Test
    fun aViewerHasNeitherPinNorArchive() {
        serve(canArchive = true)
        pumpUntil("the projects") { vm.clients.value.size == 2 && vm.archiveSupported.value }
        vm.updateSettings { it.copy(plan = PlanState(workspace = "Acme team", role = "viewer")) }
        pumpUntil("a viewer") { vm.settings.value.plan.viewer }
        showProjects()
        pumpUntil("the list") { has("Acme") }
        openPage("Acme")
        menu()
        assertTrue(has("Rename"))
        listOf("Pin", "Unpin", "Archive", "Unarchive").forEach { compose.onAllNodes(hasText(it)).assertCountEquals(0) }
    }

    private fun listMenu(name: String) {
        compose.onNode(hasContentDescription("Options for $name")).performClick()
        compose.waitForIdle()
    }

    @Test
    fun theListsMenuHasPinForALiveProjectAndNoneForAnArchivedOneOrAViewer() {
        serve(canArchive = true)
        pumpUntil("the projects") { vm.clients.value.size == 2 && vm.archivedClients.value.size == 2 && vm.archiveSupported.value }
        showProjects()
        pumpUntil("Archived") { has("Archived · 2") }

        listMenu("Acme")
        compose.onAllNodes(hasText("Pin") and hasClickAction()).assertCountEquals(1)
        press("Open")
        pumpUntil("Acme's page") { compose.onAllNodes(hasContentDescription("Project menu")).fetchSemanticsNodes().isNotEmpty() }
        page = null
        compose.waitForIdle()

        // An archived project is unarchived before it is pinned, as on its page.
        press("Archived · 2")
        listMenu("Old Co")
        assertTrue(has("Rename"))
        compose.onAllNodes(hasText("Pin")).assertCountEquals(0)
        compose.onAllNodes(hasText("Unpin")).assertCountEquals(0)
        press("Open")
        pumpUntil("Old Co's page") { compose.onAllNodes(hasContentDescription("Project menu")).fetchSemanticsNodes().isNotEmpty() }
        page = null
        compose.waitForIdle()

        // A viewer pins nothing.
        vm.updateSettings { it.copy(plan = PlanState(workspace = "Acme team", role = "viewer")) }
        pumpUntil("a viewer") { vm.settings.value.plan.viewer }
        listMenu("Acme")
        assertTrue(has("Rename"))
        compose.onAllNodes(hasText("Pin")).assertCountEquals(0)
    }

    @Test
    fun everyProjectMenuIsToldWhetherItOffersPin() {
        // No default: a new caller has to say whether Pin is offered (not for an archived project or a viewer).
        val menu = java.io.File("src/main/java/com/echoledger/mobile/ui/v2/workspace/ProjectMenu.kt").readText()
        assertTrue(Regex("""fun ProjectMenuSheet\([\s\S]*?pinnable: Boolean[\s\S]*?\) \{""").containsMatchIn(menu))
        assertFalse(Regex("""pinnable: Boolean\s*=""").containsMatchIn(menu))
    }

    @Test
    fun aRequestLinkIntoAnArchivedProjectIsNamedForIt() {
        serve(canArchive = true)
        server.on(
            "GET",
            "/api/request-links",
            FakeServer.json(200, """{"data":[{"id":"r1","title":"Old Co's files","client_id":"$OLD","received":2}]}""")
        )
        pumpUntil("the projects") { vm.archivedClients.value.any { it.id == OLD } }
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                val toasts = rememberEchoToastState()
                CompositionLocalProvider(LocalEchoToasts provides toasts) { V2RequestsPage(vm, onBack = {}) }
            }
        }
        pumpUntil("the link") { has("Old Co's files") }
        // Its project by name, archived as it is; not No project (which the page's intro also names).
        assertTrue(has("Old Co · 2 files received"))
        assertFalse(has("No project · 2 files received"))
    }

    @Test
    fun aRefusedChangeSaysWhyInEnglishAndUrdu() {
        serve(canArchive = true)
        pumpUntil("the projects") { vm.archiveSupported.value }
        server.on("POST", "/api/clients/$ACME/archive", FakeServer.json(403, """{"message":"Not allowed.","code":"not_allowed"}"""))
        assertFalse(settle { vm.setProjectArchived(ACME, true) })
        assertEquals(Problems.PROJECT_NOT_ALLOWED, vm.message.value)

        server.on(
            "POST",
            "/api/clients/$OLD/unarchive",
            FakeServer.json(404, """{"message":"Project not found.","code":"client_not_found"}""")
        )
        assertFalse(settle { vm.setProjectArchived(OLD, false) })
        assertEquals(Problems.PROJECT_NOT_FOUND, vm.message.value)

        // Any other failure: the usual sentence for it.
        server.on("POST", "/api/clients/$ZED/archive", FakeServer.json(500, """{"message":"down"}"""))
        assertFalse(settle { vm.setProjectArchived(ZED, true) })
        assertEquals(Problems.SERVER, vm.message.value)

        // A folder made in an archived project.
        server.on(
            "POST",
            "/api/clients",
            FakeServer.json(409, """{"message":"That project is archived. Unarchive it first.","code":"project_archived"}""")
        )
        assertNull(settle { vm.createProject("Q1 orders", OLD) })
        assertEquals(Problems.PROJECT_ARCHIVED, vm.message.value)

        val ur = V2Testing.resources(EchoLanguage.Urdu)
        assertEquals("یہ پروجیکٹ آرکائیو شدہ ہے۔ پہلے اسے آرکائیو سے نکالیں۔", VmMessages.localize(ur, Problems.PROJECT_ARCHIVED))
        assertEquals("اس ورک اسپیس میں آپ کا رول پروجیکٹس نہیں بدل سکتا۔", VmMessages.localize(ur, Problems.PROJECT_NOT_ALLOWED))
        assertEquals(
            "یہ پروجیکٹ اب موجود نہیں، یا اسے صرف وہی بدل سکتا ہے جس نے اسے بنایا۔",
            VmMessages.localize(ur, Problems.PROJECT_NOT_FOUND)
        )
        assertEquals("پروجیکٹ آرکائیو نہیں ہو سکا۔", VmMessages.localize(ur, "The project could not be archived."))
        assertEquals("پروجیکٹ آرکائیو سے نہیں نکل سکا۔", VmMessages.localize(ur, "The project could not be unarchived."))
    }
}
