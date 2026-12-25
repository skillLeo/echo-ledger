package com.echoledger.mobile.ui.v2.library

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import com.echoledger.mobile.R
import com.echoledger.mobile.core.ViewChecks
import com.echoledger.mobile.data.SegmentDto
import com.echoledger.mobile.data.ViewCheckDto
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoTextField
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

    /**
     * "Ali: …" with the turn's words in the view shown ([shown], else the lines as said), one paragraph; a line with
     * something to check ([checks]) says so behind it.
     */
    fun turnText(
        segments: List<SegmentDto>,
        shown: List<String?>?,
        index: Int,
        speaker: String,
        checks: Map<Int, List<ViewCheckDto>> = emptyMap()
    ): String {
        val words = turnOf(segments, index)
            .map { i -> (shown?.getOrNull(i) ?: segments[i].text).trim() to ViewChecks.plain(checks[i].orEmpty()) }
            .filter { (line, _) -> line.isNotEmpty() }
        return "$speaker: ${words.joinToString(" ") { (line, check) -> line + check }}"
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

private const val SPEAKER_NAME_MAX = 60
