package com.echoledger.mobile.ui.v2.library

import android.content.Intent
import androidx.compose.foundation.ExperimentalFoundationApi
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.combinedClickable
import androidx.compose.foundation.gestures.awaitEachGesture
import androidx.compose.foundation.gestures.awaitFirstDown
import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.sizeIn
import androidx.compose.foundation.layout.wrapContentSize
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.selection.DisableSelection
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.AbsoluteAlignment
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.StrokeCap
import androidx.compose.ui.graphics.drawscope.DrawScope
import androidx.compose.ui.hapticfeedback.HapticFeedbackType
import androidx.compose.ui.input.pointer.PointerEventPass
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.platform.LocalHapticFeedback
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.CustomAccessibilityAction
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.customActions
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.text.SpanStyle
import androidx.compose.ui.text.TextLayoutResult
import androidx.compose.ui.text.buildAnnotatedString
import androidx.compose.ui.text.style.TextDecoration
import androidx.compose.ui.unit.LayoutDirection
import com.echoledger.mobile.R
import com.echoledger.mobile.account.AccountFormat
import com.echoledger.mobile.core.Languages
import com.echoledger.mobile.core.Speakers
import com.echoledger.mobile.core.Uncertain
import com.echoledger.mobile.core.UnsavedLine
import com.echoledger.mobile.core.ViewChecks
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.SegmentDto
import com.echoledger.mobile.data.ViewCheckDto
import com.echoledger.mobile.ui.LocalListenAgain
import com.echoledger.mobile.ui.ShowAs
import com.echoledger.mobile.ui.TranscriptVersion
import com.echoledger.mobile.ui.UnclearNote
import com.echoledger.mobile.ui.asHighAsItsWords
import com.echoledger.mobile.ui.continuesTurn
import com.echoledger.mobile.ui.previousVersionId
import com.echoledger.mobile.ui.unsureParts
import com.echoledger.mobile.ui.unsureWaves
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoChip
import com.echoledger.mobile.ui.v2.components.EchoIconButton
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoSearchField
import com.echoledger.mobile.ui.v2.components.formatClock
import com.echoledger.mobile.ui.v2.help.Markdown
import com.echoledger.mobile.ui.v2.shell.V2Text
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import kotlin.math.max
import kotlin.math.min

/** A speaker as the page names them: a name the server was given first, then "You", "Other side" or "Speaker". */
fun speakerLabel(speaker: String, names: Map<String, String>, text: V2Text): String =
    names[speaker]?.trim()?.takeIf { it.isNotEmpty() && it != "Me" } ?: speakerName(speaker, text)

/** A view's name in the screen's language. */
@Composable
fun viewWords(view: ShowAs): String = stringResource(
    when (view) {
        ShowAs.ORIGINAL -> R.string.v2_rec_view_original
        ShowAs.ROMAN -> R.string.v2_rec_view_roman
        ShowAs.URDU -> R.string.v2_rec_view_urdu
        ShowAs.ENGLISH -> R.string.v2_rec_view_english
        ShowAs.ARABIC -> R.string.v2_rec_view_arabic
    }
)

/** The views locked on this plan: one line and See plans (classic's plan badge opened the plans the same way). */
@Composable
fun ViewsLocked(onPlans: () -> Unit) {
    Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
        Text(
            stringResource(R.string.v2_rec_views_locked),
            style = EchoV2.type.meta,
            color = EchoV2.colors.textSecondary,
            modifier = Modifier.weight(1f)
        )
        EchoButton(stringResource(R.string.v2_rec_see_plans), onPlans, kind = EchoButtonKind.Quiet)
    }
}

/** Current / Previous after a re-transcribe (when the recording has two versions). */
@OptIn(ExperimentalLayoutApi::class)
@Composable
fun VersionSwitch(item: LibraryItem, version: TranscriptVersion, onVersion: (TranscriptVersion) -> Unit) {
    if (previousVersionId(item) == null) return
    FlowRow(horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
        EchoChip(stringResource(R.string.v2_rec_version_current), selected = version == TranscriptVersion.CURRENT, onClick = {
            onVersion(TranscriptVersion.CURRENT)
        })
        val previous = item.transcript?.alternateLanguage?.let { stringResource(R.string.v2_rec_version_previous_in, Languages.label(it)) }
            ?: stringResource(R.string.v2_rec_version_previous)
        EchoChip(previous, selected = version == TranscriptVersion.PREVIOUS, onClick = { onVersion(TranscriptVersion.PREVIOUS) })
    }
}

/** Find in transcript: the words, "2 of 7" (or No matches), previous and next, close. */
@Composable
fun FindBar(query: String, onQuery: (String) -> Unit, current: Int, total: Int, onStep: (Int) -> Unit, onClose: () -> Unit) {
    Row(
        Modifier.fillMaxWidth().padding(end = EchoTokens.Space.s4),
        verticalAlignment = Alignment.CenterVertically
    ) {
        EchoSearchField(query, onQuery, stringResource(R.string.v2_rec_find), Modifier.weight(1f).padding(start = EchoTokens.Space.s8))
        if (query.isNotBlank()) {
            Text(
                if (total ==
                    0
                ) {
                    stringResource(R.string.v2_rec_find_none)
                } else {
                    stringResource(R.string.v2_rec_find_count, current + 1, total)
                },
                style = EchoV2.type.meta,
                color = EchoV2.colors.textSecondary,
                modifier = Modifier.padding(horizontal = EchoTokens.Space.s4).semantics { liveRegion = LiveRegionMode.Polite }
            )
        }
        EchoIconButton(EchoIcons.Previous, stringResource(R.string.v2_rec_find_prev), { onStep(-1) })
        EchoIconButton(EchoIcons.Next, stringResource(R.string.v2_rec_find_next), { onStep(1) })
        EchoIconButton(EchoIcons.Close, stringResource(R.string.v2_rec_find_close), onClose)
    }
}

/** What a line shows: its speaker (once per turn), time, words in the chosen view, and its marks. */
data class LineUi(
    val index: Int,
    val segment: SegmentDto,
    val speaker: String,
    val newTurn: Boolean,
    val words: String?,
    val keptOriginal: Boolean,
    val active: Boolean,
    val found: Boolean,
    val spoken: Int,
    /** What to check in [words] ("Check amount"): a number of the view that differs from what was said. */
    val checks: List<ViewCheckDto> = emptyList(),
    /** The words typed in it that are not saved and wait ([com.echoledger.mobile.core.UnsavedLines]); null: none do. */
    val unsaved: UnsavedLine? = null
)

/** The lines of the transcript as the page shows them (classic's speaker turns, view text, active and found lines). */
fun lines(
    segments: List<SegmentDto>,
    shown: List<String?>?,
    names: Map<String, String>,
    text: V2Text,
    activeIndex: Int,
    positionMs: Long,
    foundIndex: Int?,
    kept: Set<Int>,
    checks: Map<Int, List<ViewCheckDto>> = emptyMap(),
    unsaved: Map<Int, UnsavedLine> = emptyMap()
): List<LineUi> {
    val speakers = segments.map { it.speaker }
    return segments.mapIndexed { i, s ->
        val active = i == activeIndex
        LineUi(
            index = i,
            segment = s,
            speaker = speakerLabel(s.speaker, names, text),
            newTurn = !continuesTurn(speakers, i),
            words = shown?.getOrNull(i),
            keptOriginal = shown != null && i in kept,
            active = active,
            found = i == foundIndex,
            spoken = if (active && s.words.isNotEmpty()) s.words.indexOfLast { it.startMs <= positionMs } else -1,
            checks = if (shown?.getOrNull(i) != null) checks[i].orEmpty() else emptyList(),
            unsaved = unsaved[i]
        )
    }
}

/**
 * One transcript line: the speaker and time at a new turn, then the words. A tap plays from the line (a tap on an unsure
 * word, from that word). The line being played is tinted and the word being spoken marked; a find match is tinted in the
 * warning colour. Unsure words have the wave of a live call ([UnclearNote]).
 *
 * With [words] (UX-23): a long press on the words selects them, with the text toolbar's Copy · Share · Ask about this ·
 * Play from here · Select all; a long press on the speaker or the time, or the turn's ⋮, opens the line's menu
 * ([onActions]); screen readers get the line's menu as an action of the line. Without, a long press anywhere on the line
 * opens its menu. Under a line whose typed words wait ([LineUi.unsaved]) a small button says so and opens them ([onUnsaved]).
 */
@OptIn(ExperimentalFoundationApi::class)
@Composable
fun TranscriptRow(
    line: LineUi,
    canPlay: Boolean,
    onPlay: (Long) -> Unit,
    onActions: () -> Unit,
    words: WordsActions? = null,
    onUnsaved: () -> Unit = {}
) {
    val c = EchoV2.colors
    val haptics = LocalHapticFeedback.current
    val s = line.segment
    val playHere = stringResource(R.string.v2_rec_play_here)
    val lineActions = stringResource(R.string.v2_rec_line_actions)
    val longPress = Modifier.combinedClickable(
        onClickLabel = playHere,
        onClick = { if (canPlay) onPlay(s.startMs) },
        onLongClickLabel = lineActions,
        onLongClick = {
            haptics.performHapticFeedback(HapticFeedbackType.LongPress)
            onActions()
        }
    )
    Column(
        Modifier
            .fillMaxWidth()
            .padding(horizontal = EchoTokens.Space.s8)
            .clip(RoundedCornerShape(EchoTokens.Phone.controlRadius))
            .background(
                when {
                    line.found -> c.warningSoft
                    line.active -> c.accentSoft
                    else -> c.clear
                }
            )
            .then(
                if (words == null) {
                    longPress
                } else {
                    Modifier
                        .clickable(onClickLabel = playHere, onClick = { if (canPlay) onPlay(s.startMs) })
                        .semantics {
                            customActions = listOf(
                                CustomAccessibilityAction(lineActions) {
                                    onActions()
                                    true
                                }
                            )
                        }
                }
            )
            .padding(horizontal = EchoTokens.Space.s8, vertical = EchoTokens.Space.s8),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)
    ) {
        if (line.newTurn) {
            Row(
                // The speaker and the time are the line's handle: a long press there opens its menu, and the ⋮ at the
                // end is the same menu for those who don't know the long press.
                if (words != null) Modifier.fillMaxWidth().then(longPress) else Modifier,
                verticalAlignment = Alignment.CenterVertically,
                horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
            ) {
                Text(
                    line.speaker,
                    style = EchoV2.type.label,
                    color = if (s.speaker == Speakers.ME) c.textSecondary else c.textPrimary,
                    maxLines = 1
                )
                Text(formatClock(s.startMs), style = EchoV2.type.mono, color = c.textSecondary)
                if (words != null) {
                    Spacer(Modifier.weight(1f))
                    // A full 48 dp target, as every icon button (the icon alone was 20 dp).
                    EchoIconButton(EchoIcons.More, lineActions, onActions, tint = c.textSecondary)
                }
            }
        }
        OnItsSide(line.words ?: s.text) {
            if (words != null) {
                SelectableWords(s, words) { OnItsSide(line.words ?: s.text) { LineWords(line, canPlay, onPlay) } }
            } else {
                LineWords(line, canPlay, onPlay)
            }
            // Under the words and part of the line: a tap on it plays the line, screen readers read it with the line.
            if (line.checks.isNotEmpty()) CheckMark(line.checks)
            s.check?.let { check ->
                Text(stringResource(R.string.v2_rec_second_engine, check.text), style = EchoV2.type.meta, color = c.textSecondary)
            }
            line.unsaved?.let { waits ->
                Text(
                    stringResource(unsavedWords(waits)),
                    style = EchoV2.type.meta.copy(textDecoration = TextDecoration.Underline),
                    color = if (waits.draft) c.textSecondary else c.danger,
                    modifier = Modifier
                        .asHighAsItsWords(EchoV2.type.meta)
                        .clickable(role = Role.Button, onClick = onUnsaved)
                        .sizeIn(minWidth = EchoTokens.Layout.controlTouchMin, minHeight = EchoTokens.Layout.controlTouchMin)
                        .wrapContentSize(Alignment.CenterStart)
                )
            }
        }
    }
}

/**
 * A line's words, and the marks under them, on the side the language of [words] starts from, on every screen: English on
 * the left, Urdu on the right, as on the computer. A short line used to stand on the screen's side and a long one on its
 * own, so lines jumped from side to side.
 */
@Composable
private fun OnItsSide(words: String, content: @Composable ColumnScope.() -> Unit) {
    val side = Markdown.firstStrong(words) ?: LocalLayoutDirection.current
    Column(
        Modifier.fillMaxWidth(),
        horizontalAlignment = if (side == LayoutDirection.Rtl) AbsoluteAlignment.Right else AbsoluteAlignment.Left,
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4),
        content = content
    )
}

@Composable
private fun LineWords(line: LineUi, canPlay: Boolean, onPlay: (Long) -> Unit) {
    val c = EchoV2.colors
    val s = line.segment
    val again = LocalListenAgain.current?.takeIf { canPlay }?.let { hear -> { hear(s) } }
    val red = c.danger
    // A view's line: its "[?word]" marks shown as unsure words, without brackets.
    line.words?.let { view ->
        val (words, asked) = remember(view) { unsureParts(view) }
        val doubts = remember(view, line.checks) { ViewChecks.places(line.checks, view) }
        var laidOut by remember { mutableStateOf<TextLayoutResult?>(null) }
        val thick = EchoTokens.Border.strong
        Text(
            words,
            style = EchoV2.type.content(words, EchoV2.type.body),
            color = c.textPrimary,
            onTextLayout = { if (doubts.isNotEmpty() || asked.isNotEmpty()) laidOut = it },
            modifier = if (doubts.isEmpty() && asked.isEmpty()) {
                Modifier
            } else {
                Modifier.drawBehind {
                    laidOut?.let { l -> doubts.forEach { underline(l, it, c.warning, thick.toPx()) } }
                    unsureWaves(laidOut, asked, red)
                }
            }
        )
        if (line.keptOriginal) Text(stringResource(R.string.v2_rec_kept_original), style = EchoV2.type.meta, color = c.textSecondary)
        DisableSelection { UnclearNote(s, view, EchoV2.type.meta, c.textSecondary, again) }
        return
    }
    val unsure = remember(s) { s.words.indices.filter { Uncertain.word(s.words[it]) } }
    val useWords = s.words.isNotEmpty() && (line.spoken >= 0 || unsure.isNotEmpty())
    val (words, ranges) = remember(s, useWords) { if (useWords) Uncertain.layout(s.words) else s.text to emptyList() }
    val marked = unsure.map { ranges[it] }
    val described = when {
        s.uncertain -> stringResource(R.string.v2_rec_unsure_line)
        unsure.size == 1 -> stringResource(R.string.v2_rec_unsure_one)
        unsure.isNotEmpty() -> stringResource(R.string.v2_rec_unsure_many, unsure.size)
        else -> null
    }
    var layout by remember { mutableStateOf<TextLayoutResult?>(null) }
    val press = LocalWordsPress.current
    Text(
        buildAnnotatedString {
            append(words)
            if (line.spoken in ranges.indices) {
                addStyle(SpanStyle(background = c.warningSoft), ranges[line.spoken].first, ranges[line.spoken].last + 1)
            }
        },
        style = EchoV2.type.content(words, EchoV2.type.body),
        color = c.textPrimary,
        onTextLayout = { layout = it },
        modifier = Modifier
            .then(if (described != null) Modifier.semantics { stateDescription = described } else Modifier)
            .then(
                press?.let { held ->
                    // Where a long press selects: Play from here starts at those words, not where they first come.
                    Modifier.pointerInput(s) {
                        awaitEachGesture {
                            val down = awaitFirstDown(requireUnconsumed = false, pass = PointerEventPass.Initial)
                            layout?.let { held.offset = it.getOffsetForPosition(down.position) }
                        }
                    }
                } ?: Modifier
            )
            .drawBehind { unsureWaves(layout, marked, red) }
            .then(
                if (canPlay && unsure.isNotEmpty()) {
                    // A tap on the words plays from the word under it (classic's Uncertain.playFrom).
                    Modifier.pointerInput(s) {
                        detectTapGestures { position ->
                            val offset = layout?.getOffsetForPosition(position) ?: return@detectTapGestures
                            onPlay(Uncertain.playFrom(s, ranges, offset))
                        }
                    }
                } else {
                    Modifier
                }
            )
    )
    DisableSelection { UnclearNote(s, null, EchoV2.type.meta, c.textSecondary, again) }
}

/**
 * "Check amount: پندرہ ہزار روپے" under a translated line whose number may not be what was said: the original's words keep
 * their own direction and letters inside the phone's language. Several things to check have a line each.
 */
@Composable
private fun CheckMark(checks: List<ViewCheckDto>) {
    val label = EchoV2.type.label
    for (mark in remember(checks) { ViewChecks.marks(checks) }) {
        val word = stringResource(
            when (mark.word) {
                ViewChecks.Word.AMOUNT -> R.string.v2_rec_check_amount
                ViewChecks.Word.NUMBER -> R.string.v2_rec_check_number
                ViewChecks.Word.DATE -> R.string.v2_rec_check_date
                ViewChecks.Word.TIME -> R.string.v2_rec_check_time
            }
        )
        val heard = mark.heard?.let { AccountFormat.isolate(it) }
        val said = heard?.let { EchoV2.type.content(it, label) }
        val line = if (heard == null) word else stringResource(R.string.v2_rec_check_heard, word, heard)
        val from = heard?.let { line.indexOf(it) } ?: -1
        Text(
            buildAnnotatedString {
                append(line)
                if (said != null && from >= 0) {
                    addStyle(SpanStyle(fontFamily = said.fontFamily, fontSize = said.fontSize), from, from + heard.length)
                }
            },
            // The taller of the two line heights, so that Urdu's letters are not cut in an English line.
            style = if (said != null && said.lineHeight.value > label.lineHeight.value) label.copy(lineHeight = said.lineHeight) else label,
            color = EchoV2.colors.warning
        )
    }
}

/** A line under [range] of the laid-out text, on every line it spans (right to left too). */
private fun DrawScope.underline(layout: TextLayoutResult, range: IntRange, colour: Color, thick: Float) {
    if (range.isEmpty() || range.last >= layout.layoutInput.text.length) return
    val first = layout.getLineForOffset(range.first)
    val last = layout.getLineForOffset(range.last)
    for (l in first..last) {
        val start = if (l == first) layout.getHorizontalPosition(range.first, true) else layout.getLineLeft(l)
        val end = if (l == last) layout.getHorizontalPosition(range.last + 1, true) else layout.getLineRight(l)
        val y = layout.getLineBottom(l) - thick / 2
        drawLine(
            colour,
            Offset(min(start, end), y),
            Offset(max(start, end), y),
            strokeWidth = thick,
            cap = StrokeCap.Round
        )
    }
}

/**
 * Long-press a line, its time or its speaker (UX-23): as the desktop's, Play from here (when the recording can play),
 * Copy paragraph (the speaker's whole turn) and Rename speaker…; then Copy line and Share.
 */
@Composable
fun LineActionsSheet(
    line: LineUi,
    canPlay: Boolean,
    onCopy: (String) -> Unit,
    onPlay: (Long) -> Unit,
    onDismiss: () -> Unit,
    onCopyTurn: (() -> Unit)? = null,
    onRenameSpeaker: (() -> Unit)? = null,
    /** Edit line (the computer's Edit text): only for a finished transcript in the person's own Library. */
    onEdit: (() -> Unit)? = null
) {
    val context = androidx.compose.ui.platform.LocalContext.current
    val words = "${line.speaker}: ${line.words ?: line.segment.text}${ViewChecks.plain(line.checks)}"
    EchoBottomSheet(onDismiss = onDismiss, title = stringResource(R.string.v2_rec_line_actions)) {
        Column(Modifier.fillMaxWidth()) {
            if (canPlay) {
                MenuRow(PhoneAction.PlayFromHere, {
                    onDismiss()
                    onPlay(line.segment.startMs)
                })
            }
            onCopyTurn?.let { copy ->
                MenuRow(RecordingIcons.Copy, stringResource(R.string.v2_line_copy_turn), {
                    onDismiss()
                    copy()
                })
            }
            onRenameSpeaker?.let { rename ->
                MenuRow(PhoneAction.RenameSpeaker, {
                    onDismiss()
                    rename()
                })
            }
            onEdit?.let { edit ->
                MenuRow(EchoIcons.Rename, stringResource(R.string.v2_line_edit), {
                    onDismiss()
                    edit()
                })
            }
            MenuRow(RecordingIcons.Copy, stringResource(R.string.v2_rec_copy_line), {
                onDismiss()
                onCopy(words)
            })
            MenuRow(PhoneAction.ShareText, {
                onDismiss()
                val send = Intent(Intent.ACTION_SEND).setType("text/plain").putExtra(Intent.EXTRA_TEXT, words)
                context.startActivity(Intent.createChooser(send, null).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK))
            })
        }
    }
}

/** "Live captions (final pending)" over the lines; a finished transcript needs no label (RTX-01 removed "Final transcript"). */
@Composable
fun TranscriptKind(final: Boolean) {
    if (final) return
    Text(stringResource(R.string.v2_rec_live), style = EchoV2.type.meta, color = EchoV2.colors.textSecondary)
}
