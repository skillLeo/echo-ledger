package com.echoledger.mobile.ui.v2.components

import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.text.input.KeyboardCapitalization
import androidx.compose.ui.unit.Dp
import com.echoledger.mobile.R
import com.echoledger.mobile.core.AiFeedback
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import kotlinx.coroutines.launch

/** What the person says about one answer: a thumb, or a report with its reason and an optional note. */
data class AnswerVerdict(val rating: AiFeedback.Rating? = null, val reason: AiFeedback.Reason? = null, val note: String? = null)

/**
 * Under an AI answer (Ask, the Live Assist card): 👍 and 👎, and Report, which opens the reasons (Wrong, Harmful,
 * Offensive, Other), an optional note and Send report, right there; nothing leaves the screen. [onSend] says how it
 * went: a thumb that didn't arrive is taken back, a report that didn't stays open with the problem under it ("Check the
 * connection" only when the phone was offline). One thumb is sent at a time: taps while one is on its way are ignored.
 * A new [answer] starts afresh. [onReporting] hears the report open and close (the card's window takes the keyboard
 * only then); each new [closeRequests] count closes an open report (Back, or the card's window losing focus).
 */
@Composable
fun EchoAnswerFeedback(
    answer: Any?,
    onSend: suspend (AnswerVerdict) -> AiFeedback.Outcome,
    modifier: Modifier = Modifier,
    onReporting: (Boolean) -> Unit = {},
    /** Pictures and tests: open with the report showing. */
    startReporting: Boolean = false,
    /** How far the open report sits in from the thumbs' edge, so it lines up with the text above. */
    reportInset: Dp = EchoTokens.Space.s12,
    closeRequests: Int = 0,
    /** Where room is short (Call Assistant's card): the reasons' rows closer together, each chip still 48 dp to touch. */
    tightReasons: Boolean = false
) {
    val c = EchoV2.colors
    val scope = rememberCoroutineScope()
    var rating by remember(answer) { mutableStateOf<AiFeedback.Rating?>(null) }
    var thanked by remember(answer) { mutableStateOf(false) }
    var reporting by remember(answer) { mutableStateOf(startReporting) }
    var reason by remember(answer) { mutableStateOf<AiFeedback.Reason?>(null) }
    var note by remember(answer) { mutableStateOf("") }
    var sending by remember(answer) { mutableStateOf(false) }
    var reported by remember(answer) { mutableStateOf(false) }
    // Why the last send failed: null while nothing failed.
    var failed by remember(answer) { mutableStateOf<AiFeedback.Outcome?>(null) }
    var ratingSending by remember(answer) { mutableStateOf(false) }
    LaunchedEffect(reporting) { onReporting(reporting) }
    // Back, a touch outside or focus loss on the card closes the report as Cancel does; the first count is where it
    // starts. One that comes while the report is sending waits for the send: sent, the report closes anyway; not sent,
    // it closes then (the person left it), so the keyboard is never kept.
    val closedAt = remember(answer) { closeRequests }
    var closeWaiting by remember(answer) { mutableStateOf(false) }
    LaunchedEffect(closeRequests) {
        if (closeRequests != closedAt) {
            if (sending) {
                closeWaiting = true
            } else {
                reporting = false
                failed = null
            }
        }
    }
    LaunchedEffect(sending, closeWaiting) {
        if (!sending && closeWaiting) {
            closeWaiting = false
            reporting = false
            failed = null
        }
    }
    // Gone while a report is open (the card collapsed, the answer replaced): the keyboard is given back.
    val open by rememberUpdatedState(reporting)
    val heard by rememberUpdatedState(onReporting)
    DisposableEffect(Unit) { onDispose { if (open) heard(false) } }

    fun rate(choice: AiFeedback.Rating) {
        // One thumb on its way at a time: what the screen shows is always what was last sent.
        if (rating == choice || ratingSending) return
        val before = rating
        rating = choice
        failed = null
        ratingSending = true
        scope.launch {
            val outcome = onSend(AnswerVerdict(rating = choice))
            ratingSending = false
            if (outcome == AiFeedback.Outcome.Sent) {
                thanked = true
            } else {
                rating = before
                failed = outcome
            }
        }
    }

    Column(modifier.fillMaxWidth().testTag(FEEDBACK_TAG)) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Thumb(AiFeedback.Rating.Up, rating, ::rate)
            Thumb(AiFeedback.Rating.Down, rating, ::rate)
            Text(
                when {
                    reported -> stringResource(R.string.v2_fb_thanks_report)
                    thanked -> stringResource(R.string.v2_fb_thanks_rating)
                    else -> ""
                },
                style = EchoV2.type.meta,
                color = c.textSecondary,
                modifier = Modifier
                    .weight(1f)
                    .padding(horizontal = EchoTokens.Space.s4)
                    .semantics { liveRegion = LiveRegionMode.Polite }
            )
            if (!reported && !reporting) {
                // The button says "Report"; a screen reader hears what it does.
                val full = stringResource(R.string.v2_fb_report_title)
                EchoButton(
                    stringResource(R.string.v2_fb_report),
                    { reporting = true },
                    kind = EchoButtonKind.Quiet,
                    icon = EchoIcons.Report,
                    modifier = Modifier.semantics { contentDescription = full }
                )
            }
        }
        val problem = failed
        if (problem != null && !reporting) {
            Text(failureWords(problem), style = EchoV2.type.meta, color = c.danger)
        }
        if (reporting && !reported) {
            ReportPanel(
                inset = reportInset,
                tightReasons = tightReasons,
                reason = reason,
                onReason = { reason = it },
                note = note,
                onNote = { note = AiFeedback.cut(it, AiFeedback.NOTE_MAX) },
                sending = sending,
                failed = failed,
                onCancel = {
                    reporting = false
                    failed = null
                },
                onSend = {
                    val why = reason ?: return@ReportPanel
                    sending = true
                    failed = null
                    scope.launch {
                        val outcome = onSend(AnswerVerdict(reason = why, note = note.trim().takeIf { it.isNotEmpty() }))
                        sending = false
                        if (outcome == AiFeedback.Outcome.Sent) {
                            reported = true
                            reporting = false
                        } else {
                            failed = outcome
                        }
                    }
                }
            )
        }
    }
}

@Composable
private fun Thumb(which: AiFeedback.Rating, chosen: AiFeedback.Rating?, onRate: (AiFeedback.Rating) -> Unit) {
    val c = EchoV2.colors
    val on = chosen == which
    val up = which == AiFeedback.Rating.Up
    val state = stringResource(R.string.v2_fb_chosen)
    EchoIconButton(
        icon = if (up) EchoIcons.GoodAnswer else EchoIcons.BadAnswer,
        contentDescription = stringResource(if (up) R.string.v2_fb_good else R.string.v2_fb_bad),
        onClick = { onRate(which) },
        tint = if (on) c.accent else c.textSecondary,
        modifier = Modifier
            .background(if (on) c.accentSoft else c.clear, CircleShape)
            .semantics { if (on) stateDescription = state }
    )
}

@Composable
private fun ReportPanel(
    inset: Dp,
    tightReasons: Boolean,
    reason: AiFeedback.Reason?,
    onReason: (AiFeedback.Reason) -> Unit,
    note: String,
    onNote: (String) -> Unit,
    sending: Boolean,
    failed: AiFeedback.Outcome?,
    onCancel: () -> Unit,
    onSend: () -> Unit
) {
    val c = EchoV2.colors
    Column(
        Modifier
            .padding(top = EchoTokens.Space.s4)
            .padding(horizontal = inset)
            .fillMaxWidth()
            .background(c.bgSubtle, RoundedCornerShape(EchoTokens.Component.cardRadius))
            // Its frame shows where its tint barely does (Call Assistant's card is dark).
            .border(EchoTokens.Border.hairline, c.borderDefault, RoundedCornerShape(EchoTokens.Component.cardRadius))
            .padding(EchoTokens.Space.s12)
            .testTag(REPORT_TAG),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
    ) {
        Text(
            stringResource(R.string.v2_fb_report_title),
            style = EchoV2.type.bodyStrong,
            color = c.textPrimary,
            modifier = Modifier.semantics { heading() }
        )
        Text(stringResource(R.string.v2_fb_why), style = EchoV2.type.meta, color = c.textSecondary)
        FlowRow(
            horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8),
            verticalArrangement = Arrangement.spacedBy(if (tightReasons) EchoTokens.Space.s0 else EchoTokens.Space.s8)
        ) {
            AiFeedback.Reason.entries.forEach { r ->
                EchoChip(reasonWords(r), selected = reason == r, onClick = { onReason(r) }, enabled = !sending)
            }
        }
        EchoTextField(
            value = note,
            onValueChange = onNote,
            label = stringResource(R.string.v2_fb_note),
            singleLine = false,
            enabled = !sending,
            keyboardOptions = KeyboardOptions(capitalization = KeyboardCapitalization.Sentences)
        )
        Text(stringResource(R.string.v2_fb_what_we_get), style = EchoV2.type.meta, color = c.textSecondary)
        if (failed != null) Text(failureWords(failed), style = EchoV2.type.meta, color = c.danger)
        Row(
            Modifier.fillMaxWidth(),
            horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8, Alignment.End),
            verticalAlignment = Alignment.CenterVertically
        ) {
            EchoButton(stringResource(R.string.v2_cancel), onCancel, kind = EchoButtonKind.Quiet, enabled = !sending)
            EchoButton(
                stringResource(R.string.v2_fb_send),
                onSend,
                enabled = reason != null,
                loading = sending,
                loadingText = stringResource(R.string.v2_fb_sending)
            )
        }
    }
}

/** Why feedback wasn't sent: the connection only when the phone was offline, else plainly not sent. */
@Composable
private fun failureWords(outcome: AiFeedback.Outcome): String =
    stringResource(if (outcome == AiFeedback.Outcome.Offline) R.string.v2_fb_failed else R.string.v2_fb_not_sent)

/** A report reason's name. */
@Composable
fun reasonWords(reason: AiFeedback.Reason): String = stringResource(
    when (reason) {
        AiFeedback.Reason.Wrong -> R.string.v2_fb_wrong
        AiFeedback.Reason.Harmful -> R.string.v2_fb_harmful
        AiFeedback.Reason.Offensive -> R.string.v2_fb_offensive
        AiFeedback.Reason.Other -> R.string.v2_fb_other
    }
)

/** The thumbs and Report under an answer, for tests. */
const val FEEDBACK_TAG = "answer-feedback"

/** The open report, for tests. */
const val REPORT_TAG = "answer-report"
