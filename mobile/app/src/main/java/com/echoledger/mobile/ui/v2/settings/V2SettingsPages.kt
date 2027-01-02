package com.echoledger.mobile.ui.v2.settings

import android.content.Intent
import android.provider.Settings
import androidx.compose.foundation.background
import androidx.compose.foundation.focusable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.input.KeyboardType
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.compose.LifecycleEventEffect
import com.echoledger.mobile.R
import com.echoledger.mobile.core.Activity
import com.echoledger.mobile.core.NotifyCategory
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.notify.Notifications
import com.echoledger.mobile.ui.manualPayments
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoGroupCard
import com.echoledger.mobile.ui.v2.components.EchoRadio
import com.echoledger.mobile.ui.v2.components.EchoSectionHeader
import com.echoledger.mobile.ui.v2.components.EchoSegmented
import com.echoledger.mobile.ui.v2.components.EchoSettingRow
import com.echoledger.mobile.ui.v2.components.EchoSwitch
import com.echoledger.mobile.ui.v2.components.EchoTextField
import com.echoledger.mobile.ui.v2.components.EchoToastResult
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.UiFlags
import com.echoledger.mobile.ui.v2.shell.v2Text
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import kotlinx.coroutines.launch

/**
 * A setting a search result jumped to: scrolled to (and kept in view while its page fills in), drawn on the accent's
 * soft fill (static; nothing moves), and focused, so TalkBack starts there (the computer's reveal focuses the row too).
 */
@Composable
fun Modifier.highlightedIf(on: Boolean): Modifier {
    if (!on) return this
    val focus = remember { FocusRequester() }
    LaunchedEffect(focus) { runCatching { focus.requestFocus() } }
    return broughtIntoViewIf(true, setting = true)
        .background(EchoV2.colors.accentSoft)
        .semantics { this[Highlighted] = true }
        .focusRequester(focus)
        .focusable()
}

/** Marks the setting a search result lit (tests find it by this; TalkBack reads nothing new). */
val Highlighted = androidx.compose.ui.semantics.SemanticsPropertyKey<Boolean>("Highlighted")

/**
 * Appearance: the theme (System, Light, Dark), Wallpaper colours, the phone's font, Library swipes, Text size and App language (both
 * applied across the v2 screens, their sheets, dialogs and menus included), and Switch back to classic while v2 is on.
 */
@Composable
fun AppearancePage(
    settings: AppSettings,
    update: ((AppSettings) -> AppSettings) -> Unit,
    flags: UiFlags,
    onSwitchToClassic: (Boolean) -> Unit,
    highlight: String?,
    onBack: () -> Unit,
    modifier: Modifier = Modifier,
    /** Signed in: the language is the account's, so a choice goes to the server (every device), never "as on the phone". */
    onAccountLanguage: (String) -> Unit = {},
    /** Opens Settings › Bottom bar; null while `sidebar_custom` is off (no row). */
    onBottomBar: (() -> Unit)? = null
) {
    // Light, Dark, System: the account sheet's order (DES-08).
    val modes = com.echoledger.mobile.ui.v2.shell.AccountSheetThemes
    SettingsPageFrame(stringResource(R.string.v2_set_page_appearance), onBack, modifier, id = "appearance") {
        Column(Modifier.highlightedIf(highlight == "appearance.theme")) {
            EchoSectionHeader(stringResource(R.string.v2_set_theme))
            EchoSegmented(
                options = listOf(
                    stringResource(R.string.v2_set_value_light),
                    stringResource(R.string.v2_set_value_dark),
                    stringResource(R.string.v2_set_value_system)
                ),
                selectedIndex = modes.indexOf(settings.themeMode).takeIf { it >= 0 } ?: modes.lastIndex,
                onSelect = { i -> update { it.copy(themeMode = modes[i]) } },
                modifier = Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8)
            )
        }
        EchoGroupCard {
            // Wallpaper colours (Android 12 and later), a classic setting kept here for parity: it changes the classic
            // screens only, and the redesigned ones keep EchoLedger's own colours (its hint says so).
            if (android.os.Build.VERSION.SDK_INT >= android.os.Build.VERSION_CODES.S) {
                EchoSwitch(
                    checked = settings.dynamicColour,
                    onCheckedChange = { on -> update { it.copy(dynamicColour = on) } },
                    label = stringResource(R.string.v2_set_item_appearance_wallpaper),
                    supporting = stringResource(R.string.v2_set_wallpaper_help),
                    modifier = Modifier.highlightedIf(highlight == "appearance.wallpaper")
                )
            }
            EchoSwitch(
                checked = settings.phoneFont,
                onCheckedChange = { on -> update { it.copy(phoneFont = on) } },
                label = stringResource(R.string.v2_set_phone_font),
                supporting = stringResource(R.string.v2_set_phone_font_help),
                modifier = Modifier.highlightedIf(highlight == "appearance.font")
            )
            EchoSwitch(
                checked = settings.librarySwipes,
                onCheckedChange = { on -> update { it.copy(librarySwipes = on) } },
                label = stringResource(R.string.v2_set_swipes),
                supporting = stringResource(R.string.v2_set_swipes_help),
                modifier = Modifier.highlightedIf(highlight == "appearance.swipes")
            )
        }
        onBottomBar?.let { open ->
            // The bar's tabs as they are now, in order (2.0.0-cg).
            val words = com.echoledger.mobile.ui.v2.shell.barWords()
            val names = com.echoledger.mobile.ui.v2.shell.BottomBar.tabs(settings.phoneTabs)
                .mapNotNull(com.echoledger.mobile.ui.v2.shell.V2Tab::of)
                .joinToString(stringResource(R.string.v2_chp_list_sep)) { words.getValue(it) }
            EchoGroupCard {
                com.echoledger.mobile.ui.v2.components.EchoSettingRow(
                    stringResource(R.string.v2_bar_title),
                    subtitle = names,
                    onClick = open,
                    lineModifier = Modifier.highlightedIf(highlight == "appearance.bottom_bar")
                )
            }
        }
        Column(Modifier.highlightedIf(highlight == "appearance.textsize")) {
            EchoSectionHeader(stringResource(R.string.v2_set_item_appearance_textsize))
            Text(
                stringResource(R.string.v2_set_textsize_help),
                style = EchoV2.type.caption,
                color = EchoV2.colors.textSecondary,
                modifier = Modifier
                    .padding(horizontal = EchoTokens.Layout.pagePaddingMobile)
                    .padding(bottom = EchoTokens.Space.s8)
            )
            EchoGroupCard {
                listOf(
                    "smaller" to R.string.v2_set_textsize_smaller,
                    "system" to R.string.v2_set_textsize_system,
                    "larger" to R.string.v2_set_textsize_larger,
                    "largest" to R.string.v2_set_textsize_largest
                ).forEach { (key, words) ->
                    EchoRadio(selected = settings.textSize == key, onClick = {
                        update { it.copy(textSize = key) }
                    }, label = stringResource(words))
                }
            }
        }
        AppLanguageChoice(settings, update, onAccountLanguage, Modifier.highlightedIf(highlight == "appearance.language"))
        if (flags.offersClassicSwitch) {
            com.echoledger.mobile.ui.v2.shell.SwitchBackToClassic { onSwitchToClassic(true) }
        }
        PageReset("appearance", stringResource(R.string.v2_set_page_appearance), update)
    }
}

/**
 * App language, its heading and its choices in one card: Appearance's, and the Profile section's while signed in
 * (UX-11). Signed in it is the account's language (the same on every device): English or Urdu, never the phone's.
 */
@Composable
fun AppLanguageChoice(
    settings: AppSettings,
    update: ((AppSettings) -> AppSettings) -> Unit,
    onAccountLanguage: (String) -> Unit,
    modifier: Modifier = Modifier
) {
    Column(modifier) {
        EchoSectionHeader(stringResource(R.string.v2_set_item_appearance_language))
        val signedIn = settings.paired
        val shown = com.echoledger.mobile.ui.v2.shell.AppLook.choice(settings)
        EchoGroupCard {
            listOfNotNull(
                ("system" to R.string.v2_set_language_system).takeIf { !signedIn },
                "en" to R.string.v2_set_language_en,
                "ur" to R.string.v2_set_language_ur
            ).forEach { (key, words) ->
                EchoRadio(selected = shown == key, onClick = {
                    if (signedIn) onAccountLanguage(key) else update { it.copy(appLanguage = key) }
                }, label = stringResource(words))
            }
        }
    }
}

/**
 * Notifications: activity notifications; quiet hours with the hours they cover (From and To while on); each kind of
 * notification on or off, with Test and its sound and vibration in Android; Reset to defaults. Every control of today's
 * page (AppearanceNotificationsParityTest).
 */
@Composable
fun NotificationsPage(
    settings: AppSettings,
    update: ((AppSettings) -> AppSettings) -> Unit,
    highlight: String?,
    onBack: () -> Unit,
    modifier: Modifier = Modifier
) {
    SettingsPageFrame(stringResource(R.string.v2_set_page_notifications), onBack, modifier, id = "notifications") {
        EchoGroupCard(Modifier.padding(top = EchoTokens.Space.s8)) {
            EchoSwitch(
                checked = settings.activityNotifications,
                onCheckedChange = { on -> update { it.copy(activityNotifications = on) } },
                label = stringResource(R.string.v2_set_item_notifications_activity),
                supporting = stringResource(R.string.v2_set_activity_help),
                modifier = Modifier.highlightedIf(highlight == "notifications.activity")
            )
            EchoSwitch(
                checked = settings.quietHours,
                onCheckedChange = { on -> update { it.copy(quietHours = on) } },
                label = stringResource(R.string.v2_set_item_notifications_quiet),
                supporting = stringResource(R.string.v2_set_quiet_help, settings.quietFrom, settings.quietTo),
                modifier = Modifier.highlightedIf(highlight == "notifications.quiet")
            )
        }
        if (settings.quietHours) QuietHours(settings, update)
        NotificationKinds(settings, update)
        PageReset("notifications", stringResource(R.string.v2_set_page_notifications), update)
    }
}

/**
 * From and To of quiet hours, as 24-hour times; a time is saved once it reads as one. Four digits get their ":" here
 * ([quietTime]), so a keyboard without one still works.
 */
@Composable
private fun QuietHours(settings: AppSettings, update: ((AppSettings) -> AppSettings) -> Unit) {
    var from by remember(settings.quietFrom) { mutableStateOf(settings.quietFrom) }
    var to by remember(settings.quietTo) { mutableStateOf(settings.quietTo) }
    val bad = stringResource(R.string.v2_ntf_quiet_bad)
    Row(
        Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8),
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
    ) {
        EchoTextField(
            from,
            {
                from = quietTime(it)
                if (Activity.parseHhmm(from) != null) update { s -> s.copy(quietFrom = from) }
            },
            label = stringResource(R.string.v2_ntf_quiet_from),
            error = bad.takeIf { Activity.parseHhmm(from) == null },
            keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Ascii),
            modifier = Modifier.weight(1f)
        )
        EchoTextField(
            to,
            {
                to = quietTime(it)
                if (Activity.parseHhmm(to) != null) update { s -> s.copy(quietTo = to) }
            },
            label = stringResource(R.string.v2_ntf_quiet_to),
            error = bad.takeIf { Activity.parseHhmm(to) == null },
            keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Ascii),
            modifier = Modifier.weight(1f)
        )
    }
}

/** "22:00". */
private const val HHMM = 5

/** What was typed in a quiet-hours time: "2230" reads as "22:30"; anything else as typed, at most five characters. */
internal fun quietTime(typed: String): String {
    val t = typed.trim()
    return if (t.length == 4 && t.all(Char::isDigit)) t.substring(0, 2) + ":" + t.substring(2) else t.take(HHMM)
}

/** Plan & payments' name and line; the Google Play build sells nothing, so there they speak of the plan only. */
private fun planKindWords(): Pair<Int, Int> = if (manualPayments) {
    R.string.v2_ntf_plan_payments to R.string.v2_ntf_plan_payments_help
} else {
    R.string.v2_ntf_plan to R.string.v2_ntf_plan_help
}

/** A kind of notification's name and line, in the screen's language. */
private fun kindWords(category: NotifyCategory): Pair<Int, Int> = when (category) {
    NotifyCategory.RECORDING -> R.string.v2_ntf_recording to R.string.v2_ntf_recording_help
    NotifyCategory.TRANSCRIPTION -> R.string.v2_ntf_transcription to R.string.v2_ntf_transcription_help
    NotifyCategory.ENHANCEMENT -> R.string.v2_ntf_enhancement to R.string.v2_ntf_enhancement_help
    NotifyCategory.UPLOADS -> R.string.v2_ntf_uploads to R.string.v2_ntf_uploads_help
    NotifyCategory.READINESS -> R.string.v2_ntf_readiness to R.string.v2_ntf_readiness_help
    NotifyCategory.SHARING -> R.string.v2_ntf_sharing to R.string.v2_ntf_sharing_help
    NotifyCategory.ACCOUNT -> R.string.v2_ntf_account to R.string.v2_ntf_account_help
    NotifyCategory.USAGE -> R.string.v2_ntf_usage to R.string.v2_ntf_usage_help
    NotifyCategory.PLAN_PAYMENTS -> planKindWords()
    NotifyCategory.STORAGE -> R.string.v2_ntf_storage to R.string.v2_ntf_storage_help
    NotifyCategory.LIVE_TRANSLATE -> R.string.v2_ntf_live_translate to R.string.v2_ntf_live_translate_help
    NotifyCategory.UPDATES -> R.string.v2_ntf_updates to R.string.v2_ntf_updates_help
    NotifyCategory.OTHER -> R.string.v2_ntf_other to R.string.v2_ntf_other_help
}

/**
 * Each kind of notification: on or off (Recording is always on), Test, and its sound and vibration in Android's own
 * page. The switch and Android agree (P-133): off here takes the kind's channel away; a kind off in Android shows off
 * here (checked again on coming back), and switching it on opens Android's page for it, where only the person can.
 */
@Composable
private fun NotificationKinds(settings: AppSettings, update: ((AppSettings) -> AppSettings) -> Unit) {
    val c = EchoV2.colors
    val context = LocalContext.current
    val toasts = LocalEchoToasts.current
    val scope = rememberCoroutineScope()
    var looked by remember { mutableIntStateOf(0) }
    LifecycleEventEffect(Lifecycle.Event.ON_RESUME) { looked++ }
    fun open(intent: Intent) = runCatching { context.startActivity(intent.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)) }
    val allowFirst = stringResource(R.string.v2_ntf_allow_first)
    val openSettings = stringResource(R.string.v2_ntf_open_settings)
    EchoSectionHeader(stringResource(R.string.v2_ntf_kinds))
    NotifyCategory.entries.forEachIndexed { index, category ->
        val (titleRes, lineRes) = kindWords(category)
        val title = stringResource(titleRes)
        val on = category.key !in settings.notifyOff
        val androidOn = remember(looked, on) { Notifications.channelOn(context, category) }
        // One card per kind: its Test and Sound buttons (and any warning) sit under its own card, never inside it.
        EchoGroupCard(Modifier.padding(top = if (index == 0) EchoTokens.Space.s0 else EchoTokens.Space.s8)) {
            if (category == NotifyCategory.RECORDING) {
                EchoSettingRow(title, subtitle = stringResource(lineRes), value = stringResource(R.string.v2_ntf_always_on))
            } else {
                EchoSwitch(
                    checked = on && androidOn,
                    onCheckedChange = { v ->
                        update { s -> s.copy(notifyOff = if (v) s.notifyOff - category.key else (s.notifyOff + category.key).distinct()) }
                        Notifications.switchKind(context, category, v)?.let(::open)
                        looked++
                    },
                    label = title,
                    supporting = stringResource(lineRes)
                )
            }
        }
        val warning = when {
            on && !androidOn -> R.string.v2_ntf_android_off
            category.critical && !on -> R.string.v2_ntf_critical_off
            else -> null
        }
        warning?.let {
            Text(
                stringResource(it),
                style = EchoV2.type.meta,
                color = c.warning,
                modifier = Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile)
            )
        }
        val testWords = stringResource(R.string.v2_ntf_test_cd, title)
        val soundWords = stringResource(R.string.v2_ntf_sound_cd, title)
        Row(
            Modifier.padding(horizontal = EchoTokens.Space.s8, vertical = EchoTokens.Space.s4),
            horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
        ) {
            EchoButton(
                stringResource(R.string.v2_ntf_test),
                {
                    if (!Notifications.test(context, category)) {
                        scope.launch {
                            if (toasts.show(allowFirst, openSettings) == EchoToastResult.Action) {
                                val page = Intent(Settings.ACTION_APP_NOTIFICATION_SETTINGS)
                                open(page.putExtra(Settings.EXTRA_APP_PACKAGE, context.packageName))
                            }
                        }
                    }
                },
                Modifier.semantics { contentDescription = testWords },
                kind = EchoButtonKind.Quiet,
                // Switched off here, nothing of this kind shows (most have no channel then): nothing to test.
                enabled = on
            )
            EchoButton(
                stringResource(if (on && !androidOn) R.string.v2_ntf_turn_on else R.string.v2_ntf_sound),
                { open(Notifications.channelSettings(context, category)) },
                Modifier.semantics { contentDescription = soundWords },
                kind = EchoButtonKind.Quiet,
                // Nor any sound to set while it is off here.
                enabled = on
            )
        }
    }
}

/**
 * "Reset to defaults" at the end of a page whose choices have defaults (as today's pages): it asks first, then puts only
 * that page's choices back (SettingsReset; picked apps, games and words stay) and says so. [first]: what has to go well
 * before it (App lock's unlock).
 */
@Composable
fun PageReset(page: String, title: String, update: ((AppSettings) -> AppSettings) -> Unit, first: ((reset: () -> Unit) -> Unit)? = null) {
    val group = when (page) {
        "appearance", "notifications", "lock", "language" -> com.echoledger.mobile.core.SettingsGroup.General
        "voice" -> com.echoledger.mobile.core.SettingsGroup.VoiceNotes
        "calls", "mic", "captions" -> com.echoledger.mobile.core.SettingsGroup.Calls
        "games" -> com.echoledger.mobile.core.SettingsGroup.Game
        "videos" -> com.echoledger.mobile.core.SettingsGroup.Watch
        else -> null
    } ?: return
    val toasts = com.echoledger.mobile.ui.v2.shell.LocalEchoToasts.current
    val scope = androidx.compose.runtime.rememberCoroutineScope()
    val done = stringResource(R.string.v2_calls_reset_done, title)
    var confirm by androidx.compose.runtime.remember { androidx.compose.runtime.mutableStateOf(false) }
    com.echoledger.mobile.ui.v2.components.EchoButton(
        stringResource(R.string.v2_calls_reset),
        { confirm = true },
        Modifier.padding(horizontal = EchoTokens.Space.s8, vertical = EchoTokens.Space.s8),
        kind = com.echoledger.mobile.ui.v2.components.EchoButtonKind.Quiet
    )
    if (confirm) {
        com.echoledger.mobile.ui.v2.components.EchoDialog(
            title = stringResource(R.string.v2_calls_reset),
            text = stringResource(R.string.v2_calls_reset_text, title),
            confirmLabel = stringResource(R.string.v2_calls_reset_confirm),
            onConfirm = {
                confirm = false
                val reset = {
                    update { com.echoledger.mobile.core.SettingsReset.resetPage(page, group, it) }
                    scope.launch { toasts.show(done) }
                    Unit
                }
                if (first != null) first(reset) else reset()
            },
            dismissLabel = stringResource(R.string.v2_calls_reset_cancel),
            onDismiss = { confirm = false }
        )
    }
}
