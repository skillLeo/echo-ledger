package com.echoledger.mobile.ui.v2.assist

import android.content.Context
import android.content.Intent
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.LocalWindowInfo
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.style.TextDirection
import androidx.compose.ui.unit.Dp
import com.echoledger.mobile.R
import com.echoledger.mobile.assist.CallNotes
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.scrollFade
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/**
 * Card v2's measured lines under its chips (V23-27), as the desktop's `CallLines`:
 * - "I can't hear the other person yet." with Fix it, while a two-sided call has recorded a while with nothing from them
 *   (Fix it opens call capture's Setup, with its capture test);
 * - while the connection is down, that it reconnects, with Your notes when the prep has them (they are on the phone, so
 *   they work offline); notes opened stay until hidden, the line saying "Connected again." meanwhile once it is back, so
 *   its button never moves under the finger.
 * Each line is announced as it comes. Nothing shows once the call ended.
 */
@Composable
internal fun CallLines(state: CardState, onFix: () -> Unit) {
    var notesOpen by rememberSaveable(state.sessionId) { mutableStateOf(false) }
    val notes = state.notes.takeUnless { state.ended }
    if (!state.ended && state.otherSilent) {
        LineBar(stringResource(R.string.cv2_other_silent), stringResource(R.string.cv2_fix_it), onFix, CARD_V2_OTHER_SILENT_TAG)
    }
    if (!state.ended && (state.offline || (notesOpen && notes != null))) {
        val line = when {
            !state.offline -> R.string.cv2_connected_again
            notes != null -> R.string.cv2_reconnecting_notes
            else -> R.string.cv2_reconnecting
        }
        LineBar(
            stringResource(line),
            notes?.let { stringResource(if (notesOpen) R.string.cv2_hide_notes else R.string.cv2_your_notes) },
            { notesOpen = !notesOpen },
            CARD_V2_OFFLINE_TAG
        )
    }
    if (notes != null && notesOpen && !state.ended) NotesView(notes)
}

/**
 * One line on the soft accent fill the waiting answer's bar has, with its quiet button at the end; the words wrap (Urdu's
 * are longer), never cut.
 */
@Composable
private fun LineBar(words: String, button: String?, onClick: () -> Unit, tag: String) {
    val c = EchoV2.colors
    Row(
        Modifier
            .padding(horizontal = EchoTokens.Space.s8, vertical = EchoTokens.Space.s4)
            .fillMaxWidth()
            .heightIn(min = EchoTokens.Layout.controlTouchMin)
            .background(c.accentSoft, RoundedCornerShape(EchoTokens.Component.cardRadius / 2))
            .testTag(tag),
        verticalAlignment = Alignment.CenterVertically
    ) {
        Text(
            EchoV2.type.latinRuns(words),
            style = EchoV2.type.label.copy(textDirection = TextDirection.Content),
            color = c.textPrimary,
            modifier = Modifier
                .weight(1f)
                .padding(start = EchoTokens.Space.s12, top = EchoTokens.Space.s8, bottom = EchoTokens.Space.s8)
                .semantics { liveRegion = LiveRegionMode.Polite }
        )
        // Its words say what it does now (Your notes, Hide your notes).
        if (button != null) EchoButton(button, onClick, kind = EchoButtonKind.Quiet)
    }
}

/**
 * Your notes: the opening or the introduction, the stories (a title and its line) and the questions to ask, in the
 * card's quiet type; a long set scrolls in at most a third of the screen, so the chips stay in reach.
 */
@Composable
private fun NotesView(notes: CallNotes) {
    val c = EchoV2.colors
    // A third of the window; before the window has a size, no limit (never a set squeezed to nothing).
    val most =
        with(LocalDensity.current) { LocalWindowInfo.current.containerSize.height.takeIf { it > 0 }?.let { (it / 3).toDp() } }
            ?: Dp.Unspecified
    val scroll = rememberScrollState()
    Column(
        Modifier
            .padding(horizontal = EchoTokens.Space.s8, vertical = EchoTokens.Space.s4)
            .fillMaxWidth()
            .heightIn(max = most)
            // A set taller than its room fades at its edge, as the answer does, so a cut line reads as more below.
            .scrollFade(scroll)
            .verticalScroll(scroll)
            .padding(horizontal = EchoTokens.Space.s12)
            .testTag(CARD_V2_NOTES_TAG),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
    ) {
        notes.opening?.let { Part(stringResource(R.string.cv2_notes_opening)) { Words(it) } }
        notes.intro?.let { Part(stringResource(R.string.cv2_notes_intro)) { Words(it) } }
        if (notes.stories.isNotEmpty()) {
            Part(stringResource(R.string.cv2_notes_stories)) {
                notes.stories.forEach { story ->
                    Column {
                        Text(story.title, style = EchoV2.type.content(story.title, EchoV2.type.captionStrong), color = c.textPrimary)
                        story.line?.let { Words(it) }
                    }
                }
            }
        }
        if (notes.ask.isNotEmpty()) {
            Part(stringResource(R.string.cv2_notes_ask)) { notes.ask.forEach { Words("• $it") } }
        }
    }
}

@Composable
private fun Part(title: String, body: @Composable () -> Unit) {
    Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)) {
        Text(title, style = EchoV2.type.meta, color = EchoV2.colors.textSecondary, modifier = Modifier.semantics { heading() })
        body()
    }
}

@Composable
private fun Words(text: String) {
    Text(text, style = EchoV2.type.content(text, EchoV2.type.caption), color = EchoV2.colors.textPrimary)
}

/** Fix it on "I can't hear the other person yet": call capture's Setup (its capture test), over the call. */
internal fun openCaptureSetup(context: Context) {
    val open = Intent(context, com.echoledger.mobile.MainActivity::class.java)
        .putExtra(com.echoledger.mobile.MainActivity.EXTRA_OPEN, com.echoledger.mobile.MainActivity.OPEN_SETUP)
        .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TOP)
    runCatching { context.startActivity(open) }
}

const val CARD_V2_OTHER_SILENT_TAG = "assist-card-v2-other-silent"
const val CARD_V2_OFFLINE_TAG = "assist-card-v2-offline"
const val CARD_V2_NOTES_TAG = "assist-card-v2-notes"
