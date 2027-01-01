package com.echoledger.mobile.core

import com.echoledger.mobile.data.ApiJson
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.dictation.DictationText
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.put

/**
 * Settings as a portable JSON file (B19), same envelope as the desktop app. Only the preferences listed in [PORTABLE]
 * travel: never the device token or the pairing (server, pins, device), the lock (a lock is switched on by unlocking
 * once), consent (given in person) or anything the server decides.
 */
object SettingsTransfer {
    const val FORMAT = "echoledger-settings"
    const val VERSION = 1

    /** The largest file we are willing to read. */
    const val MAX_BYTES = 256 * 1024

    val PORTABLE: Set<String> = setOf(
        // Library swipes on or off (Appearance) go to another phone with the rest of the preferences.
        "librarySwipes",
        "autoRecordArmed",
        "widgetHideTitles",
        // Game and Watch translate (since v1.3): the choices travel; box spots are fractions of the screen.
        "liveTranslate",
        "captionsEnabled",
        "micSource",
        "decisionTimeout",
        "afterShare",
        "decisionTimeoutChosen",
        "undecidedKeepHours",
        "afterCall",
        "afterEachCall",
        "whenToAsk",
        // The recording notice is a preference: it goes with the others (whether it was asked is this phone's own).
        "recordingNotice",
        "skipCallsShorterThanS",
        "autoRecordApps",
        "extraCallApps",
        "captionsDuringCalls",
        "recordingKbps",
        "captionStyle",
        "farSideWarning",
        "inputDevice",
        "transcriptionLanguage",
        "dictationMode",
        "dictationCleanup",
        "dictationSounds",
        "dictationReplacements",
        "dictationSnippets",
        "activityNotifications",
        "quietHours",
        "quietFrom",
        "quietTo",
        "notifyOff"
    )

    /**
     * Kept on this phone: the pairing and everything tied to this server, the lock, consent, the wizard flag, the
     * look (theme and wallpaper colours follow this phone, like the desktop's theme) and recording SIM phone calls
     * (switched on on the phone itself, with its call-log permission).
     */
    val NOT_PORTABLE: Set<String> = setOf(
        // What the server says for this person (since 2.0.0), and when this phone saved the Free plan's key (v1.8.1).
        "uiFlags",
        "uiClassic",
        "uiDesign",
        "trashKeepHours",
        "relayPins",
        // How to reach support, from the server's config (since 2.1).
        "support",
        "ownKeySavedAt",
        "phoneCalls",
        // The Phone app's own recordings belong to this phone (since v1.8).
        "phoneAppImport",
        "deletePhoneAppCopy",
        // The small after-call bar needs this phone's overlay permission (v2.1).
        "afterCallBar",
        // How often this phone opened the app and showed the Record hint and the avatar's tip (v2.1).
        "appOpens",
        "recordHintShows",
        "recordHintDone",
        "avatarTipShows",
        "avatarTipDone",
        // The Record tile was offered after this phone's first recording, or added to its Quick Settings (v2.1).
        "recordedOnce",
        "recordTileAnswered",
        "whatsNewSeen",
        // The Live Assist card's last answer style and thinking level (1.9.0-s), as on the computer: kept where they
        // were chosen.
        "assistHintLevel",
        "assistThinking",
        "cardChoicesReset",
        // "Help on every call automatically" starts a paid assistant by itself: turned on on each phone, never by a file.
        "assistEveryCall",
        // Where the control pill sits belongs to this phone's screen.
        "pillEdge",
        "pillY",
        "pillYLandscape",
        "pillDot",
        "serverUrl",
        "pins",
        "deviceId",
        "signIns",
        "deviceName",
        "clientId",
        "serverApiVersion",
        "markerTags",
        "unsureStyle",
        "unsureThreshold",
        "unsureNote",
        "consentAcknowledged",
        "appLockEnabled",
        "lockAfterMs",
        "secureScreen",
        "blockScreens",
        // Send error reports is this phone's own: a file from another phone never turns reports on (or off).
        "errorReports",
        // Hide live words, in either form, is this phone's own (2.1, MOM-02): what it does and its first value depend on
        // the Android version (on Android 14 and older it blocks screenshots), so a file from another phone never sets it.
        "screenShareMode",
        "hideLiveWords",
        // Which rule this phone's Hide live words was read with.
        "liveWordsRule",
        "liveWordsTurnedOff",
        // The account's "During calls, keep EchoLedger windows private" follows the account, never a file (V23-12).
        "accountPrivateCalls",
        "privateCallsPending",
        "privateCallsMigrated",
        "privateCallsNotice",
        // The bottom bar's tabs follow the account (`phone_tabs`), never a file.
        "phoneTabs",
        "phoneTabsPending",
        "sidebarVersion",
        "callChoiceHintShown",
        "recordingNoticeAsked",
        "callChoiceStreak",
        "callChoiceStreakCount",
        "callChoiceAlwaysOffered",
        "settingsVersion",
        // Whether this phone's own settings know of every sign-in it had.
        "settingsWhole",
        "onboardingDone",
        "themeMode",
        "dynamicColour",
        "phoneFont",
        "textSize",
        "appLanguage",
        // The account's own, read from the server on each phone.
        "accountLanguage",
        "avatarColor",
        "setupCardHidden",
        "recentSearches",
        // How this phone shows the Library, and what was opened on it (since v1.6).
        "libraryViews",
        "libraryOpened",
        // The Projects list's sort and Recent, each account's own on this phone (UX-09).
        "projectSorts",
        "recentProjects",
        // What the server says now, and what was closed on this phone (since v1.6).
        "serverNotices",
        "closedAnnouncements",
        // The server says what the plan allows and the role (since v1.5).
        "plan",
        // Whose waiting recordings these are (since v1.5): this phone's sign-in, never another's.
        "account"
    )

    sealed interface Result {
        data class Applied(val settings: AppSettings, val applied: Int) : Result

        data class Rejected(val reason: String) : Result
    }

    const val NOT_A_SETTINGS_FILE = "That is not an EchoLedger settings file."

    fun export(settings: AppSettings): String {
        val all = ApiJson.encodeToJsonElement(AppSettings.serializer(), settings).jsonObject
        val portable = JsonObject(all.filterKeys { it in PORTABLE })
        val doc = buildJsonObject {
            put("format", FORMAT)
            put("version", VERSION)
            put("platform", "android")
            put("settings", portable)
        }
        return PRETTY.encodeToString(JsonObject.serializer(), doc) + "\n"
    }

    /** Applies the portable values of [text] on top of [current]; values this build does not understand are skipped one by one. */
    fun import(text: String, current: AppSettings): Result {
        if (text.length > MAX_BYTES) return Result.Rejected(NOT_A_SETTINGS_FILE)
        val doc = runCatching { ApiJson.parseToJsonElement(text).jsonObject }.getOrNull() ?: return Result.Rejected(NOT_A_SETTINGS_FILE)
        if ((doc["format"] as? JsonPrimitive)?.contentOrNull != FORMAT) return Result.Rejected(NOT_A_SETTINGS_FILE)
        val incoming = doc["settings"] as? JsonObject ?: return Result.Rejected("The file has no settings.")
        var merged: JsonObject = ApiJson.encodeToJsonElement(AppSettings.serializer(), current).jsonObject
        var applied = 0
        for ((key, value) in incoming) {
            if (key !in PORTABLE) continue
            val probe = JsonObject(merged + (key to value))
            if (decode(probe) != null) {
                merged = probe
                applied++
            }
        }
        val decoded = decode(merged) ?: return Result.Rejected(NOT_A_SETTINGS_FILE)
        // A file from before 2.0.5 carries the old choices only: they arrive as the store's migration reads them.
        val settings = decoded.let {
            val afterCall = (incoming["afterCall"] as? JsonPrimitive)?.contentOrNull
            val old = afterCall?.takeIf { "afterEachCall" !in incoming }
            if (old != null) it.copy(afterEachCall = com.echoledger.mobile.calls.CallChoice.fromOld(old)) else it
        }
        val clean = settings.copy(
            captionStyle = settings.captionStyle.sanitized(),
            dictationReplacements = DictationText.cleanReplacements(settings.dictationReplacements),
            dictationSnippets = DictationText.cleanSnippets(settings.dictationSnippets),
            quietFrom = settings.quietFrom.takeIf { Activity.parseHhmm(it) != null } ?: current.quietFrom,
            quietTo = settings.quietTo.takeIf { Activity.parseHhmm(it) != null } ?: current.quietTo
        )
        return Result.Applied(clean, applied)
    }

    private fun decode(obj: JsonObject): AppSettings? =
        runCatching { ApiJson.decodeFromJsonElement(AppSettings.serializer(), obj) }.getOrNull()

    private val PRETTY = Json(ApiJson) { prettyPrint = true }
}
