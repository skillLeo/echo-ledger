package com.echoledger.mobile.ui.v2.assistant

import androidx.activity.compose.BackHandler
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableLongStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.pluralStringResource
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.testTag
import com.echoledger.mobile.R
import com.echoledger.mobile.assist.PracticeMic
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoCard
import com.echoledger.mobile.ui.v2.components.EchoSegmented
import com.echoledger.mobile.ui.v2.components.EchoStatus
import com.echoledger.mobile.ui.v2.components.EchoStatusKind
import com.echoledger.mobile.ui.v2.components.EchoTopBar
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import kotlinx.coroutines.delay

/** What the practice page's buttons do. */
interface PracticeActions {
    fun next()
    fun done()
    fun retry()
    fun urduFirst()
    fun inEnglish()
    fun hintMore()

    /** Explain in Urdu (or Roman Urdu, or Arabic): the line that explains the question. */
    fun explain()
    fun repeat()
    fun setSlower(on: Boolean)
    fun end()

    /** Practice again: a new practice on the same prep; [questions]: these only (Practice these again). */
    fun again(questions: List<com.echoledger.mobile.assist.PracticeQuestion>? = null)

    /** Start the call: back to the prep, ready for its call. */
    fun startCall()
    fun close()
}

/**
 * A practice on the phone (V23-24, the desktop's V23-08 and V23-23): no call is recorded. The phone reads each question
 * aloud (Normal or Slower), then listens; "I'm done", or 4 s of quiet after speaking, asks for gentle feedback (what was
 * good, one thing to try, the pace, the fillers when there were many, one English fix), never a score. The hint comes in
 * steps (key words, the first sentence, the whole answer); the whole answer and the prepared answer wait until the
 * person answered out loud. "Say it in Urdu first" gives the answer back in simple English. The bottom bar's two
 * buttons keep their places whatever the question's length: I'm done (Try again after feedback), and Next question.
 */
@Composable
fun PracticeScreen(
    ui: PracticeUi,
    actions: PracticeActions,
    modifier: Modifier = Modifier,
    /** The relay is ready (Getting your first question…); else Connecting…. */
    connected: Boolean = true,
    slower: Boolean = false,
    /** A client or boss meeting's opening, rehearsed first. */
    opening: String? = null,
    /** Start the call is offered at the end (a prep to start). */
    canStartCall: Boolean = false,
    /** The practice's language help, for Explain in Urdu's name (`urdu`, `roman_urdu`, `arabic`). */
    languageHelp: String = "urdu",
    /** The end's questions to practise again, as asked again. */
    againQuestions: () -> List<com.echoledger.mobile.assist.PracticeQuestion> = { emptyList() },
    now: () -> Long = android.os.SystemClock::elapsedRealtime
) {
    val c = EchoV2.colors
    BackHandler { if (ui.phase == PracticePhase.Done) actions.close() else actions.end() }
    Column(modifier.fillMaxSize().background(c.bgCanvas).testTag(PRACTICE_TAG)) {
        EchoTopBar(
            stringResource(R.string.ca_kind_practice),
            onBack = { if (ui.phase == PracticePhase.Done) actions.close() else actions.end() }
        ) {
            if (ui.phase != PracticePhase.Done) {
                EchoButton(
                    stringResource(R.string.ca_pr_end),
                    actions::end,
                    Modifier.padding(end = EchoTokens.Space.s8),
                    kind = EchoButtonKind.Quiet
                )
            }
        }
        Column(
            Modifier
                .weight(1f)
                .verticalScroll(rememberScrollState())
                .padding(horizontal = EchoTokens.Layout.pagePaddingMobile)
                .padding(bottom = EchoTokens.Space.s24),
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s16)
        ) {
            when (ui.phase) {
                PracticePhase.Starting -> Starting(ui, connected)
                PracticePhase.Opening -> OpeningStep(opening.orEmpty())
                PracticePhase.Question, PracticePhase.Feedback -> Asked(ui, actions, slower, now, languageHelp)
                PracticePhase.Done -> Done(ui, actions, canStartCall, againQuestions)
            }
        }
        if (ui.phase != PracticePhase.Done) Bar(ui, actions)
    }
}

@Composable
private fun Starting(ui: PracticeUi, connected: Boolean) {
    Text(
        stringResource(if (connected) R.string.ca_pr_getting_first else R.string.ca_pr_connecting),
        style = EchoV2.type.body,
        color = EchoV2.colors.textSecondary,
        modifier = Modifier.padding(top = EchoTokens.Space.s16).semantics { liveRegion = LiveRegionMode.Polite }
    )
    Lines(ui)
}

@Composable
private fun OpeningStep(opening: String) {
    val c = EchoV2.colors
    Text(
        stringResource(R.string.ca_pr_opening_title),
        style = EchoV2.type.titleS,
        color = c.textPrimary,
        modifier = Modifier.semantics {
            heading()
        }
    )
    Text(stringResource(R.string.ca_pr_opening_line), style = EchoV2.type.body, color = c.textSecondary)
    EchoCard { Text(opening, style = EchoV2.type.content(opening, EchoV2.type.body), color = c.textPrimary) }
}

/** A question, what was heard, the hint, the Urdu step and the feedback. */
@Composable
private fun Asked(ui: PracticeUi, actions: PracticeActions, slower: Boolean, now: () -> Long, languageHelp: String) {
    val c = EchoV2.colors
    val q = ui.question ?: return
    Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
        Text(
            stringResource(R.string.ca_pr_your_turn, maxOf(q.index, 1), maxOf(q.total, q.index, 1)),
            style = EchoV2.type.label,
            color = c.textSecondary
        )
        if (q.followUp) EchoStatus(stringResource(R.string.ca_pr_follow_up), EchoStatusKind.Accent)
    }
    EchoCard(Modifier.testTag(QUESTION_TAG)) {
        // Said by a screen reader only when the phone has no voice: never over the phone reading it aloud.
        Text(
            q.text,
            style = EchoV2.type.content(q.text, EchoV2.type.titleS),
            color = c.textPrimary,
            modifier = Modifier.semantics { if (!ui.readAloud) liveRegion = LiveRegionMode.Polite }
        )
        FlowRow(horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
            EchoButton(
                stringResource(R.string.ca_pr_repeat),
                actions::repeat,
                kind = EchoButtonKind.Quiet,
                icon = AssistantIcons.Repeat,
                enabled = !ui.reading
            )
            EchoButton(
                stringResource(explainWords(languageHelp)),
                actions::explain,
                Modifier.testTag(EXPLAIN_TAG),
                kind = EchoButtonKind.Quiet,
                icon = com.echoledger.mobile.ui.v2.components.EchoIcons.Translate
            )
        }
        EchoSegmented(
            listOf(stringResource(R.string.ca_pr_normal), stringResource(R.string.ca_pr_slower)),
            if (slower) 1 else 0,
            { actions.setSlower(it == 1) },
            Modifier.fillMaxWidth(),
            label = stringResource(R.string.ca_pr_speed)
        )
    }
    if (ui.explain) Explanation(ui)
    if (ui.phase == PracticePhase.Question) Listening(ui, now)
    Heard(ui)
    Lines(ui)
    if (ui.phase == PracticePhase.Question) {
        UrduStep(ui, actions)
        Hint(ui, actions)
    }
    if (ui.waitingFeedback) {
        Text(
            stringResource(R.string.ca_pr_waiting),
            style = EchoV2.type.meta,
            color = c.textSecondary,
            modifier = Modifier.semantics {
                liveRegion =
                    LiveRegionMode.Polite
            }
        )
    }
    ui.feedback?.let { Feedback(it, ui) }
}

/** Reading the question… / Listening. Answer when you're ready. (with its time); the pause tip after 3 s. */
@Composable
private fun Listening(ui: PracticeUi, now: () -> Long) {
    val c = EchoV2.colors
    var seconds by remember { mutableLongStateOf(0L) }
    LaunchedEffect(ui.listeningSinceMs, ui.reading) {
        while (!ui.reading && ui.listeningSinceMs != null) {
            seconds = ((now() - ui.listeningSinceMs) / 1000).coerceAtLeast(0)
            delay(500)
        }
    }
    val line = when {
        ui.starting -> R.string.ca_starting
        ui.reading -> R.string.ca_pr_reading
        else -> R.string.ca_pr_listening
    }
    Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
        Box(Modifier.size(EchoTokens.Space.s8).background(if (ui.reading || ui.starting) c.textSecondary else c.success, CircleShape))
        // Said when it changes, but never while the phone reads the question aloud.
        Text(
            stringResource(line),
            style = EchoV2.type.body,
            color = c.textPrimary,
            modifier = Modifier.weight(1f).semantics { if (!ui.reading) liveRegion = LiveRegionMode.Polite }
        )
        // The ticking time is out of what a screen reader says, so the line is said once, never each second.
        if (!ui.reading && !ui.starting && ui.listeningSinceMs != null) {
            Text(
                PrepRules.clock(seconds),
                style = EchoV2.type.meta,
                color = c.textSecondary,
                modifier = Modifier.clearAndSetSemantics { testTag = PRACTICE_TIMER_TAG }
            )
        }
    }
    if (ui.pauseTip) {
        Text(
            stringResource(R.string.ca_pr_pause),
            style = EchoV2.type.meta,
            color = c.textSecondary,
            modifier = Modifier.testTag(PAUSE_TAG)
        )
    }
}

/** What was heard of the answer so far. */
@Composable
private fun Heard(ui: PracticeUi) {
    val words = listOf(ui.heard, ui.partial).filter { it.isNotBlank() }.joinToString(" ")
    if (words.isBlank()) return
    Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)) {
        Text(stringResource(R.string.ca_pr_heard), style = EchoV2.type.captionStrong, color = EchoV2.colors.textSecondary)
        Text(words, style = EchoV2.type.content(words, EchoV2.type.body), color = EchoV2.colors.textPrimary)
    }
}

/** The relay's refusal and trouble hearing the person, in practice's own words (never the call's). */
@Composable
private fun Lines(ui: PracticeUi) {
    ui.problem?.let { code ->
        val line = when (code) {
            "no_answer" -> R.string.ca_pr_no_answer
            "budget_exhausted" -> R.string.ca_pr_budget
            "turned_off" -> R.string.ca_pr_paused
            else -> R.string.ca_pr_failed
        }
        Problem(stringResource(line))
    }
    ui.trouble?.let { trouble ->
        val line = when (trouble) {
            PracticeMic.Trouble.Budget -> R.string.ca_pr_trouble_budget

            PracticeMic.Trouble.PracticeBudget -> R.string.ca_pr_trouble_practice_budget

            // The practice ended with it: nothing is said.
            PracticeMic.Trouble.Ended -> return

            PracticeMic.Trouble.NotSetUp -> R.string.ca_pr_trouble_setup

            PracticeMic.Trouble.Unavailable -> R.string.ca_pr_trouble_off

            PracticeMic.Trouble.NoMicrophone -> R.string.ca_pr_no_mic
        }
        Problem(stringResource(line), Modifier.testTag(TROUBLE_TAG))
    }
}

/** "Say it in Urdu first", then See it in English; its English, to say again. */
@Composable
private fun UrduStep(ui: PracticeUi, actions: PracticeActions) {
    val c = EchoV2.colors
    ui.english?.let { english ->
        EchoCard(Modifier.testTag(ENGLISH_TAG)) {
            Text(stringResource(R.string.ca_pr_in_english), style = EchoV2.type.captionStrong, color = c.textSecondary)
            Text(english, style = EchoV2.type.content(english, EchoV2.type.body), color = c.textPrimary)
            Text(stringResource(R.string.ca_pr_try_english), style = EchoV2.type.meta, color = c.textSecondary)
        }
        return
    }
    if (ui.urduFirst) {
        Text(stringResource(R.string.ca_pr_urdu_line), style = EchoV2.type.meta, color = c.textSecondary)
        if (ui.spoke) {
            EchoButton(
                stringResource(R.string.ca_pr_see_english),
                actions::inEnglish,
                kind = EchoButtonKind.Secondary,
                loading = ui.waitingFeedback
            )
        }
    } else if (!ui.spoke) {
        EchoButton(
            stringResource(R.string.ca_pr_urdu_first),
            actions::urduFirst,
            kind = EchoButtonKind.Quiet,
            icon = com.echoledger.mobile.ui.v2.components.EchoIcons.Translate
        )
    }
}

/** The hint's steps: key words, the first sentence, the whole answer (only once the person answered). */
@OptIn(ExperimentalLayoutApi::class)
@Composable
private fun Hint(ui: PracticeUi, actions: PracticeActions) {
    val c = EchoV2.colors
    val source = ui.hintSource
    if (ui.findingHint) {
        Text(
            stringResource(R.string.ca_pr_hint_finding),
            style = EchoV2.type.meta,
            color = c.textSecondary,
            modifier = Modifier.testTag(HINT_TAG).semantics { liveRegion = LiveRegionMode.Polite }
        )
    } else if (ui.hintStep >= 1 && source.isNotBlank()) {
        Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8), modifier = Modifier.testTag(HINT_TAG)) {
            Text(stringResource(R.string.ca_pr_hint_words), style = EchoV2.type.captionStrong, color = c.textSecondary)
            FlowRow(
                horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8),
                verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
            ) {
                Practice.keyWords(source).forEach { EchoStatus(it, EchoStatusKind.Accent) }
            }
            if (ui.hintStep >= 2) {
                Text(stringResource(R.string.ca_pr_hint_first), style = EchoV2.type.captionStrong, color = c.textSecondary)
                Words(Practice.firstSentence(source), EchoV2.type.body)
            }
            if (ui.hintStep >= 3) {
                Text(stringResource(R.string.ca_pr_hint_answer), style = EchoV2.type.captionStrong, color = c.textSecondary)
                Words(Practice.plainHint(source), EchoV2.type.body)
            }
            if (ui.hintStep >= 2 && ui.holds) Text(stringResource(R.string.ca_pr_hold), style = EchoV2.type.meta, color = c.textSecondary)
        }
    }
    if (ui.canHintMore) {
        EchoButton(
            stringResource(if (ui.hintStep == 0) R.string.ca_pr_hint else R.string.ca_pr_hint_more),
            actions::hintMore,
            kind = EchoButtonKind.Quiet,
            icon = AssistantIcons.Hint,
            modifier = Modifier.testTag(HINT_BUTTON_TAG)
        )
    }
}

/** Explain in Urdu's line (its own direction: Urdu and Arabic right to left, Roman Urdu left to right), or why not yet. */
@Composable
private fun Explanation(ui: PracticeUi) {
    val c = EchoV2.colors
    val line = ui.explanation
    when {
        line != null -> EchoCard(Modifier.testTag(EXPLANATION_TAG)) { Words(line.text, EchoV2.type.body) }

        ui.suggestionDone -> Text(
            stringResource(R.string.ca_pr_no_explanation),
            style = EchoV2.type.meta,
            color = c.textSecondary,
            modifier = Modifier.semantics { liveRegion = LiveRegionMode.Polite }
        )

        else -> Text(
            stringResource(R.string.ca_pr_explaining),
            style = EchoV2.type.meta,
            color = c.textSecondary,
            modifier = Modifier.semantics { liveRegion = LiveRegionMode.Polite }
        )
    }
}

/** Explain in Urdu's name by the practice's language help: Urdu unless it is Roman Urdu or Arabic. */
internal fun explainWords(languageHelp: String): Int = when (languageHelp) {
    "roman_urdu" -> R.string.ca_pr_explain_roman_urdu
    "arabic" -> R.string.ca_pr_explain_arabic
    else -> R.string.ca_pr_explain_urdu
}

/** Gentle feedback: Good, Try, the pace, the fillers when many, one English fix; a better answer a tap away. */
@Composable
private fun Feedback(f: com.echoledger.mobile.assist.PracticeEvent.Feedback, ui: PracticeUi) {
    val c = EchoV2.colors
    var better by rememberSaveable(f.questionId, f.attempt) { mutableStateOf(false) }
    EchoCard(Modifier.testTag(FEEDBACK_TAG)) {
        f.good?.takeIf {
            it.isNotBlank()
        }?.let { Text(stringResource(R.string.ca_pr_good, it), style = EchoV2.type.body, color = c.textPrimary) }
        f.tip?.takeIf {
            it.isNotBlank()
        }?.let { Text(stringResource(R.string.ca_pr_tip, it), style = EchoV2.type.body, color = c.textPrimary) }
        val before = if (f.wpm != null && f.wpm > 0) ui.wpms.dropLast(1) else ui.wpms
        Practice.pace(f.wpm, before)?.let { pace ->
            val line = when (pace) {
                Pace.Calm -> R.string.ca_pr_pace_calm
                Pace.Fast -> R.string.ca_pr_pace_fast
                Pace.Slow -> R.string.ca_pr_pace_slow
            }
            Text(stringResource(line), style = EchoV2.type.meta, color = c.textSecondary)
        }
        if (Practice.manyFillers(f.fillers, f.words)) {
            val n = f.fillers ?: 0
            Text(pluralStringResource(R.plurals.ca_pr_fillers, n, n), style = EchoV2.type.meta, color = c.textSecondary)
        }
        f.englishFix?.takeIf { it.isNotBlank() }?.let { fix ->
            HorizontalDivider(color = c.borderDefault)
            Text(stringResource(R.string.ca_pr_english_fix), style = EchoV2.type.captionStrong, color = c.textSecondary)
            Text(fix, style = EchoV2.type.content(fix, EchoV2.type.body), color = c.textPrimary)
        }
        f.betterAnswer?.takeIf { it.isNotBlank() }?.let { answer ->
            EchoButton(
                stringResource(if (better) R.string.ca_pr_better_hide else R.string.ca_pr_better),
                { better = !better },
                kind = EchoButtonKind.Quiet
            )
            if (better) {
                Text(stringResource(R.string.ca_pr_better_title), style = EchoV2.type.captionStrong, color = c.textSecondary)
                Words(Practice.plain(answer), EchoV2.type.body)
            }
        }
    }
    // The prepared answer only after the person's own answer (never while it is held).
    ui.prepared?.takeIf { it.isNotBlank() && !ui.holds }?.let { prepared ->
        EchoCard(Modifier.testTag(PREPARED_TAG)) {
            Text(stringResource(R.string.ca_pr_prepared_title), style = EchoV2.type.captionStrong, color = c.textSecondary)
            Words(Practice.plain(prepared), EchoV2.type.body)
        }
    }
}

/**
 * Practice done: the questions asked, what went well, two to practise again; Practice these again (else Practice
 * again), Start the call, Done.
 */
@Composable
private fun Done(
    ui: PracticeUi,
    actions: PracticeActions,
    canStartCall: Boolean,
    againQuestions: () -> List<com.echoledger.mobile.assist.PracticeQuestion>
) {
    val c = EchoV2.colors
    Column(Modifier.testTag(DONE_TAG), verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s16)) {
        Text(
            stringResource(R.string.ca_pr_done_title),
            style = EchoV2.type.titleM,
            color = c.textPrimary,
            modifier = Modifier.semantics {
                heading()
            }
        )
        when (ui.ended) {
            PracticeEnd.Recording -> Problem(stringResource(R.string.ca_pr_ended_recording))
            PracticeEnd.Lost -> Problem(stringResource(R.string.ca_pr_ended_lost))
            else -> Unit
        }
        Lines(ui)
        Text(stringResource(R.string.ca_pr_asked, ui.asked), style = EchoV2.type.body, color = c.textSecondary)
        if (ui.wentWell.isNotEmpty()) {
            EchoCard {
                Text(stringResource(R.string.ca_pr_went_well), style = EchoV2.type.captionStrong, color = c.textSecondary)
                ui.wentWell.take(3).forEach { Text(it, style = EchoV2.type.content(it, EchoV2.type.body), color = c.textPrimary) }
            }
        }
        val again = ui.again
        if (again.isNotEmpty()) {
            EchoCard {
                Text(stringResource(R.string.ca_pr_practise_these), style = EchoV2.type.captionStrong, color = c.textSecondary)
                again.forEach { Words(it.text, EchoV2.type.body) }
            }
            EchoButton(
                pluralStringResource(R.plurals.ca_pr_again_these, again.size, again.size),
                { actions.again(againQuestions()) },
                Modifier.fillMaxWidth().testTag(AGAIN_TAG),
                icon = AssistantIcons.Practice
            )
        } else {
            EchoButton(stringResource(R.string.ca_pr_again), {
                actions.again(null)
            }, Modifier.fillMaxWidth().testTag(AGAIN_TAG), icon = AssistantIcons.Practice)
        }
        if (canStartCall) {
            EchoButton(
                stringResource(R.string.ca_start_call),
                actions::startCall,
                Modifier.fillMaxWidth(),
                kind = EchoButtonKind.Secondary
            )
        }
        EchoButton(stringResource(R.string.ca_pr_close), actions::close, Modifier.fillMaxWidth(), kind = EchoButtonKind.Quiet)
    }
}

/**
 * The bottom bar: two equal places that never move. The start one is I'm done (Try again once there is feedback);
 * the end one is always Next question.
 */
@Composable
private fun Bar(ui: PracticeUi, actions: PracticeActions) {
    val c = EchoV2.colors
    Column(Modifier.fillMaxWidth().background(c.bgSurface)) {
        HorizontalDivider(color = c.borderDefault)
        Row(
            Modifier
                .fillMaxWidth()
                .padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s12)
                .testTag(BAR_TAG),
            horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
        ) {
            val feedback = ui.phase == PracticePhase.Feedback
            if (feedback) {
                EchoButton(
                    stringResource(R.string.ca_pr_try_again),
                    actions::retry,
                    Modifier.weight(1f).testTag(RETRY_TAG),
                    kind = EchoButtonKind.Secondary,
                    enabled = !ui.nextAsked
                )
            } else {
                EchoButton(
                    stringResource(R.string.ca_pr_done_answering),
                    actions::done,
                    Modifier.weight(1f).testTag(DONE_ANSWERING_TAG),
                    kind = EchoButtonKind.Secondary,
                    enabled = ui.phase == PracticePhase.Question && !ui.reading && !ui.starting && !ui.nextAsked,
                    loading = ui.waitingFeedback,
                    loadingText = stringResource(R.string.ca_pr_waiting)
                )
            }
            EchoButton(
                stringResource(R.string.ca_pr_next),
                actions::next,
                Modifier.weight(1f).testTag(NEXT_TAG),
                enabled = ui.phase != PracticePhase.Starting || ui.problem != null,
                loading = ui.nextAsked
            )
        }
    }
}

const val PRACTICE_TAG = "assistant-practice"
const val QUESTION_TAG = "practice-question"
const val PAUSE_TAG = "practice-pause"
const val TROUBLE_TAG = "practice-trouble"
const val ENGLISH_TAG = "practice-english"
const val HINT_TAG = "practice-hint"
const val HINT_BUTTON_TAG = "practice-hint-button"
const val FEEDBACK_TAG = "practice-feedback"
const val PREPARED_TAG = "practice-prepared"
const val DONE_TAG = "practice-done"
const val BAR_TAG = "practice-bar"
const val RETRY_TAG = "practice-retry"
const val DONE_ANSWERING_TAG = "practice-done-answering"
const val NEXT_TAG = "practice-next"
const val EXPLAIN_TAG = "practice-explain"
const val EXPLANATION_TAG = "practice-explanation"
const val AGAIN_TAG = "practice-again"

/** Practice's ticking time while it listens (drawn, never read out), for tests. */
const val PRACTICE_TIMER_TAG = "practice-timer"
