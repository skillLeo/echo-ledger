package com.echoledger.mobile.ui.v2.shell

import androidx.compose.foundation.ExperimentalFoundationApi
import androidx.compose.foundation.background
import androidx.compose.foundation.combinedClickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Icon
import androidx.compose.material3.Text
import androidx.compose.material3.minimumInteractiveComponentSize
import androidx.compose.runtime.Composable
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.style.TextOverflow
import com.echoledger.mobile.R
import com.echoledger.mobile.core.ReadyChip
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoCountBadge
import com.echoledger.mobile.ui.v2.components.EchoIconButton
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoSettingRow
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/**
 * The Record button in the middle of the bottom bar (docs/PLAN_V2_PARITY.md section 2): the accent colour, as in
 * classic. A tap records a voice note now (or stops the recording that runs); a long press opens the Record sheet.
 */
@OptIn(ExperimentalFoundationApi::class)
@Composable
fun EchoRecordButton(recording: Boolean, onTap: () -> Unit, onLongPress: () -> Unit, modifier: Modifier = Modifier) {
    val c = EchoV2.colors
    // The button keeps its fixed colours with Wallpaper colours on, as classic's Record button.
    val fixed = if (c.isDark) com.echoledger.mobile.ui.v2.theme.EchoV2Colors.Dark else com.echoledger.mobile.ui.v2.theme.EchoV2Colors.Light
    val name = stringResource(if (recording) R.string.v2_nav_stop else R.string.v2_nav_record)
    val more = stringResource(R.string.v2_nav_record_more)
    Box(
        modifier
            .size(EchoTokens.Component.recordButton)
            .background(if (recording) c.record else fixed.accent, CircleShape)
            .combinedClickable(
                role = Role.Button,
                onClickLabel = name,
                onLongClickLabel = more,
                onLongClick = onLongPress,
                onClick = onTap
            )
            .semantics { contentDescription = name },
        contentAlignment = Alignment.Center
    ) {
        Icon(if (recording) EchoIcons.Stop else EchoIcons.Mic, null, Modifier.size(EchoTokens.Icon.lg), tint = fixed.textOnAccent)
    }
}

/**
 * While a recording runs, above the bar (classic's recording strip): the dot, "Recording" and the time, and Stop; a
 * tap elsewhere opens the voice page. It alone reads the time, so nothing else redraws each second.
 */
@Composable
fun RecordingStrip(onStop: () -> Unit, onOpen: () -> Unit, modifier: Modifier = Modifier) {
    val live by com.echoledger.mobile.recording.RecordingService.live.collectAsState()
    val c = EchoV2.colors
    val recordingWords = stringResource(R.string.v2_nav_recording)
    val openWords = stringResource(R.string.v2_nav_open_recording)
    Row(
        modifier
            .fillMaxWidth()
            .heightIn(min = EchoTokens.Layout.controlTouchMin)
            .background(c.dangerSoft)
            .combinedClickable(role = Role.Button, onClickLabel = openWords, onClick = onOpen)
            .padding(start = EchoTokens.Layout.pagePaddingMobile),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
    ) {
        com.echoledger.mobile.ui.v2.components.EchoRecordingDot(live = !live.paused)
        Text(recordingWords, style = EchoV2.type.label, color = c.textPrimary)
        Text(
            "\u2066" + com.echoledger.mobile.ui.v2.components.formatClock(live.elapsedMs) + "\u2069",
            style = EchoV2.type.mono,
            color = c.textPrimary,
            modifier = Modifier.weight(1f)
        )
        EchoIconButton(EchoIcons.Stop, stringResource(R.string.v2_nav_stop), onStop)
    }
}

/** Library's "Calls: Ready" chip, as classic's header has it; nothing where this phone can't record calls. */
@Composable
fun CallsChip(chip: ReadyChip, onClick: () -> Unit, modifier: Modifier = Modifier) {
    if (chip == ReadyChip.NONE) return
    val c = EchoV2.colors
    val (words, dot) = when (chip) {
        ReadyChip.READY -> stringResource(R.string.v2_calls_ready) to c.success
        ReadyChip.NOT_READY -> stringResource(R.string.v2_calls_not_ready) to c.warning
        else -> stringResource(R.string.v2_calls_off) to c.textSecondary
    }
    Row(
        modifier
            // 48 dp to touch, however small the chip draws.
            .minimumInteractiveComponentSize()
            .background(c.bgSubtle, RoundedCornerShape(EchoTokens.Component.chipRadius))
            .combinedClickable(role = Role.Button, onClick = onClick)
            .padding(horizontal = EchoTokens.Space.s12, vertical = EchoTokens.Space.s8),
        verticalAlignment = Alignment.CenterVertically
    ) {
        Box(Modifier.size(EchoTokens.Space.s8).background(dot, CircleShape))
        Text(
            words,
            style = EchoV2.type.captionStrong,
            color = c.textPrimary,
            maxLines = 1,
            overflow = TextOverflow.Ellipsis,
            modifier = Modifier.padding(start = EchoTokens.Space.s8)
        )
    }
}

/**
 * Activity as a bell in Library's header, with Activity's one number as its badge (UX-08: the server's, up to 99, then
 * "99+"), red only when something failed, its name saying so ("Activity, 6 need you, something failed").
 */
@Composable
fun ActivityBell(bell: com.echoledger.mobile.ui.ActivityBadge.Bell, onClick: () -> Unit) {
    val count = bell.count
    val counted = if (count > 0) {
        androidx.compose.ui.res.pluralStringResource(R.plurals.v2_nav_activity_n, count, count)
    } else {
        stringResource(R.string.v2_nav_activity)
    }
    val name = if (count > 0 && bell.failed) stringResource(R.string.v2_nav_activity_failed, counted) else counted
    Box(contentAlignment = Alignment.TopStart) {
        EchoIconButton(EchoIcons.Bell, name, onClick)
        if (count > 0) {
            // Its start is fixed just past the bell's middle (on the bell's left in Urdu, mirrored), so a wider number
            // ("99+") grows outwards, away from the bell, in either direction.
            Box(Modifier.padding(start = EchoTokens.Space.s24 + EchoTokens.Space.s2, top = EchoTokens.Space.s4)) {
                EchoCountBadge(
                    count,
                    name,
                    Modifier.clearAndSetSemantics { },
                    color = if (bell.failed) EchoV2.colors.danger else EchoV2.colors.accent,
                    cap = 99
                )
            }
        }
    }
}

/** What the "New" sheet shows (v2.1 UX-15: actions only; the calls' and Live Translate's states are on the Live tab). */
class RecordSheetState(
    val liveAssist: Boolean,
    val liveTranslate: Boolean,
    /** The plan's badge when Live Translate is not in the plan (it then opens the plans). */
    val translateLocked: String?,
    /** "Storage almost full" or "Storage full" (STO-C), or null. */
    val storage: String? = null
)

/** Where the "New" sheet's rows go. */
class RecordSheetActions(
    val onRecordNow: () -> Unit,
    val onVoiceNote: () -> Unit,
    /** Import audio: the voice page's file picker, open at once. */
    val onImport: () -> Unit,
    val onLiveAssist: () -> Unit,
    val onDictation: () -> Unit,
    /** Translate a game or video: where both are, with their state (the Live tab). */
    val onTranslate: () -> Unit,
    val onLocked: () -> Unit
)

/**
 * The "New" sheet (a long press on Record, v2.1 UX-15): actions only, at most six, each also reachable without the long
 * press: Record now (the big one; a tap on Record does the same), Start Live Assist (for this person's flag), Voice note,
 * Import audio, Dictation, and Translate a game or video (or one row with the plan's badge). The auto-record switch
 * and the statuses are on the Live tab and in Settings.
 */
@Composable
fun V2RecordSheet(state: RecordSheetState, actions: RecordSheetActions, onDismiss: () -> Unit) {
    EchoBottomSheet(onDismiss = onDismiss, title = stringResource(R.string.v2_rs_title)) {
        // The rows scroll: on a narrow phone with large text they are taller than the screen.
        androidx.compose.foundation.layout.Column(
            Modifier.verticalScroll(androidx.compose.foundation.rememberScrollState())
        ) { V2RecordSheetBody(state, actions, onDismiss) }
    }
}

/** The sheet's rows (also drawn on their own in tests and pictures). */
@Composable
fun V2RecordSheetBody(state: RecordSheetState, actions: RecordSheetActions, onDismiss: () -> Unit) {
    fun go(run: () -> Unit) = {
        onDismiss()
        run()
    }
    EchoButton(
        stringResource(R.string.v2_rs_record_now),
        go(actions.onRecordNow),
        Modifier
            .padding(horizontal = EchoTokens.Layout.pagePaddingMobile)
            .fillMaxWidth()
            .heightIn(min = EchoTokens.Component.bigButtonHeight),
        icon = EchoIcons.Mic
    )
    Text(
        stringResource(R.string.v2_rs_record_now_help),
        style = EchoV2.type.caption,
        color = EchoV2.colors.textSecondary,
        modifier = Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8)
    )
    state.storage?.let { words ->
        androidx.compose.foundation.layout.Row(
            Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile).padding(bottom = EchoTokens.Space.s8),
            verticalAlignment = Alignment.CenterVertically,
            horizontalArrangement = androidx.compose.foundation.layout.Arrangement.spacedBy(EchoTokens.Space.s8)
        ) {
            androidx.compose.material3.Icon(EchoIcons.Storage, null, Modifier.size(EchoTokens.Icon.sm), tint = EchoV2.colors.warning)
            Text(words, style = EchoV2.type.caption, color = EchoV2.colors.textPrimary)
        }
    }
    // Live Assist, the interview and meeting coach, is the first of the rows (for this person's flag).
    if (state.liveAssist) {
        // Start Call Assistant, or Get help on this call while a call is recorded and no assistant is on it (the hub's and
        // the notification's words, by the start screen's one condition).
        val inCall = com.echoledger.mobile.ui.v2.assistant.helpOnCallOffered()
        EchoSettingRow(
            stringResource(if (inCall) R.string.ca_help_on_call else R.string.v2_rs_start_assist),
            icon = EchoIcons.Assist,
            onClick = go(actions.onLiveAssist)
        )
    }
    EchoSettingRow(stringResource(R.string.v2_rs_voice_note), icon = EchoIcons.VoiceNote, onClick = go(actions.onVoiceNote))
    EchoSettingRow(stringResource(R.string.v2_rs_import), icon = EchoIcons.Upload, onClick = go(actions.onImport))
    // The same icons as the Live tab's rows: the mic is Voice note's alone.
    EchoSettingRow(stringResource(R.string.v2_rs_dictation), icon = EchoIcons.Transcribe, onClick = go(actions.onDictation))
    if (state.liveTranslate || state.translateLocked != null) {
        EchoSettingRow(
            stringResource(R.string.v2_rs_translate_any),
            subtitle = state.translateLocked.takeIf { !state.liveTranslate },
            icon = EchoIcons.Translate,
            onClick = go(if (state.liveTranslate) actions.onTranslate else actions.onLocked)
        )
    }
}

/**
 * The person (their initials, their name for "Account, <name>", and their picture while they have one) and what their
 * avatar opens, the account sheet, for every main screen's top bar; [tip]: the avatar's first-run tip while it shows.
 */
class AccountEntry(
    val initials: String,
    val name: String? = null,
    val avatarUrl: String? = null,
    val avatarVersion: Long? = null,
    val tip: AvatarTipUi? = null,
    val onOpen: () -> Unit
)

val LocalAccountEntry = androidx.compose.runtime.staticCompositionLocalOf<AccountEntry?> { null }

/** The avatar's accessibility name (DES-08): "Account, <name>", or "Account" until the name is known. */
@Composable
fun accountLabel(name: String?): String =
    if (name.isNullOrBlank()) stringResource(R.string.v2_account) else stringResource(R.string.v2_account_named, name)

/**
 * More on the main screens' top bars (`sidebar_custom`): the tabs that are not on the bottom bar, and Edit bottom bar.
 * [count] is Activity's number while Activity is off the bar (0 otherwise), [countName] what it says ("More, 6 need you"),
 * [failed] whether something failed (the number red, as the bell's).
 */
data class MoreEntry(val count: Int, val countName: String?, val failed: Boolean = false, val onOpen: () -> Unit)

/** Given by the shell on its main screens while `sidebar_custom` is on; null elsewhere (no dots). */
val LocalMoreEntry = androidx.compose.runtime.staticCompositionLocalOf<MoreEntry?> { null }

/**
 * More's dots, just before the avatar at the top end of a main screen (as WhatsApp's ⋮), opening the sheet of the tabs
 * not on the bar. They carry Activity's number while Activity is off the bar, but where the bell beside them already
 * does ([counted] false). Nothing without [LocalMoreEntry].
 */
@Composable
fun MoreTabsButton(counted: Boolean = true) {
    val entry = LocalMoreEntry.current ?: return
    val name = entry.countName?.takeIf { counted && entry.count > 0 }
    Box(contentAlignment = Alignment.TopStart) {
        EchoIconButton(EchoIcons.More, name ?: stringResource(R.string.v2_bar_more), entry.onOpen)
        if (name != null) {
            // As the bell's, a little further out, and ringed in the top bar's colour: clear of the dots at any text size.
            Box(Modifier.padding(start = EchoTokens.Space.s24 + EchoTokens.Space.s4, top = EchoTokens.Space.s4)) {
                EchoCountBadge(
                    entry.count,
                    name,
                    Modifier.clearAndSetSemantics { },
                    color = if (entry.failed) EchoV2.colors.danger else EchoV2.colors.accent,
                    cap = 99,
                    ring = EchoV2.colors.bgCanvas
                )
            }
        }
    }
}

/**
 * The avatar at the top right of a main screen, after More's dots ([MoreTabsButton], [counted] as there): it opens the
 * account sheet. Nothing outside the shell.
 */
@Composable
fun AccountButton(counted: Boolean = true) {
    MoreTabsButton(counted)
    val entry = LocalAccountEntry.current ?: return
    AccountAvatarButton(entry.initials, entry.name, entry.onOpen, avatarUrl = entry.avatarUrl, avatarVersion = entry.avatarVersion)
}

/**
 * A top bar's avatar: the person's picture, or their initials on their colour (also while a picture fails to load), in
 * a 48 dp touch target named "Account, <name>".
 */
@Composable
fun AccountAvatarButton(
    initials: String,
    name: String?,
    onClick: () -> Unit,
    modifier: Modifier = Modifier,
    avatarUrl: String? = null,
    avatarVersion: Long? = null
) {
    val words = accountLabel(name)
    Box(
        modifier
            .size(EchoTokens.Layout.controlTouchMin)
            .combinedClickable(role = Role.Button, onClick = onClick)
            .semantics { contentDescription = words },
        contentAlignment = Alignment.Center
    ) {
        if (avatarVersion != null) {
            com.echoledger.mobile.ui.v2.account.AccountAvatar(
                name,
                avatarUrl,
                avatarVersion,
                com.echoledger.mobile.account.AvatarCache.personOf(avatarUrl, "me"),
                Modifier.testTag(ACCOUNT_AVATAR_TAG),
                size = HEADER_AVATAR
            )
        } else {
            PersonAvatar(initials, Modifier.testTag(ACCOUNT_AVATAR_TAG).size(HEADER_AVATAR))
        }
        // The avatar's first-run tip (UX-19), under it, on whichever main screen shows it.
        LocalAccountEntry.current?.tip?.let { AvatarTipBubble(it) }
    }
}

/** The avatar in a top bar (DES-08: 32 dp, inside the 48 dp touch target). */
private val HEADER_AVATAR = EchoTokens.Space.s32

/** The top bar avatar's circle, for tests. */
const val ACCOUNT_AVATAR_TAG = "account-avatar"
