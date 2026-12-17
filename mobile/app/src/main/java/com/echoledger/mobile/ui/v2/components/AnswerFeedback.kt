package com.echoledger.mobile.ui.v2.components

import androidx.compose.foundation.background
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
 * Offensive, Other), an optional note and Send report, right there; nothing leaves the screen. [onSend] says whether it
 * arrived: a thumb that didn't is taken back, a report that didn't stays open with the problem under it. A new [answer]
 * starts afresh. [onReporting] hears the report open and close (the card's window takes the keyboard only then).
 */
@Composable
fun EchoAnswerFeedback(
    answer: Any?,
    onSend: suspend (AnswerVerdict) -> Boolean,
    modifier: Modifier = Modifier,
    onReporting: (Boolean) -> Unit = {},
    /** Pictures and tests: open with the report showing. */
    startReporting: Boolean = false,
    /** How far the open report sits in from the thumbs' edge, so it lines up with the text above. */
    reportInset: Dp = EchoTokens.Space.s12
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
    var failed by remember(answer) { mutableStateOf(false) }
    LaunchedEffect(reporting) { onReporting(reporting) }
    // Gone while a report is open (the card collapsed, the answer replaced): the keyboard is given back.
    val open by rememberUpdatedState(reporting)
    val heard by rememberUpdatedState(onReporting)
    DisposableEffect(Unit) { onDispose { if (open) heard(false) } }

    fun rate(choice: AiFeedback.Rating) {
        if (rating == choice) return
        val before = rating
        rating = choice
        failed = false
        scope.launch {
            if (onSend(AnswerVerdict(rating = choice))) {
                thanked = true
            } else {
                rating = before
                failed = true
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
                EchoButton(
                    stringResource(R.string.v2_fb_report),
                    { reporting = true },
                    kind = EchoButtonKind.Quiet,
                    icon = EchoIcons.Report
                )
            }
        }
        if (failed && !reporting) {
            Text(stringResource(R.string.v2_fb_failed), style = EchoV2.type.meta, color = c.danger)
        }
        if (reporting && !reported) {
            ReportPanel(
                inset = reportInset,
                reason = reason,
                onReason = { reason = it },
                note = note,
                onNote = { note = it.take(AiFeedback.NOTE_MAX) },
                sending = sending,
                failed = failed,
                onCancel = {
                    reporting = false
                    failed = false
                },
                onSend = {
                    val why = reason ?: return@ReportPanel
                    sending = true
                    failed = false
                    scope.launch {
                        val ok = onSend(AnswerVerdict(reason = why, note = note.trim().takeIf { it.isNotEmpty() }))
                        sending = false
                        if (ok) {
                            reported = true
                            reporting = false
                        } else {
                            failed = true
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
    reason: AiFeedback.Reason?,
    onReason: (AiFeedback.Reason) -> Unit,
    note: String,
    onNote: (String) -> Unit,
    sending: Boolean,
    failed: Boolean,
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
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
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
        if (failed) Text(stringResource(R.string.v2_fb_failed), style = EchoV2.type.meta, color = c.danger)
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
