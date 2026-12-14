package com.echoledger.mobile.ui.v2.library

import androidx.annotation.StringRes
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import com.echoledger.mobile.R

/**
 * UX-21: the commands the phone's menus offer, each under its id in actions.json (desktop/src/v2/actions), the one list
 * every platform's menus are made from. A menu line takes its words from here, never its own, and carries the id
 * ([Modifier.actionId]); ActionsJsonTest holds every line to that file, in English and in the desktop's Urdu.
 *
 * [label] is the action's words, [on] its state's while that is on (a pinned recording offers Unpin). [asksFirst] adds
 * "…" where the phone asks before it acts: Move to trash from a menu asks, a swipe moves it at once and offers Undo.
 * An action the desktop ticks (Skip silence) names its on side in words, as a phone menu has no ticks.
 */
enum class PhoneAction(val id: String, @StringRes val label: Int, @StringRes val on: Int? = null, val asksFirst: Boolean = false) {
    Open("recording.open", R.string.v2_row_open),
    Ask("recording.ask", R.string.v2_row_ask),
    Rename("file.rename", R.string.v2_act_rename, asksFirst = true),
    MoveToProject("recording.moveToProject", R.string.v2_rec_move),
    Labels("recording.labels", R.string.v2_rec_labels),
    Pin("recording.pin", R.string.v2_lib_pin, on = R.string.v2_lib_unpin),
    Important("recording.important", R.string.v2_lib_mark_important, on = R.string.v2_lib_unmark_important),
    Unread("recording.unread", R.string.v2_lib_mark_unread, on = R.string.v2_lib_mark_read),
    KeepForever("recording.keepForever", R.string.v2_lib_keep, on = R.string.v2_lib_unkeep),
    Transcribe("recording.transcribe", R.string.v2_tx_menu, on = R.string.v2_rec_retranscribe, asksFirst = true),
    SkipSilence("recording.skipSilence", R.string.v2_rec_skip_silences, on = R.string.v2_rec_play_silences),
    Export("recording.exportAs", R.string.v2_rec_menu_export),

    // One recording's share sheet (its link, transcript or audio), as the computer's Share ▸ (Copy link, Share with
    // people). Files in a format are Export's alone, so a selection has no Share.
    Share("file.share", R.string.v2_lib_share),

    SelectAll("edit.selectAll", R.string.v2_lib_select_all),
    MoveToTrash("recording.moveToTrash", R.string.v2_act_move_to_trash_ask, asksFirst = true),
    SwipeToTrash("recording.moveToTrash", R.string.v2_act_move_to_trash),

    // A recording's other places: Recently deleted's sheet, a failed upload's ⋮ (it can't be brought back either), a
    // transcript line's sheet, the script menu, and a move sheet's new project.
    Restore("trash.restore", R.string.v2_restore),
    DeleteNow("recording.deleteNow", R.string.v2_act_delete_now),
    PlayFromHere("player.playFromHere", R.string.v2_rec_play_here),
    RenameSpeaker("speaker.rename", R.string.v2_line_rename_speaker),
    ShareText("text.share", R.string.v2_rec_words_share),
    ScriptUrdu("view.scriptUrdu", R.string.v2_rec_script_urdu),
    ScriptRomanUrdu("view.scriptRomanUrdu", R.string.v2_rec_view_roman),
    NewProject("file.newProject", R.string.v2_act_new_project);

    /** The words for a tap now: [on]'s while the state is on, else [label]. */
    @StringRes
    fun words(stateOn: Boolean = false): Int = if (stateOn) on ?: label else label
}

/** Marks a menu line as [action]'s (its id from actions.json), so tests hold the line to that action. */
fun Modifier.actionId(action: PhoneAction): Modifier = testTag(ACTION_TAG + action.id)

internal const val ACTION_TAG = "action:"
