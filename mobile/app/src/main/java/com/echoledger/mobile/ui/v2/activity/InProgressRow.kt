package com.echoledger.mobile.ui.v2.activity

import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.LocalRecording
import com.echoledger.mobile.ui.v2.library.LibraryModel
import com.echoledger.mobile.ui.v2.library.RowStatus
import com.echoledger.mobile.ui.v2.library.uploadRows
import com.echoledger.mobile.ui.v2.shell.V2Text

/** One row of Activity › In progress: a recording on its way, and the recording it opens (null: still on this phone). */
data class InProgressRow(val id: String, val title: String, val line: String, val recordingId: String?)

/**
 * Activity › In progress, as on the computer (pure): this phone's uploads first, waiting or being sent with how much
 * went ("Uploading 40%"), then the Library's recordings being transcribed, each opening its recording. A failed upload
 * or one held for storage is in Needs action, not here.
 */
fun inProgressRows(
    pending: List<LocalRecording>,
    library: List<LibraryItem>,
    text: V2Text,
    transcribing: String,
    uploadingPercent: (Int) -> String,
    sent: Map<String, Pair<Int, Int>> = emptyMap(),
    /** What a recording of somebody else says in the place of its words, and which ones are. */
    someoneElsesLine: String = "",
    someoneElses: (LocalRecording) -> Boolean = { false }
): List<InProgressRow> {
    val moves = pending.filter { it.state == "queued" || it.state == "uploading" }
    val uploads = uploadRows(moves, text, sent, someoneElses = someoneElses).map { up ->
        val line = when {
            up.someoneElses -> someoneElsesLine
            up.state == "queued" -> text.waitingToUpload
            else -> up.percent?.let(uploadingPercent) ?: text.uploading
        }
        InProgressRow("upload-${up.id}", up.title, line, null)
    }
    val moving = library.filter { !it.deleted && LibraryModel.status(it) == RowStatus.Transcribing }.map { item ->
        InProgressRow(item.id, item.title?.takeIf { it.isNotBlank() } ?: text.sourceName(item.sourceApp), transcribing, item.id)
    }
    return uploads + moving
}
