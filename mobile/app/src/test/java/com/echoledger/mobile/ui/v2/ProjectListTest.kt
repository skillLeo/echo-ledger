package com.echoledger.mobile.ui.v2

import com.echoledger.mobile.core.Owner
import com.echoledger.mobile.core.PlanState
import com.echoledger.mobile.data.ApiJson
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.NamedRef
import com.echoledger.mobile.data.ProjectMembersResponse
import com.echoledger.mobile.data.SenderDto
import com.echoledger.mobile.data.SentItemDto
import com.echoledger.mobile.data.ShareLinkDto
import com.echoledger.mobile.testsupport.EndsTheApp
import com.echoledger.mobile.ui.v2.workspace.MemberRow
import com.echoledger.mobile.ui.v2.workspace.MemberWay
import com.echoledger.mobile.ui.v2.workspace.Members
import com.echoledger.mobile.ui.v2.workspace.ProjectList
import com.echoledger.mobile.ui.v2.workspace.ProjectSort
import com.echoledger.mobile.ui.v2.workspace.SentMember
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** UX-09's rules for the Projects list, without a screen: its parts and order, the search from 11, sort and Recent, Members. */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class ProjectListTest {
    @get:Rule(order = Int.MIN_VALUE)
    val endsTheApp = EndsTheApp()

    private fun p(id: String, parent: String? = null, pinned: Boolean = false, archived: Boolean = false) =
        ClientDto(id, id, pinned = pinned, parentId = parent, archivedAt = if (archived) "2026-12-01T10:00:00Z" else null)

    private val byName = ProjectList.order(ProjectSort.Name, emptyList())

    private fun ids(list: List<ClientDto>) = list.map { it.id }

    @Test
    fun pinnedOnesComeFirstThenTheRestThenTheArchivedOnesAtTheTopOfTheirTree() {
        val live = listOf(
            p("Zed"),
            p("acme"),
            p("Bilal", pinned = true),
            p("March order", parent = "acme", pinned = true),
            p("April order", parent = "acme"),
            // A live folder whose parent is archived (archive takes the subprojects with it; an older list could still have it).
            p("Stray", parent = "Gone Co")
        )
        val archived = listOf(p("Gone Co", archived = true), p("Gone sub", parent = "Gone Co", archived = true), p("Old", archived = true))
        val sections = ProjectList.sections(live, archived, byName)
        // A pinned folder is under Pinned only; a folder that isn't is inside its project.
        assertEquals(listOf("Bilal", "March order"), ids(sections.pinned))
        assertEquals(listOf("acme", "Stray", "Zed"), ids(sections.rest))
        assertEquals(listOf("Gone Co", "Old"), ids(sections.archived))
    }

    @Test
    fun byNameIgnoresCapitalsAndRecentPutsTheOnesOpenedLatelyFirstPinnedStillFirst() {
        val list = listOf(p("beta"), p("Alpha"), p("gamma"), p("Delta", pinned = true))
        assertEquals(listOf("Delta", "Alpha", "beta", "gamma"), ids(list.sortedWith(byName)))
        val recent = ProjectList.order(ProjectSort.Recent, listOf("gamma", "beta"))
        assertEquals(listOf("Delta", "gamma", "beta", "Alpha"), ids(list.sortedWith(recent)))
        // Recent kept but Name chosen: the names decide.
        assertEquals(ids(list.sortedWith(byName)), ids(list.sortedWith(ProjectList.order(ProjectSort.Name, listOf("gamma")))))
    }

    @Test
    fun theSearchBoxComesFromElevenProjectsCountingFoldersAndArchivedOnes() {
        val ten = (1..9).map { p("p$it") } + p("f", parent = "p1")
        assertFalse(ProjectList.searchable(ten, emptyList()))
        assertTrue(ProjectList.searchable(ten, listOf(p("old", archived = true))))
        assertTrue(ProjectList.searchable(ten + p("p10"), emptyList()))
        assertEquals(11, ProjectList.SEARCH_FROM)
    }

    @Test
    fun aSearchFindsFoldersAndArchivedOnesIgnoringCapitals() {
        val live = listOf(p("Acme"), p("Acme March", parent = "Acme"), p("Zed"))
        val archived = listOf(p("Old acme", archived = true))
        assertEquals(listOf("Acme", "Acme March", "Old acme"), ids(ProjectList.matches(live, archived, " ACME ", byName)))
        assertEquals(emptyList<String>(), ids(ProjectList.matches(live, archived, "  ", byName)))
        assertEquals(emptyList<String>(), ids(ProjectList.matches(live, archived, "nothing", byName)))
    }

    @Test
    fun recentKeepsEightNewestFirstWithoutRepeats() {
        var recent = emptyList<String>()
        (1..10).forEach { recent = ProjectList.noted(recent, "p$it") }
        assertEquals((10 downTo 3).map { "p$it" }, recent)
        assertEquals(listOf("p5") + (10 downTo 6).map { "p$it" } + listOf("p4", "p3"), ProjectList.noted(recent, "p5"))
        assertEquals(ProjectSort.Recent, ProjectSort.of("recent"))
        assertEquals(ProjectSort.Name, ProjectSort.of(null))
        assertEquals(ProjectSort.Name, ProjectSort.of("size"))
    }

    @Test
    fun theSortAndRecentAreEachAccountsOwnAndNothingIsKeptWithoutOne() {
        val nobody = AppSettings()
        assertNull(ProjectList.accountKey(nobody))
        assertEquals(nobody, ProjectList.withSort(nobody, ProjectSort.Recent))
        assertEquals(nobody, ProjectList.withRecent(nobody, "p1"))
        assertNull(ProjectList.sort(nobody))
        assertNull(ProjectList.recent(nobody))

        val ayesha = AppSettings(
            account = Owner("https://echo.example.com", "ayesha@bilal.pk"),
            plan = PlanState(workspace = "Bilal", workspaceId = 7)
        )
        val kept = ProjectList.withRecent(ProjectList.withSort(ayesha, ProjectSort.Recent), "p1")
        assertEquals(ProjectSort.Recent, ProjectList.sort(kept))
        assertEquals(listOf("p1"), ProjectList.recent(kept))
        // Another person, or the same person in another workspace, has their own.
        val omar = kept.copy(account = Owner("https://echo.example.com", "omar@bilal.pk"))
        assertEquals(ProjectSort.Name, ProjectList.sort(omar))
        assertEquals(emptyList<String>(), ProjectList.recent(omar))
        val elsewhere = kept.copy(plan = PlanState(workspace = "Rehman", workspaceId = 9))
        assertEquals(ProjectSort.Name, ProjectList.sort(elsewhere))
        // Keyed by the workspace's id, not its name: renamed, it keeps them; another of the same name has its own.
        val renamed = kept.copy(plan = PlanState(workspace = "Bilal Traders", workspaceId = 7))
        assertEquals(ProjectSort.Recent, ProjectList.sort(renamed))
        assertEquals(listOf("p1"), ProjectList.recent(renamed))
        val sameName = kept.copy(plan = PlanState(workspace = "Bilal", workspaceId = 8))
        assertEquals(ProjectSort.Name, ProjectList.sort(sameName))
        assertEquals(emptyList<String>(), ProjectList.recent(sameName))
        // Back to the first: theirs again.
        assertEquals(ProjectSort.Recent, ProjectList.sort(omar.copy(account = kept.account)))
        // The id comes with the server's config.
        val config = com.echoledger.mobile.data.ConfigWorkspaceDto(id = 7, name = "Bilal", role = "owner")
        assertEquals(7L, PlanState.from(null, config).workspaceId)
    }

    @Test
    fun everyRowsCountLastCallAndFoldersAreWorkedOutOnce() {
        val projects = listOf(
            p("acme"),
            p("march", parent = "acme"),
            p("april", parent = "march"),
            p("q4", parent = "acme", archived = true),
            p("zed")
        )
        fun rec(id: String, project: String?, at: String, deleted: Boolean = false) =
            LibraryItem(id, deleted = deleted, client = project?.let { NamedRef(it, it) }, startedAt = at, updatedAt = at)
        val library = listOf(
            rec("r1", "acme", "2026-12-01T09:00:00Z"),
            // Its folder's folder: counted for every project above it. 10:30 in Karachi is 05:30 UTC, before r3.
            rec("r2", "april", "2026-12-01T10:30:00+05:00"),
            rec("r3", "march", "2026-12-01T08:00:00Z"),
            rec("r4", "acme", "2026-12-03T08:00:00Z", deleted = true),
            rec("r5", null, "2026-12-03T08:00:00Z")
        )
        val lines = ProjectList.lines(projects, library)
        assertEquals(3, lines.getValue("acme").recordings)
        assertEquals("r1", lines.getValue("acme").last?.id)
        assertEquals(2, lines.getValue("march").recordings)
        // The newest by the moment it began, not by how it is written.
        assertEquals("r3", lines.getValue("march").last?.id)
        assertEquals("r2", lines.getValue("april").last?.id)
        assertEquals(0, lines.getValue("zed").recordings)
        assertNull(lines.getValue("zed").last)
        // Folders in the project's own state: acme's archived q4 is under Archived.
        assertEquals(1, lines.getValue("acme").folders)
        assertEquals(1, lines.getValue("march").folders)
        assertEquals(0, lines.getValue("q4").folders)
    }

    @Test
    fun membersAreOneRowAPersonWithEveryWayTheyCanOpenIt() {
        val acme = p("Acme")
        fun sent(name: String?, email: String?) = SentItemDto("s-$email", kind = "client", to = SenderDto(name = name, email = email))
        val links = listOf(
            ShareLinkDto("l1", active = true, kind = "client", audience = "people", people = listOf("omar@x.pk", "sara@x.pk")),
            ShareLinkDto("l2", active = true, kind = "client", audience = "public"),
            ShareLinkDto("l3", active = false, kind = "client", audience = "people", people = listOf("gone@x.pk"))
        )
        val rows = Members.rows(
            links,
            listOf(
                SentMember(sent("Omar", "omar@x.pk"), null),
                SentMember(sent(null, "zara@x.pk"), acme),
                SentMember(sent("Zara", "zara@x.pk"), null)
            )
        )
        assertEquals(
            listOf(
                MemberRow("omar@x.pk", "Omar", "omar@x.pk", listOf(MemberWay.Sent, MemberWay.Link)),
                // The name seen later takes the place of the email shown as the name.
                MemberRow("zara@x.pk", "Zara", "zara@x.pk", listOf(MemberWay.SentWith("Acme"), MemberWay.Sent)),
                MemberRow("sara@x.pk", "sara@x.pk", null, listOf(MemberWay.Link))
            ),
            rows
        )
        // The revoked link lets nobody in; the open one for anyone is one row of its own.
        assertEquals(listOf("l1", "l2"), Members.open(links).map { it.id })
        assertEquals(listOf("l2"), Members.anyone(links).map { it.id })
    }

    @Test
    fun membersFromTheServerAreOneRowAPersonWithTheProjectsTheyCameThrough() {
        val raw = """{"people":[{"name":"Omar","email":"omar@x.pk","avatar_url":null,"avatar_version":null,"avatar_color":2,
            "ways":[{"via":"sent","project":null},{"via":"sent","project":{"id":"c1","name":"Acme"}},
            {"via":"link","project":{"id":"c1","name":"Acme"}}]},
            {"name":null,"email":"sara@x.pk","avatar_url":null,"avatar_version":null,"avatar_color":null,
            "ways":[{"via":"link","project":null}]}],
            "links":[{"id":"l1","active":true,"kind":"project","client_id":"c1","audience":"public","view_count":2,
            "project":{"id":"c1","name":"Acme"}},
            {"id":"l2","active":true,"kind":"project","client_id":"c2","audience":"people","people":["sara@x.pk"],"project":null}]}"""
        val members = Members.fromServer(ApiJson.decodeFromString(ProjectMembersResponse.serializer(), raw))
        assertEquals(
            listOf(
                MemberRow("omar@x.pk", "Omar", "omar@x.pk", listOf(MemberWay.Sent, MemberWay.SentWith("Acme"), MemberWay.LinkOf("Acme"))),
                MemberRow("sara@x.pk", "sara@x.pk", null, listOf(MemberWay.Link))
            ),
            members.rows
        )
        assertEquals(listOf("Acme", null), members.links.orEmpty().map { it.project?.name })
        assertEquals(listOf("l1"), Members.anyone(members.links.orEmpty()).map { it.id })
    }
}
