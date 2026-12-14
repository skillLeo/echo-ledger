package com.echoledger.mobile.ui.v2

import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import com.echoledger.mobile.R
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.shell.AccountEntry
import com.echoledger.mobile.ui.v2.shell.LocalAccountEntry
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.workspace.V2WorkspaceScreen
import com.echoledger.mobile.ui.v2.workspace.V2WorkspacesContent
import com.github.takahirom.roborazzi.captureRoboImage
import java.io.File
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * UX-09 on the phone in English and Urdu, light and dark: the Projects tab with no project (one empty state, New project
 * and Request files from a client), the list (Pinned, Projects with its sort, Archived opened at the end, then the
 * smart folders), and a project's page with UX-09's tabs (Recordings with Request files in the header; Members).
 * Written to docs/design/screens/phone/ux-09 when recording.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w360dp-h780dp-xhdpi")
class ProjectsUx09ShotsTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/ux-09")
    private val record = System.getProperty("roborazzi.test.record") == "true"

    private var dark by mutableStateOf(false)
    private var language by mutableStateOf(EchoLanguage.English)
    private var round by mutableIntStateOf(0)

    private val variants = listOf(
        false to EchoLanguage.English,
        true to EchoLanguage.English,
        false to EchoLanguage.Urdu,
        true to EchoLanguage.Urdu
    )

    private fun page(content: @Composable () -> Unit) = show {
        key(round) {
            EchoV2Theme(darkTheme = dark, language = language) {
                CompositionLocalProvider(
                    LocalEchoToasts provides rememberEchoToastState(),
                    LocalAccountEntry provides AccountEntry("AK") {}
                ) { content() }
            }
        }
    }

    private fun each(name: String, ready: (EchoLanguage) -> Unit = {}) {
        variants.forEach { (d, l) ->
            dark = d
            language = l
            round++
            compose.waitForIdle()
            ready(l)
            compose.waitForIdle()
            val variant = "${if (d) "dark" else "light"}-${if (l == EchoLanguage.Urdu) "ur" else "en"}"
            if (record) compose.onRoot().captureRoboImage(File(out, "$name-$variant.png").path)
        }
    }

    private fun words(l: EchoLanguage, id: Int, vararg args: Any): String = V2Testing.resources(l).getString(id, *args)

    private fun shows(text: String) = compose.onAllNodes(hasText(text, substring = true)).fetchSemanticsNodes().isNotEmpty()

    @Test
    fun noProjects() {
        page { V2WorkspacesContent(emptyList(), emptyList(), onOpen = {}, onNew = {}, onBack = null) }
        each("empty") { l ->
            pumpUntil("the empty state") { shows(words(l, R.string.v2_ws_empty_title)) }
        }
    }

    @Test
    @Config(qualifiers = "w360dp-h1000dp-xhdpi")
    fun theListWithPinnedProjectsAndArchived() {
        val at = "2026-12-01T10:00:00Z"
        val live = listOf(
            ClientDto("b", "Bilal Traders", pinned = true, sessionCount = 12),
            ClientDto("a", "Acme Holdings", sessionCount = 7),
            ClientDto("m", "March order", parentId = "a", pinned = true, sessionCount = 3),
            ClientDto("r", "Rehman and Sons Textiles", sessionCount = 4),
            ClientDto("z", "Zed Exports", sessionCount = 9)
        )
        val archived = listOf(
            ClientDto("o", "Omar Logistics", sessionCount = 5, archivedAt = at),
            ClientDto("os", "2025 shipments", parentId = "o", sessionCount = 2, archivedAt = at)
        )
        page { V2WorkspacesContent(live, emptyList(), onOpen = {}, onNew = {}, onBack = null, archived = archived) }
        each("list") { l ->
            // Every archived project is counted, its subfolder too.
            val heading = words(l, R.string.v2_lib_with_count, words(l, R.string.v2_ws_archived), 2)
            pumpUntil("Archived") { shows(heading) }
            compose.onNode(hasText(heading) and hasClickAction()).performScrollTo().performClick()
            pumpUntil("the archived project") { shows("Omar Logistics") }
        }
    }

    private fun projectPage(tab: Int?) {
        WorkspaceFixtures.serve(server, vm, app)
        server.on(
            "GET",
            "/api/shares",
            FakeServer.json(
                200,
                """{"data":[{"id":"l1","active":true,"kind":"client","audience":"people","people":["sara@bilal.pk"],"view_count":2},
                {"id":"l2","active":true,"kind":"client","audience":"public","view_count":5,"allow_download":true}]}"""
            )
        )
        server.on(
            "GET",
            "/api/sent",
            FakeServer.json(
                200,
                """{"data":[{"id":"t1","kind":"client","to":{"name":"Omar Rehman","email":"omar@bilal.pk"},
                "sent_at":"2026-12-02T09:00:00Z"}]}"""
            )
        )
        page {
            V2WorkspaceScreen(
                vm,
                WorkspaceFixtures.PROJECT,
                onBack = {},
                onOpenProject = {},
                onOpenRecording = {},
                onOpenAt = { _, _ -> },
                onRequest = {}
            )
        }
        val tabs = SemanticsMatcher.expectValue(SemanticsProperties.Role, Role.Tab)
        each(if (tab == null) "project-recordings" else "project-members") {
            pumpUntil("the page") { shows("Payment terms for the March shipment") }
            if (tab != null) {
                compose.onAllNodes(tabs)[tab].performClick()
                pumpUntil("the members") { shows("Omar Rehman") }
            }
        }
    }

    @Test
    fun aProjectsPageOnRecordings() = projectPage(tab = null)

    @Test
    @Config(qualifiers = "w360dp-h1120dp-xhdpi")
    fun aProjectsPageOnMembers() = projectPage(tab = 4)
}
