package com.echoledger.mobile.ui.v2.library

import androidx.annotation.StringRes
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import com.echoledger.mobile.R
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoSettingRow

/**
 * UX-21: the commands the phone's menus offer, each under its id in actions.json (desktop/src/v2/actions), the one list
 * every platform's menus are made from. A menu line takes its words and its icon from here, never its own, and carries
 * the id ([Modifier.actionId]); ActionsJsonTest holds every line to that file, in English and in the desktop's Urdu.
 *
 * [label] is the action's words, [on] its state's while that is on (a pinned recording offers Unpin). [asksFirst] adds
 * "…" where the phone asks before it acts: Move to trash from a menu asks, a swipe moves it at once and offers Undo.
 * An action the desktop ticks (Skip silence) names its on side in words, as a phone menu has no ticks.
 *
 * [desktopIcon] and [desktopOnIcon] are actions.json's `icon` and `state.onIcon`, by the desktop's names; [DesktopIcons]
 * draws them on the phone. [phoneIcon] is the phone's own icon for an action actions.json draws none for.
 */
enum class PhoneAction(
    val id: String,
    @StringRes val label: Int,
    @StringRes val on: Int? = null,
    val asksFirst: Boolean = false,
    val desktopIcon: String? = null,
    val desktopOnIcon: String? = null,
    private val phoneIcon: (() -> ImageVector)? = null
) {
    Open("recording.open", R.string.v2_row_open, desktopIcon = "TranscriptIcon"),
    Ask("recording.ask", R.string.v2_row_ask, desktopIcon = "AskIcon"),
    Rename("file.rename", R.string.v2_act_rename, asksFirst = true, desktopIcon = "RenameIcon"),
    MoveToProject("recording.moveToProject", R.string.v2_rec_move, desktopIcon = "MoveIcon"),
    Labels("recording.labels", R.string.v2_rec_labels, desktopIcon = "LabelIcon"),
    Pin("recording.pin", R.string.v2_lib_pin, on = R.string.v2_lib_unpin, desktopIcon = "PinIcon", desktopOnIcon = "PinOffIcon"),
    Important(
        "recording.important",
        R.string.v2_lib_mark_important,
        on = R.string.v2_lib_unmark_important,
        desktopIcon = "StarIcon",
        desktopOnIcon = "StarOffIcon"
    ),
    Unread(
        "recording.unread",
        R.string.v2_lib_mark_unread,
        on = R.string.v2_lib_mark_read,
        desktopIcon = "MailIcon",
        desktopOnIcon = "MailOpenIcon"
    ),
    KeepForever(
        "recording.keepForever",
        R.string.v2_lib_keep,
        on = R.string.v2_lib_unkeep,
        desktopIcon = "KeepIcon",
        desktopOnIcon = "KeepOffIcon"
    ),
    Transcribe(
        "recording.transcribe",
        R.string.v2_tx_menu,
        on = R.string.v2_rec_retranscribe,
        asksFirst = true,
        desktopIcon = "TranscriptIcon"
    ),

    // The pill's choice for a call or a voice note: transcribe it once it ends, nothing asked.
    ChooseTranscribe("recording.transcribe", R.string.v2_live_card_transcribe, desktopIcon = "TranscriptIcon"),
    SkipSilence(
        "recording.skipSilence",
        R.string.v2_rec_skip_silences,
        on = R.string.v2_rec_play_silences,
        phoneIcon = { RecordingIcons.SkipSilence }
    ),
    Export("recording.exportAs", R.string.v2_rec_menu_export, desktopIcon = "DownloadIcon"),

    // Export ▸ For AI, with screens (AIX-01): the transcript and its screens as one ZIP or PDF for an AI tool.
    ExportForAi("recording.exportForAi", R.string.v2_rec_export_for_ai, desktopIcon = "DownloadIcon"),

    // One recording's share sheet (its link, transcript or audio), as the computer's Share ▸ (Copy link, Share with
    // people). Files in a format are Export's alone, so a selection has no Share.
    Share("file.share", R.string.v2_lib_share, desktopIcon = "ShareIcon"),

    SelectAll("edit.selectAll", R.string.v2_lib_select_all, phoneIcon = { EchoIcons.SelectAll }),

    // The row menu's Select (row_menu_v2): choosing starts with this row, a tick on every row.
    Select("recording.select", R.string.v2_lib_select, desktopIcon = "SelectIcon"),
    MoveToTrash("recording.moveToTrash", R.string.v2_act_move_to_trash_ask, asksFirst = true, desktopIcon = "TrashIcon"),
    SwipeToTrash("recording.moveToTrash", R.string.v2_act_move_to_trash, desktopIcon = "TrashIcon"),

    // A recording's other places: Trash's sheet, a failed upload's ⋮ (it can't be brought back either), a
    // transcript line's sheet and its selected words, the script menu, and a move sheet's new project.
    Restore("trash.restore", R.string.v2_restore, desktopIcon = "RefreshIcon"),
    DeleteNow("recording.deleteNow", R.string.v2_act_delete_now, phoneIcon = { EchoIcons.Delete }),
    Retry("activity.retry", R.string.v2_act_retry, desktopIcon = "RefreshIcon"),

    // An Activity row's menu (row_menu_v2), as the computer's: Open where the row leads somewhere, then Mark as read.
    OpenPlace("place.open", R.string.v2_row_open, phoneIcon = { EchoIcons.Next }),
    MarkRead("activity.markRead", R.string.v2_lib_mark_read, desktopIcon = "CheckIcon"),
    PlayFromHere("player.playFromHere", R.string.v2_rec_play_here, desktopIcon = "PlayIcon"),
    RenameSpeaker("speaker.rename", R.string.v2_line_rename_speaker, desktopIcon = "RenameIcon"),
    ShareText("text.share", R.string.v2_rec_words_share, desktopIcon = "ShareIcon"),
    AskText("text.ask", R.string.v2_rec_words_ask, desktopIcon = "AskIcon"),
    ScriptUrdu("view.scriptUrdu", R.string.v2_rec_script_urdu),
    ScriptRomanUrdu("view.scriptRomanUrdu", R.string.v2_rec_view_roman),
    NewProject("file.newProject", R.string.v2_act_new_project, desktopIcon = "FolderIcon"),

    // The recording pill (its buttons and its More menu).
    PauseRecording(
        "live.pauseRecording",
        R.string.v2_pill_pause,
        on = R.string.v2_pill_resume,
        desktopIcon = "PauseIcon",
        desktopOnIcon = "PlayIcon"
    ),
    Captions("live.captions", R.string.v2_pill_captions_show, on = R.string.v2_pill_captions_hide, desktopIcon = "CaptionsIcon"),
    SaveAudioOnly("recording.saveAudioOnly", R.string.cc_pill_audio, phoneIcon = { EchoIcons.Mic }),
    StopAndDelete("live.stopAndDelete", R.string.cc_pill_stop_delete, desktopIcon = "TrashIcon"),

    // The Library's places (its title's menu) and what a place, a view or a label offers.
    AllRecordings("go.allRecordings", R.string.v2_lf_all_recordings, phoneIcon = { EchoIcons.Library }),
    NeedsYou("go.needsYou", R.string.v2_lib_needs_you, phoneIcon = { EchoIcons.Error }),
    GoUnread("go.unread", R.string.v2_lists_unread, phoneIcon = { EchoIcons.Unread }),
    AudioOnly("go.audioOnly", R.string.v2_lib_audio_only, phoneIcon = { EchoIcons.AudioOnly }),
    Shared("go.shared", R.string.v2_lf_shared, phoneIcon = { EchoIcons.SharedWithMe }),
    Trash("go.trash", R.string.v2_lf_trash, desktopIcon = "TrashIcon"),
    MarkAllRead("view.markAllRead", R.string.v2_lib_mark_all_read, desktopIcon = "CheckIcon"),
    MoveUp("view.moveUp", R.string.v2_lf_move_up),
    MoveDown("view.moveDown", R.string.v2_lf_move_down),
    DeleteView("view.delete", R.string.v2_lf_delete_view, desktopIcon = "TrashIcon"),

    // labels_v2: a label's name, colour and icon in one sheet (in place of Rename… and Change colour…).
    EditLabel("label.edit", R.string.v2_lb_edit_ask, desktopIcon = "RenameIcon"),
    DeleteLabel("label.delete", R.string.v2_lf_delete_label, desktopIcon = "TrashIcon"),
    NewLabel("label.new", R.string.v2_lf_new_label_ask, desktopIcon = "PlusIcon");

    /** The words for a tap now: [on]'s while the state is on, else [label]. */
    @StringRes
    fun words(stateOn: Boolean = false): Int = if (stateOn) on ?: label else label

    /** The icon for a tap now: actions.json's (its on side's while the state is on), else the phone's own; null: none. */
    fun icon(stateOn: Boolean = false): ImageVector? =
        ((if (stateOn) desktopOnIcon else null) ?: desktopIcon)?.let(DesktopIcons::of) ?: phoneIcon?.invoke()
}

/**
 * The desktop's icons (desktop/src/v2/components/Icons, by the names actions.json gives) as the phone draws them, from
 * its one icon family; null for a name the phone does not draw (ActionsJsonTest: every name a [PhoneAction] gives).
 */
object DesktopIcons {
    fun of(name: String): ImageVector? = when (name) {
        "TranscriptIcon" -> EchoIcons.Transcribe
        "AskIcon" -> EchoIcons.Ask
        "RenameIcon" -> EchoIcons.Rename
        "MoveIcon" -> EchoIcons.Move
        "LabelIcon" -> EchoIcons.Label
        "DownloadIcon" -> EchoIcons.Export
        "ShareIcon" -> EchoIcons.Share
        "TrashIcon" -> EchoIcons.Delete
        "RefreshIcon" -> EchoIcons.Refresh
        "PlayIcon" -> EchoIcons.Play
        "PauseIcon" -> EchoIcons.Pause
        "CaptionsIcon" -> EchoIcons.Captions
        "FolderIcon" -> EchoIcons.Folder
        "PlusIcon" -> EchoIcons.Add
        "CheckIcon" -> EchoIcons.Check
        "PinIcon" -> EchoIcons.Pin
        "PinOffIcon" -> EchoIcons.Unpin
        "StarIcon" -> EchoIcons.Important
        "StarOffIcon" -> EchoIcons.NotImportant
        "KeepIcon" -> EchoIcons.Keep
        "KeepOffIcon" -> EchoIcons.KeepOff
        "MailIcon" -> EchoIcons.Unread
        "MailOpenIcon" -> EchoIcons.Read
        "SelectIcon" -> EchoIcons.SelectAll
        else -> null
    }
}

/** Marks a menu line as [action]'s (its id from actions.json), so tests hold the line to that action. */
fun Modifier.actionId(action: PhoneAction): Modifier = testTag(ACTION_TAG + action.id)

internal const val ACTION_TAG = "action:"

/** A settings-style line (a sheet's) that is [action]: its words, its icon and its id, all the action's. */
@Composable
internal fun ActionSettingRow(action: PhoneAction, stateOn: Boolean = false, onClick: () -> Unit) = EchoSettingRow(
    stringResource(action.words(stateOn)),
    icon = action.icon(stateOn),
    onClick = onClick,
    lineModifier = Modifier.actionId(action).actionIcon(action.icon(stateOn))
)
