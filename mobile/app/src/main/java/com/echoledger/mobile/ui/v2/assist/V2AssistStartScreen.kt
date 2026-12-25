package com.echoledger.mobile.ui.v2.assist

import android.Manifest
import android.content.pm.PackageManager
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.platform.LocalClipboardManager
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.AnnotatedString
import androidx.compose.ui.text.style.TextDirection
import androidx.compose.ui.unit.LayoutDirection
import androidx.core.content.ContextCompat
import com.echoledger.mobile.R
import com.echoledger.mobile.assist.AssistHub
import com.echoledger.mobile.ui.permissionIntent
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoStatus
import com.echoledger.mobile.ui.v2.components.EchoStatusKind
import com.echoledger.mobile.ui.v2.components.EchoTopBar
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch

/** What Live Assist's start screen shows. */
sealed interface AssistStartUi {
    /** Nothing is being recorded: Live Assist follows a recording's words. */
    data object NeedsRecording : AssistStartUi

    /** A recording runs: Start now. [problem] says why the last start did not happen; [busy]: one runs already. */
    data class CanStart(val starting: Boolean = false, val problem: String? = null, val busy: Boolean = false) : AssistStartUi

    /** This phone's session runs. [cardAllowed]: the card can show over other apps. */
    data class On(val cardAllowed: Boolean) : AssistStartUi
}

/**
 * Live Assist's start screen (the Live tab's "Start Live Assist"): on the recording under way, Start now; while a session
 * runs, show its card or end it. The consent line is shown before a start, as on the card. [onMicrophone]: the
 * microphone was refused, so Record now can't record; the way to allow it (null while nothing was refused).
 */
@Composable
fun V2AssistStartScreen(
    ui: AssistStartUi,
    onBack: () -> Unit,
    onRecord: () -> Unit,
    onStart: (endOther: Boolean) -> Unit,
    onShowCard: () -> Unit,
    onAllowCard: () -> Unit,
    onEnd: () -> Unit,
    modifier: Modifier = Modifier,
    onMicrophone: (() -> Unit)? = null
) {
    val c = EchoV2.colors
    Column(modifier.fillMaxSize().background(c.bgCanvas)) {
        EchoTopBar(stringResource(R.string.v2_assist_title), onBack = onBack)
        Column(
            Modifier
                .weight(1f)
                .verticalScroll(rememberScrollState())
                .padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s16),
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s16)
        ) {
            when (ui) {
                AssistStartUi.NeedsRecording -> {
                    Body(stringResource(R.string.v2_assist_start_intro))
                    Body(stringResource(R.string.v2_assist_start_needs_recording))
                    EchoButton(stringResource(R.string.v2_assist_start_record), onRecord, Modifier.fillMaxWidth())
                    onMicrophone?.let { open ->
                        Text(stringResource(R.string.v2_setup_why_microphone), style = EchoV2.type.body, color = c.danger)
                        EchoButton(
                            stringResource(R.string.ca_setup_mic_settings),
                            open,
                            Modifier.fillMaxWidth(),
                            kind = EchoButtonKind.Secondary
                        )
                    }
                }

                is AssistStartUi.CanStart -> {
                    Body(stringResource(R.string.v2_assist_start_intro))
                    ConsentQuote(stringResource(R.string.v2_assist_consent))
                    ui.problem?.let { Text(it, style = EchoV2.type.body, color = c.danger) }
                    if (ui.busy) {
                        Body(stringResource(R.string.v2_assist_start_busy))
                        EchoButton(
                            stringResource(R.string.v2_assist_start_end_other),
                            { onStart(true) },
                            Modifier.fillMaxWidth(),
                            loading = ui.starting,
                            loadingText = stringResource(R.string.v2_assist_start_starting)
                        )
                    } else {
                        EchoButton(
                            stringResource(R.string.v2_assist_start_now),
                            { onStart(false) },
                            Modifier.fillMaxWidth(),
                            loading = ui.starting,
                            loadingText = stringResource(R.string.v2_assist_start_starting)
                        )
                    }
                }

                is AssistStartUi.On -> {
                    EchoStatus(stringResource(R.string.v2_assist_start_on), EchoStatusKind.Success)
                    Body(stringResource(R.string.v2_assist_start_on_help))
                    if (ui.cardAllowed) {
                        EchoButton(stringResource(R.string.v2_assist_start_show_card), onShowCard, Modifier.fillMaxWidth())
                    } else {
                        Body(stringResource(R.string.v2_assist_start_no_overlay))
                        EchoButton(stringResource(R.string.v2_assist_start_allow), onAllowCard, Modifier.fillMaxWidth())
                    }
                    EchoButton(
                        stringResource(R.string.v2_assist_start_end),
                        onEnd,
                        Modifier.fillMaxWidth(),
                        kind = EchoButtonKind.Secondary
                    )
                }
            }
        }
    }
}

/**
 * The line to say before a start: its label and the sentence in one tinted block, with Copy at its end (it says Copied
 * for a moment). The sentence is English in every language: laid out left to right, so its "?" stays at
 * the end, in the system face, as on the card.
 */
@Composable
private fun ConsentQuote(consent: String) {
    val c = EchoV2.colors
    val clipboard = LocalClipboardManager.current
    var copied by remember { mutableStateOf(false) }
    LaunchedEffect(copied) {
        if (copied) {
            delay(COPIED_MS)
            copied = false
        }
    }
    val shape = RoundedCornerShape(EchoTokens.Phone.cardRadius)
    Column(
        Modifier
            .fillMaxWidth()
            .clip(shape)
            .background(c.accentSoft, shape)
            .padding(start = EchoTokens.Space.s16, end = EchoTokens.Space.s8, top = EchoTokens.Space.s12)
            .testTag(START_CONSENT_TAG),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)
    ) {
        Text(stringResource(R.string.v2_assist_consent_label), style = EchoV2.type.label, color = c.textSecondary)
        CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Ltr) {
            Text(
                consent,
                style = EchoV2.type.content(consent, EchoV2.type.body).copy(textDirection = TextDirection.Ltr),
                color = c.textPrimary,
                modifier = Modifier.fillMaxWidth().padding(end = EchoTokens.Space.s8)
            )
        }
        Box(Modifier.fillMaxWidth(), contentAlignment = Alignment.CenterEnd) {
            EchoButton(
                stringResource(if (copied) R.string.cv2_copied else R.string.v2_assist_copy),
                {
                    clipboard.setText(AnnotatedString(consent))
                    copied = true
                },
                kind = EchoButtonKind.Quiet,
                icon = if (copied) EchoIcons.Check else EchoIcons.Copy
            )
        }
    }
}

/** The start screen's consent block (pictures and tests). */
const val START_CONSENT_TAG = "assist-start-consent"

/** How long Copy says Copied. */
private const val COPIED_MS = 2_000L

@Composable
private fun Body(text: String) {
    Text(text, style = EchoV2.type.body, color = EchoV2.colors.textPrimary)
}

/**
 * The start screen on [AssistHub]: [start] asks the server (with the phone's API and the relay's pins), [cardAllowed]
 * says whether the card may show over other apps, [showCard] shows it. [onRecord] starts a recording: without the
 * microphone allowed, Record now asks for it here first. Any recording under way will do, from its first moment.
 */
@Composable
fun V2AssistStart(
    onBack: () -> Unit,
    onRecord: () -> Unit,
    start: suspend (endOther: Boolean) -> AssistHub.Start,
    cardAllowed: () -> Boolean,
    showCard: () -> Unit,
    onAllowCard: () -> Unit
) {
    val recording by AssistHub.underWay.collectAsState()
    val active by AssistHub.active.collectAsState()
    val context = LocalContext.current
    var microphoneRefused by remember { mutableStateOf(false) }
    val microphone = rememberLauncherForActivityResult(ActivityResultContracts.RequestPermission()) { granted ->
        microphoneRefused = !granted
        if (granted) onRecord()
    }
    // Refused for good, Android asks no more: this app's page in the phone's settings is the way then.
    val microphoneSettings: () -> Unit = {
        permissionIntent(context, "microphone")?.let { runCatching { context.startActivity(it) } }
    }
    var starting by remember { mutableStateOf(false) }
    var problem by remember { mutableStateOf<String?>(null) }
    var busy by remember { mutableStateOf(false) }
    val scope = rememberCoroutineScope()
    val notSetUp = stringResource(R.string.v2_assist_error_not_set_up)
    // The phone's own English sentences (Problems, the hub's fallback) in the screen's language; the server's words stay.
    val own = mapOf(
        AssistHub.NOT_STARTED to stringResource(R.string.v2_assist_not_started),
        com.echoledger.mobile.core.Problems.OFFLINE to stringResource(R.string.v2_assist_offline),
        com.echoledger.mobile.core.Problems.SERVER to stringResource(R.string.v2_assist_server),
        com.echoledger.mobile.core.Problems.SIGN_IN to stringResource(R.string.v2_vm_sign_in_first),
        com.echoledger.mobile.core.Problems.CERTIFICATE to stringResource(R.string.v2_assist_certificate)
    )
    fun said(words: String): String = own[words] ?: words
    val updateApp = stringResource(R.string.v2_assist_error_update_app)
    val cantConnect = stringResource(R.string.v2_assist_error_cant_connect)
    val captionsOff = stringResource(R.string.v2_assist_captions_off)

    val ui = when {
        active != null -> AssistStartUi.On(cardAllowed())
        recording == null -> AssistStartUi.NeedsRecording
        else -> AssistStartUi.CanStart(starting, problem, busy)
    }
    V2AssistStartScreen(
        ui = ui,
        onBack = onBack,
        onRecord = {
            if (ContextCompat.checkSelfPermission(context, Manifest.permission.RECORD_AUDIO) == PackageManager.PERMISSION_GRANTED) {
                microphoneRefused = false
                onRecord()
            } else {
                microphone.launch(Manifest.permission.RECORD_AUDIO)
            }
        },
        onStart = { endOther ->
            if (!starting) {
                starting = true
                scope.launch {
                    val result = start(endOther)
                    starting = false
                    busy = result is AssistHub.Start.Busy
                    problem = when (result) {
                        is AssistHub.Start.Started -> null.also { showCard() }
                        AssistHub.Start.NotSetUp -> notSetUp
                        is AssistHub.Start.Refused -> said(result.words)
                        is AssistHub.Start.Failed -> said(result.words)
                        AssistHub.Start.UpdateApp -> updateApp
                        AssistHub.Start.CantConnect -> cantConnect
                        AssistHub.Start.CaptionsOff -> captionsOff
                        AssistHub.Start.Busy, AssistHub.Start.NoRecording -> null
                    }
                }
            }
        },
        onShowCard = showCard,
        onAllowCard = onAllowCard,
        onEnd = AssistHub::end,
        onMicrophone = microphoneSettings.takeIf { microphoneRefused }
    )
}
