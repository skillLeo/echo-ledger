package com.echoledger.mobile.ui

import androidx.annotation.StringRes
import androidx.compose.runtime.Composable
import androidx.compose.runtime.staticCompositionLocalOf
import androidx.compose.ui.res.stringResource
import com.echoledger.mobile.R

/**
 * The name of the place that holds the projects, behind `md_people`: "Projects" while the flag is off, "People & projects"
 * while it is on, as on the computer (lib/placeNames.ts). Only the words on the screen change: a project is still a
 * project ("New project"), and the place's id, its links and the API keep their names. Every screen asks here
 * (PlaceNamesTest finds one that says the name itself).
 */
object PlaceNames {
    const val FLAG = "md_people"

    /** Every line that says the place's name: today's, and the one with the new name. */
    enum class Line(@StringRes val off: Int, @StringRes val on: Int) {
        /** The place in the lists of places: More, Settings › Bottom bar. */
        Nav(R.string.v2_nav_projects, R.string.md_place_name),

        /** The place under its icon in the bottom bar, where only a short name fits. */
        Bar(R.string.v2_nav_projects, R.string.md_place_name_bar),

        /** The page's title. */
        Title(R.string.v2_pj_title, R.string.md_place_name),

        /** The place over a list of its projects, and on the way back to it. */
        Heading(R.string.v2_ws_projects, R.string.md_place_name),

        /** After Archive; takes the project's name. */
        Archived(R.string.v2_ws_archived_done, R.string.md_place_archived_done),

        /** After Pin; takes the project's name. */
        Pinned(R.string.v2_ws_pinned_done, R.string.md_place_pinned_done),

        /** Archived while nothing is in it. */
        ArchivedEmpty(R.string.v2_pj_archived_empty_body, R.string.md_place_archived_empty)
    }

    /** Whether the server's [flags] (`ui_flags`) have the new name on; a server that doesn't send it has it off. */
    fun isNew(flags: Map<String, Boolean>): Boolean = flags[FLAG] == true

    /** [line] as [flags] say. */
    @StringRes
    fun text(line: Line, flags: Map<String, Boolean>): Int = if (isNew(flags)) line.on else line.off

    /** The name on the classic screens, which are in English only. */
    fun classic(flags: Map<String, Boolean>): String = if (isNew(flags)) "People & projects" else "Projects"

    /** The same under its icon in the classic bottom bar, where only a short name fits. */
    fun classicBar(flags: Map<String, Boolean>): String = if (isNew(flags)) "People" else "Projects"
}

/** Whether the screens inside say the new name: the shell sets it once, from the flags it opened with. */
val LocalPeopleNames = staticCompositionLocalOf { false }

/** [line] in the screen's language, by [LocalPeopleNames], with its [values] filled in. */
@Composable
fun placeText(line: PlaceNames.Line, vararg values: Any): String =
    stringResource(if (LocalPeopleNames.current) line.on else line.off, *values)
