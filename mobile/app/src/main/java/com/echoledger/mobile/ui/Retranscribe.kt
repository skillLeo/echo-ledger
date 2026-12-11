package com.echoledger.mobile.ui

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.FilterChip
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import com.echoledger.mobile.R
import com.echoledger.mobile.core.Languages
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.ui.design.BannerKind
import com.echoledger.mobile.ui.design.InlineBanner
import com.echoledger.mobile.ui.design.TextButton
import com.echoledger.mobile.ui.v2.library.ImproveAnnouncer
import com.echoledger.mobile.ui.v2.library.ImproveLines
import com.echoledger.mobile.ui.v2.library.ImproveTracker
import com.echoledger.mobile.ui.v2.library.improveFailedWords
import com.echoledger.mobile.ui.v2.library.improvingWords
import kotlinx.coroutines.launch

/** Which version of the transcript the recording screen shows: the newest (the default) or the previous one. */
enum class TranscriptVersion { CURRENT, PREVIOUS }

/** The previous version's transcript id, once it is ready to read; null when the recording has only one version. */
internal fun previousVersionId(item: LibraryItem): String? =
    item.transcript?.alternateTranscriptId?.takeIf { item.transcript.alternateStatus == "completed" }

internal const val ENGLISH_ONLY_WARNING =
    "This recording has Urdu in it. English only makes the engine translate the Urdu into English. Choose UR to keep every word, or tap Re-transcribe anyway."

/** The classic page's transcript, for tests (a stable tag, so copy changes do not break them). */
const val TRANSCRIPT_TAG = "session-transcript"

/**
 * Under the player: Current / Previous (when the recording has two versions) and "Re-transcribe as…", which asks
 * for the language (null = Auto). The current transcript stays until the new one is ready (since v1.2); since RTX-01
 * [onRetranscribe] starts an Improve, whose line above the transcript says how far it is.
 */
@Composable
internal fun RetranscribeRow(
    item: LibraryItem,
    version: TranscriptVersion,
    onVersion: (TranscriptVersion) -> Unit,
    onRetranscribe: suspend (String?) -> Unit
) {
    val scope = rememberCoroutineScope()
    var asking by remember(item.id) { mutableStateOf(false) }
    Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(6.dp)) {
        if (previousVersionId(item) != null) {
            FilterChip(
                selected = version == TranscriptVersion.CURRENT,
                onClick = { onVersion(TranscriptVersion.CURRENT) },
                label = { Text("Current") }
            )
            val previous = item.transcript?.alternateLanguage?.let { " (${Languages.label(it)})" }.orEmpty()
            FilterChip(
                selected = version == TranscriptVersion.PREVIOUS,
                onClick = { onVersion(TranscriptVersion.PREVIOUS) },
                label = { Text("Previous$previous") }
            )
        }
        Spacer(Modifier.weight(1f))
        TextButton(onClick = { asking = true }) { Text("Re-transcribe as…") }
    }
    if (asking) {
        var chosen by remember(item.id) { mutableStateOf(Languages.canonical(item.language)) }
        // English only on a recording with Urdu in it is said once (the engine would translate the Urdu).
        var warned by remember(item.id) { mutableStateOf(false) }
        val risk = chosen == "en" && Languages.englishOnlyRisk(item.transcript?.finalLanguage, item.transcript?.preview)
        AlertDialog(
            onDismissRequest = { asking = false },
            title = { Text("Re-transcribe as") },
            text = {
                Column(verticalArrangement = Arrangement.spacedBy(10.dp)) {
                    LanguageChips(chosen) { chosen = it }
                    if (risk && warned) {
                        Text(ENGLISH_ONLY_WARNING, color = Brand.Warning, fontSize = 13.sp)
                    }
                    Text("The current transcript stays until the new one is ready.", color = Brand.Muted, fontSize = 13.sp)
                }
            },
            confirmButton = {
                TextButton(onClick = {
                    if (risk && !warned) {
                        warned = true
                        return@TextButton
                    }
                    asking = false
                    scope.launch { onRetranscribe(chosen) }
                }) { Text(if (risk && warned) "Re-transcribe anyway" else "Re-transcribe") }
            },
            dismissButton = { TextButton(onClick = { asking = false }) { Text("Cancel") } }
        )
    }
}

/**
 * The Improve line on the classic page (RTX-01), in the new page's words and its neutral style: a quick transcript offers
 * Improve (in the recording's own [language]); while it runs, how far it is with Cancel; then "Better transcript ready",
 * or that it failed, why, and Try again. TalkBack hears the start and the end only.
 */
@Composable
internal fun ClassicImproveLine(line: ImproveLines.Line?, improver: ImproveTracker, language: String?, modifier: Modifier = Modifier) {
    val scope = rememberCoroutineScope()
    var busy by remember { mutableStateOf(false) }
    fun once(action: suspend () -> Unit) {
        if (busy) return
        busy = true
        scope.launch {
            action()
            busy = false
        }
    }
    val starting = stringResource(R.string.v2_rec_starting)
    // With no line left (a Cancel that worked over a transcript that is not a quick one), no room: TalkBack's sentence only.
    Column(if (line == null) Modifier else modifier) {
        when (line) {
            null -> Unit

            ImproveLines.Line.Quick -> InlineBanner(
                stringResource(R.string.v2_rec_quick),
                action = if (busy) starting else stringResource(R.string.v2_rec_improve),
                onAction = { once { improver.start(language, null) } }
            )

            is ImproveLines.Line.Running -> InlineBanner(
                improvingWords(line.progress, improver.cancelProblem),
                action = stringResource(R.string.v2_rec_improve_cancel).takeIf { line.cancellable },
                onAction = { once { improver.cancel() } },
                // Only Cancel stops it: a tap on the line by the way does not.
                onClick = null
            )

            ImproveLines.Line.Done -> InlineBanner(stringResource(R.string.v2_rec_improved))

            is ImproveLines.Line.Failed -> InlineBanner(
                improveFailedWords(line.reason),
                kind = BannerKind.Warning,
                action = when {
                    !ImproveLines.retryable(line.reason) -> null
                    busy -> starting
                    else -> stringResource(R.string.v2_rec_improve_again)
                },
                onAction = { once { improver.again() } }
            )
        }
        // After the line, so a swipe reads the line first.
        ImproveAnnouncer(line, improver.stopped)
    }
}
