package com.echoledger.mobile.ui.v2

import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.performSemanticsAction
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.workspace.CardSort
import com.echoledger.mobile.ui.v2.workspace.CardsActions
import com.echoledger.mobile.ui.v2.workspace.ProjectCards
import com.echoledger.mobile.ui.v2.workspace.V2ProjectCards
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * All projects as cards on the phone (plans/PROJECTS_REDESIGN.md §2 and §5, contract 2.0.0-cd, flag projects_v2): the
 * top projects of each tab, pinned first then Last activity, Name or Created; a card's description and counts; a tap
 * opens, a long-press opens the menu; no project yet is a page that says what a project is, never a dialog by itself.
 */
class ProjectCardsTest : ScreenTest() {
    // ULIDs: a later id was made later.
    private val acme = ClientDto(
        "01JC0000000000000000000001",
        "Acme Holdings",
        sessionCount = 3,
        fileCount = 1,
        description = "Spare parts shop",
        lastActivityAt = "2026-11-18T09:00:00Z"
    )
    private val bilal = ClientDto("01JC0000000000000000000002", "Bilal Traders", pinned = true, lastActivityAt = "2026-10-01T09:00:00Z")
    private val cargo = ClientDto("01JC0000000000000000000003", "Karachi Cargo", lastActivityAt = "2026-11-20T09:00:00Z")
    private val idle = ClientDto("01JC0000000000000000000004", "Zeta Idle")
    private val sub = ClientDto("01JC0000000000000000000005", "Acme invoices", parentId = acme.id)
    private val old = ClientDto("01JC0000000000000000000006", "Old shop", archivedAt = "2026-09-01T00:00:00Z")

    @Test
    fun aTabShowsTheTopOfEachTree() {
        assertEquals(listOf(acme, bilal), ProjectCards.top(listOf(acme, bilal, sub)))
        // A subproject whose project is not in the list is at the top of what is shown.
        assertEquals(listOf(sub), ProjectCards.top(listOf(sub)))
    }

    @Test
    fun pinnedFirstThenLastActivityNameOrCreated() {
        val list = listOf(idle, acme, cargo, bilal)
        val last: (ClientDto) -> Long? = { ProjectCards.lastActivity(it, null) }
        assertEquals(listOf(bilal, cargo, acme, idle), ProjectCards.sorted(list, CardSort.Activity, last))
        assertEquals(listOf(bilal, acme, cargo, idle), ProjectCards.sorted(list, CardSort.Name, last))
        assertEquals(listOf(bilal, idle, cargo, acme), ProjectCards.sorted(list, CardSort.Created, last))
    }

    @Test
    fun theSearchReadsTheNameAndTheDescription() {
        val list = listOf(acme, bilal, cargo)
        assertEquals(listOf(acme), ProjectCards.matches(list, "spare"))
        assertEquals(listOf(cargo), ProjectCards.matches(list, " karachi "))
        assertEquals(list, ProjectCards.matches(list, "  "))
    }

    private val opened = mutableListOf<String>()
    private val menus = mutableListOf<String>()
    private var news = 0

    private fun cards(projects: List<ClientDto>, archived: List<ClientDto> = emptyList()) = show {
        EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
            V2ProjectCards(
                projects = projects,
                archived = archived,
                library = emptyList(),
                actions = CardsActions(
                    onOpen = { opened += it },
                    onNew = { news++ },
                    onRequests = {},
                    onMenu = { project, _ -> menus += project.id }
                )
            )
        }
    }

    private fun has(text: String) = compose.onAllNodesWithText(text, substring = true).fetchSemanticsNodes().isNotEmpty()

    private fun tap(text: String) {
        compose.onAllNodes(hasText(text) and hasClickAction()).onFirst().performSemanticsAction(SemanticsActions.OnClick)
        compose.waitForIdle()
    }

    private fun card(id: String) = compose.onAllNodes(hasTestTag("project-card-$id")).onFirst()

    @Test
    fun aCardSaysWhatItIsAndATapOpensAndALongPressOpensItsMenu() {
        cards(listOf(acme, bilal, sub))
        assertTrue(has("Keep each client's calls, voice notes and files in one place."))
        assertTrue(has("Spare parts shop"))
        assertTrue(has("3 recordings · 1 file · Last activity"))
        // A subproject is on its project's page, not a card of its own.
        assertFalse(has("Acme invoices"))
        card(acme.id).performSemanticsAction(SemanticsActions.OnClick)
        assertEquals(listOf(acme.id), opened)
        card(bilal.id).performSemanticsAction(SemanticsActions.OnLongClick)
        assertEquals(listOf(bilal.id), menus)
    }

    @Test
    fun archivedHasItsOwnTabAndTheSortSheetChangesTheOrder() {
        cards(listOf(acme, cargo), archived = listOf(old))
        assertFalse(has("Old shop"))
        tap("Archived")
        assertTrue(has("Old shop"))
        assertFalse(has("Acme Holdings"))
        tap("Your projects")
        tap("Sort: Last activity")
        tap("Name")
        assertTrue(has("Sort: Name"))
    }

    @Test
    fun noProjectYetSaysWhatOneIsAndOnlyTheButtonMakesOne() {
        cards(emptyList())
        assertTrue(has("What is a project?"))
        assertEquals(0, news)
        tap("Create your first project")
        assertEquals(1, news)
    }
}
