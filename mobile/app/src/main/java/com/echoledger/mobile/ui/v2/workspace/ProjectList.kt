package com.echoledger.mobile.ui.v2.workspace

import com.echoledger.mobile.R
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.ProjectMembersResponse
import com.echoledger.mobile.data.SentItemDto
import com.echoledger.mobile.data.ShareLinkDto
import java.time.Instant
import java.time.OffsetDateTime

/**
 * How the projects are listed (UX-09, as the desktop's projectSort.ts): by name, or the ones opened lately first
 * ("Recent", once a row of its own, now a sort option). Pinned ones come first either way.
 */
enum class ProjectSort(val wire: String, val label: Int) {
    Name("name", R.string.v2_ws_sort_name),
    Recent("recent", R.string.v2_ws_sort_recent);

    companion object {
        /** A kept choice: Recent only when it says so, Name otherwise (and until the account chose). */
        fun of(wire: String?): ProjectSort = if (wire == Recent.wire) Recent else Name
    }
}

/**
 * What a project's row says: how many recordings it has with its folders' ([recordings]), its last call (the newest by
 * the moment it began, whatever offset each was written with; null without one) and how many folders it has in its own
 * state ([folders]: a live project's archived folders are under Archived).
 */
data class ProjectLine(val recordings: Int = 0, val last: LibraryItem? = null, val folders: Int = 0)

/** The Projects list's parts, top to bottom (UX-09): Pinned, then the rest, then Archived. A project is in one only. */
data class ProjectSections(val pinned: List<ClientDto>, val rest: List<ClientDto>, val archived: List<ClientDto>)

/** The Projects list's rules (UX-09), pure: its parts and order, the search, and the sort and Recent of each account. */
object ProjectList {
    /** From this many projects (more than 10, archived ones and folders counted) the list has a search box. */
    const val SEARCH_FROM = 11

    /** How many projects Recent keeps, newest first (the desktop's 8). */
    const val RECENT_KEEP = 8

    /**
     * Whose sort and Recent these are: the server, the email and the workspace's id (the desktop's account key), so a
     * renamed workspace keeps them and two workspaces of one name don't share them; null while the account isn't known,
     * when nothing is kept. A server without workspaces has one key per person.
     */
    fun accountKey(settings: AppSettings): String? = settings.account?.let { owner ->
        listOf(owner.server, owner.email.orEmpty(), settings.plan.workspaceId?.toString().orEmpty()).joinToString("|")
    }

    /** The account's sort, or null while the account isn't known. */
    fun sort(settings: AppSettings): ProjectSort? = accountKey(settings)?.let { ProjectSort.of(settings.projectSorts[it]) }

    /** The projects the account opened lately on this phone, newest first; null while the account isn't known. */
    fun recent(settings: AppSettings): List<String>? = accountKey(settings)?.let { settings.recentProjects[it].orEmpty() }

    fun withSort(settings: AppSettings, sort: ProjectSort): AppSettings =
        accountKey(settings)?.let { settings.copy(projectSorts = settings.projectSorts + (it to sort.wire)) } ?: settings

    fun withRecent(settings: AppSettings, id: String): AppSettings = accountKey(settings)?.let {
        settings.copy(recentProjects = settings.recentProjects + (it to noted(settings.recentProjects[it].orEmpty(), id)))
    } ?: settings

    /** [id] first, without its earlier place, at most [RECENT_KEEP]. */
    fun noted(recent: List<String>, id: String): List<String> = (listOf(id) + recent.filter { it != id }).take(RECENT_KEEP)

    /** Pinned first; then by name, or the ones opened lately first (newest first) and the rest by name. */
    fun order(sort: ProjectSort, recent: List<String>): Comparator<ClientDto> {
        val rank = if (sort == ProjectSort.Recent) recent.withIndex().associate { it.value to it.index } else emptyMap()
        return compareByDescending<ClientDto> { it.pinned }
            .thenBy { rank[it.id] ?: Int.MAX_VALUE }
            .thenBy { it.name.lowercase() }
    }

    /**
     * The parts: every pinned project (a folder too) under Pinned only; the other top-level projects; and the archived
     * ones at the top of their own tree (their subprojects are inside them). Each part in [order].
     */
    fun sections(live: List<ClientDto>, archived: List<ClientDto>, order: Comparator<ClientDto>): ProjectSections {
        val liveIds = live.mapTo(HashSet()) { it.id }
        val archivedIds = archived.mapTo(HashSet()) { it.id }
        return ProjectSections(
            pinned = live.filter { it.pinned }.sortedWith(order),
            rest = live.filter { !it.pinned && (it.parentId == null || it.parentId !in liveIds) }.sortedWith(order),
            archived = archived.filter { it.parentId == null || it.parentId !in archivedIds }.sortedWith(order)
        )
    }

    /**
     * Every project's [ProjectLine] at once (UX-09), for the rows to look up: one pass over the Library, each recording
     * counted for its project and every project above it, and one over the projects for their folders.
     */
    fun lines(projects: List<ClientDto>, library: List<LibraryItem>): Map<String, ProjectLine> {
        val byId = projects.associateBy { it.id }
        val counts = HashMap<String, Int>()
        val newest = HashMap<String, Pair<LibraryItem, Instant>>()
        library.forEach { item ->
            if (item.deleted) return@forEach
            val began = runCatching { OffsetDateTime.parse(item.startedAt).toInstant() }.getOrNull()
            // Its project, then every one above it; a cycle in bad data ends the walk.
            val seen = HashSet<String>()
            var at = item.client?.id
            while (at != null && seen.add(at)) {
                counts[at] = (counts[at] ?: 0) + 1
                if (began != null && newest[at]?.second?.isBefore(began) != false) newest[at] = item to began
                at = byId[at]?.parentId
            }
        }
        val folders = HashMap<String, Int>()
        projects.forEach { p ->
            val parent = p.parentId?.let(byId::get) ?: return@forEach
            if ((parent.archivedAt == null) == (p.archivedAt == null)) folders[parent.id] = (folders[parent.id] ?: 0) + 1
        }
        return projects.associate { it.id to ProjectLine(counts[it.id] ?: 0, newest[it.id]?.first, folders[it.id] ?: 0) }
    }

    /** Whether the list has its search box: more than 10 projects, every level and the archived ones counted. */
    fun searchable(live: List<ClientDto>, archived: List<ClientDto>): Boolean = live.size + archived.size >= SEARCH_FROM

    /** Every project (a folder, an archived one) whose name has [query], ignoring capitals, in [order]. */
    fun matches(live: List<ClientDto>, archived: List<ClientDto>, query: String, order: Comparator<ClientDto>): List<ClientDto> {
        val q = query.trim().lowercase()
        if (q.isEmpty()) return emptyList()
        return (live + archived).filter { it.name.lowercase().contains(q) }.sortedWith(order)
    }
}

/** A teammate a project was sent to: the send, and the project it was sent with ([from]; null: this one). */
data class SentMember(val item: SentItemDto, val from: ClientDto?)

/**
 * What a project's Members are read from (UX-09): its share links (null: a server without them) and its sends, or
 * (since 2.0.0-bp) the server's [rows], which count the projects it sits in as the web does, with its open links.
 */
data class ProjectMembers(val links: List<ShareLinkDto>?, val sent: List<SentMember>, val rows: List<MemberRow>? = null)

/** Why a person can open a project. */
sealed interface MemberWay {
    /** It was sent to them. */
    data object Sent : MemberWay

    /** The project it sits in ([name]) was sent to them. */
    data class SentWith(val name: String) : MemberWay

    /** A share link made for them. */
    data object Link : MemberWay

    /** A share link of the project it sits in ([name]) made for them. */
    data class LinkOf(val name: String) : MemberWay
}

/** A person who can open a project: their name (else their email), their email when the name is shown, and why. */
data class MemberRow(val key: String, val who: String, val email: String?, val ways: List<MemberWay>)

object Members {
    /**
     * One row a person (by email, else name; the desktop's memberRows): sent of this project, of one it sits in, or a
     * link for chosen people that is still open. A name seen later replaces an email shown as the name.
     */
    fun rows(links: List<ShareLinkDto>, sent: List<SentMember>): List<MemberRow> {
        class Person(var who: String, val email: String?, val ways: MutableList<MemberWay>)
        val people = LinkedHashMap<String, Person>()
        fun add(email: String?, name: String?, way: MemberWay) {
            val key = (email ?: name ?: "").lowercase()
            if (key.isEmpty()) return
            val row = people.getOrPut(key) { Person(name?.takeIf { it.isNotBlank() } ?: email.orEmpty(), email, mutableListOf()) }
            if (way !in row.ways) row.ways += way
            if (!name.isNullOrBlank() && row.who == email) row.who = name
        }
        sent.forEach { (item, from) ->
            add(item.to?.email?.takeIf { it.isNotBlank() }, item.to?.name, from?.let { MemberWay.SentWith(it.name) } ?: MemberWay.Sent)
        }
        open(links).filter { it.audience == "people" }.forEach { link -> link.people.orEmpty().forEach { add(it, null, MemberWay.Link) } }
        return people.map { (key, p) -> MemberRow(key, p.who, p.email?.takeIf { it != p.who }, p.ways.toList()) }
    }

    /** The server's list (since 2.0.0-bp): one row a person with every way they have, and the open links. */
    fun fromServer(members: ProjectMembersResponse): ProjectMembers = ProjectMembers(
        members.links,
        emptyList(),
        members.people.map { p ->
            val name = p.name?.takeIf { it.isNotBlank() }
            val email = p.email?.takeIf { it.isNotBlank() }
            val ways = p.ways.map { way ->
                val of = way.project?.name
                when {
                    way.via == "sent" -> of?.let { MemberWay.SentWith(it) } ?: MemberWay.Sent
                    else -> of?.let { MemberWay.LinkOf(it) } ?: MemberWay.Link
                }
            }.distinct()
            MemberRow((email ?: name.orEmpty()).lowercase(), name ?: email.orEmpty(), email?.takeIf { name != null }, ways)
        }
    )

    /** The links that still open it. */
    fun open(links: List<ShareLinkDto>): List<ShareLinkDto> = links.filter { it.active }

    /** The open links anyone with them can use (with or without a password), as one "Through a share link" row. */
    fun anyone(links: List<ShareLinkDto>): List<ShareLinkDto> = open(links).filter { it.audience != "people" }
}
