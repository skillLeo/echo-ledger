package com.echoledger.mobile.data

import android.content.Context
import android.util.Base64
import androidx.datastore.preferences.core.MutablePreferences
import androidx.datastore.preferences.core.Preferences
import androidx.datastore.preferences.core.booleanPreferencesKey
import androidx.datastore.preferences.core.edit
import androidx.datastore.preferences.core.stringPreferencesKey
import androidx.datastore.preferences.preferencesDataStore
import com.echoledger.mobile.util.AppClock
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.flow.onEach
import kotlinx.serialization.Serializable
import kotlinx.serialization.builtins.ListSerializer

private val Context.dataStore by preferencesDataStore(name = "echoledger_settings")

@Serializable
data class AppSettings(
    val serverUrl: String? = null,
    val pins: List<String> = emptyList(),
    val deviceId: String? = null,
    /**
     * Counts this phone's sign-ins (since 2.0.0-p), one more at each: whose My views are is confirmed for one sign-in
     * only. The device id can't say it: the server gives the same person's same install its device again.
     */
    val signIns: Long = 0,
    val deviceName: String? = null,
    val autoRecordArmed: Boolean = false,
    val captionsEnabled: Boolean = true,
    val consentAcknowledged: Boolean = false,
    val clientId: String? = null,
    val micSource: String = "voice_communication",
    /** Require a fingerprint/face/PIN unlock when the app is opened. */
    val appLockEnabled: Boolean = false,
    /** How long the app may stay in the background before the lock engages again: 0, 60 000 or 300 000 ms. */
    val lockAfterMs: Long = 0L,
    /**
     * Until 2.0.5: while the lock was on, hide the app's content in Recents and screenshots. Folded into [blockScreens]
     * (a phone with the lock and this on reads as blocked); kept so older settings files still read.
     */
    val secureScreen: Boolean = false,
    /**
     * Settings › Privacy & data › "Block screenshots of EchoLedger" (since 2.0.5, off by default): FLAG_SECURE on the
     * app's own screens. Off, screenshots of the app are allowed at any time, also while recording.
     */
    val blockScreens: Boolean = false,
    /**
     * Settings › Privacy & data › Send error reports (on by default): crashes and errors, scrubbed, go to Sentry when the
     * build has a DSN (reports.ErrorReports, which keeps a copy for the next start).
     */
    val errorReports: Boolean = true,
    /** What the server last said about updates, an announcement and maintenance (since v1.6, P2.7). */
    val serverNotices: com.echoledger.mobile.core.ServerNotices = com.echoledger.mobile.core.ServerNotices(),
    /** The announcement texts the person closed (their hashes), the latest 20. */
    val closedAnnouncements: List<String> = emptyList(),
    /** The home-screen widget shows "WhatsApp call" instead of each recording's title (since v1.6). */
    val widgetHideTitles: Boolean = false,
    /**
     * v1.8.1 to 2.0.4, During screen sharing: "hide" (Private, the default), "black_box" (the first v1.8.1 builds) or
     * "show". Since 2.0.5 it is only read once, to give [hideLiveWords] its first value (Show is off, the others on).
     */
    val screenShareMode: String = "hide",
    /**
     * Since 2.0.5, Settings › Privacy & data › "Hide EchoLedger's live words in screen shares"
     * ([com.echoledger.mobile.core.ShareGuard]): captions, Live Assist and Live Translate are a black box in a share. Since
     * 2.1 (MOM-02) on by default from Android 15, where they carry FLAG_SECURE only while Android reports a share; off by
     * default before, where on blocks screenshots while they are open. The pill and the after-call card never carry it.
     *
     * Retired on 2026-12-19 (CA-A4): every window starts Private in each call and has its own switch. Nothing reads this
     * any more; it is kept only so settings files written before still read (and their migrations below still run).
     */
    val hideLiveWords: Boolean = com.echoledger.mobile.core.ShareGuard.defaultHideLive(),
    /**
     * Since 2.1: the switch above follows MOM-02's rule. Absent in settings stored before; on Android 14 and older those
     * read the switch as off once (it was on there only by the old default), and the next write keeps it.
     */
    val liveWordsRule: Int = 2,
    /**
     * Since 2.1: the rule above turned this phone's switch off (it was on before the update). Privacy & data says so
     * until the person puts the line away or changes the switch.
     */
    val liveWordsTurnedOff: Boolean = false,
    /**
     * "During calls, keep EchoLedger windows private" (V23-12, behind `ca_privacy_v2`): the account's `hide_live_words`
     * as this phone last read it, the default each new call's windows start with ([com.echoledger.mobile.core.PrivateCalls]);
     * null while the account keeps no choices (the flag off, or an older server): every window starts Private (CA-A4).
     */
    val accountPrivateCalls: Boolean? = null,
    /** The person turned that switch here and the server doesn't have it yet: it wins over the account's until sent. */
    val privateCallsPending: Boolean? = null,
    /** This phone did the one-time turn-on (`private_calls_migrated`), or the account said another device did. */
    val privateCallsMigrated: Boolean = false,
    /** The one-time line that the turn-on happened, until the person puts it away or turns the switch. */
    val privateCallsNotice: Boolean = false,
    /** Absent in settings stored before v1.1.1, which also reset the old default "hide content" (on) to off. */
    val settingsVersion: Int = 2,
    /**
     * These settings know of every sign-in this phone ever had: they were read whole, or there were none yet. False for the
     * defaults that stand in until they are read, and for those in the place of stored ones that nobody could read ([reader]).
     */
    val settingsWhole: Boolean = false,
    /** What happens to a recording nobody decided on within 60 s: "keep", "discard" or "wait" (same as the desktop). */
    val decisionTimeout: String = "wait",
    /** True once the user picked an option in Settings; until then the phone waits (an older stored "keep" was only the default). */
    val decisionTimeoutChosen: Boolean = false,
    /** Since 1.3.2: calls still waiting for Keep or Discard after this many hours are kept (24, 72, or 0 = never). */
    val undecidedKeepHours: Int = 24,
    /**
     * v1.5 to 2.0.4, after a call: "keep" (kept and transcribed at once) or "ask" (a small chip). Since 2.0.5 it is only
     * read once, to give [afterEachCall] its first value ([com.echoledger.mobile.calls.CallChoice.fromOld]).
     */
    val afterCall: String = "keep",
    /**
     * Since 2.0.5, Settings › Recording › After each call ([com.echoledger.mobile.calls.CallChoice]): "ask" (Ask me, the
     * default), "transcribe", "audio" or "off" (Don't record calls: automatic call recording only).
     */
    val afterEachCall: String = "ask",
    /** Since 2.0.5, When to ask (with Ask me): "after" the call (recommended, the default) or at the "start" of it. */
    val whenToAsk: String = "after",
    /**
     * Settings › Privacy & data › Recording notice ([com.echoledger.mobile.core.RecordingNotice]): "remind" (the default:
     * "Tell them you're recording" as each call recording starts) or "off".
     */
    val recordingNotice: String = "remind",
    /** The one-time question (Remind me to tell them, or I'll handle it myself) was answered on this phone. */
    val recordingNoticeAsked: Boolean = false,
    /** The after-call card has shown its first-time hint ("You can change this in Settings › After each call."). */
    val callChoiceHintShown: Boolean = false,
    /** The card's last choice ("transcribe", "audio" or "delete") and how many times in a row it was made. */
    val callChoiceStreak: String? = null,
    val callChoiceStreakCount: Int = 0,
    /** "Always do this?" was offered (once). */
    val callChoiceAlwaysOffered: Boolean = false,
    /**
     * v2.1 UX-13, Settings › After each call › "Show a small bar on screen" (off by default; needs the overlay
     * permission): a 56 dp line under the status bar beside the after-call notification.
     */
    val afterCallBar: Boolean = false,
    /** v2.1 UX-15: how many times the app was opened, and the Record hint ("Tap to record · Hold for more"). */
    val appOpens: Int = 0,
    val recordHintShows: Int = 0,
    val recordHintDone: Boolean = false,
    /**
     * v2.1 UX-19: the avatar's first-run tip ("Your account, theme and settings are here"): in how many sessions it was
     * shown, and whether it is over for good (its × or the account sheet opened).
     */
    val avatarTipShows: Int = 0,
    val avatarTipDone: Boolean = false,
    /**
     * v2.1 UX-24: a recording was finished on this phone ([recordedOnce]); after the first, the app offers the Quick
     * Settings Record tile once (Android 13+), and never again once it was answered or the tile was added
     * ([recordTileAnswered]).
     */
    val recordedOnce: Boolean = false,
    val recordTileAnswered: Boolean = false,
    /** The release whose What's New this phone has shown or skipped (v2.1: "2.1"); null before any. */
    val whatsNewSeen: String? = null,
    /** Since v1.5: automatic call recordings shorter than this are skipped (0 = never). */
    val skipCallsShorterThanS: Int = 10,
    /** The server's `api_version` ("1.1") from the last config; null for a v1 server or before the first fetch. */
    val serverApiVersion: String? = null,
    /** Per call app (`source_app` wire value): false keeps auto-record from recording it. Missing apps are on. */
    val autoRecordApps: Map<String, Boolean> = emptyMap(),
    /** Since v1.3: call apps the person added by package name (the known ones are always in the list). */
    val extraCallApps: List<String> = emptyList(),
    /** Since v1.3: open the caption panel when a call recording starts (off: the control pill only, captions one tap away). */
    val captionsDuringCalls: Boolean = false,
    /** Since v1.3: where the control pill sits: the edge (`right` / `left`) and the height as a fraction of the screen. */
    val pillEdge: String = "right",
    val pillY: Float = 0.22f,
    /** Since 2.1 (PILL-08): the pill's height in landscape, kept apart so a move there leaves the upright place as it was. */
    val pillYLandscape: Float = 0.22f,
    /** Since v1.3: the control pill shrunk to a dot. */
    val pillDot: Boolean = false,
    /** Since v1.3: Opus bitrate per side in kbps (32, 48 or 64); the recording is encoded once and uploaded as it is. */
    val recordingKbps: Int = 32,
    /** SIM phone calls (since v1.2): `off` (default), `ask` (a notification offers to record each call) or `always`. */
    val phoneCalls: String = "off",
    /**
     * Since v1.8 (0.3): with phone calls set to Always, the Phone app's own recording of each SIM call is brought in
     * after the call (Samsung's Auto record calls, other brands' call recorder). On by default; does nothing until the
     * Phone app records.
     */
    val phoneAppImport: Boolean = true,
    /** Since v1.8 (0.3): after an import, Android asks to delete the Phone app's copy. Off: its copy is never touched. */
    val deletePhoneAppCopy: Boolean = false,
    /** How the floating caption bubble looks (B4). */
    val captionStyle: CaptionStyle = CaptionStyle(),
    /** Warn when a call has not heard the other side for 30 seconds (B5). */
    val farSideWarning: Boolean = true,
    /** Bookmark tag presets from the last server config; empty = the defaults. */
    val markerTags: List<String> = emptyList(),
    /** How unsure words appear in copied text, from the console (since v1.3, plan A4). */
    val unsureStyle: String = "brackets",
    val unsureThreshold: Double = 0.5,
    val unsureNote: Boolean = true,
    /** After sharing a voice note from another app: open it in EchoLedger (`open`, default) or stay there (`stay`). */
    val afterShare: String = "open",
    /** Microphone kind for recordings made on this phone (`builtin`, `wired`, `bluetooth`, `usb`); null = automatic. */
    val inputDevice: String? = null,
    /** Language of new recordings: null (the client's or the console default, else automatic), `en`, `ur`, `hi` or `en+ur`. */
    val transcriptionLanguage: String? = null,
    /** Voice keyboard (B14): `toggle` (tap to start, tap to insert) or `push_to_talk` (hold the mic). */
    val dictationMode: String = "toggle",
    val dictationCleanup: Boolean = true,
    val dictationSounds: Boolean = true,
    val dictationReplacements: List<com.echoledger.mobile.dictation.Replacement> = emptyList(),
    val dictationSnippets: List<com.echoledger.mobile.dictation.Snippet> = emptyList(),
    /** Activity centre (B18): show new activity as notifications, except in the quiet hours (local `HH:MM`). */
    val activityNotifications: Boolean = true,
    val quietHours: Boolean = false,
    val quietFrom: String = "22:00",
    val quietTo: String = "07:00",
    /** Since v1.5 (Phase 1C): the notification categories ([com.echoledger.mobile.core.NotifyCategory] keys) switched off. */
    val notifyOff: List<String> = emptyList(),
    /** The first-run wizard has been finished or skipped (B19). Installs paired before v1.1 count as done. */
    val onboardingDone: Boolean = false,
    /** App theme (C4): `system`, `light` or `dark`. */
    val themeMode: String = "system",
    /** Use the wallpaper's colours (Material You, Android 12 and later) instead of the EchoLedger accent. */
    val dynamicColour: Boolean = false,
    /** Show text in the phone's own font instead of the bundled Inter (since v1.3; sizes always follow the phone). */
    val phoneFont: Boolean = false,
    /** The new design's text size (since 2.0): `system` (the phone's), `smaller`, `larger` or `largest`, on top of the phone's. */
    val textSize: String = "system",
    /** The new design's language (since 2.0): `system` (the phone's), `en` or `ur`. Signed in, the account's wins. */
    val appLanguage: String = "system",
    /** The account's language (`en` or `ur`) last read on this phone; spoken while signed in, also while it loads. */
    val accountLanguage: String? = null,
    /** The account's avatar colour (0-7) last read on this phone, for the initials circle (DES-08). */
    val avatarColor: Int? = null,
    /** Library rows swipe (right Pin, left Delete with Undo) in the new design; off, a row only taps and long-presses. */
    val librarySwipes: Boolean = true,
    /** The setup card at the top of the new design's Library was hidden (since 2.0); Setup & health still has it all. */
    val setupCardHidden: Boolean = false,
    /** The last five Library searches (since v1.3), newest first; this phone only. */
    val recentSearches: List<String> = emptyList(),
    /** Group by, Sort by and Density per Library view (since v1.6, Phase 1C D1/D4); this phone only. */
    val libraryViews: Map<String, com.echoledger.mobile.core.LibraryViewChoice> = emptyMap(),
    /** When each recording was last opened on this phone (ms), the latest 300, for Sort by Recently opened. */
    val libraryOpened: Map<String, Long> = emptyMap(),
    /**
     * The Projects list's sort (UX-09: `name` or `recent`) and the projects opened lately (newest first), each account's
     * own on this phone ([com.echoledger.mobile.ui.v2.workspace.ProjectList.accountKey]), as the desktop keeps them.
     */
    val projectSorts: Map<String, String> = emptyMap(),
    val recentProjects: Map<String, List<String>> = emptyMap(),
    /** Game and Watch translate (since v1.3, Phase B). */
    val liveTranslate: com.echoledger.mobile.translate.LiveTranslatePrefs = com.echoledger.mobile.translate.LiveTranslatePrefs(),
    /** The workspace plan's features and this person's role (since v1.5, from the server's config; this phone only). */
    val plan: com.echoledger.mobile.core.PlanState = com.echoledger.mobile.core.PlanState(),
    /** The account this phone signs in as (since v1.5), kept after signing out: whose waiting recordings these are ([com.echoledger.mobile.core.Owner]). */
    val account: com.echoledger.mobile.core.Owner? = null,
    /** When this phone last saved the Free plan's own key (since v1.8.1, an instant): a refused key's Retry follows it. */
    val ownKeySavedAt: String? = null,
    /** The redesigned screens' flags for this person, from the server (since 2.0.0-a); never decided on the phone. */
    val uiFlags: Map<String, Boolean> = emptyMap(),
    /** This person chose "Switch back to classic" (since 2.0.0-a). */
    val uiClassic: Boolean = false,
    /** The design switch as the server says it (since 2.0.0-g); null: an older server, the choice stays on this phone. */
    val uiDesign: com.echoledger.mobile.data.UiDesignDto? = null,
    /** The Live Assist relay host's pins from the server (`relay_pins`, since 1.9.0-g); empty: it can't connect yet. */
    val relayPins: List<String> = emptyList(),
    /**
     * The Live Assist card's answer style (`keywords` | `outline` | `full` | `natural`) and thinking level (`less` |
     * `medium` | `more`) last chosen during a call (1.9.0-s); the next call starts with them. Null: never chosen.
     */
    val assistHintLevel: String? = null,
    val assistThinking: String? = null,
    /**
     * Card v2 (CA-A2): the card's saved choices went back to Natural once with this update ([assistHintLevel] natural,
     * [assistThinking] none); absent in settings stored before, which are reset as they are read.
     */
    val cardChoicesReset: Boolean = true,
    /** "Help on every call automatically" (Call Assistant's hub): a call recorded by itself starts it, with no prep. Off unless turned on. */
    val assistEveryCall: Boolean = false,
    /** How long a deleted recording can be restored, in hours, from the server (since 2.0.0-b; 48 on an older one). */
    val trashKeepHours: Int = com.echoledger.mobile.data.TrashConfig.DEFAULT_HOURS,
    /** How to reach support outside the app (`support` in `GET /api/config`, since 2.1); null: none offered. */
    val support: com.echoledger.mobile.data.SupportDto? = null,
    /**
     * The bottom bar's tabs as the account keeps them (`phone_tabs`, behind `sidebar_custom`), or as chosen here and
     * not sent yet; null while the flag is off or before they were read ([com.echoledger.mobile.ui.v2.shell.BottomBar]).
     */
    val phoneTabs: List<String>? = null,
    /** The tabs chosen here that the server doesn't have yet: sent again after the next config read. */
    val phoneTabsPending: List<String>? = null,
    /** The sidebar `version` the tabs above were read at; a config with another one reads them again. */
    val sidebarVersion: Int? = null
) {
    /** What happens to an undecided recording: "keep", "discard" or "wait" (the default; nothing is uploaded or paid for). */
    val afterCallTimeout: String get() = if (decisionTimeoutChosen) decisionTimeout else "wait"
    val serverIsV1_1: Boolean get() = serverApiVersion != null
    val paired: Boolean get() = serverUrl != null && deviceId != null

    /**
     * The person signed in on this phone, by their server alone while their email is not known; null while nobody is. Where nobody
     * has ever been, as far as the phone surely knows, it is whoever holds it ([com.echoledger.mobile.core.Owner.NOBODY_YET]).
     */
    val reader: com.echoledger.mobile.core.Owner?
        get() = when {
            paired -> account ?: serverUrl?.let { com.echoledger.mobile.core.Owner.of(it, null) }
            settingsWhole && serverUrl == null && account == null && signIns == 0L -> com.echoledger.mobile.core.Owner.NOBODY_YET
            else -> null
        }

    /** The Opus bitrate per side actually used: one of [RECORDING_KBPS], 32 for anything else. */
    val opusBitsPerSide: Int get() = (recordingKbps.takeIf { it in RECORDING_KBPS } ?: 32) * 1000

    companion object {
        val RECORDING_KBPS = listOf(32, 48, 64)

        fun nextRecordingKbps(current: Int): Int = RECORDING_KBPS[(RECORDING_KBPS.indexOf(current) + 1).mod(RECORDING_KBPS.size)]
    }
}

/**
 * Caption bubble style (B4): text size, background opacity (40-100 %), visible lines (2, 3 or 5), position (top or
 * bottom of the screen), compact mode (colours instead of speaker labels), auto-hide after 0 / 5 / 10 / 30 s
 * without captions, and speaker colours as `#rrggbb` (null = theme colour).
 */
@Serializable
data class CaptionStyle(
    val size: String = "medium",
    val opacity: Int = 85,
    val lines: Int = 3,
    val position: String = "bottom",
    val compact: Boolean = false,
    val autoHideSeconds: Int = 0,
    val meColor: String? = null,
    val clientColor: String? = null,
    /** The captions panel's width: narrow, normal or wide (as the desktop's captions). */
    val width: String = "normal"
) {
    /** The style with each out-of-range value replaced by its default. */
    fun sanitized(): CaptionStyle {
        val d = CaptionStyle()
        return copy(
            size = size.takeIf { it in SIZES } ?: d.size,
            opacity = opacity.takeIf { it in 40..100 } ?: d.opacity,
            lines = lines.takeIf { it in LINES } ?: d.lines,
            position = position.takeIf { it in POSITIONS } ?: d.position,
            autoHideSeconds = autoHideSeconds.takeIf { it in AUTO_HIDE } ?: 0,
            meColor = meColor?.takeIf(::isHexColour),
            clientColor = clientColor?.takeIf(::isHexColour),
            width = width.takeIf { it in WIDTHS } ?: d.width
        )
    }

    /** The captions panel's width in dp on a screen [screenDp] wide, a margin kept at each side. */
    fun panelWidthDp(screenDp: Int): Int = when (width) {
        "narrow" -> minOf(screenDp - 24, 300)
        "wide" -> minOf(screenDp - 8, 640)
        else -> minOf(screenDp - 24, 440)
    }

    /** Caption text size in sp. */
    val textSp: Float get() = when (size) {
        "small" -> 13f
        "large" -> 19f
        else -> 15f
    }

    companion object {
        val SIZES = listOf("small", "medium", "large")
        val LINES = listOf(2, 3, 5)
        val POSITIONS = listOf("top", "bottom")
        val AUTO_HIDE = listOf(0, 5, 10, 30)
        val WIDTHS = listOf("narrow", "normal", "wide")

        fun isHexColour(value: String): Boolean = Regex("#[0-9a-fA-F]{6}").matches(value)
    }
}

/**
 * A sign-in that is over on this phone ([endedAt], ms) while its server still takes its [key]: kept until that server has
 * ended it too ([com.echoledger.mobile.net.SignOutWorker]), with the address and the pins it was signed in with.
 */
@Serializable
data class EndedSignIn(val serverUrl: String, val pins: List<String>, val key: String, val endedAt: Long) {
    /** Never the key, wherever this is written down. */
    override fun toString(): String = "EndedSignIn"
}

/**
 * Non-secret settings in DataStore; the device token is stored separately, encrypted with the Keystore keyset, and so are
 * the sign-ins that ended here and still have to end on their servers.
 * [onSaved] hears every settings change [update] saved (the app graph passes it to screen-share privacy).
 */
class SettingsStore(
    private val context: Context,
    private val cipher: SecretCipher,
    /** Where [latest] is kept: the app's own, so reading it never makes this store (nor opens the file). */
    private val latestValue: kotlinx.coroutines.flow.MutableStateFlow<AppSettings?> = kotlinx.coroutines.flow.MutableStateFlow(null),
    private val onSaved: (AppSettings) -> Unit = {}
) {
    private object Keys {
        val SETTINGS = stringPreferencesKey("settings_json")
        val TOKEN = stringPreferencesKey("device_token_enc")
        val ENDED = stringPreferencesKey("ended_sign_ins_enc")
        val SETUP_SEEN = booleanPreferencesKey("setup_seen")
        val LEAVING = booleanPreferencesKey("leaving")
    }

    /**
     * The settings as last read or saved, at once and without touching the store (null before the first read): what
     * draws outside the activity (the recording pill, the after-call card, the Live Assist card) starts from it.
     */
    val latest: kotlinx.coroutines.flow.StateFlow<AppSettings?> get() = latestValue

    /**
     * Writes through this store are the authority for [latest]: each is numbered inside the store's own (serialized)
     * transaction and published only if no later one was, so a slow write never puts an older value over a newer one.
     * A read publishes only until the first write has: a reader that lags can't undo a save.
     */
    private val order = Any()
    private var written = 0L
    private var published = 0L

    private fun nextWrite(): Long = synchronized(order) { ++written }

    private fun publish(write: Long, value: AppSettings) = synchronized(order) {
        if (write > published) {
            published = write
            latestValue.value = value
        }
    }

    private fun publishRead(value: AppSettings) = synchronized(order) { if (published == 0L) latestValue.value = value }

    val settings: Flow<AppSettings> = context.dataStore.data.map { it.toSettings() }.onEach { publishRead(it) }

    suspend fun current(): AppSettings = settings.first()

    suspend fun update(transform: (AppSettings) -> AppSettings) = save({}, transform)

    /** The saved token ([token]) and the settings ([transform]) change in one write. */
    private suspend fun save(token: (MutablePreferences) -> Unit, transform: (AppSettings) -> AppSettings) {
        var saved: AppSettings? = null
        var write = 0L
        context.dataStore.edit { prefs ->
            token(prefs)
            val next = transform(prefs.toSettings())
            prefs[Keys.SETTINGS] = ApiJson.encodeToString(AppSettings.serializer(), next)
            saved = next
            write = nextWrite()
        }
        saved?.let {
            publish(write, it)
            onSaved(it)
        }
    }

    /** A sign-in's token, with what [transform] saves beside it (its server, its account). */
    suspend fun saveToken(token: String, transform: (AppSettings) -> AppSettings = { it }) {
        // A new sign-in may be another account or another server: no picture of the last one is kept.
        com.echoledger.mobile.account.AvatarCache.clearAll(context)
        val enc = cipher.encrypt(token.toByteArray(), TOKEN_CONTEXT)
        save({
            // Two sign-ins at the same moment: the one whose key is here by now is over.
            if (it.secret(Keys.TOKEN, TOKEN_CONTEXT) != token) it.keepEnding()
            it[Keys.TOKEN] = Base64.encodeToString(enc, Base64.NO_WRAP)
            // Whoever is here now keeps what is on the phone: the last sign-out has nothing left to do.
            it.remove(Keys.LEAVING)
        }, transform)
    }

    /**
     * The token goes, and the device it was for, with what [transform] changes: nothing is sent until the next one is saved.
     * The sign-in it was is kept for its server ([endedSignIns]).
     */
    suspend fun dropToken(transform: (AppSettings) -> AppSettings) = save({
        it.keepEnding()
        it.remove(Keys.TOKEN)
    }) { transform(it).copy(deviceId = null) }

    suspend fun token(): String? = withToken().second

    /** The settings with the token beside them, read at once: a token never goes to the server of another sign-in. */
    suspend fun withToken(): Pair<AppSettings, String?> {
        val saved = context.dataStore.data.first()
        return saved.toSettings().also { publishRead(it) } to saved.secret(Keys.TOKEN, TOKEN_CONTEXT)
    }

    /** What is stored encrypted under [key] for [purpose]; null when there is nothing, or nothing that can be read now. */
    private fun Preferences.secret(key: Preferences.Key<String>, purpose: ByteArray): String? = this[key]?.let { enc ->
        runCatching { String(cipher.decrypt(Base64.decode(enc, Base64.NO_WRAP), purpose)) }.getOrNull()
    }

    /** The sign-ins that ended here and still have to end on their servers, the oldest first. After 90 days one is forgotten. */
    suspend fun endedSignIns(): List<EndedSignIn> {
        val all = context.dataStore.data.first().ended()
        val kept = all.filterNot { it.isOld() }
        if (kept.size < all.size) context.dataStore.edit { prefs -> prefs.keepEnded(prefs.ended().filterNot { it.isOld() }) }
        return kept
    }

    /** [signIn] has ended on its server: only it goes, whatever was kept meanwhile. */
    suspend fun forgetEnded(signIn: EndedSignIn) {
        context.dataStore.edit { prefs -> prefs.keepEnded(prefs.ended().filterNot { it.key == signIn.key }) }
    }

    private fun EndedSignIn.isOld(): Boolean = AppClock.millis() - endedAt > ENDED_KEPT_MS

    private fun Preferences.ended(): List<EndedSignIn> = secret(Keys.ENDED, ENDED_CONTEXT)
        ?.let { runCatching { ApiJson.decodeFromString(ENDED_LIST, it) }.getOrNull() }
        .orEmpty()

    private fun MutablePreferences.keepEnded(signIns: List<EndedSignIn>) {
        if (signIns.isEmpty()) {
            remove(Keys.ENDED)
            return
        }
        val newest = ApiJson.encodeToString(ENDED_LIST, signIns.takeLast(ENDED_AT_MOST))
        this[Keys.ENDED] = Base64.encodeToString(cipher.encrypt(newest.toByteArray(), ENDED_CONTEXT), Base64.NO_WRAP)
    }

    /** Before the token goes: the sign-in it is of. One that can't be read or kept now is not: signing out never fails for it. */
    private fun MutablePreferences.keepEnding() {
        val key = secret(Keys.TOKEN, TOKEN_CONTEXT) ?: return
        val settings = toSettings()
        val server = settings.serverUrl ?: return
        runCatching {
            keepEnded(ended().filterNot { it.key == key } + EndedSignIn(server, settings.pins, key, AppClock.millis()))
        }
    }

    /** A sign-out has begun here ([clearPairing]), and its second step has not ended yet ([left]). */
    suspend fun leaving(): Boolean = context.dataStore.data.first()[Keys.LEAVING] == true

    /** What the phone kept for the person beside the settings is gone too: the sign-out is over. */
    suspend fun left() {
        context.dataStore.edit { it.remove(Keys.LEAVING) }
    }

    /**
     * Signs the phone out: the token goes, its device, and what was the account's. With [signIn], the count of sign-ins as a
     * question went to the server ([AppSettings.signIns]), only while that sign-in is the one here: a 401 that comes after a
     * sign-out or another sign-in is not about what is here now. [tellServer]: the server has not ended it itself, so it is
     * kept to be ended there ([endedSignIns]). Whether the phone was signed out. This is the first step: that the second one
     * is still to come is written down with it ([leaving]).
     */
    suspend fun clearPairing(signIn: Long? = null, tellServer: Boolean = false): Boolean {
        if (signIn != null && current().signIns != signIn) return false
        // A device report sent for this account is never attached to another account's support message.
        com.echoledger.mobile.help.DeviceReports(context).clear()
        // Nor the account's pictures, nor a two-step key or recovery codes still on the clipboard.
        com.echoledger.mobile.account.AvatarCache.clearAll(context)
        com.echoledger.mobile.account.SecretClip.clearNow(context)
        // And any account page's remembered step (the two-step key and codes kept across a rotation).
        com.echoledger.mobile.account.SignOuts.happened()
        var cleared: AppSettings? = null
        var write = 0L
        context.dataStore.edit {
            val before = it.toSettings()
            // Asked again with the write: another sign-in may have been saved just now.
            if (signIn != null && before.signIns != signIn) return@edit
            if (tellServer) it.keepEnding()
            it.remove(Keys.TOKEN)
            it[Keys.LEAVING] = true
            // Signed out: the account's language, colour, private-calls switch and bottom bar go with it (the next account
            // brings its own; every window starts Private until then), and a switch or bar choice not sent yet is never
            // sent for another account. So do the words the person searched for. The sign-in count moves on too: a read
            // begun before the sign-out changes nothing after it.
            val next = before.copy(
                signIns = before.signIns + 1,
                deviceId = null,
                deviceName = null,
                accountLanguage = null,
                avatarColor = null,
                accountPrivateCalls = null,
                privateCallsPending = null,
                privateCallsMigrated = false,
                privateCallsNotice = false,
                phoneTabs = null,
                phoneTabsPending = null,
                sidebarVersion = null,
                recentSearches = emptyList()
            )
            it[Keys.SETTINGS] = ApiJson.encodeToString(AppSettings.serializer(), next)
            cleared = next
            write = nextWrite()
        }
        // Windows outside the app see the phone signed out at once (it is a write like any other).
        cleared?.let { publish(write, it) }
        return cleared != null
    }

    private fun Preferences.toSettings(): AppSettings {
        val raw = this[Keys.SETTINGS] ?: return AppSettings(settingsWhole = true)
        val parsed = runCatching { ApiJson.decodeFromString(AppSettings.serializer(), raw) }.getOrNull() ?: return AppSettings()
        // 2.4.1: older settings have no such key and are whole: since the first version a sign-out leaves its server in them.
        val whole = if (raw.contains("\"settingsWhole\"")) parsed else parsed.copy(settingsWhole = true)
        // Settings written before the wizard existed have no such key: a phone that is already paired skips it.
        val migrated = if (!raw.contains("\"onboardingDone\"") && whole.paired) whole.copy(onboardingDone = true) else whole
        // Until v1.1.1 "Hide content in Recents and screenshots" was on by default; screenshots are always allowed now
        // unless the person turns the option on themselves.
        val versioned = if (!raw.contains(
                "\"settingsVersion\""
            )
        ) {
            migrated.copy(secureScreen = false, settingsVersion = SETTINGS_VERSION)
        } else {
            migrated
        }
        // 2.0.5: the app lock's "hide content" became Block screenshots of EchoLedger. Where it was in effect (the lock
        // on and it on) screenshots stay blocked; nobody else gets a block they didn't choose.
        val unblocked = if (!raw.contains(
                "\"blockScreens\""
            )
        ) {
            versioned.copy(blockScreens = versioned.appLockEnabled && versioned.secureScreen)
        } else {
            versioned
        }
        // 2.0.5 (the owner's decision): During screen sharing became Hide EchoLedger's live words; Show is off, Private
        // ("hide", or the first v1.8.1 builds' "black_box") is on.
        val live = if (!raw.contains(
                "\"hideLiveWords\""
            )
        ) {
            unblocked.copy(hideLiveWords = unblocked.screenShareMode != "show")
        } else {
            unblocked
        }
        // 2.1 (MOM-02): on Android 14 and older Hide live words starts off, so screenshots work during calls; a phone
        // that had it on by the old default reads it as off once.
        val rule = if (!raw.contains("\"liveWordsRule\"") && !com.echoledger.mobile.core.ShareGuard.detectsShares()) {
            // Privacy & data says so where it was on: some had turned it on themselves.
            live.copy(hideLiveWords = false, liveWordsTurnedOff = live.hideLiveWords)
        } else {
            live
        }
        // Card v2 (CA-A2): the card's saved style goes back to Natural once, and a saved thinking level is dropped.
        val cardReset = if (!raw.contains("\"cardChoicesReset\"")) {
            rule.copy(assistHintLevel = "natural", assistThinking = null, cardChoicesReset = true)
        } else {
            rule
        }
        // 2.0.5: "After a call" (keep or ask) became After each call: Ask me, the default, from either (as on the desktop).
        return if (!raw.contains(
                "\"afterEachCall\""
            )
        ) {
            cardReset.copy(afterEachCall = com.echoledger.mobile.calls.CallChoice.fromOld(cardReset.afterCall))
        } else {
            cardReset
        }
    }

    private companion object {
        const val SETTINGS_VERSION = 2
        val TOKEN_CONTEXT = "echoledger.device_token".toByteArray()

        /** The sign-ins still to be ended on their servers: a key that nobody used for 90 days has run out there by itself. */
        val ENDED_CONTEXT = "echoledger.ended_sign_ins".toByteArray()
        val ENDED_LIST = ListSerializer(EndedSignIn.serializer())
        const val ENDED_AT_MOST = 5
        const val ENDED_KEPT_MS = 90 * 24 * 3_600_000L
    }
}
