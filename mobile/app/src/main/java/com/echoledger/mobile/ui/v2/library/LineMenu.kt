package com.echoledger.mobile.ui.v2.library

import androidx.annotation.StringRes
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import com.echoledger.mobile.R
import com.echoledger.mobile.core.UnsavedLine
import com.echoledger.mobile.core.UnsavedLines
import com.echoledger.mobile.core.ViewChecks
import com.echoledger.mobile.data.LearnOfferDto
import com.echoledger.mobile.data.SegmentDto
import com.echoledger.mobile.data.ViewCheckDto
import com.echoledger.mobile.ui.LocalPeopleNames
import com.echoledger.mobile.ui.v2.components.EchoBanner
import com.echoledger.mobile.ui.v2.components.EchoBannerKind
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoSkeletonBlock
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

/**
 * Speakers (the computer's dialog): every speaker of the recording named at once, a blank field for the label itself,
 * and, for a recording in a project, its names kept for the project's next recordings. Until the [names] given before are
 * known (null) there is nothing to fill in or to save; when they are [unread], the sheet says so and offers Try again. It
 * stays, with the names as typed, while they are [saving] and when the save [failed]; the caller closes it once they are
 * saved.
 */
@Composable
fun SpeakersSheet(
    labels: List<String>,
    names: Map<String, String>?,
    unread: Boolean,
    inProject: Boolean,
    saving: Boolean,
    failed: Boolean,
    onReadAgain: () -> Unit,
    /** [names]: only what is to be saved ([namesToSend]); empty when nothing is. */
    onSave: (names: Map<String, String>, rememberForProject: Boolean) -> Unit,
    onDismiss: () -> Unit
) {
    // The names the fields were filled with: one changed on another device since then was not changed here.
    val filled = remember(labels, names != null) { labels.associateWith { names?.get(it).orEmpty() } }
    var draft by remember(filled) { mutableStateOf(filled) }
    var keep by remember { mutableStateOf(false) }
    EchoBottomSheet(onDismiss = onDismiss, title = stringResource(R.string.v2_rec_speakers)) {
        Column(
            Modifier.fillMaxWidth().padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8),
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
        ) {
            Text(stringResource(R.string.v2_rec_speakers_help), style = EchoV2.type.meta, color = EchoV2.colors.textSecondary)
            if (names == null) {
                NamesNotHere(labels.size, unread, onReadAgain)
            } else {
                labels.forEach { label ->
                    EchoTextField(
                        draft[label].orEmpty(),
                        { draft = draft + (label to it.take(SPEAKER_NAME_MAX)) },
                        label,
                        placeholder = label,
                        enabled = !saving
                    )
                }
                if (inProject) EchoSwitch(keep, { keep = it }, stringResource(R.string.v2_rec_speakers_remember), enabled = !saving)
                if (failed) EchoBanner(stringResource(R.string.v2_rec_speakers_failed), EchoBannerKind.Error)
                EchoButton(
                    stringResource(R.string.v2_rec_save),
                    { onSave(namesToSend(filled, draft, names, keep), keep) },
                    Modifier.fillMaxWidth(),
                    loading = saving
                )
            }
        }
    }
}

/**
 * What Save sends of the names as [typed]: only the speakers whose name the person changed from what the field was
 * [filled] with, "" for one they took away, so a name nobody touched here is never written over. To [keep] names for the
 * project when none changed: the ones there are by [now].
 */
internal fun namesToSend(
    filled: Map<String, String>,
    typed: Map<String, String>,
    now: Map<String, String>,
    keep: Boolean
): Map<String, String> {
    val changed = typed.mapValues { (_, name) -> name.trim() }.filter { (label, name) -> name != filled[label].orEmpty().trim() }
    if (changed.isNotEmpty() || !keep) return changed
    return typed.keys.associateWith { now[it].orEmpty().trim() }.filterValues { it.isNotEmpty() }
}

/** In the place of the speakers' fields until their names are known: placeholders, or that they could not be read. */
@Composable
private fun NamesNotHere(speakers: Int, unread: Boolean, onReadAgain: () -> Unit) {
    if (unread) {
        EchoBanner(
            stringResource(R.string.v2_rec_speakers_unread),
            EchoBannerKind.Error,
            actionLabel = stringResource(R.string.v2_try_again),
            onAction = onReadAgain
        )
        return
    }
    val loading = EchoV2.strings.loading
    Column(
        Modifier.fillMaxWidth().clearAndSetSemantics { contentDescription = loading },
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
    ) {
        repeat(speakers.coerceAtLeast(1)) { EchoSkeletonBlock(height = EchoTokens.Layout.rowComfortable) }
    }
}

/**
 * What is said of typed words the server does not have, in their sheet and on the button under their line: never sent, not saved,
 * or nobody could say.
 */
@StringRes
internal fun unsavedWords(line: UnsavedLine): Int = when {
    line.draft -> R.string.v2_line_not_saved_yet
    line.unsure -> R.string.v2_line_unsure
    else -> R.string.v2_vm_ws_the_line_could_not_be_saved
}

/**
 * Edit line: the line's own words (never a Show as view's), saved when they changed. The sheet stays, with the words as
 * typed, while they are [saving]; the caller closes it once they are saved. What is typed goes to [onType] letter by letter, so
 * closing the sheet loses nothing; only [onDiscard] gives it up (null: nothing was typed, or it is on its way). [typed]: the
 * words that waited. [failed]: why the last try saved nothing. [newer]: [text] is what another device wrote there meanwhile; it
 * stands above the typed words, which go only when the person tries again.
 */
@Composable
fun EditLineSheet(
    text: String,
    saving: Boolean,
    failed: String?,
    onSave: (String) -> Unit,
    onDismiss: () -> Unit,
    newer: Boolean = false,
    typed: String? = null,
    onType: (String) -> Unit = {},
    onDiscard: (() -> Unit)? = null
) {
    var words by remember { mutableStateOf(typed ?: text) }
    val changed = !UnsavedLines.same(words, text)
    // A transcript's line can be longer than an edit may be: it is said, and nothing of it is cut off.
    val tooLong = changed && words.trim().let { it.codePointCount(0, it.length) } > LINE_MAX
    // A save that failed may have gone through all the same: after one, the words that stood there before are saved too.
    val toSave = !UnsavedLines.same(words, "") && !tooLong && (failed != null || changed)
    EchoBottomSheet(onDismiss = onDismiss, title = stringResource(R.string.v2_line_edit)) {
        Column(
            Modifier.fillMaxWidth().verticalScroll(rememberScrollState())
                .padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8),
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
        ) {
            if (newer) {
                Text(text, style = EchoV2.type.content(text, EchoV2.type.body), color = EchoV2.colors.textPrimary)
                EchoBanner(stringResource(R.string.v2_line_newer), EchoBannerKind.Warning)
            }
            // Above the words as well: they fill several screens by then, and what stands under them is out of sight.
            if (tooLong) EchoBanner(stringResource(R.string.v2_acct_err_too_long, LINE_MAX), EchoBannerKind.Error)
            EchoTextField(
                words,
                {
                    words = it
                    onType(it)
                },
                stringResource(R.string.v2_line_edit),
                error = if (tooLong) stringResource(R.string.v2_acct_err_too_long, LINE_MAX) else failed,
                enabled = !saving,
                singleLine = false
            )
            EchoButton(
                stringResource(if (newer) R.string.v2_try_again else R.string.v2_rec_save),
                { onSave(words.trim()) },
                Modifier.fillMaxWidth(),
                enabled = toSave,
                loading = saving,
                loadingText = stringResource(R.string.v2_acct_picture_saving)
            )
            // Always there, so that the sheet keeps its height with the first letter typed and while it saves.
            EchoButton(
                stringResource(R.string.v2_vn_discard),
                { onDiscard?.invoke() },
                Modifier.fillMaxWidth(),
                kind = EchoButtonKind.Quiet,
                enabled = onDiscard != null
            )
        }
    }
}

/**
 * After an edit in a project's recording: "Always write la ravel as Laravel for Acme?", one offer at a time. With md_people
 * "Remember this for Khalid?", and it says what a Yes does.
 */
@Composable
fun LearnOfferSheet(offer: LearnOfferDto, onAnswer: (Boolean) -> Unit) {
    val people = LocalPeopleNames.current
    val title = if (people) R.string.md_remember_title else R.string.v2_line_learn_title
    EchoBottomSheet(onDismiss = { onAnswer(false) }, title = stringResource(title)) {
        Column(
            Modifier.fillMaxWidth().padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8),
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
        ) {
            if (people) {
                val ask = askToRemember(LocalContext.current.resources, offer)
                Text(ask, style = EchoV2.type.body, color = EchoV2.colors.textPrimary)
            } else {
                val ask = stringResource(R.string.v2_line_learn_ask, offer.from, offer.to, offer.clientName.orEmpty())
                Text(ask, style = EchoV2.type.body, color = EchoV2.colors.textPrimary)
            }
            EchoButton(stringResource(R.string.v2_line_learn_yes), { onAnswer(true) }, Modifier.fillMaxWidth())
            EchoButton(stringResource(R.string.v2_line_learn_no), { onAnswer(false) }, Modifier.fillMaxWidth(), kind = EchoButtonKind.Quiet)
        }
    }
}

/**
 * After an edit: the new words worth adding to the vocabulary (the project's, else the account's), each one tap. With
 * md_people "Remember for Khalid:".
 */
@Composable
fun VocabularySheet(terms: List<String>, project: String?, onAdd: (String) -> Unit, onDismiss: () -> Unit) {
    val people = LocalPeopleNames.current
    val res = LocalContext.current.resources
    val title = if (people) R.string.md_remember_next_title else R.string.v2_vocab_title
    EchoBottomSheet(onDismiss = onDismiss, title = stringResource(title)) {
        Column(
            Modifier.fillMaxWidth().padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8),
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
        ) {
            val line = if (people) {
                newWordsLine(res, project)
            } else {
                project?.let { stringResource(R.string.v2_vocab_line_project, it) } ?: stringResource(R.string.v2_vocab_line)
            }
            Text(line, style = EchoV2.type.body, color = EchoV2.colors.textPrimary)
            terms.forEach { term ->
                val add = if (people) newWordButton(res, term, project) else stringResource(R.string.v2_vocab_add, term)
                EchoButton(
                    term,
                    { onAdd(term) },
                    Modifier.fillMaxWidth().semantics { contentDescription = add },
                    kind = EchoButtonKind.Secondary,
                    icon = EchoIcons.Add
                )
            }
            EchoButton(stringResource(R.string.v2_vocab_not_now), onDismiss, Modifier.fillMaxWidth(), kind = EchoButtonKind.Quiet)
        }
    }
}

private const val LINE_MAX = 5_000

private const val SPEAKER_NAME_MAX = 60
