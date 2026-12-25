package com.echoledger.mobile.ui.v2

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.LifecycleOwner
import androidx.lifecycle.LifecycleRegistry
import androidx.lifecycle.compose.LocalLifecycleOwner
import com.echoledger.mobile.data.ProjectScreenDto
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.workspace.ProjectLive
import com.echoledger.mobile.ui.v2.workspace.V2WorkspaceScreen
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.robolectric.annotation.Config

/**
 * A project's page as live as the Library (owner, 24 Dec 2026): a file that reaches the project shows on its Files tab
 * without leaving and opening the project again, and what was shown stays while it is read.
 */
@Config(sdk = [34], qualifiers = "w411dp-h2400dp-mdpi")
class ProjectLiveTest : ScreenTest() {
    private val project = WorkspaceFixtures.PROJECT
    private val workspacePath = "/api/clients/$project/workspace"
    private val owner = object : LifecycleOwner {
        val registry = LifecycleRegistry(this).apply { currentState = Lifecycle.State.RESUMED }
        override val lifecycle: Lifecycle get() = registry
    }

    @Before
    fun serve() = WorkspaceFixtures.serve(server, vm, app)

    private fun has(text: String) = runCatching { compose.onNodeWithText(text, substring = true).fetchSemanticsNode() }.isSuccess

    private fun openFiles() {
        show {
            EchoV2Theme {
                CompositionLocalProvider(LocalLifecycleOwner provides owner, LocalEchoToasts provides rememberEchoToastState()) {
                    V2WorkspaceScreen(vm, project, onBack = {}, onOpenProject = {}, onOpenRecording = {}, onOpenAt = { _, _ -> })
                }
            }
        }
        pumpUntil("the page") { has("Payment terms for the March shipment") }
        compose.onAllNodes(hasText("Files") and hasClickAction()).onFirst().performScrollTo().performClick()
        pumpUntil("the files") { has("Proforma March.pdf") }
    }

    /** The server's workspace from now on: with a file sent through a Request files link. */
    private fun aFileArrives() {
        val sent = """{"id":"f3","name":"Omar brief.pdf","mime":"application/pdf","size_bytes":5000,"pages":1,"status":"ready",""" +
            """"instructions":false},"""
        val json = WorkspaceFixtures.workspaceJson().replace("\"files\":[", "\"files\":[$sent")
        server.on("GET", workspacePath, FakeServer.json(200, json))
    }

    @Test
    fun theOpenFilesTabShowsANewFileWithin10Seconds() {
        openFiles()
        aFileArrives()
        compose.mainClock.advanceTimeBy(ProjectLive.OPEN_POLL_MS - 1_000)
        compose.waitForIdle()
        assertFalse("not read again before 10 s", has("Omar brief.pdf"))
        compose.mainClock.advanceTimeBy(1_500)
        pumpUntil("the new file") { has("Omar brief.pdf") }
        assertTrue("what was shown stays", has("Proforma March.pdf"))
    }

    @Test
    fun aReturnToTheAppReadsTheFilesAgain() {
        openFiles()
        val reads = server.requestsTo("GET", workspacePath).size
        aFileArrives()
        compose.runOnIdle { owner.registry.handleLifecycleEvent(Lifecycle.Event.ON_PAUSE) }
        compose.runOnIdle { owner.registry.handleLifecycleEvent(Lifecycle.Event.ON_RESUME) }
        pumpUntil("the new file") { has("Omar brief.pdf") }
        assertEquals("one read for the return", reads + 1, server.requestsTo("GET", workspacePath).size)
    }

    @Test
    fun aNewRecordingInTheProjectReadsTheFilesAgain() {
        openFiles()
        aFileArrives()
        // A voice note sent with the file, into this project, as the Library's sync brings it.
        server.on(
            "GET",
            "/api/library",
            FakeServer.json(
                200,
                ServerFixtures.libraryPage(
                    listOf(
                        ServerFixtures.libraryItem("s1", title = "Payment terms for the March shipment", client = "Qureshi Textiles"),
                        ServerFixtures.libraryItem("s3", title = "Voice note from Omar", client = "Qureshi Textiles", status = "processing")
                    )
                )
            )
        )
        vm.refresh()
        pumpUntil("the new recording") { vm.library.value.any { it.id == "s3" } }
        compose.mainClock.advanceTimeBy(ProjectLive.SETTLE_MS + 100)
        pumpUntil("the new file") { has("Omar brief.pdf") }
    }

    @Test
    fun aNewReadOfScreensKeepsWhatShowMoreAddedAndThePicturesAddresses() {
        fun screen(id: String, url: String) = ProjectScreenDto(id = id, imageUrl = url, thumbUrl = url, sessionId = "s1")
        val shown = listOf(screen("a", "old-a"), screen("b", "old-b"))
        // Without Show more: the first page as it now is, a screen gone leaves, a kept one keeps its addresses.
        val fresh = listOf(screen("n", "new-n"), screen("a", "new-a"))
        assertEquals(listOf("n" to "new-n", "a" to "old-a"), ProjectLive.screens(shown, firstPage = 2, fresh).map { it.id to it.imageUrl })
        // With Show more (a third screen from page 2): the new one first, none of the others missing.
        val more = shown + screen("c", "old-c")
        assertEquals(
            listOf("n", "a", "b", "c"),
            ProjectLive.screens(more, firstPage = 2, fresh).map { it.id }
        )
        // The first read: what came.
        assertEquals(listOf("n"), ProjectLive.screens(null, 0, listOf(screen("n", "new-n"))).map { it.id })
    }
}
