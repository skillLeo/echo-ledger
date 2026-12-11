package com.echoledger.mobile.ui.v2.library

import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.semantics.SemanticsPropertyKey
import androidx.compose.ui.semantics.semantics
import com.echoledger.mobile.R
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.ui.v2.components.EchoIcons

/** One side of an on/off action: the words for what a tap does, and its icon. */
data class OnOffAction(val label: Int, val icon: ImageVector)

/**
 * PIN-01: an on/off action names what a tap will do, and the side that undoes a state shows the crossed-out icon, so a
 * pinned recording offers "Unpin" with the slashed pin and never the same pin again. One rule for every place that
 * offers them: the recording's ⋮, the selection's ⋮ and a row's swipe.
 */
object OnOffActions {
    fun pin(pinned: Boolean) = if (pinned) {
        OnOffAction(R.string.v2_lib_unpin, EchoIcons.Unpin)
    } else {
        OnOffAction(R.string.v2_lib_pin, EchoIcons.Pin)
    }

    fun important(important: Boolean) = if (important) {
        OnOffAction(R.string.v2_lib_unmark_important, EchoIcons.NotImportant)
    } else {
        OnOffAction(R.string.v2_lib_mark_important, EchoIcons.Important)
    }

    /** Keep forever, or Delete with plan: the plan's clean-up applies to it again. */
    fun keep(kept: Boolean) = if (kept) {
        OnOffAction(R.string.v2_lib_unkeep, EchoIcons.KeepOff)
    } else {
        OnOffAction(R.string.v2_lib_keep, EchoIcons.Keep)
    }

    /** Mark as unread for a recording that has been read (or that an older server says nothing about), else Mark as read. */
    fun read(read: Boolean) = if (read) {
        OnOffAction(R.string.v2_lib_mark_unread, EchoIcons.Unread)
    } else {
        OnOffAction(R.string.v2_lib_mark_read, EchoIcons.Check)
    }
}

/**
 * Which of Mark as read and Mark as unread the selection's ⋮ offers: only the one that applies, both when the selection
 * is mixed. As on one recording's ⋮, a recording an older server says nothing about counts as read.
 */
data class ReadChoices(val read: Boolean, val unread: Boolean) {
    companion object {
        /** Both, for a selection whose recordings are not known. */
        val BOTH = ReadChoices(read = true, unread = true)

        fun of(items: List<LibraryItem>): ReadChoices = if (items.isEmpty()) {
            BOTH
        } else {
            ReadChoices(read = items.any { it.opened == false }, unread = items.any { it.opened != false })
        }
    }
}

/** The icon a menu line draws, by its name (for tests: the icon is hidden from TalkBack, the line's words name it). */
val ActionIconKey = SemanticsPropertyKey<String>("ActionIcon")

/** Says which [icon] this menu line draws (see [ActionIconKey]). */
internal fun Modifier.actionIcon(icon: ImageVector?): Modifier = if (icon == null) this else semantics { this[ActionIconKey] = icon.name }
