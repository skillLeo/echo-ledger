package com.echoledger.mobile.ui.v2.assistant

import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.material3.Icon
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableLongStateOf
import androidx.compose.runtime.mutableStateMapOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.error
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.unit.LayoutDirection
import com.echoledger.mobile.R
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoCard
import com.echoledger.mobile.ui.v2.components.EchoIconButton
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoSkeletonBlock
import com.echoledger.mobile.ui.v2.components.EchoStatus
import com.echoledger.mobile.ui.v2.components.EchoStatusKind
import com.echoledger.mobile.ui.v2.components.EchoTextField
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch

/**
 * "Here's what I understood" (V23-24, the desktop's Understood, CA-B3): Get ready's result, to read and fix. While it
 * runs, its progress line; then a summary in the screen's language (the other one a tap away), up to 3 quick questions
 * answered by typing or speaking, what they asked for, what is done and left and the opening (a meeting), or the gaps,
 * the 60-second intro and the likely questions with their answers (an interview: Edit keeps them as "Your words",
 * Practice this), the stories and the questions to ask. "Something wrong? Tell me" fixes it on the spot; once the
 * prep's corrections are used the server says so and the page asks for Get ready again. Then Practice first or Start.
 */
@Composable
internal fun ColumnScope.Understood(
    page: PrepPage,
    session: PrepSession,
    host: PrepHost,
    onCall: Boolean,
    start: StartUi,
    now: () -> Long
) {
    val prep = page.prep ?: return
    val res = LocalContext.current.resources
    val state = PrepRules.readyState(prep)
    val build = prep.build
    val result = build?.result
    val c = EchoV2.colors
    if (state == ReadyState.Building || (state == ReadyState.None && result == null)) {
        var ran by remember { mutableLongStateOf(0L) }
        LaunchedEffect(page.buildAskedMs) {
            val since = page.buildAskedMs ?: now()
            while (true) {
                ran = now() - since
                delay(1_000)
            }
        }
        val line = PrepRules.progressLine(res, prep, page.kind, ran)
        EchoCard(Modifier.testTag(PROGRESS_TAG)) {
            Text(
                line,
                style = EchoV2.type.bodyStrong,
                color = c.textPrimary,
                modifier = Modifier.semantics {
                    liveRegion =
                        LiveRegionMode.Polite
                }
            )
            EchoSkeletonBlock()
            EchoSkeletonBlock(fraction = 0.7f)
            EchoSkeletonBlock()
        }
        page.errors[PrepSession.GO]?.let { Problem(it) }
        return
    }
    if (state == ReadyState.Failed || result == null) {
        val line = stringResource(
            when (build?.error) {
                "budget_exhausted" -> R.string.ca_err_budget_prep
                "turned_off" -> R.string.ca_err_paused
                else -> R.string.ca_err_prep_failed
            }
        )
        EchoCard(Modifier.testTag(FAILED_TAG)) {
            Text(
                line,
                style = EchoV2.type.body,
                color = c.textPrimary,
                modifier = Modifier.semantics {
                    liveRegion = LiveRegionMode.Polite
                }
            )
            Row(horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
                EchoButton(stringResource(R.string.ca_try_again), session::prepare, loading = page.busy == PrepSession.GO)
                EchoButton(stringResource(R.string.ca_edit_prep), { session.show(PrepView.Boxes) }, kind = EchoButtonKind.Quiet)
            }
        }
        page.errors[PrepSession.GO]?.let { Problem(it) }
        return
    }
    val interview = page.kind.interview
    Row(
        Modifier.fillMaxWidth().testTag(UNDERSTOOD_TAG),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
    ) {
        Text(
            stringResource(R.string.ca_understood),
            style = EchoV2.type.titleS,
            color = c.textPrimary,
            modifier = Modifier.weight(1f).semantics { heading() }
        )
        if (state == ReadyState.Stale) {
            EchoStatus(stringResource(R.string.ca_changed), EchoStatusKind.Warning)
        } else {
            EchoStatus(stringResource(R.string.ca_ready), EchoStatusKind.Success)
        }
    }
    // While a quick answer records or is read, the page stays (Edit prep and Get ready again wait): its words would be lost.
    val held = page.held
    Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
        Tier.of(build.tier)?.let { Text(stringResource(it.nameRes), style = EchoV2.type.caption, color = c.textSecondary) }
        EchoButton(
            stringResource(R.string.ca_edit_prep),
            { session.show(PrepView.Boxes) },
            Modifier.testTag(EDIT_PREP_TAG),
            kind = EchoButtonKind.Quiet,
            icon = EchoIcons.Rename,
            enabled = !held
        )
    }
    if (state == ReadyState.Stale) {
        EchoCard {
            Text(stringResource(R.string.ca_stale_line), style = EchoV2.type.body, color = c.textPrimary)
            EchoButton(
                stringResource(R.string.ca_get_ready_again),
                session::prepare,
                Modifier.testTag(GET_READY_AGAIN_TAG),
                kind = EchoButtonKind.Secondary,
                enabled = !held,
                loading = page.busy == PrepSession.GO,
                loadingText = stringResource(R.string.ca_getting_ready)
            )
        }
    }
    if (build.notice ==
        "prep_light_to_save"
    ) {
        Text(stringResource(R.string.ca_light_notice), style = EchoV2.type.caption, color = c.textSecondary)
    }

    EchoCard {
        val urdu = LocalLayoutDirection.current == LayoutDirection.Rtl
        val (shown, other) = PrepRules.summaries(result, urdu)
        var otherShown by rememberSaveable { mutableStateOf(false) }
        if (shown.isNotEmpty()) Words(if (otherShown && other != null) other else shown, EchoV2.type.body)
        if (other != null) {
            val label = when {
                otherShown -> if (urdu) R.string.ca_show_mine else R.string.ca_show_english
                urdu -> R.string.ca_show_english
                else -> R.string.ca_show_mine
            }
            EchoButton(stringResource(label), { otherShown = !otherShown }, kind = EchoButtonKind.Quiet)
        }
        if (!interview) {
            Part(stringResource(R.string.ca_they_asked), result.asked)
            Part(stringResource(R.string.ca_done), result.done)
            Part(
                stringResource(R.string.ca_not_done),
                result.notDone.map { n ->
                    (listOf(n.item) + n.details).filter { it.isNotBlank() }.joinToString(" · ")
                }
            )
        } else {
            Part(stringResource(R.string.ca_be_ready), result.gaps)
        }
        TellMe(page, session)
    }
    val quick = result.missingInfo.filter { it.question.isNotBlank() }.take(3)
    if (quick.isNotEmpty()) QuickQuestions(quick, page, session, host)
    if (!interview && result.opening.isNotBlank()) Opening(result.opening.trim(), page, session)
    if (interview && result.intro.isNotBlank()) {
        EchoCard {
            Heading(stringResource(R.string.ca_intro))
            Text(result.intro.trim(), style = EchoV2.type.content(result.intro.trim(), EchoV2.type.body), color = c.textPrimary)
        }
    }
    val questions = result.questions.filter { it.q.isNotBlank() }
    if (questions.isNotEmpty()) {
        var all by rememberSaveable { mutableStateOf(false) }
        EchoCard(Modifier.testTag(QUESTIONS_TAG)) {
            Heading(
                if (interview) {
                    stringResource(
                        R.string.ca_likely,
                        questions.size
                    )
                } else {
                    stringResource(R.string.ca_they_may_ask, questions.size)
                }
            )
            val shownQuestions = if (all) questions else questions.take(5)
            shownQuestions.forEach { q -> LikelyQuestion(result.questions.indexOf(q), questions.indexOf(q), q, page, session, host) }
            if (questions.size > shownQuestions.size) {
                EchoButton(stringResource(R.string.ca_show_all, questions.size), { all = true }, kind = EchoButtonKind.Quiet)
            }
        }
    }
    val stories = result.stories.filter { it.title.isNotBlank() }
    if (stories.isNotEmpty()) {
        EchoCard {
            Heading(stringResource(R.string.ca_stories))
            stories.forEach { s ->
                Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s2)) {
                    Text(s.title, style = EchoV2.type.content(s.title, EchoV2.type.bodyStrong), color = c.textPrimary)
                    if (s.body.isNotBlank()) Text(s.body, style = EchoV2.type.content(s.body, EchoV2.type.meta), color = c.textSecondary)
                }
            }
        }
    }
    if (result.askThem.isNotEmpty()) {
        EchoCard { Part(stringResource(R.string.ca_ask_them), result.askThem) }
    }
    page.errors[PrepSession.RESULT]?.let { Problem(it) }
    page.errors[PrepSession.GO]?.let { Problem(it) }
    start.problem?.let { Problem(it) }
    if (start.busy) Busy(host)
    Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
        EchoButton(
            stringResource(R.string.ca_practice_first),
            { host.practise() },
            Modifier.weight(1f).testTag(PRACTICE_FIRST_TAG),
            kind = EchoButtonKind.Secondary,
            icon = AssistantIcons.Practice
        )
        StartButton(page, host, onCall, start, Modifier.weight(1f), primary = true)
    }
    if (page.armed) Armed()
}

@Composable
private fun Heading(text: String) {
    Text(text, style = EchoV2.type.captionStrong, color = EchoV2.colors.textSecondary, modifier = Modifier.semantics { heading() })
}

/** A part of the result as a list; not shown when empty. */
@Composable
private fun Part(title: String, lines: List<String>) {
    val shown = lines.map { it.trim() }.filter { it.isNotEmpty() }
    if (shown.isEmpty()) return
    Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)) {
        Heading(title)
        shown.forEach { line ->
            Row(horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
                Box(
                    Modifier.padding(
                        top = EchoTokens.Space.s8
                    ).size(EchoTokens.Space.s4).background(EchoV2.colors.textSecondary, CircleShape)
                )
                Text(line, style = EchoV2.type.content(line, EchoV2.type.body), color = EchoV2.colors.textPrimary)
            }
        }
    }
}

/** "Something wrong? Tell me"; once the corrections are used: Press Get ready again. */
@Composable
private fun TellMe(page: PrepPage, session: PrepSession) {
    val scope = rememberCoroutineScope()
    var text by rememberSaveable { mutableStateOf("") }
    val used = page.prep?.build?.correctionsLeft == 0L
    val sending = page.busy == PrepSession.RESULT
    if (used) {
        Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8), modifier = Modifier.testTag(TELL_TAG)) {
            Text(stringResource(R.string.ca_tell_me), style = EchoV2.type.label, color = EchoV2.colors.textSecondary)
            Text(stringResource(R.string.ca_err_corrections_used), style = EchoV2.type.body, color = EchoV2.colors.textPrimary)
            EchoButton(
                stringResource(R.string.ca_get_ready_again),
                session::prepare,
                Modifier.testTag(GET_READY_AGAIN_TAG),
                kind = EchoButtonKind.Secondary,
                enabled = !page.held,
                loading = page.busy == PrepSession.GO
            )
        }
        return
    }
    Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8), modifier = Modifier.testTag(TELL_TAG)) {
        EchoTextField(
            value = text,
            onValueChange = { text = it },
            label = stringResource(R.string.ca_tell_me),
            placeholder = stringResource(R.string.ca_tell_me_hint),
            singleLine = false,
            modifier = Modifier.fillMaxWidth()
        )
        EchoButton(
            stringResource(R.string.ca_send),
            { scope.launch { if (session.correct(text)) text = "" } },
            kind = EchoButtonKind.Secondary,
            enabled = text.isNotBlank(),
            loading = sending && text.isNotBlank(),
            loadingText = stringResource(R.string.ca_updating)
        )
    }
}

/**
 * Up to 3 quick questions, answered by typing or speaking; Update my prep sends them as one fix. Each question says
 * its own line under it (why its spoken answer was refused, or that speaking is off now), read with its field.
 */
@Composable
private fun QuickQuestions(quick: List<PrepResult.MissingInfo>, page: PrepPage, session: PrepSession, host: PrepHost) {
    val scope = rememberCoroutineScope()
    val answers = remember { mutableStateMapOf<String, String>() }
    // A spoken answer's words come into its field after anything typed there (nothing the person wrote is lost), once:
    // a page drawn again never adds them twice.
    LaunchedEffect(page.spoken?.n) {
        val spoken = page.spoken ?: return@LaunchedEffect
        val typed = answers[spoken.key].orEmpty().trimEnd()
        answers[spoken.key] = if (typed.isEmpty()) spoken.text else "$typed ${spoken.text}"
        session.spokenUsed()
    }
    val recording = page.recording?.quick
    // The microphone only from a server that reads spoken words and keeps nothing (`voice_words`).
    val voice = session.quickVoice()
    EchoCard(Modifier.testTag(QUICK_TAG)) {
        Heading(stringResource(R.string.ca_quick_title))
        Text(stringResource(R.string.ca_quick_line), style = EchoV2.type.meta, color = EchoV2.colors.textSecondary)
        quick.forEach { q ->
            val key = q.key.ifBlank { q.question }
            val line = page.quickLines[key]
            Row(verticalAlignment = Alignment.Bottom, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)) {
                EchoTextField(
                    value = answers[key].orEmpty(),
                    onValueChange = {
                        answers[key] = it
                        session.quickTyped(key)
                    },
                    // The server's question keeps its own direction inside the label (its question mark at its end).
                    label = isolated(q.question),
                    singleLine = false,
                    invalid = line?.error == true,
                    // Its line is read with the field: a refusal as the field's error, the note as its state.
                    modifier = Modifier.weight(1f).testTag("$QUICK_FIELD_TAG-$key").semantics {
                        when {
                            line == null -> Unit
                            line.error -> error(line.text)
                            else -> stateDescription = line.text
                        }
                    }
                )
                when {
                    // Recording: Cancel and Done under the field instead.
                    recording == key -> Unit

                    voice || page.hearing == key -> EchoIconButton(
                        EchoIcons.Mic,
                        stringResource(R.string.ca_quick_speak, q.question),
                        { host.speak(key) },
                        Modifier.testTag("$QUICK_MIC_TAG-$key"),
                        enabled = !page.held
                    )
                }
            }
            if (recording == key) {
                // As the desktop's: Cancel drops the recording (nothing is sent), Done sends it for its words.
                Row(
                    Modifier.fillMaxWidth(),
                    horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8, Alignment.End),
                    verticalAlignment = Alignment.CenterVertically
                ) {
                    EchoButton(
                        stringResource(R.string.ca_cancel),
                        session::cancelVoice,
                        Modifier.testTag("$QUICK_CANCEL_TAG-$key"),
                        kind = EchoButtonKind.Quiet
                    )
                    EchoButton(
                        stringResource(R.string.ca_done),
                        session::sendVoice,
                        Modifier.testTag("$QUICK_DONE_TAG-$key"),
                        kind = EchoButtonKind.Secondary
                    )
                }
            }
            if (page.hearing == key) {
                Text(
                    stringResource(R.string.ca_quick_reading),
                    style = EchoV2.type.caption,
                    color = EchoV2.colors.textSecondary,
                    modifier = Modifier.semantics { liveRegion = LiveRegionMode.Polite }
                )
            }
            line?.let { QuickLineUnder(key, it) }
        }
        val given = quick.mapNotNull { q -> answers[q.key.ifBlank { q.question }]?.takeIf { it.isNotBlank() }?.let { q.question to it } }
        EchoButton(
            stringResource(R.string.ca_update_prep),
            { scope.launch { if (session.answerQuick(given)) answers.clear() } },
            kind = EchoButtonKind.Secondary,
            enabled = given.isNotEmpty(),
            loading = page.busy == PrepSession.RESULT && given.isNotEmpty(),
            loadingText = stringResource(R.string.ca_updating)
        )
    }
}

/**
 * A quick question's own line, under its field and the microphone beside it, never at the foot of the page: a refusal
 * as the fields' errors look (said at once), the note that speaking is off as a caption (said politely).
 */
@Composable
private fun QuickLineUnder(key: String, line: QuickLine) {
    val c = EchoV2.colors
    Row(
        Modifier.fillMaxWidth().testTag("$QUICK_LINE_TAG-$key").semantics(mergeDescendants = true) {
            liveRegion = if (line.error) LiveRegionMode.Assertive else LiveRegionMode.Polite
        },
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)
    ) {
        if (line.error) Icon(EchoIcons.Error, null, Modifier.size(EchoTokens.Icon.md), tint = c.danger)
        Text(
            line.text,
            style = EchoV2.type.content(line.text, EchoV2.type.meta),
            color = if (line.error) c.danger else c.textSecondary
        )
    }
}

/** A meeting's opening: Edit (kept word for word) and Shorter. */
@Composable
private fun Opening(text: String, page: PrepPage, session: PrepSession) {
    val scope = rememberCoroutineScope()
    var editing by rememberSaveable { mutableStateOf(false) }
    var draft by rememberSaveable(text) { mutableStateOf(text) }
    EchoCard(Modifier.testTag(OPENING_TAG)) {
        Heading(stringResource(R.string.ca_opening))
        Text(stringResource(R.string.ca_opening_line), style = EchoV2.type.meta, color = EchoV2.colors.textSecondary)
        if (editing) {
            EchoTextField(value = draft, onValueChange = {
                draft = it
            }, label = stringResource(R.string.ca_opening), singleLine = false, modifier = Modifier.fillMaxWidth())
            Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8, Alignment.End)) {
                EchoButton(stringResource(R.string.ca_cancel), { editing = false }, kind = EchoButtonKind.Quiet)
                EchoButton(
                    stringResource(R.string.ca_save),
                    { scope.launch { if (session.correct("$USE_OPENING\n${draft.trim()}")) editing = false } },
                    enabled = draft.isNotBlank(),
                    loading = page.busy == PrepSession.RESULT
                )
            }
        } else {
            Text(text, style = EchoV2.type.content(text, EchoV2.type.body), color = EchoV2.colors.textPrimary)
            Row(horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
                EchoButton(stringResource(R.string.ca_edit), {
                    draft = text
                    editing = true
                }, kind = EchoButtonKind.Quiet, icon = EchoIcons.Rename)
                EchoButton(
                    stringResource(R.string.ca_shorter),
                    { scope.launch { session.correct(MAKE_SHORTER) } },
                    kind = EchoButtonKind.Quiet,
                    loading = page.busy == PrepSession.RESULT
                )
            }
        }
    }
}

/**
 * A likely question: tap to open its answer (the first is open); Edit keeps it as "Your words"; Practice this starts
 * the practice with it ([asked]: its place among the questions with words).
 */
@OptIn(ExperimentalLayoutApi::class)
@Composable
private fun LikelyQuestion(n: Int, asked: Int, q: PrepResult.PreparedQuestion, page: PrepPage, session: PrepSession, host: PrepHost) {
    val c = EchoV2.colors
    val scope = rememberCoroutineScope()
    var open by rememberSaveable("q-$n") { mutableStateOf(n == 0) }
    var editing by rememberSaveable("e-$n") { mutableStateOf(false) }
    var draft by rememberSaveable("d-$n") { mutableStateOf(q.answer) }
    val opened = stringResource(R.string.ca_your_answer)
    Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
        Row(
            Modifier
                .fillMaxWidth()
                .clickable(role = Role.Button) { open = !open }
                .semantics { stateDescription = if (open) opened else "" }
                .padding(vertical = EchoTokens.Space.s4),
            verticalAlignment = Alignment.Top,
            horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
        ) {
            Icon(if (open) EchoIcons.Collapse else EchoIcons.Expand, null, Modifier.size(EchoTokens.Icon.md), tint = c.textSecondary)
            Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)) {
                Text(q.q, style = EchoV2.type.content(q.q, EchoV2.type.bodyStrong), color = c.textPrimary)
                FlowRow(horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)) {
                    if (q.own) EchoStatus(stringResource(R.string.ca_your_words), EchoStatusKind.Accent)
                    if (q.type == "out_of_scope") EchoStatus(stringResource(R.string.ca_outside_role), EchoStatusKind.Neutral)
                }
            }
        }
        if (!open) return@Column
        if (editing) {
            EchoTextField(value = draft, onValueChange = {
                draft = it
            }, label = stringResource(R.string.ca_your_answer), singleLine = false, modifier = Modifier.fillMaxWidth())
            Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8, Alignment.End)) {
                EchoButton(stringResource(R.string.ca_cancel), { editing = false }, kind = EchoButtonKind.Quiet)
                EchoButton(
                    stringResource(R.string.ca_save),
                    { scope.launch { if (session.ownAnswer(n, draft)) editing = false } },
                    enabled = draft.isNotBlank(),
                    loading = page.busy == PrepSession.RESULT
                )
            }
        } else {
            if (q.answer.isNotBlank()) {
                Words(
                    Practice.plain(q.answer),
                    EchoV2.type.body,
                    modifier = Modifier.padding(start = EchoTokens.Space.s24)
                )
            }
            Row(Modifier.padding(start = EchoTokens.Space.s16), horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
                EchoButton(stringResource(R.string.ca_edit), {
                    draft = q.answer
                    editing = true
                }, kind = EchoButtonKind.Quiet, icon = EchoIcons.Rename)
                EchoButton(
                    stringResource(R.string.ca_practice_this),
                    { host.practise(asked) },
                    Modifier.testTag("$PRACTICE_THIS_TAG-$asked"),
                    kind = EchoButtonKind.Quiet,
                    icon = AssistantIcons.Practice
                )
            }
        }
    }
}

/** The fixes the opening's buttons send ("Something wrong? Tell me" in the model's language, as the desktop sends them). */
private const val USE_OPENING = "Use this opening, word for word:"
private const val MAKE_SHORTER = "Make the opening shorter."

const val PROGRESS_TAG = "assistant-progress"
const val FAILED_TAG = "assistant-failed"
const val UNDERSTOOD_TAG = "assistant-understood"
const val QUESTIONS_TAG = "assistant-questions"
const val TELL_TAG = "assistant-tell"
const val QUICK_TAG = "assistant-quick"
const val QUICK_MIC_TAG = "assistant-quick-mic"
const val QUICK_DONE_TAG = "assistant-quick-done"
const val QUICK_CANCEL_TAG = "assistant-quick-cancel"
const val QUICK_FIELD_TAG = "assistant-quick-field"
const val QUICK_LINE_TAG = "assistant-quick-line"
const val EDIT_PREP_TAG = "assistant-edit-prep"
const val GET_READY_AGAIN_TAG = "assistant-get-ready-again"
const val OPENING_TAG = "assistant-opening"
const val PRACTICE_FIRST_TAG = "assistant-practice-first"
const val PRACTICE_THIS_TAG = "assistant-practice-this"
