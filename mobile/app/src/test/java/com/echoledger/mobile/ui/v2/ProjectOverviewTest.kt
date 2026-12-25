package com.echoledger.mobile.ui.v2

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onLast
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performTextInput
import com.echoledger.mobile.R
import com.echoledger.mobile.data.OverviewSummaryDto
import com.echoledger.mobile.data.ProjectOverviewDto
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.UiFlags
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.workspace.OverviewModel
import com.echoledger.mobile.ui.v2.workspace.V2WorkspaceScreen
import com.echoledger.mobile.ui.v2.workspace.WorkspaceTab
import java.util.Locale
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/** A project's Overview in the redesigned Projects (projects_v2): its summary, the Ask box, the newest recordings, first steps. */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w411dp-h891dp-420dpi")
class ProjectOverviewTest : ScreenTest() {
    private val project = WorkspaceFixtures.PROJECT
    private val overviewPath = "/api/clients/$project/overview"
    private val opened = mutableListOf<Pair<String, Long>>()
    private val requested = mutableListOf<String>()

    @Before
    fun serve() {
        WorkspaceFixtures.serve(server, vm, app)
        server.on("GET", overviewPath, FakeServer.json(200, overviewJson()))
    }

    private fun overviewJson(ai: String = "on", files: Int = 2, summary: String = SUMMARY, recordings: Int = 2): String =
        """{"data":{"summary":${if (ai == "on") summary else "null"},"recent":[],
            "stats":{"recordings":$recordings,"files":$files,"submissions":0,"last_activity_at":null},"ai":"$ai"}}"""

    private fun flag(on: Boolean) {
        vm.updateSettings { it.copy(uiFlags = it.uiFlags + (UiFlags.PROJECTS_V2 to on)) }
        pumpUntil("the flag") { vm.settings.value.uiFlags[UiFlags.PROJECTS_V2] == on }
    }

    private fun has(text: String) = runCatching { compose.onNodeWithText(text, substring = true).fetchSemanticsNode() }.isSuccess

    private fun waitFor(text: String) = pumpUntil(text) { has(text) }

    private fun open() {
        show {
            EchoV2Theme {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    V2WorkspaceScreen(
                        vm,
                        project,
                        onBack = {},
                        onOpenProject = {},
                        onOpenRecording = {},
                        onOpenAt = { id, ms -> opened += id to ms },
                        onRequest = { requested += it }
                    )
                }
            }
        }
    }

    private fun press(text: String) {
        compose.onAllNodes(hasText(text) and hasClickAction()).onFirst().performScrollTo().performClick()
        compose.waitForIdle()
    }

    @Test
    fun theRedesignedProjectsOpenAProjectOnItsOverview() {
        flag(true)
        open()
        waitFor("Ship cotton lawn to Qureshi Textiles in March")
        assertTrue(has("Overview"))
        assertTrue(has("Open questions"))
        assertTrue(has("Which bank opens the LC?"))
        assertTrue(has("Decisions"))
        assertTrue(has(OverviewModel.day("2026-10-30", Locale.getDefault())))
        // Its newest recordings, its folder's included, as the website counts them.
        assertTrue(has("Payment terms for the March shipment"))
        assertTrue(has("Cutting schedule"))
        // A decision opens its call at the moment it was said.
        compose.onNode(hasContentDescription("Open the call at 2:05")).performScrollTo().performClick()
        assertEquals(listOf("s1" to 125_000L), opened)
        assertEquals(1, server.requestsTo("GET", overviewPath).size)
    }

    @Test
    fun withTheFlagOffThePageIsAsBeforeAndAsksForNoOverview() {
        flag(false)
        open()
        waitFor("Payment terms for the March shipment")
        assertFalse(has("Overview"))
        assertFalse(has("Summary"))
        assertTrue(server.requestsTo("GET", overviewPath).isEmpty())
    }

    @Test
    fun whileTheProjectsAiIsOffTheOverviewShowsTheRecordingsAndAskOnly() {
        server.on("GET", overviewPath, FakeServer.json(200, overviewJson(ai = "off")))
        flag(true)
        open()
        waitFor("Recent")
        assertFalse(has("Summary"))
        assertTrue(has("Ask anything about this project"))
        assertTrue(has("Payment terms for the March shipment"))
    }

    @Test
    fun theAskBoxAsksTheProjectInAskAtOnce() {
        flag(true)
        open()
        waitFor("Ask anything about this project")
        compose.onAllNodes(hasText("Ask anything about this project")).onFirst().performScrollTo().performTextInput("What is the advance?")
        // The box's Ask button (the tab of the same name comes first).
        compose.onAllNodes(hasText("Ask") and hasClickAction()).onLast().performScrollTo().performClick()
        pumpUntil("the question") { server.requestsTo("POST", "/api/clients/$project/ask").isNotEmpty() }
        assertTrue(server.requestsTo("POST", "/api/clients/$project/ask").single().bodyText().contains("What is the advance?"))
        waitFor("40% in advance.")
    }

    /** Files, but no recording: "Get started" stood above it for a moment, until the first answer came (BW-194). */
    @Test
    fun aProjectIsOnlyCalledEmptyOnceTheServerHasSaidSo() {
        val held = server.hold()
        val nothing = """{"status":"none","what_it_is":null,"open_items":[],"decisions":[]}"""
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(emptyList())))
        server.on("GET", "/api/clients/$project/rules", FakeServer.json(200, """{"data":[]}"""))
        server.on("GET", "/api/clients/$project/workspace") {
            held.await()
            FakeServer.json(200, WorkspaceFixtures.workspaceJson())
        }
        server.on("GET", overviewPath) {
            held.await()
            FakeServer.json(200, overviewJson(summary = nothing, recordings = 0))
        }
        app.graph.library.clear()
        flag(true)
        open()
        pumpUntil("both reads on their way") {
            listOf(overviewPath, "/api/clients/$project/workspace").all { server.requestsTo("GET", it).isNotEmpty() }
        }
        compose.waitForIdle()
        assertTrue(has("Overview"))
        assertFalse("nobody knows yet whether it is empty", has("Get started"))
        assertFalse(has("Ask anything about this project"))
        held.open()
        waitFor("Ask anything about this project")
        assertFalse(has("Get started"))
    }

    /** No network, and no recording of it on this phone: the Overview says so, and Try again reads both answers anew. */
    @Test
    fun anOverviewThatCannotBeReadSaysSoAndTriesAgain() {
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(emptyList())))
        server.on("GET", "/api/clients/$project/workspace", FakeServer.json(500, "{}"))
        server.on("GET", overviewPath, FakeServer.json(500, "{}"))
        app.graph.library.clear()
        flag(true)
        open()
        waitFor(app.getString(R.string.v2_ws_failed_title))
        assertFalse(has("Get started"))
        server.on("GET", "/api/clients/$project/workspace", FakeServer.json(200, WorkspaceFixtures.workspaceJson()))
        server.on("GET", overviewPath, FakeServer.json(200, overviewJson(recordings = 0)))
        press(app.getString(R.string.v2_ws_try_again))
        waitFor("Ship cotton lawn to Qureshi Textiles in March")
        waitFor("Ask anything about this project")
    }

    @Test
    fun aProjectWithNothingInItYetShowsItsFirstSteps() {
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(emptyList())))
        server.on("GET", "/api/clients/$project/rules", FakeServer.json(200, """{"data":[]}"""))
        val nothing = """{"status":"none","what_it_is":null,"open_items":[],"decisions":[]}"""
        server.on("GET", overviewPath, FakeServer.json(200, overviewJson(files = 0, summary = nothing, recordings = 0)))
        // The Library is a cache a later read only adds to: it is emptied as signing out does, and the reads after stay empty.
        app.graph.library.clear()
        flag(true)
        open()
        waitFor("Get started")
        assertTrue(has("Send a link; voice notes and files people send land here."))
        waitFor("Add a filing rule")
        // Nothing to ask about yet, and nothing summed up.
        assertFalse(has("Ask anything about this project"))
        assertFalse(has("Summary"))
        press("Send a link; voice notes and files people send land here.")
        assertEquals(listOf(project), requested)
        // The filing rules are under Recordings on the phone.
        press("Add a filing rule")
        waitFor("Filing rules")
    }

    @Test
    fun theOverviewIsTheFirstTabAndItsSummaryShowsOnlyWithSomethingInIt() {
        assertEquals(WorkspaceTab.Overview, WorkspaceTab.shown(aiNotesInPlan = true, overview = true).first())
        assertFalse(WorkspaceTab.Overview in WorkspaceTab.shown(aiNotesInPlan = true))
        val ready = OverviewSummaryDto(status = "ready", whatItIs = "A shop")
        assertEquals(ready, OverviewModel.summary(ProjectOverviewDto(summary = ready)))
        assertNull(OverviewModel.summary(ProjectOverviewDto(summary = ready, ai = "off")))
        assertNull(OverviewModel.summary(ProjectOverviewDto(summary = OverviewSummaryDto(status = "none"))))
        assertNull(OverviewModel.summary(null))
        val writing = OverviewSummaryDto(status = "working")
        assertEquals(writing, OverviewModel.summary(ProjectOverviewDto(summary = writing)))
        assertEquals("30 Oct 2026", OverviewModel.day("2026-10-30", Locale.UK))
        assertEquals("soon", OverviewModel.day("soon", Locale.UK))
    }

    private companion object {
        const val SUMMARY = """{"status":"ready","what_it_is":"Ship cotton lawn to Qureshi Textiles in March",
            "open_items":[{"id":"m2","text":"Which bank opens the LC?","happened_on":null,"source":{"type":"user","id":null,"at_ms":null}}],
            "decisions":[{"id":"m1","text":"40% in advance, the balance against the bill of lading","happened_on":"2026-10-30",
            "source":{"type":"call","id":"s1","at_ms":125000}}],"updated_at":"2026-11-04T10:00:00Z"}"""
    }
}
