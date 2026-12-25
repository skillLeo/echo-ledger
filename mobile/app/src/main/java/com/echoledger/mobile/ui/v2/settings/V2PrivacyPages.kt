package com.echoledger.mobile.ui.v2.settings

import android.content.Intent
import android.provider.Settings
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.ProgressBarRangeInfo
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.progressBarRangeInfo
import androidx.compose.ui.semantics.semantics
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.compose.LifecycleEventEffect
import com.echoledger.mobile.R
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.data.LimitDto
import com.echoledger.mobile.data.StorageDto
import com.echoledger.mobile.ui.LocalUnlockPrompter
import com.echoledger.mobile.ui.LockAfter
import com.echoledger.mobile.ui.LockNow
import com.echoledger.mobile.ui.Method
import com.echoledger.mobile.ui.REASON_NO_SCREEN_LOCK
import com.echoledger.mobile.ui.REASON_SECURITY_UPDATE
import com.echoledger.mobile.ui.lockAvailability
import com.echoledger.mobile.ui.rememberUnlockPrompter
import com.echoledger.mobile.ui.v2.components.EchoBanner
import com.echoledger.mobile.ui.v2.components.EchoBannerKind
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoCheckbox
import com.echoledger.mobile.ui.v2.components.EchoGroupCard
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoRadio
import com.echoledger.mobile.ui.v2.components.EchoSectionHeader
import com.echoledger.mobile.ui.v2.components.EchoSettingRow
import com.echoledger.mobile.ui.v2.components.EchoSkeletonBlock
import com.echoledger.mobile.ui.v2.components.EchoSwitch
import com.echoledger.mobile.ui.v2.library.daysWords
import com.echoledger.mobile.ui.v2.library.keepWords
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

@Composable
private fun Note(words: String, modifier: Modifier = Modifier) {
    Text(
        words,
        style = EchoV2.type.meta,
        color = EchoV2.colors.textSecondary,
        modifier = modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s4)
    )
}

/**
 * App lock (Privacy & security, IA 5.4). The lock is the phone's own screen lock (fingerprint, face, PIN, pattern or
 * password; the app keeps no PIN of its own): without one, why not and Open security settings, where the PIN is set or
 * changed (checked again on coming back). Turning the lock on asks for an unlock first and stays off if it's refused;
 * when on, Lock after and Hide content; when off, Hide recording titles on the widget. Reset to defaults asks first.
 * Every control and state of today's page (PrivacyPagesParityTest).
 */
@Composable
fun AppLockPage(
    settings: AppSettings,
    update: ((AppSettings) -> AppSettings) -> Unit,
    setWidgetHideTitles: (Boolean) -> Unit,
    highlight: String?,
    onBack: () -> Unit,
    modifier: Modifier = Modifier
) {
    val context = LocalContext.current
    var recheck by remember { mutableIntStateOf(0) }
    // A screen lock set (or removed) in the phone's settings counts as soon as the person comes back.
    LifecycleEventEffect(Lifecycle.Event.ON_RESUME) { recheck++ }
    val availability = remember(recheck) { lockAvailability(context) }
    val prompter = LocalUnlockPrompter.current ?: rememberUnlockPrompter()
    val available = availability.method != Method.None
    val on = settings.appLockEnabled && available
    var prompting by remember { mutableStateOf(false) }
    val title = stringResource(R.string.v2_set_page_lock)
    // With the lock on the widget shows no recordings, so its titles matter only while it's off.
    val widgetTitles: @Composable () -> Unit = {
        EchoSwitch(
            checked = settings.widgetHideTitles,
            onCheckedChange = setWidgetHideTitles,
            label = stringResource(R.string.v2_priv_lock_widget),
            supporting = stringResource(R.string.v2_priv_lock_widget_line),
            modifier = Modifier.highlightedIf(highlight == "lock.hide")
        )
    }
    SettingsPageFrame(title, onBack, modifier, id = "lock") {
        EchoGroupCard(Modifier.padding(top = EchoTokens.Space.s8)) {
            EchoSwitch(
                checked = on,
                onCheckedChange = { wanted ->
                    if (!wanted) {
                        update { it.copy(appLockEnabled = false) }
                    } else if (prompter != null && !prompting) {
                        prompting = true
                        prompter.prompt { ok ->
                            prompting = false
                            if (ok) update { it.copy(appLockEnabled = true) }
                        }
                    }
                },
                label = stringResource(R.string.v2_priv_lock_title),
                supporting = stringResource(R.string.v2_priv_lock_line),
                enabled = available && prompter != null,
                modifier = Modifier.highlightedIf(highlight == "lock.app")
            )
            // Off with a screen lock set: the widget's switch comes straight after, in the same card.
            if (!on && available) widgetTitles()
            // On: Lock now covers the app at once (as the desktop's), until the next unlock.
            if (on) EchoSettingRow(stringResource(R.string.v2_priv_lock_lock_now), icon = EchoIcons.Lock, onClick = LockNow::ask)
        }
        if (!available) {
            // A reason this page doesn't know yet reads as the common one: set a screen lock.
            val reason = LOCK_REASONS[availability.reason] ?: R.string.v2_priv_lock_no_screen_lock
            EchoBanner(
                stringResource(reason),
                EchoBannerKind.Warning,
                Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8),
                actionLabel = stringResource(R.string.v2_priv_lock_open_security),
                onAction = { runCatching { context.startActivity(Intent(Settings.ACTION_SECURITY_SETTINGS)) } }
            )
        }
        if (on) {
            EchoSectionHeader(stringResource(R.string.v2_priv_lock_after))
            val lockAfter = LockAfter.normalize(settings.lockAfterMs)
            val words = mapOf(
                LockAfter.IMMEDIATELY to R.string.v2_priv_lock_now,
                LockAfter.ONE_MINUTE to R.string.v2_priv_lock_1min,
                LockAfter.FIVE_MINUTES to R.string.v2_priv_lock_5min,
                LockAfter.FIFTEEN_MINUTES to R.string.v2_priv_lock_15min,
                LockAfter.ONE_HOUR to R.string.v2_priv_lock_1h
            )
            EchoGroupCard {
                LockAfter.choices.forEach { (ms, _) ->
                    EchoRadio(lockAfter == ms, { update { it.copy(lockAfterMs = ms) } }, stringResource(words.getValue(ms)))
                }
            }
            // Hiding the app's content in screenshots and Recents is Privacy & data's Block screenshots now (2.0.5).
            // Widget titles: with the lock on the widget shows no recordings, so a search for them lands on this line.
            Note(stringResource(R.string.v2_priv_lock_widget_locked), Modifier.highlightedIf(highlight == "lock.hide"))
        } else if (!available) {
            EchoGroupCard { widgetTitles() }
        }
        PageReset("lock", title, update)
    }
}

/** Why App lock can't be used, in the screen's language: each reason of [lockAvailability] by its own words. */
internal val LOCK_REASONS: Map<String, Int> = mapOf(
    REASON_NO_SCREEN_LOCK to R.string.v2_priv_lock_no_screen_lock,
    REASON_SECURITY_UPDATE to R.string.v2_priv_lock_security_update
)

/**
 * The note on screen shares and recordings (CA-A4): in a call each live-words window starts Private and has its own
 * switch; from Android 15 screenshots keep working, before a Private window blocks them while it is open (MOM-02).
 */
internal fun shareSettingsNote(): Int =
    if (com.echoledger.mobile.core.ShareGuard.detectsShares()) R.string.share_settings_note else R.string.share_settings_note_old

/** The same note on Settings v2's Privacy & data, in one or two lines (Learn more has the rest). */
internal fun shareSettingsLine(): Int =
    if (com.echoledger.mobile.core.ShareGuard.detectsShares()) R.string.v2_priv_share_note else R.string.v2_priv_share_note_old

/**
 * Privacy & data: recording consent (I understand, and the Recording notice as calls are recorded), Block screenshots of
 * EchoLedger (off by default: the app's own screens), the note on screen shares and recordings (each live-words window
 * starts Private in a call and has its own switch; the pill and the after-call card always show), and Export or delete my
 * data (on Sign-in & security, [onOpenPage]).
 */
@Composable
fun PrivacyPage(
    settings: AppSettings,
    update: ((AppSettings) -> AppSettings) -> Unit,
    highlight: String?,
    onOpenPage: (String) -> Unit,
    onBack: () -> Unit,
    modifier: Modifier = Modifier,
    /** Settings' Privacy & data (UX-11): Your data (Export, Delete my account) in the page, as on the computer. */
    yourData: (@Composable () -> Unit)? = null,
    /** "During calls, keep EchoLedger windows private" turned (V23-12): kept here and sent to the account. */
    onPrivateCalls: (Boolean) -> Unit = { v -> update { com.echoledger.mobile.core.PrivateCalls.chosen(it, v) } },
    /** Learn more under the screen-share settings: Help's guides on it; null where Help isn't there. */
    onLearnMore: (() -> Unit)? = null
) {
    SettingsPageFrame(stringResource(R.string.v2_set_page_privacy), onBack, modifier, id = "privacy") {
        Column(Modifier.highlightedIf(highlight == "privacy.consent")) {
            EchoSectionHeader(stringResource(R.string.v2_set_item_privacy_consent))
            Note(stringResource(R.string.v2_priv_consent_line))
            EchoGroupCard {
                // An acknowledgement, not a setting that turns something on: a checkbox.
                EchoCheckbox(
                    checked = settings.consentAcknowledged,
                    onCheckedChange = { v -> update { it.copy(consentAcknowledged = v) } },
                    label = stringResource(R.string.v2_priv_consent_ok)
                )
                // "Tell them you're recording" as each call recording starts (on by default).
                EchoSwitch(
                    checked = com.echoledger.mobile.core.RecordingNotice.reminds(settings),
                    onCheckedChange = { v -> update { com.echoledger.mobile.core.RecordingNotice.answer(it, remind = v) } },
                    label = stringResource(R.string.v2_rn_setting),
                    supporting = stringResource(R.string.v2_rn_setting_help),
                    modifier = Modifier.highlightedIf(highlight == "privacy.notice")
                )
            }
        }
        // Its own card: the consent heading above is for the consent switch only.
        EchoGroupCard(Modifier.padding(top = EchoTokens.Space.s24)) {
            EchoSwitch(
                checked = settings.blockScreens,
                onCheckedChange = { v -> update { it.copy(blockScreens = v) } },
                label = stringResource(R.string.cc_block_screens),
                // One line here; the deck's full sentence (cc_block_screens_help) is the guide's.
                supporting = stringResource(R.string.v2_priv_block_line),
                modifier = Modifier.highlightedIf(highlight == "privacy.block")
            )
            // Crashes and errors, scrubbed, so we can fix them (on by default; only in a build with error reports).
            EchoSwitch(
                checked = settings.errorReports,
                onCheckedChange = { v -> update { it.copy(errorReports = v) } },
                label = stringResource(R.string.v2_priv_errors),
                supporting = stringResource(R.string.v2_priv_errors_line),
                modifier = Modifier.highlightedIf(highlight == "privacy.errors")
            )
        }
        // Each window's own switch, in its header, decides for that window until it closes or the call ends (CA-A4); with
        // ca_privacy_v2 the account's switch decides how each new call's windows start (V23-12).
        Column(Modifier.highlightedIf(highlight == "privacy.share")) {
            EchoSectionHeader(stringResource(R.string.share_settings_title))
            if (settings.accountPrivateCalls != null) {
                ShareAccountSection(settings, update, onPrivateCalls)
            } else {
                Note(stringResource(shareSettingsLine()))
                ShareNotCheckedNote()
            }
            onLearnMore?.let { open ->
                EchoGroupCard(Modifier.padding(top = EchoTokens.Space.s8)) {
                    EchoSettingRow(
                        stringResource(R.string.v2_priv_learn_more),
                        subtitle = stringResource(R.string.v2_priv_learn_more_sub),
                        icon = EchoIcons.Help,
                        onClick = open,
                        lineModifier = Modifier.testTag(PRIVACY_LEARN_MORE_TAG)
                    )
                }
            }
        }
        if (yourData != null) {
            yourData()
        } else {
            EchoButton(
                stringResource(R.string.v2_priv_export),
                { onOpenPage("account") },
                Modifier.padding(horizontal = EchoTokens.Space.s8, vertical = EchoTokens.Space.s8),
                kind = EchoButtonKind.Quiet
            )
        }
    }
}

/** Privacy & data's Learn more row (tests). */
const val PRIVACY_LEARN_MORE_TAG = "privacy-learn-more"

/**
 * Storage: this person's recordings on the server ([load], `GET /api/storage`; never the server's own disk), the
 * plan's storage with its meter, how long recordings are kept (the server's retention days) and how long Trash can
 * restore them ([keepHours], the server's `trash.keep_hours`: "7 days"; whole days in days, else hours). Signed in to
 * a server that has it (STO-A), how long is the account's own choice: Keep recordings for and What to delete ([RetentionSetting]).
 */
@Composable
fun StoragePage(
    load: suspend () -> StorageDto?,
    planStorage: LimitDto?,
    keepHours: Int,
    highlight: String?,
    onBack: () -> Unit,
    modifier: Modifier = Modifier,
    /** `GET /api/v1/storage` (STO-C); null from an older server: the page as before. */
    storage: com.echoledger.mobile.data.StorageInfoDto? = null,
    /** The recordings kept on this phone because the storage is full. */
    held: com.echoledger.mobile.ui.v2.storage.HeldSummary? = null,
    onFreeUp: (() -> Unit)? = null,
    onGetMore: (() -> Unit)? = null,
    /** The plans flow Plan & usage opens; null where the person can't change it. */
    onChangePlan: (() -> Unit)? = null,
    /** `GET /api/v1/storage/addons` (2.0.0-an): the running and upcoming add-ons; null from an older server. */
    loadAddons: suspend () -> com.echoledger.mobile.data.StorageAddonsDto? = { null },
    /** The account's retention; null signed out or from an older server, which shows the plain line instead. */
    retention: com.echoledger.mobile.data.RetentionDto? = null,
    plan: com.echoledger.mobile.core.PlanState = com.echoledger.mobile.core.PlanState(),
    /** The retention as the server holds it after a change. */
    onRetention: (com.echoledger.mobile.data.RetentionDto) -> Unit = {},
    /** A choice the plan doesn't include: the plans, at the cheapest that has it. */
    onLocked: (com.echoledger.mobile.ui.FlowStart) -> Unit = {}
) {
    val res = LocalContext.current.resources
    var addons by remember { mutableStateOf<com.echoledger.mobile.data.StorageAddonsDto?>(null) }
    LaunchedEffect(Unit) { addons = runCatching { loadAddons() }.getOrNull() }
    var info by remember { mutableStateOf<StorageDto?>(null) }
    var loaded by remember { mutableStateOf(false) }
    var attempt by remember { mutableIntStateOf(0) }
    LaunchedEffect(attempt) {
        info = load()
        loaded = true
    }
    val pad = Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8)
    SettingsPageFrame(stringResource(R.string.v2_set_page_storage), onBack, modifier, id = "storage") {
        val current = info
        when {
            !loaded -> Column(pad, verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
                EchoSkeletonBlock(fraction = 0.6f)
                EchoSkeletonBlock(fraction = 0.9f)
            }

            current == null && storage == null -> EchoBanner(
                stringResource(R.string.v2_priv_storage_error),
                EchoBannerKind.Warning,
                pad,
                actionLabel = stringResource(R.string.v2_priv_storage_retry),
                onAction = {
                    loaded = false
                    attempt++
                }
            )

            // Only the person's storage answered (`GET /api/storage` did not): the space, without the recordings' lines.
            current == null -> {
                StorageSpace(storage, null, planStorage, held, highlight, onFreeUp, onGetMore, onChangePlan, addons)
            }

            else -> {
                StorageSpace(storage, current, planStorage, held, highlight, onFreeUp, onGetMore, onChangePlan, addons)
            }
        }
        // How long recordings are kept (RET-01): Keep recordings for and What to delete, else the server's line.
        if (retention != null || current != null) {
            Column(Modifier.highlightedIf(highlight == "storage.kept")) {
                EchoSectionHeader(stringResource(R.string.v2_set_item_storage_kept))
                when {
                    retention != null -> RetentionSetting(retention, plan, onRetention, onLocked, highlight)
                    current != null && current.retentionDays <= 0 -> Note(stringResource(R.string.v2_sto_saved_never))
                    current != null -> Note(stringResource(R.string.v2_priv_storage_kept, daysWords(res, current.retentionDays)))
                }
                Note(stringResource(R.string.v2_priv_storage_restore, keepWords(res, retention?.let { it.trashDays * 24 } ?: keepHours)))
            }
        }
        // The phone's safety net last, under how long recordings are kept.
        if (loaded) storage?.let { com.echoledger.mobile.ui.v2.storage.StorageSafetyNet(it) }
    }
}

/**
 * Space used (STO-C): the person's storage, its level and what uses it, this person's recordings on the server
 * ([current]), the plan, extra storage and Free up space ([storage], `GET /api/v1/storage`). From an older server, the
 * recordings with the plan's storage meter.
 */
@Composable
private fun StorageSpace(
    storage: com.echoledger.mobile.data.StorageInfoDto?,
    current: StorageDto?,
    planStorage: LimitDto?,
    held: com.echoledger.mobile.ui.v2.storage.HeldSummary?,
    highlight: String?,
    onFreeUp: (() -> Unit)?,
    onGetMore: (() -> Unit)?,
    onChangePlan: (() -> Unit)?,
    addons: com.echoledger.mobile.data.StorageAddonsDto?
) {
    Column(Modifier.highlightedIf(highlight == "storage.space")) {
        EchoSectionHeader(stringResource(R.string.v2_set_item_storage_space))
        if (storage != null) {
            com.echoledger.mobile.ui.v2.storage.StorageSections(storage, held, onFreeUp, onGetMore, onChangePlan, addons) {
                // Lit once, by the section around it.
                if (current != null) StorageRecordings(current, null, highlight = null, spaced = true)
            }
        }
    }
    if (storage == null && current != null) StorageRecordings(current, planStorage, highlight, spaced = false)
}

/**
 * This person's recordings on the server (`GET /api/storage`), and the plan's storage with its meter where the server
 * has no `GET /api/v1/storage` ([planStorage]; null when the page shows the storage above).
 */
@Composable
private fun StorageRecordings(current: StorageDto, planStorage: LimitDto?, highlight: String?, spaced: Boolean) {
    Column(Modifier.highlightedIf(highlight == "storage.space")) {
        val size = com.echoledger.mobile.core.StorageRules.size(current.recordingsBytes)
        val limit = planStorage?.limit
        EchoGroupCard(if (spaced) Modifier.padding(top = EchoTokens.Space.s12) else Modifier) {
            // The plan's storage first, with its real value on the row ("1.2 GB of 5 GB").
            if (planStorage != null && limit != null) {
                val used = planStorage.used
                EchoSettingRow(
                    stringResource(R.string.v2_priv_storage_plan),
                    value = if (used == null) {
                        stringResource(R.string.v2_priv_storage_plan_limit, com.echoledger.mobile.core.StorageRules.size(limit))
                    } else {
                        stringResource(
                            R.string.v2_priv_storage_plan_of,
                            com.echoledger.mobile.core.StorageRules.size(used),
                            com.echoledger.mobile.core.StorageRules.size(limit)
                        )
                    }
                )
            }
            EchoSettingRow(
                stringResource(R.string.v2_priv_storage_recordings),
                subtitle = if (current.recordingsCount == 1) {
                    stringResource(R.string.v2_priv_storage_one, size)
                } else {
                    stringResource(R.string.v2_priv_storage_many, size, current.recordingsCount)
                }
            )
        }
        if (planStorage != null && limit != null) {
            val meter = stringResource(R.string.v2_priv_storage_meter)
            com.echoledger.mobile.core.PlanFormat.fraction(planStorage.used, limit)?.let { Meter(it, meter) }
        }
    }
}

/** A thin meter: the used share of the plan's storage. */
@Composable
private fun Meter(used: Float, label: String) {
    val c = EchoV2.colors
    Box(
        Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8)
            .fillMaxWidth()
            .height(EchoTokens.Space.s4)
            .clip(RoundedCornerShape(EchoTokens.Radius.full))
            .background(c.bgSubtle)
            .semantics {
                contentDescription = label
                progressBarRangeInfo = ProgressBarRangeInfo(used, 0f..1f)
            }
    ) {
        Box(Modifier.fillMaxWidth(used).fillMaxHeight().background(c.accent))
    }
}
