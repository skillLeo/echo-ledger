package com.echoledger.mobile.ui.v2.assistant

import android.Manifest
import android.content.Context
import android.content.pm.PackageManager
import androidx.activity.compose.BackHandler
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.ProgressBarRangeInfo
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.progressBarRangeInfo
import androidx.compose.ui.semantics.semantics
import androidx.core.content.ContextCompat
import com.echoledger.mobile.R
import com.echoledger.mobile.assist.CallCapture
import com.echoledger.mobile.assist.SetupResult
import com.echoledger.mobile.assist.SetupSide
import com.echoledger.mobile.assist.SetupTally
import com.echoledger.mobile.recording.CaptureHealth
import com.echoledger.mobile.recording.Levels
import com.echoledger.mobile.ui.permissionIntent
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoCard
import com.echoledger.mobile.ui.v2.components.EchoGroupCard
import com.echoledger.mobile.ui.v2.components.EchoSectionHeader
import com.echoledger.mobile.ui.v2.components.EchoStatus
import com.echoledger.mobile.ui.v2.components.EchoStatusKind
import com.echoledger.mobile.ui.v2.components.EchoTopBar
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CoroutineStart
import kotlinx.coroutines.Job
import kotlinx.coroutines.launch

/** Where Check my setup is. */
sealed interface CheckStep {
    data object Idle : CheckStep

    data object Running : CheckStep

    /** Ended, by itself or by Stop ([SetupResult.stopped]). */
    data class Done(val result: SetupResult) : CheckStep

    /** The microphone could not be opened. */
    data object Failed : CheckStep
}

/**
 * Check my setup on the phone (V23-27, the desktop's page): up to 20 seconds of the microphone's level as a meter, then
 * whether the person is heard, with the plain fix; and whether calls record the other side on their own track (the
 * phone can't hear them outside a call), with call capture's Setup when it isn't on. Waits while something records: the
 * check needs the microphone to itself. Nothing is recorded, kept or sent, and no minutes are used.
 */
@Composable
fun SetupCheckScreen(
    capture: CallCapture,
    recording: Boolean,
    onBack: () -> Unit,
    onOpenSetup: () -> Unit,
    modifier: Modifier = Modifier,
    /** The microphone's levels (RMS 0-1) about every 100 ms, until cancelled or [SetupTally.LONGEST_SECONDS] are up. */
    record: (suspend (onLevel: (Float) -> Unit) -> Unit)? = null,
    /** Where it starts (pictures and tests): a run in progress shows [firstLevel]. */
    first: CheckStep = CheckStep.Idle,
    firstLevel: Float = 0f
) {
    val context = LocalContext.current
    val c = EchoV2.colors
    val scope = rememberCoroutineScope()
    val listen: suspend (onLevel: (Float) -> Unit) -> Unit = record ?: { onLevel ->
        CaptureHealth.record(context, null, SetupTally.LONGEST_SECONDS) { onLevel(it) }
    }
    var step by remember { mutableStateOf(first) }
    var level by remember { mutableFloatStateOf(firstLevel) }
    val run = remember { CheckRun() }
    BackHandler(onBack = onBack)

    fun start() {
        run.reader?.cancel()
        val tally = SetupTally()
        run.stopped = false
        step = CheckStep.Running
        scope.launch {
            var failed = false
            // Known as the run's before it reads, so a level that ends it (enough heard) finds it.
            val reader = launch(start = CoroutineStart.LAZY) {
                failed = try {
                    listen { rms ->
                        level = rms
                        val enough = synchronized(tally) {
                            tally.look(rms)
                            tally.enough
                        }
                        if (enough) run.reader?.cancel()
                    }
                    false
                } catch (e: CancellationException) {
                    false
                } catch (e: Exception) {
                    true
                }
            }
            run.reader = reader
            reader.start()
            reader.join()
            if (run.reader !== reader) return@launch
            run.reader = null
            level = 0f
            step = if (failed) CheckStep.Failed else CheckStep.Done(synchronized(tally) { tally.result(capture, run.stopped) })
        }
    }

    val mic = rememberLauncherForActivityResult(ActivityResultContracts.RequestPermission()) { granted ->
        if (granted) start() else step = CheckStep.Done(SetupResult(SetupSide.Nothing, capture))
    }

    Column(modifier.fillMaxSize().background(c.bgCanvas).testTag(SETUP_CHECK_TAG)) {
        EchoTopBar(stringResource(R.string.ca_setup_title), onBack = onBack)
        Column(Modifier.weight(1f).verticalScroll(rememberScrollState())) {
            val margin = Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile)
            Text(
                stringResource(if (recording) R.string.ca_setup_after else R.string.ca_setup_line),
                style = EchoV2.type.body,
                color = c.textSecondary,
                modifier = margin
            )
            // Each card names its side in its title ("You: heard", "The other side: ready"), as the desktop's: no labels above.
            YouCard(step, level, recording, margin.padding(top = EchoTokens.Space.s16)) {
                context.startActivity(permissionIntent(context, "microphone") ?: return@YouCard)
            }
            ThemCard(capture, margin.padding(top = EchoTokens.Space.s12), onOpenSetup)
            Verdict(step, capture, margin.padding(top = EchoTokens.Space.s16))
        }
        Box(Modifier.fillMaxWidth().padding(EchoTokens.Layout.pagePaddingMobile)) {
            when (step) {
                CheckStep.Running -> EchoButton(stringResource(R.string.ca_setup_stop), {
                    run.stopped = true
                    run.reader?.cancel()
                }, Modifier.fillMaxWidth().testTag(SETUP_CHECK_BUTTON_TAG), kind = EchoButtonKind.Secondary)

                else -> EchoButton(
                    stringResource(if (step == CheckStep.Idle) R.string.ca_setup_check else R.string.ca_setup_again),
                    { if (micAllowed(context)) start() else mic.launch(Manifest.permission.RECORD_AUDIO) },
                    Modifier.fillMaxWidth().testTag(SETUP_CHECK_BUTTON_TAG),
                    enabled = !recording
                )
            }
        }
    }
}

/** The run under way: its reader (Stop cancels it), and whether Stop ended it. */
private class CheckRun {
    @Volatile var reader: Job? = null

    @Volatile var stopped = false
}

private fun micAllowed(context: Context) =
    ContextCompat.checkSelfPermission(context, Manifest.permission.RECORD_AUDIO) == PackageManager.PERMISSION_GRANTED

/**
 * The person's side: what was heard, the meter while it runs, and the plain fix. While something records and no check has
 * run, it has nothing to ask yet: no meter and no "say a few words" (the line above says it waits for the recording).
 */
@Composable
private fun YouCard(step: CheckStep, level: Float, recording: Boolean, modifier: Modifier, onMicSettings: () -> Unit) {
    val c = EchoV2.colors
    val me = (step as? CheckStep.Done)?.result?.me
    val waiting = recording && step == CheckStep.Idle
    EchoCard(modifier) {
        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
            val title = when (me) {
                SetupSide.Heard -> R.string.ca_setup_you_heard
                SetupSide.Quiet -> R.string.ca_setup_you_quiet
                SetupSide.Nothing -> R.string.ca_setup_you_nothing
                null -> R.string.ca_setup_you
            }
            Text(stringResource(title), style = EchoV2.type.bodyStrong, color = c.textPrimary, modifier = Modifier.weight(1f))
            when {
                step == CheckStep.Running -> EchoStatus(stringResource(R.string.ca_setup_checking), EchoStatusKind.Accent)
                me == SetupSide.Heard -> EchoStatus(stringResource(R.string.ca_setup_done), EchoStatusKind.Success)
                me != null || step == CheckStep.Failed -> EchoStatus(stringResource(R.string.ca_setup_needs_fix), EchoStatusKind.Warning)
            }
        }
        // The meter while it can move: before and during a run (after it, the words say what it found).
        if (me == null && step != CheckStep.Failed && !waiting) {
            Meter(stringResource(R.string.ca_setup_level), if (step == CheckStep.Running) Levels.meter(level) else 0f)
        }
        val tip = when {
            step == CheckStep.Failed -> R.string.ca_setup_failed
            me == SetupSide.Quiet -> R.string.ca_setup_quiet_tip
            me == SetupSide.Nothing -> R.string.ca_setup_nothing_tip
            me == SetupSide.Heard || waiting -> null
            else -> R.string.ca_setup_say
        }
        tip?.let { Text(stringResource(it), style = EchoV2.type.body, color = c.textSecondary) }
        if (me == SetupSide.Nothing) {
            EchoButton(stringResource(R.string.ca_setup_mic_settings), onMicSettings, kind = EchoButtonKind.Secondary)
        }
    }
}

/** The other side: whether calls record them on their own track, and Setup when call capture isn't on. */
@Composable
private fun ThemCard(capture: CallCapture, modifier: Modifier, onOpenSetup: () -> Unit) {
    val c = EchoV2.colors
    val (title, tip) = when (capture) {
        CallCapture.Ready -> R.string.ca_setup_them_ready to R.string.ca_setup_them_ready_tip
        CallCapture.NeedsSetup -> R.string.ca_setup_them_setup to R.string.ca_setup_them_setup_tip
        CallCapture.OneTrack -> R.string.ca_setup_them_one to R.string.ca_setup_them_one_tip
    }
    EchoCard(modifier.testTag(SETUP_CHECK_THEM_TAG)) {
        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
            Text(stringResource(title), style = EchoV2.type.bodyStrong, color = c.textPrimary, modifier = Modifier.weight(1f))
            when (capture) {
                CallCapture.Ready -> EchoStatus(stringResource(R.string.ca_setup_done), EchoStatusKind.Success)
                CallCapture.NeedsSetup -> EchoStatus(stringResource(R.string.ca_setup_needs_fix), EchoStatusKind.Warning)
                CallCapture.OneTrack -> EchoStatus(stringResource(R.string.ca_setup_tip), EchoStatusKind.Neutral)
            }
        }
        Text(stringResource(tip), style = EchoV2.type.body, color = c.textSecondary)
        if (capture == CallCapture.NeedsSetup) {
            EchoButton(stringResource(R.string.ca_setup_open_capture), onOpenSetup, kind = EchoButtonKind.Secondary)
        }
    }
}

/** What the check found, in one line under both sides; said as it comes. */
@Composable
private fun Verdict(step: CheckStep, capture: CallCapture, modifier: Modifier) {
    val result = (step as? CheckStep.Done)?.result ?: return
    val c = EchoV2.colors
    val ready = result.me == SetupSide.Heard && capture == CallCapture.Ready
    // One track can't be fixed: with the person heard, that alone is no fix to make before the call.
    val fine = ready || (result.me == SetupSide.Heard && capture == CallCapture.OneTrack)
    Column(modifier.semantics { liveRegion = LiveRegionMode.Polite }, verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)) {
        if (result.stopped) Text(stringResource(R.string.ca_setup_stopped), style = EchoV2.type.body, color = c.textSecondary)
        Text(
            stringResource(
                when {
                    ready -> R.string.ca_setup_ready
                    fine -> R.string.ca_setup_ready_one
                    else -> R.string.ca_setup_fix
                }
            ),
            style = EchoV2.type.bodyStrong,
            color = if (fine) c.textPrimary else c.warning
        )
    }
}

/** A level as a bar in the accent: [level] 0-1, named for TalkBack. */
@Composable
private fun Meter(label: String, level: Float) {
    val c = EchoV2.colors
    Box(
        Modifier
            .fillMaxWidth()
            .height(EchoTokens.Space.s8)
            .clip(RoundedCornerShape(EchoTokens.Space.s4))
            .background(c.bgSubtle)
            .semantics {
                contentDescription = label
                progressBarRangeInfo = ProgressBarRangeInfo(level.coerceIn(0f, 1f), 0f..1f)
            }
    ) {
        Box(Modifier.fillMaxWidth(level.coerceIn(0f, 1f)).fillMaxHeight().background(c.accent))
    }
}

/**
 * The hub's Your setup (V23-27, the desktop's row): Check my setup, what it takes, and Check; while something records,
 * that it waits for the end (the check needs the microphone to itself).
 */
@Composable
internal fun YourSetup(recording: Boolean, onCheck: () -> Unit) {
    val c = EchoV2.colors
    EchoSectionHeader(stringResource(R.string.ca_setup_section))
    EchoGroupCard(Modifier.testTag(YOUR_SETUP_TAG), radius = EchoTokens.Phone.cardRadius) {
        Row(
            Modifier.fillMaxWidth().padding(EchoTokens.Space.s16),
            verticalAlignment = Alignment.CenterVertically,
            horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
        ) {
            Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)) {
                Text(stringResource(R.string.ca_setup_title), style = EchoV2.type.bodyStrong, color = c.textPrimary)
                val line = stringResource(if (recording) R.string.ca_setup_after else R.string.ca_setup_row)
                Text(line, style = EchoV2.type.content(line, EchoV2.type.meta), color = c.textSecondary)
            }
            EchoButton(stringResource(R.string.ca_setup_check), onCheck, kind = EchoButtonKind.Secondary, enabled = !recording)
        }
    }
}

const val SETUP_CHECK_TAG = "assistant-setup-check"
const val SETUP_CHECK_BUTTON_TAG = "assistant-setup-check-button"
const val SETUP_CHECK_THEM_TAG = "assistant-setup-check-them"
const val YOUR_SETUP_TAG = "assistant-your-setup"
