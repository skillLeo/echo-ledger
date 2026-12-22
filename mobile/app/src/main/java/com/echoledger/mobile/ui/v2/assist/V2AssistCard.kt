package com.echoledger.mobile.ui.v2.assist

import android.os.SystemClock
import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.runtime.withFrameMillis
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.collapse
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.expand
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.text.AnnotatedString
import androidx.compose.ui.text.SpanStyle
import androidx.compose.ui.text.buildAnnotatedString
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextDirection
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.text.withStyle
import androidx.compose.ui.unit.LayoutDirection
import com.echoledger.mobile.R
import com.echoledger.mobile.core.AiFeedback
import com.echoledger.mobile.ui.v2.components.AnswerVerdict
import com.echoledger.mobile.ui.v2.components.EchoAnswerFeedback
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoIconButton
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoSegmented
import com.echoledger.mobile.ui.v2.components.ShareCapture
import com.echoledger.mobile.ui.v2.components.ShareCaptureButton
import com.echoledger.mobile.ui.v2.components.ShareCaptureLine
import com.echoledger.mobile.ui.v2.components.shareCaptureBorder
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.EchoV2Colors
import com.echoledger.mobile.ui.v2.theme.LocalEchoV2Colors
import com.echoledger.mobile.ui.v2.theme.largeText
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import kotlinx.coroutines.delay

@Composable
private fun modeWord(mode: LiveMode): String = stringResource(
    when (mode) {
        LiveMode.Fast -> R.string.v2_assist_mode_fast
        LiveMode.Balanced -> R.string.v2_assist_mode_balanced
        LiveMode.Deep -> R.string.v2_assist_mode_deep
        LiveMode.Max -> R.string.v2_assist_mode_max
        LiveMode.CaptionsOnly -> R.string.v2_assist_mode_captions_only
    }
)

/** Why the mode changed, in words (never a code). */
@Composable
fun modeNote(change: Pair<LiveMode, ModeReason>): String? {
    val (mode, reason) = change
    if (mode == LiveMode.CaptionsOnly) {
        return stringResource(if (reason == ModeReason.Plan) R.string.v2_assist_mode_off_plan else R.string.v2_assist_mode_off_budget)
    }
    val word = modeWord(mode)
    return when (reason) {
        ModeReason.Budget -> stringResource(R.string.v2_assist_mode_budget, word)
        ModeReason.BudgetRestored -> stringResource(R.string.v2_assist_mode_restored, word)
        ModeReason.Plan -> stringResource(R.string.v2_assist_mode_plan, word)
        ModeReason.AssistTime -> stringResource(R.string.v2_assist_mode_time, word)
        ModeReason.Requested -> null
    }
}

@Composable
internal fun problemWords(state: CardState): String? {
    val problem = state.problem ?: return null
    if (problem == AssistProblem.NotSetUp) return state.problemText ?: stringResource(R.string.v2_assist_error_not_set_up)
    return stringResource(
        when (problem) {
            AssistProblem.Reconnecting -> R.string.v2_assist_error_reconnecting
            AssistProblem.Session -> R.string.v2_assist_error_session
            AssistProblem.Busy -> R.string.v2_assist_error_busy
            AssistProblem.BusyTryAgain -> R.string.v2_assist_busy_retrying
            AssistProblem.NotSetUp -> R.string.v2_assist_error_not_set_up
            AssistProblem.Slow -> R.string.v2_assist_error_slow
            AssistProblem.Declined -> R.string.v2_assist_error_declined
            AssistProblem.NothingToRewrite -> R.string.v2_assist_error_nothing_to_rewrite
            AssistProblem.DocumentsTooLarge -> R.string.v2_assist_error_documents_too_large
            AssistProblem.TooFast -> R.string.v2_assist_error_too_fast
            AssistProblem.BadMessage -> R.string.v2_assist_error_bad_message
            AssistProblem.BudgetOff -> R.string.v2_assist_error_budget_off
            AssistProblem.BudgetWait -> R.string.v2_assist_error_budget_wait
            AssistProblem.UpdateApp -> R.string.v2_assist_error_update_app
            AssistProblem.CantConnect -> R.string.v2_assist_error_cant_connect
            AssistProblem.Unreachable -> R.string.v2_assist_error_unreachable
            AssistProblem.Other -> R.string.v2_assist_error_other
        }
    )
}

/** An answer style's name. */
@Composable
fun hintWords(level: HintLevel): String = stringResource(
    when (level) {
        HintLevel.Keywords -> R.string.v2_assist_hint_keywords
        HintLevel.Outline -> R.string.v2_assist_hint_outline
        HintLevel.Full -> R.string.v2_assist_hint_full
        HintLevel.Natural -> R.string.v2_assist_hint_natural
    }
)

/** A thinking level's name. */
@Composable
private fun thinkingWords(level: ThinkingLevel): String = stringResource(
    when (level) {
        ThinkingLevel.Less -> R.string.v2_assist_thinking_less
        ThinkingLevel.Medium -> R.string.v2_assist_thinking_medium
        ThinkingLevel.More -> R.string.v2_assist_thinking_more
    }
)

/** A thinking level's expected wait for the first words: "~0.4 s", "~10+ s". */
@Composable
private fun waitWords(level: ThinkingLevel, waits: FirstWords): String {
    val rtl = LocalLayoutDirection.current == LayoutDirection.Rtl
    return stringResource(R.string.v2_assist_wait, FirstWords.seconds(waits.of(level), rtl))
}

/**
 * The card's rewrites of the suggestion on it, in order: the first [IN_ROW] in the row, the rest behind More rewrites
 * (only with the answer controls; an older relay has no Detailed or Humanize, and its four show at once). Professional
 * is the relay's `formal`, Explain in Urdu its `translate`.
 */
private val REWRITES =
    listOf(SendKind.Regenerate, SendKind.Shorter, SendKind.Detailed, SendKind.Formal, SendKind.Humanize, SendKind.Translate)
private const val IN_ROW = 3

@Composable
private fun rewriteWords(kind: SendKind): String = stringResource(
    when (kind) {
        SendKind.Shorter -> R.string.v2_assist_shorter
        SendKind.Detailed -> R.string.v2_assist_detailed
        SendKind.Formal -> R.string.v2_assist_formal
        SendKind.Humanize -> R.string.v2_assist_humanize
        SendKind.Translate -> R.string.v2_assist_urdu
        else -> R.string.v2_assist_regenerate
    }
)

private fun bold(text: String): AnnotatedString = buildAnnotatedString {
    SuggestionText.boldParts(text).forEach { (part, strong) ->
        if (strong) withStyle(SpanStyle(fontWeight = FontWeight.SemiBold)) { append(part) } else append(part)
    }
}

/**
 * A thumb or a report on the card's suggestion [on]: `practice` during a practice, else `live_assist`. A report carries
 * the suggestion's text (never the call's words), a thumb none.
 */
internal fun assistReport(state: CardState, on: Suggestion, verdict: AnswerVerdict) = AiFeedback.Report(
    surface = if (state.practice != null || state.practiceDone != null) AiFeedback.Surface.Practice else AiFeedback.Surface.LiveAssist,
    rating = verdict.rating,
    reason = verdict.reason,
    note = verdict.note,
    // The words as they were read: card v2's key-word marks are never part of them.
    excerpt = on.text.takeIf { verdict.reason != null }?.replace("⟦", "")?.replace("⟧", "")
)

/**
 * The Live Assist card in the phone's call pill (v1.9 L5, behind `live_assist` and `ui_v2.live`). Collapsed it is a dot
 * that lights when a suggestion is ready; expanded it shows at most three lines (the first line, then bullets) with
 * Help me now and the rewrites (Regenerate, Shorter, Detailed; More rewrites: Professional, Humanize, Explain in Urdu),
 * which wait while an answer is still being written. Its bar has the answer style; under the rewrites the thinking level
 * (Less, Medium, More) shows each level's expected wait, from the relay. Both apply from the next answer on. The
 * interview reminder or the consent line shows once per session. Under a finished suggestion: 👍, 👎 and Report
 * ([onFeedback]). It floats over the call, so it uses the dark roles. A component on [CardState]; the core feeds it
 * through [AssistAdapter].
 */
@Composable
fun V2AssistCard(
    state: CardState,
    expanded: Boolean,
    onExpand: (Boolean) -> Unit,
    onSend: (SendKind) -> Unit,
    onCopyConsent: () -> Unit,
    modifier: Modifier = Modifier,
    onShown: (suggestionId: String, renderMs: Long) -> Unit = { _, _ -> },
    elapsedMs: () -> Long = SystemClock::elapsedRealtime,
    onHint: (HintLevel) -> Unit = {},
    onThinking: (ThinkingLevel) -> Unit = {},
    /** A thumb or a report on the suggestion, and how it went. None: no thumbs. */
    onFeedback: (suspend (AiFeedback.Report) -> AiFeedback.Outcome)? = null,
    /** The report opened or closed (its note needs the keyboard). */
    onReporting: (Boolean) -> Unit = {},
    /** Each new count closes an open report (Back, or the card's window losing focus). */
    closeReport: Int = 0,
    /**
     * Over other apps (the card's own window): its Private or Visible switch in its bar, the line at its bottom and its
     * border (dashed while Private; CA-A4). None: the card alone, as in a picture of it.
     */
    share: ShareCapture? = null
) {
    // "shown" once per suggestion, when its first text is drawn (expanded or not: the dot lights then).
    val reported = remember(state.sessionId) { mutableSetOf<String>() }
    val first = state.shown?.takeIf { it.text.isNotEmpty() && it.id !in reported }
    if (first != null) {
        LaunchedEffect(first.id) {
            withFrameMillis { }
            if (reported.add(first.id)) onShown(first.id, (elapsedMs() - first.receivedAtMs).coerceAtLeast(0))
        }
    }
    CompositionLocalProvider(LocalEchoV2Colors provides EchoV2Colors.Dark) {
        if (!expanded) {
            AssistDot(state, onExpand, modifier, share)
        } else {
            AssistExpanded(
                state,
                onExpand,
                onSend,
                onCopyConsent,
                modifier,
                onHint,
                onThinking,
                onFeedback,
                onReporting,
                closeReport,
                share
            )
        }
    }
}

@Composable
private fun AssistDot(state: CardState, onExpand: (Boolean) -> Unit, modifier: Modifier, share: ShareCapture?) {
    val c = EchoV2.colors
    val label = if (state.ready) stringResource(R.string.v2_assist_ready_dot) else stringResource(R.string.v2_assist_title)
    val shareState = share?.let { stringResource(if (it.hidden) R.string.share_private else R.string.share_visible) }
    Surface(
        onClick = { onExpand(true) },
        shape = CircleShape,
        color = c.bgOverlay,
        // Over other apps the dot's ring says Private (dashed) or Visible (solid), as the open card's border does.
        border = if (share == null) BorderStroke(EchoTokens.Border.hairline, c.borderDefault) else null,
        shadowElevation = EchoTokens.Space.s8,
        modifier = modifier
            .size(EchoTokens.Layout.controlTouchMin)
            .then(if (share != null) Modifier.shareCaptureBorder(share.hidden, CircleShape) else Modifier)
            .semantics {
                contentDescription = label
                shareState?.let { stateDescription = it }
            }
    ) {
        Box(contentAlignment = Alignment.Center) {
            Box(
                Modifier
                    .size(EchoTokens.Component.statusDotSize + EchoTokens.Space.s4)
                    .background(if (state.ready) c.accent else c.borderStrong, CircleShape)
            )
        }
    }
}

@Composable
private fun AssistExpanded(
    state: CardState,
    onExpand: (Boolean) -> Unit,
    onSend: (SendKind) -> Unit,
    onCopyConsent: () -> Unit,
    modifier: Modifier,
    onHint: (HintLevel) -> Unit,
    onThinking: (ThinkingLevel) -> Unit,
    onFeedback: (suspend (AiFeedback.Report) -> AiFeedback.Outcome)?,
    onReporting: (Boolean) -> Unit,
    closeReport: Int,
    share: ShareCapture?
) {
    val c = EchoV2.colors
    var noteSeen by remember(state.sessionId) { mutableStateOf(false) }
    var moreRewrites by remember(state.sessionId) { mutableStateOf(false) }
    var reportingOn by remember(state.sessionId) { mutableStateOf<Suggestion?>(null) }
    // A rewrite tapped waits for the relay's answer (its start or an error), at most 1.5 s, so a double tap sends one:
    // the relay bills each rewrite it starts. The [CardState.replies] count at the tap.
    var pendingAt by remember(state.sessionId) { mutableStateOf<Int?>(null) }
    LaunchedEffect(pendingAt) {
        if (pendingAt != null) {
            delay(REWRITE_WAIT_MS)
            pendingAt = null
        }
    }
    val rewriteOpen = state.rewriteOpen(pendingAt)
    val controlsOn = !state.captionsOnly && !state.ended
    val s = state.shown
    val parsed = s?.text?.takeIf { it.isNotBlank() }?.let(SuggestionText::parse)
    val question = s?.turnId?.let { state.turns[it] }
    val cardShape = RoundedCornerShape(EchoTokens.Component.cardRadius)
    Surface(
        shape = cardShape,
        color = c.bgOverlay,
        contentColor = c.textPrimary,
        border = if (share == null) BorderStroke(EchoTokens.Border.hairline, c.borderDefault) else null,
        shadowElevation = EchoTokens.Space.s8,
        modifier = modifier
            .widthIn(max = EchoTokens.Space.s64 * 6)
            .fillMaxWidth()
            .then(if (share != null) Modifier.shareCaptureBorder(share.hidden, cardShape) else Modifier)
    ) {
        Column(Modifier.padding(bottom = EchoTokens.Space.s8)) {
            Row(Modifier.padding(start = EchoTokens.Space.s16), verticalAlignment = Alignment.CenterVertically) {
                Text(
                    stringResource(R.string.v2_assist_title),
                    style = EchoV2.type.label,
                    color = c.textSecondary,
                    maxLines = 1,
                    overflow = TextOverflow.Ellipsis,
                    modifier = Modifier.weight(1f).testTag(TITLE_TAG)
                )
                if (controlsOn) {
                    // The answer style, in turn on each tap (from the next answer on).
                    val next = state.style.next(state.controls)
                    val change = stringResource(R.string.v2_assist_hint_change, hintWords(state.style), hintWords(next))
                    EchoButton(
                        hintWords(state.style),
                        { onHint(next) },
                        kind = EchoButtonKind.Quiet,
                        modifier = Modifier.testTag(STYLE_TAG).semantics { contentDescription = change }
                    )
                }
                Text(modeWord(state.mode), style = EchoV2.type.caption, color = c.textSecondary)
                if (share != null) ShareCaptureButton(share, Modifier.testTag(SHARE_TAG), textStyle = EchoV2.type.caption)
                EchoIconButton(EchoIcons.Expand, stringResource(R.string.v2_assist_collapse), { onExpand(false) }, tint = c.textSecondary)
            }
            if (!noteSeen && state.meetingType != null) {
                Reminder(state.meetingType, onCopyConsent, onOk = { noteSeen = true })
            }
            if (state.autoPaused) {
                Text(
                    stringResource(R.string.v2_assist_auto_paused),
                    style = EchoV2.type.meta,
                    color = c.textSecondary,
                    modifier = Modifier.padding(horizontal = EchoTokens.Space.s16)
                )
            }
            state.modeChange?.let { change ->
                modeNote(change)?.let {
                    Text(
                        it,
                        style = EchoV2.type.meta,
                        color = c.textSecondary,
                        modifier = Modifier.padding(horizontal = EchoTokens.Space.s16)
                    )
                }
            }
            // At large text the suggestion gets all its lines: up to six show, and the text scrolls beyond that.
            val large = largeText()
            // One line converted, then times six: Android scales large sizes less, so 6 × 24 sp would come out short.
            val sixLines = with(LocalDensity.current) { EchoV2.type.contentStrong.lineHeight.toDp() } * MAX_LINES_LARGE
            Column(
                Modifier
                    .then(if (large) Modifier.heightIn(max = sixLines).verticalScroll(rememberScrollState()) else Modifier)
                    .testTag(TEXT_TAG)
                    .padding(horizontal = EchoTokens.Space.s16, vertical = EchoTokens.Space.s8)
                    .semantics { liveRegion = LiveRegionMode.Polite },
                verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)
            ) {
                state.practiceDone?.let {
                    Text(stringResource(R.string.v2_assist_practice_done, it), style = EchoV2.type.meta, color = c.textSecondary)
                }
                state.practice?.takeIf { state.practiceDone == null }?.let { (index, total) ->
                    Text(
                        stringResource(R.string.v2_assist_practice_question, index, total),
                        style = EchoV2.type.caption,
                        color = c.textSecondary
                    )
                }
                question?.let {
                    Text(
                        it,
                        style = EchoV2.type.contentCaption.copy(textDirection = TextDirection.Content),
                        color = c.textSecondary,
                        maxLines = if (large) 2 else 1,
                        overflow = TextOverflow.Ellipsis
                    )
                }
                when {
                    state.ended -> Text(stringResource(R.string.v2_assist_ended), style = EchoV2.type.meta, color = c.textSecondary)

                    state.captionsOnly -> Unit

                    parsed != null && parsed.first.isNotEmpty() -> {
                        // At most three lines on the phone: the first line, then bullets while there is room. At large
                        // text nothing is cut: the area scrolls instead.
                        Text(
                            bold(parsed.first),
                            style = EchoV2.type.contentStrong.copy(textDirection = TextDirection.Content),
                            maxLines = if (large) Int.MAX_VALUE else 2,
                            overflow = TextOverflow.Ellipsis,
                            modifier = Modifier.fillMaxWidth()
                        )
                        parsed.bullets.take(if (large) 3 else 1).forEach {
                            Text(
                                bold("• $it"),
                                style = EchoV2.type.metaLatin.copy(textDirection = TextDirection.Content),
                                maxLines = if (large) Int.MAX_VALUE else 1,
                                overflow = TextOverflow.Ellipsis,
                                modifier = Modifier.fillMaxWidth()
                            )
                        }
                        parsed.language?.let { (label, text) ->
                            // The language line, styled apart: its label, then the explanation in its own direction.
                            Row(
                                verticalAlignment = Alignment.CenterVertically,
                                horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
                            ) {
                                Text(label, style = EchoV2.type.contentCaption, color = c.textSecondary)
                                Text(
                                    text,
                                    style = (
                                        if (label ==
                                            "Roman Urdu"
                                        ) {
                                            EchoV2.type.metaLatin
                                        } else {
                                            EchoV2.type.urduBody
                                        }
                                        ).copy(textDirection = TextDirection.Content),
                                    color = c.textSecondary,
                                    maxLines = if (large) Int.MAX_VALUE else 1,
                                    overflow = TextOverflow.Ellipsis,
                                    modifier = Modifier.weight(1f)
                                )
                            }
                        }
                    }

                    s?.status == SuggestionStatus.Streaming -> Text(
                        stringResource(R.string.v2_assist_writing),
                        style = EchoV2.type.meta,
                        color = c.textSecondary
                    )

                    state.skipped -> Text(stringResource(R.string.v2_assist_no_reply), style = EchoV2.type.meta, color = c.textSecondary)

                    state.problem == null -> Text(
                        stringResource(R.string.v2_assist_waiting),
                        style = EchoV2.type.meta,
                        color = c.textSecondary
                    )
                }
                problemWords(state)?.let { Text(it, style = EchoV2.type.meta, color = c.danger) }
            }
            // A finished suggestion can be rated or reported (Google Play's rule for AI answers). While a report is open
            // it stays on the suggestion it is about, though newer ones take the card.
            val rated = reportingOn ?: s?.takeIf { it.status == SuggestionStatus.Done && parsed != null && parsed.first.isNotEmpty() }
            if (onFeedback != null && rated != null) {
                EchoAnswerFeedback(
                    rated.id,
                    onSend = { onFeedback(assistReport(state, rated, it)) },
                    modifier = Modifier.padding(horizontal = EchoTokens.Space.s8),
                    reportInset = EchoTokens.Space.s8,
                    closeRequests = closeReport,
                    onReporting = { open ->
                        reportingOn = if (open) rated else null
                        onReporting(open)
                    }
                )
            }
            if (controlsOn) {
                // The buttons wrap onto another line rather than scroll out of sight (narrow phones, large text). One
                // rewrite at a time: none while the suggestion on the card is still being written.
                val rewrites = REWRITES.filter { state.controls || !it.needsControls }
                FlowRow(
                    Modifier.fillMaxWidth().padding(horizontal = EchoTokens.Space.s8),
                    horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)
                ) {
                    EchoButton(stringResource(R.string.v2_assist_help_now), { onSend(SendKind.HelpNow) })
                    (if (state.controls && !moreRewrites) rewrites.take(IN_ROW) else rewrites).forEach { kind ->
                        EchoButton(
                            rewriteWords(kind),
                            {
                                // Read now, not at the last frame: a second tap before it is drawn sends nothing.
                                if (state.rewriteOpen(pendingAt)) {
                                    pendingAt = state.replies
                                    onSend(kind)
                                }
                            },
                            kind = EchoButtonKind.Plain,
                            enabled = rewriteOpen
                        )
                    }
                    if (state.controls) {
                        val toggle =
                            stringResource(if (moreRewrites) R.string.v2_assist_fewer_rewrites else R.string.v2_assist_more_rewrites)
                        val open = stringResource(if (moreRewrites) R.string.v2_expanded else R.string.v2_collapsed)
                        EchoButton(
                            toggle,
                            { moreRewrites = !moreRewrites },
                            kind = EchoButtonKind.Quiet,
                            modifier = Modifier.semantics {
                                stateDescription = open
                                if (moreRewrites) {
                                    collapse {
                                        moreRewrites = false
                                        true
                                    }
                                } else {
                                    expand {
                                        moreRewrites = true
                                        true
                                    }
                                }
                            }
                        )
                    }
                }
                state.waits?.let { waits -> ThinkingRow(state.thinking, waits, onThinking) }
            }
            // CA-A4: the line at the bottom says who can see the card.
            if (share != null) {
                ShareCaptureLine(
                    share.hidden,
                    Modifier.padding(horizontal = EchoTokens.Space.s16, vertical = EchoTokens.Space.s4),
                    style = EchoV2.type.meta,
                    privateColor = c.success,
                    visibleColor = c.warning,
                    window = share.window,
                    failedColor = c.danger
                )
            }
        }
    }
}

/** How long the model thinks: Less, Medium or More, each with its expected wait (the relay's median, "~10+ s" at most). */
@Composable
private fun ThinkingRow(level: ThinkingLevel, waits: FirstWords, onThinking: (ThinkingLevel) -> Unit) {
    val c = EchoV2.colors
    Column(
        Modifier.fillMaxWidth().padding(start = EchoTokens.Space.s16, end = EchoTokens.Space.s16, top = EchoTokens.Space.s8),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)
    ) {
        val name = stringResource(R.string.v2_assist_thinking)
        // Screen readers hear the name once, on the choice itself.
        Text(name, style = EchoV2.type.caption, color = c.textSecondary, modifier = Modifier.clearAndSetSemantics { })
        // Each level's name over its wait.
        EchoSegmented(
            options = ThinkingLevel.entries.map { thinkingWords(it) },
            selectedIndex = level.ordinal,
            onSelect = { onThinking(ThinkingLevel.entries[it]) },
            modifier = Modifier.testTag(THINKING_TAG),
            supporting = ThinkingLevel.entries.map { waitWords(it, waits) },
            label = name
        )
    }
}

/** Once per session: the interview reminder, or for other meetings the consent line to say, with Copy. */
@Composable
private fun Reminder(meeting: MeetingType, onCopyConsent: () -> Unit, onOk: () -> Unit) {
    val c = EchoV2.colors
    Column(
        Modifier
            .padding(horizontal = EchoTokens.Space.s8)
            .fillMaxWidth()
            .background(c.bgSubtle, RoundedCornerShape(EchoTokens.Component.cardRadius))
            .padding(start = EchoTokens.Space.s8, top = EchoTokens.Space.s8)
    ) {
        if (meeting == MeetingType.Interview) {
            Text(
                stringResource(R.string.v2_assist_interview_note),
                style = EchoV2.type.meta,
                color = c.textPrimary,
                modifier = Modifier.padding(end = EchoTokens.Space.s8)
            )
        } else {
            Text(stringResource(R.string.v2_assist_consent_label), style = EchoV2.type.caption, color = c.textSecondary)
            // The sentence to say is English in every language: laid out left to right as a whole (its own direction,
            // alignment and layout), so on an Urdu screen its "?" stays at the end of the last line.
            CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Ltr) {
                Text(
                    stringResource(R.string.v2_assist_consent),
                    style = EchoV2.type.metaLatin.copy(textDirection = TextDirection.Ltr),
                    color = c.textPrimary,
                    textAlign = TextAlign.Left,
                    modifier = Modifier.fillMaxWidth().padding(end = EchoTokens.Space.s8).testTag(CONSENT_TAG)
                )
            }
        }
        Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.End) {
            if (meeting !=
                MeetingType.Interview
            ) {
                EchoButton(stringResource(R.string.v2_assist_copy), onCopyConsent, kind = EchoButtonKind.Quiet)
            }
            EchoButton(stringResource(R.string.v2_assist_ok), onOk, kind = EchoButtonKind.Quiet)
        }
    }
}

/** The card's text area, for tests. */
const val TEXT_TAG = "assist-text"

/** How long a tapped rewrite waits for the relay's answer before the buttons open again (the relay's own gap). */
private const val REWRITE_WAIT_MS = 1_500L

/** Lines of suggestion shown at large text before the text area scrolls. */
private const val MAX_LINES_LARGE = 6

/** The consent sentence, for tests. */
const val CONSENT_TAG = "assist-consent"

/** The card's title, for tests. */
const val TITLE_TAG = "assist-title"

/** The answer style's button, for tests. */
const val STYLE_TAG = "assist-style"

/** The Private or Visible switch in the card's bar, for tests. */
const val SHARE_TAG = "assist-share"

/** The thinking level's choice, for tests. */
const val THINKING_TAG = "assist-thinking"
