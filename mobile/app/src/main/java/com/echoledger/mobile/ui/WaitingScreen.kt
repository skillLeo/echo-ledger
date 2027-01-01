package com.echoledger.mobile.ui

import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.rounded.ArrowBack
import androidx.compose.material.icons.rounded.HourglassTop
import androidx.compose.material3.Icon
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.unit.dp
import com.echoledger.mobile.core.CallUndo
import com.echoledger.mobile.core.SourceApp
import com.echoledger.mobile.data.LocalRecording
import com.echoledger.mobile.data.isReadableBy
import com.echoledger.mobile.notify.Notifications
import com.echoledger.mobile.ui.design.BarIcon
import com.echoledger.mobile.ui.design.ButtonKind
import com.echoledger.mobile.ui.design.EchoButton
import com.echoledger.mobile.ui.design.EchoEmptyState
import com.echoledger.mobile.ui.design.EchoTopBar
import com.echoledger.mobile.ui.design.UndoSnackbar
import com.echoledger.mobile.ui.design.tabular
import com.echoledger.mobile.util.AppClock
import java.time.Instant
import java.time.ZoneId
import java.time.format.DateTimeFormatter
import java.util.Locale
import kotlinx.coroutines.delay

/** Calls waiting for their choice (Transcribe, Save audio only or Delete), summed up in one line (since 1.3.2: one card instead of a row per call). */
object WaitingSummary {
    /** "4 calls waiting · oldest Oct 30 · 2:18 total" ("1 call waiting · Oct 30 · 0:36"; of another year "Oct 30 2026"). */
    fun line(waiting: List<LocalRecording>, zone: ZoneId = ZoneId.systemDefault()): String {
        if (waiting.isEmpty()) return ""
        val oldest = waiting.mapNotNull { runCatching { Instant.parse(it.startedAt) }.getOrNull() }.minOrNull()
        val day = oldest?.atZone(zone)?.let { it.format(DateTimeFormatter.ofPattern(AppClock.withYear("MMM d", it), Locale.ENGLISH)) }
        val total = formatDuration(waiting.sumOf { it.durationMs }).ifEmpty { "0:00" }
        val count = if (waiting.size == 1) "1 call waiting" else "${waiting.size} calls waiting"
        return listOfNotNull(count, day?.let { if (waiting.size == 1) it else "oldest $it" }, "$total total").joinToString(" · ")
    }
}

/**
 * The Library's, the Calls view's and Activity's one slim line for the calls still waiting for a decision (since v1.5:
 * no big card; only "Ask me" calls not decided yet, or calls left from before, wait).
 */
@Composable
fun WaitingSummaryCard(waiting: List<LocalRecording>, onReview: () -> Unit, modifier: Modifier = Modifier) {
    if (waiting.isEmpty()) return
    val c = LocalEchoColors.current
    val type = LocalEchoType.current
    Row(
        modifier.fillMaxWidth().padding(horizontal = Space.screen, vertical = Space.s1).clip(RoundedCornerShape(Radius.field))
            .clickable(role = Role.Button, onClickLabel = "Review the calls waiting", onClick = onReview)
            .padding(start = Space.s1, top = Space.s1, bottom = Space.s1, end = 0.dp),
        verticalAlignment = Alignment.CenterVertically
    ) {
        Icon(Icons.Rounded.HourglassTop, contentDescription = null, tint = c.textMuted, modifier = Modifier.size(16.dp))
        Spacer(Modifier.width(Space.s2))
        Text(
            WaitingSummary.line(waiting),
            style = type.labelM.tabular(),
            color = c.textMuted,
            modifier = Modifier.weight(1f)
        )
        EchoButton("Review", onReview, kind = ButtonKind.Text)
    }
}

/**
 * Waiting for you (since 1.3.2): every call waiting for its choice, each with its title, client and language, and Save
 * all as audio only / Delete all for the lot (the copy deck's words since 2.0.5). Delete all can be undone for 8 seconds
 * before anything is deleted.
 */
@Composable
fun WaitingScreen(vm: MainViewModel, onBack: () -> Unit) {
    val context = androidx.compose.ui.platform.LocalContext.current
    val pending by vm.pending.collectAsState()
    val clients by vm.clients.collectAsState()
    val learn by vm.learn.collectAsState()
    val waiting = pending.filter { it.state == "pending_decision" }
    var discarding by remember { mutableStateOf<List<String>>(emptyList()) }
    LaunchedEffect(Unit) { vm.reloadLocal() }
    LaunchedEffect(discarding) {
        if (discarding.isEmpty()) return@LaunchedEffect
        delay(UNDO_MS)
        discarding.forEach { vm.decide(it, keep = false) }
        discarding = emptyList()
    }
    val shown = waiting.filterNot { it.id in discarding }
    // What the buttons for all of them work on: a recording of somebody else is decided on its own card alone.
    val settings by vm.settings.collectAsState()
    val own = shown.filter { it.isReadableBy(settings.reader) }
    Box(Modifier.fillMaxSize()) {
        Column(Modifier.fillMaxSize()) {
            EchoTopBar(
                "Waiting for you",
                large = false,
                navigation = { BarIcon(Icons.AutoMirrored.Rounded.ArrowBack, "Back", onBack, tint = LocalEchoColors.current.text) }
            )
            if (shown.isEmpty()) {
                EchoEmptyState(
                    Icons.Rounded.HourglassTop,
                    "Nothing waiting",
                    body = "Calls waiting for Transcribe, Save audio only or Delete appear here."
                )
                return@Column
            }
            Text(
                WaitingSummary.line(shown),
                style = LocalEchoType.current.labelM.tabular(),
                color = LocalEchoColors.current.textMuted,
                modifier = Modifier.padding(horizontal = Space.screen)
            )
            // P-110: when both don't fit (a small phone, large text), Delete all goes under Save all, never cut to "Del".
            if (own.isNotEmpty()) {
                FlowRow(
                    Modifier.padding(horizontal = Space.screen, vertical = Space.s3),
                    horizontalArrangement = Arrangement.spacedBy(Space.s2),
                    verticalArrangement = Arrangement.spacedBy(Space.s2)
                ) {
                    EchoButton(androidx.compose.ui.res.stringResource(com.echoledger.mobile.R.string.cc_save_audio_all), {
                        own.forEach { vm.decide(it.id, keep = true, title = it.title, transcribe = false) }
                    })
                    EchoButton(
                        androidx.compose.ui.res.stringResource(com.echoledger.mobile.R.string.v2_act_discard_all),
                        // A call whose own Delete is already counting down stays on its way out.
                        { discarding = discarding + own.map { it.id } },
                        kind = ButtonKind.Secondary
                    )
                }
            }
            Column(Modifier.weight(1f).verticalScroll(rememberScrollState()).padding(bottom = 96.dp)) {
                shown.forEach { rec ->
                    val someoneElses = !rec.isReadableBy(settings.reader)
                    // Each card stays with its call: what is typed in one never stands in another when the list changes.
                    key(rec.id) {
                        KeepDiscardCard(
                            // A call left to choose again says why (2.0.5): its Delete was lost, or not done yet.
                            whenText = com.echoledger.mobile.ui.v2.live.whyWaiting(context, rec, someoneElses)?.let { words ->
                                "${formatWhen(rec.startedAt).orEmpty()} · " + androidx.compose.ui.res.stringResource(words)
                            } ?: formatWhen(rec.startedAt),
                            title = Notifications.decisionText(rec, null),
                            app = SourceApp.from(rec.sourceApp),
                            language = rec.language,
                            onLanguage = { vm.setPendingLanguage(rec.id, it) },
                            onKeep = { title -> vm.decide(rec.id, keep = true, title = title, transcribe = true) },
                            onDiscard = { discarding = discarding + rec.id },
                            onSaveAudio = { title -> vm.decide(rec.id, keep = true, title = title, transcribe = false) },
                            question = learn?.takeIf { it.recordingId == rec.id }?.question,
                            onAnswer = { vm.answerLearn(it) },
                            typedTitle = rec.title,
                            onTitle = { vm.setPendingTitle(rec.id, it) },
                            clients = clients,
                            clientId = rec.clientId,
                            onClient = { vm.setPendingClient(rec.id, it) },
                            someoneElses = someoneElses
                        )
                    }
                }
            }
        }
        if (discarding.isNotEmpty()) {
            UndoSnackbar(
                if (discarding.size == 1) "Deleting 1 call" else "Deleting ${discarding.size} calls",
                onUndo = { discarding = emptyList() },
                modifier = Modifier.align(Alignment.BottomCenter).padding(Space.screen).padding(bottom = 80.dp),
                // Closing it (× or a swipe, since v1.6.1) means "go ahead": the calls are discarded now.
                onDismiss = {
                    discarding.forEach { vm.decide(it, keep = false) }
                    discarding = emptyList()
                }
            )
        }
    }
}

/** Delete and Delete all wait this long for Undo: the phone's one time for a call's Undo ([CallUndo]). */
private const val UNDO_MS = CallUndo.MS
