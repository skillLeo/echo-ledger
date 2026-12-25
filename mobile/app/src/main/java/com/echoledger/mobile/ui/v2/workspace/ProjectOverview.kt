package com.echoledger.mobile.ui.v2.workspace

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.text.input.ImeAction
import com.echoledger.mobile.R
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.OverviewLineDto
import com.echoledger.mobile.data.OverviewSummaryDto
import com.echoledger.mobile.data.ProjectOverviewDto
import com.echoledger.mobile.ui.v2.components.EchoAvatar
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoCard
import com.echoledger.mobile.ui.v2.components.EchoIconButton
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoListRow
import com.echoledger.mobile.ui.v2.components.EchoSectionHeader
import com.echoledger.mobile.ui.v2.components.EchoTextField
import com.echoledger.mobile.ui.v2.components.formatClock
import com.echoledger.mobile.ui.v2.library.LibraryModel
import com.echoledger.mobile.ui.v2.library.RowSourceLogo
import com.echoledger.mobile.ui.v2.shell.v2Text
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.screenLocale
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import com.echoledger.mobile.util.AppClock
import java.text.NumberFormat
import java.time.LocalDate
import java.time.format.DateTimeFormatter
import java.time.format.FormatStyle
import java.util.Locale

/** What a project's Overview shows (projects_v2, PROJECTS_REDESIGN 3); the page works it out, the tab only draws it. */
data class OverviewState(
    /** The server's summary while the project's AI is on and there is something in it ([OverviewModel.summary]). */
    val summary: OverviewSummaryDto?,
    /** Its newest recordings, its folders' included, newest first: at most [OverviewModel.MAX]. */
    val recent: List<LibraryItem>,
    /** How many recordings View all opens. */
    val total: Int,
    /** A project with nothing in it yet (no recording, no file): its first steps instead. */
    val empty: Boolean,
    /** The Ask box: the plan has Ask and there is something to ask about. */
    val canAsk: Boolean
)

class OverviewActions(
    val onAsk: (question: String) -> Unit,
    val onOpenAt: (sessionId: String, atMs: Long) -> Unit,
    val onOpenRecording: (LibraryItem) -> Unit,
    val onViewAll: () -> Unit,
    /** Request files into it; none in an archived project or where the page cannot. */
    val onRequest: (() -> Unit)? = null,
    /** Add a filing rule; none once it has one, or for a viewer. */
    val onRule: (() -> Unit)? = null
)

object OverviewModel {
    /** At most this many recent recordings (the contract's open items and decisions are 5 each too). */
    const val MAX = 5

    /** The summary to draw: only while the project's AI is on, and only when there is something in it or it is being written. */
    fun summary(overview: ProjectOverviewDto?): OverviewSummaryDto? = overview?.takeIf { it.ai == "on" }?.summary?.takeIf {
        it.status == "working" || !it.whatItIs.isNullOrBlank() || it.openItems.isNotEmpty() || it.decisions.isNotEmpty()
    }

    /** "30 Oct 2026" in the reader's language; the server's own text when it is not a date. */
    fun day(iso: String, locale: Locale): String =
        runCatching { LocalDate.parse(iso).format(DateTimeFormatter.ofLocalizedDate(FormatStyle.MEDIUM).withLocale(locale)) }
            .getOrDefault(iso)
}

/**
 * A project's Overview, its first tab in the redesigned Projects: what it is and where it stands, read from its own brief
 * and memory while its AI is on (the goal, the open questions, the decisions, each with its call's moment); an Ask box
 * that asks in Ask; its five newest recordings with View all. A project with nothing in it yet shows its first steps.
 */
@Composable
fun ProjectOverviewTab(state: OverviewState, actions: OverviewActions) {
    Column(Modifier.fillMaxWidth()) {
        if (state.empty && (actions.onRequest != null || actions.onRule != null)) {
            EchoSectionHeader(stringResource(R.string.v2_po_start))
            actions.onRequest?.let {
                Step(EchoIcons.RequestFiles, stringResource(R.string.v2_req_title), stringResource(R.string.v2_po_request_body), it)
            }
            actions.onRule?.let {
                Step(EchoIcons.Filters, stringResource(R.string.v2_po_rule), stringResource(R.string.v2_po_rule_body), it)
            }
        }
        state.summary?.let { Summary(it, actions.onOpenAt) }
        if (state.canAsk) AskBox(actions.onAsk)
        if (state.recent.isNotEmpty()) Recent(state, actions)
    }
}

@Composable
private fun Step(icon: ImageVector, title: String, body: String, onClick: () -> Unit) {
    val c = EchoV2.colors
    Row(
        Modifier
            .fillMaxWidth()
            .clickable(role = Role.Button, onClick = onClick)
            .padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s12),
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12),
        verticalAlignment = Alignment.CenterVertically
    ) {
        EchoAvatar(icon = icon)
        Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s2)) {
            Text(title, style = EchoV2.type.bodyStrong, color = c.textPrimary)
            Text(body, style = EchoV2.type.meta, color = c.textSecondary)
        }
    }
}

@Composable
private fun Summary(summary: OverviewSummaryDto, onOpenAt: (String, Long) -> Unit) {
    val c = EchoV2.colors
    EchoSectionHeader(stringResource(R.string.v2_po_summary))
    EchoCard(Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile)) {
        Column(Modifier.padding(EchoTokens.Space.s16), verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)) {
            if (summary.status == "working") Text(stringResource(R.string.v2_po_working), style = EchoV2.type.meta, color = c.textSecondary)
            summary.whatItIs?.takeIf { it.isNotBlank() }?.let { what ->
                Text(what, style = EchoV2.type.content(what, EchoV2.type.body), color = c.textPrimary)
            }
            Lines(stringResource(R.string.v2_po_open_q), summary.openItems, dated = false, onOpenAt)
            Lines(stringResource(R.string.v2_po_decisions), summary.decisions, dated = true, onOpenAt)
        }
    }
}

@Composable
private fun Lines(title: String, lines: List<OverviewLineDto>, dated: Boolean, onOpenAt: (String, Long) -> Unit) {
    if (lines.isEmpty()) return
    val c = EchoV2.colors
    val locale = screenLocale()
    Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
        Text(title, style = EchoV2.type.captionStrong, color = c.textSecondary)
        lines.forEach { line ->
            val call = line.source.id?.takeIf { line.source.type == "call" }
            Row(horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8), verticalAlignment = Alignment.CenterVertically) {
                Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s2)) {
                    Text(line.text, style = EchoV2.type.content(line.text, EchoV2.type.body), color = c.textPrimary)
                    line.happenedOn?.takeIf { dated }?.let {
                        Text(OverviewModel.day(it, locale), style = EchoV2.type.caption, color = c.textSecondary)
                    }
                }
                // Open the call at the moment the line came from.
                call?.let { id ->
                    val at = line.source.atMs ?: 0
                    EchoIconButton(EchoIcons.Play, stringResource(R.string.v2_ws_open_call, formatClock(at)), { onOpenAt(id, at) })
                }
            }
        }
    }
}

@Composable
private fun AskBox(onAsk: (String) -> Unit) {
    var question by rememberSaveable { mutableStateOf("") }
    val send = { if (question.isNotBlank()) onAsk(question.trim()) }
    Column(
        Modifier.fillMaxWidth().padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s16),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8),
        horizontalAlignment = Alignment.End
    ) {
        EchoTextField(
            question,
            { question = it },
            label = stringResource(R.string.v2_po_ask_label),
            modifier = Modifier.fillMaxWidth(),
            placeholder = stringResource(R.string.v2_po_ask_hint),
            leadingIcon = EchoIcons.Ask,
            keyboardOptions = KeyboardOptions(imeAction = ImeAction.Send),
            keyboardActions = KeyboardActions(onSend = { send() })
        )
        EchoButton(stringResource(R.string.v2_po_ask), { send() }, enabled = question.isNotBlank(), icon = EchoIcons.Send)
    }
}

@Composable
private fun Recent(state: OverviewState, actions: OverviewActions) {
    val c = EchoV2.colors
    val text = v2Text
    val locale = screenLocale()
    val now = remember(state.recent) { AppClock.zonedNow() }
    Row(Modifier.fillMaxWidth().padding(end = EchoTokens.Layout.pagePaddingMobile), verticalAlignment = Alignment.Bottom) {
        EchoSectionHeader(stringResource(R.string.v2_po_recent), Modifier.weight(1f))
        if (state.total > state.recent.size) {
            EchoButton(
                stringResource(R.string.v2_po_view_all, NumberFormat.getIntegerInstance(locale).format(state.total)),
                actions.onViewAll,
                kind = EchoButtonKind.Quiet
            )
        }
    }
    state.recent.forEach { item ->
        val row = remember(item, text, locale) { LibraryModel.row(item, now, text, locale) }
        EchoListRow(
            title = row.title,
            meta = row.meta,
            titleEnd = row.time,
            metaEnd = { Text(row.duration, style = EchoV2.type.mono, color = c.textSecondary) },
            leading = { RowSourceLogo(row) },
            tall = true,
            onClick = { actions.onOpenRecording(item) }
        )
    }
}
