package com.echoledger.mobile.ui.v2.library

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import com.echoledger.mobile.R
import com.echoledger.mobile.data.SegmentDto
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoSwitch
import com.echoledger.mobile.ui.v2.components.EchoTextField
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/** A transcript line's menu (UX-23): the speaker's turn it is in, for Copy paragraph. */
object LineMenu {
    /** The lines of the turn [index] is in: the run of lines one speaker said without the other speaking. */
    fun turnOf(segments: List<SegmentDto>, index: Int): IntRange {
        if (index !in segments.indices) return IntRange.EMPTY
        val who = segments[index].speaker
        var first = index
        while (first > 0 && segments[first - 1].speaker == who) first--
        var last = index
        while (last < segments.size - 1 && segments[last + 1].speaker == who) last++
        return first..last
    }

    /** "Ali: …" with the turn's words in the view shown ([shown], else the lines as said), one paragraph. */
    fun turnText(segments: List<SegmentDto>, shown: List<String?>?, index: Int, speaker: String): String {
        val words = turnOf(segments, index).map { i -> shown?.getOrNull(i) ?: segments[i].text }.filter { it.isNotBlank() }
        return "$speaker: ${words.joinToString(" ") { it.trim() }}"
    }
}

/** Rename speaker… from a line's menu: the name now, then Save (the server keeps names up to 60 characters). */
@Composable
fun SpeakerNameSheet(current: String, onSave: (String) -> Unit, onDismiss: () -> Unit) {
    var name by remember { mutableStateOf(current) }
    EchoBottomSheet(onDismiss = onDismiss, title = stringResource(R.string.v2_line_rename_speaker_title)) {
        Column(
            Modifier.fillMaxWidth().padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8),
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
        ) {
            EchoTextField(name, { name = it.take(SPEAKER_NAME_MAX) }, stringResource(R.string.v2_line_speaker_name))
            EchoButton(stringResource(R.string.v2_rec_save), { onSave(name.trim()) }, Modifier.fillMaxWidth(), enabled = name.isNotBlank())
        }
    }
}

/**
 * Speakers (the computer's dialog): every speaker of the recording named at once, a blank field for the label itself,
 * and, for a recording in a project, its names kept for the project's next recordings.
 */
@Composable
fun SpeakersSheet(
    labels: List<String>,
    names: Map<String, String>,
    inProject: Boolean,
    onSave: (names: Map<String, String>, rememberForProject: Boolean) -> Unit,
    onDismiss: () -> Unit
) {
    var draft by remember(labels) { mutableStateOf(labels.associateWith { names[it].orEmpty() }) }
    var keep by remember { mutableStateOf(false) }
    EchoBottomSheet(onDismiss = onDismiss, title = stringResource(R.string.v2_rec_speakers)) {
        Column(
            Modifier.fillMaxWidth().padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8),
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
        ) {
            Text(stringResource(R.string.v2_rec_speakers_help), style = EchoV2.type.meta, color = EchoV2.colors.textSecondary)
            labels.forEach { label ->
                EchoTextField(draft[label].orEmpty(), { draft = draft + (label to it.take(SPEAKER_NAME_MAX)) }, label, placeholder = label)
            }
            if (inProject) EchoSwitch(keep, { keep = it }, stringResource(R.string.v2_rec_speakers_remember))
            EchoButton(stringResource(R.string.v2_rec_save), { onSave(draft, keep) }, Modifier.fillMaxWidth())
        }
    }
}

private const val SPEAKER_NAME_MAX = 60
