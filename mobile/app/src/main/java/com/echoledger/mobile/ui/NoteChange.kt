package com.echoledger.mobile.ui

import androidx.annotation.StringRes
import com.echoledger.mobile.R

/**
 * What a call did to something agreed before: the word in front of a line under "Changes" in the call notes, on the new
 * pages and on the classic one. Without it "Air freight", which the customer took out, reads as if it was ordered.
 */
enum class NoteChange(@StringRes val word: Int) {
    Added(R.string.v2_ws_note_added),
    Removed(R.string.v2_ws_note_removed),
    Changed(R.string.v2_ws_note_changed);

    companion object {
        /** By the server's [kind] (add, remove, modify). One this app doesn't know yet is still a change; none is no change. */
        fun of(kind: String?): NoteChange? = when (kind) {
            null, "" -> null
            "add" -> Added
            "remove" -> Removed
            else -> Changed
        }
    }
}
