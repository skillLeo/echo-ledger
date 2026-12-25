package com.echoledger.mobile.ui.v2.workspace

import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.ProjectScreenDto

/**
 * A project's page as live as the Library (owner, 24 Dec 2026). Its Recordings tab and its counts read the Library's own
 * list, so they change with it; the Files tab (files and screens) comes from the server, so it is read again when this
 * project's recordings change, on every return to the app, and every 10 s while the tab is open. What is shown stays until
 * the new answer comes: no empty list, no jump.
 */
internal object ProjectLive {
    /** How often the open Files tab is read again while the app is in front. */
    const val OPEN_POLL_MS = 10_000L

    /** A burst of changes (20 files at once) is read once, this long after the last of them. */
    const val SETTLE_MS = 1_000L

    /** What, in this project's recordings, can bring files or screens: which ones there are and how far along each is. */
    fun key(recordings: List<LibraryItem>): List<String> = recordings.map { "${it.id}|${it.status}|${it.transcript?.finalStatus}" }

    /**
     * The screens after a new read of the first page. Without "Show more" used ([shown] no longer than the [firstPage]
     * screens of the last read): that page as it now is. With it: the new screens first, then every screen shown, so
     * none goes missing between pages (one gone leaves when the page opens again). A screen already shown keeps its
     * picture's addresses, so its picture is not fetched again.
     */
    fun screens(shown: List<ProjectScreenDto>?, firstPage: Int, fresh: List<ProjectScreenDto>): List<ProjectScreenDto> {
        if (shown == null) return fresh
        val before = shown.associateBy { it.id }
        val first = fresh.map { s -> before[s.id]?.let { old -> s.copy(imageUrl = old.imageUrl, thumbUrl = old.thumbUrl) } ?: s }
        if (shown.size <= firstPage) return first
        val now = first.associateBy { it.id }
        return first.filter { it.id !in before } + shown.map { now[it.id] ?: it }
    }
}
