package com.echoledger.mobile.ui.v2.library

import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.AbsoluteAlignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.LayoutDirection
import com.echoledger.mobile.R
import com.echoledger.mobile.data.NoteItemDto
import com.echoledger.mobile.ui.NoteChange
import com.echoledger.mobile.ui.v2.help.Markdown
import com.echoledger.mobile.ui.v2.theme.EchoV2

/** The headings the server puts over the call notes' lines (CallNote::SECTIONS), always in English, and the app's words. */
private val HEADINGS = mapOf(
    "Asked for" to R.string.v2_ws_note_h_asked_for,
    "Changes" to R.string.v2_ws_h_change,
    "New, not in the brief" to R.string.v2_ws_note_h_new_items,
    "Decisions" to R.string.v2_ws_h_decision,
    "To confirm with the client" to R.string.v2_ws_note_h_to_confirm,
    "Deadlines, prices, numbers" to R.string.v2_ws_note_h_numbers,
    "My action items" to R.string.v2_ws_note_h_my_actions
)

/** The app's word for the server's [heading]; null for one it doesn't know, which is shown as it was sent. */
internal fun noteHeadingWord(heading: String): Int? = HEADINGS[heading]

/** The heading over a part of the call notes, in the app's language. */
@Composable
internal fun NoteHeading(heading: String) {
    val words = noteHeadingWord(heading)?.let { stringResource(it) } ?: heading
    Text(words, style = EchoV2.type.content(words, EchoV2.type.captionStrong), color = EchoV2.colors.textSecondary)
}

/**
 * The words of one line of the call notes. What the call did to it ([NoteChange]) stands over them, on the side the line
 * starts from, so it is read and heard first: Removed in red, Added and Changed quiet.
 */
@Composable
internal fun NoteWords(line: NoteItemDto, modifier: Modifier = Modifier) {
    val c = EchoV2.colors
    val side = Markdown.firstStrong(line.text) ?: LocalLayoutDirection.current
    Column(modifier, horizontalAlignment = if (side == LayoutDirection.Rtl) AbsoluteAlignment.Right else AbsoluteAlignment.Left) {
        NoteChange.of(line.kind)?.let { change ->
            val removed = change == NoteChange.Removed
            Text(
                stringResource(change.word),
                style = if (removed) EchoV2.type.captionStrong else EchoV2.type.caption,
                color = if (removed) c.danger else c.textSecondary
            )
        }
        Text(
            line.text,
            style = EchoV2.type.content(line.text, EchoV2.type.body),
            color = c.textPrimary,
            modifier = Modifier.fillMaxWidth()
        )
    }
}
