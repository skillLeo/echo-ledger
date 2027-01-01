package com.echoledger.mobile.core

import com.echoledger.mobile.BuildConfig
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.data.CaptionStyle
import com.echoledger.mobile.translate.GamePrefs
import com.echoledger.mobile.translate.LiveTranslatePrefs
import com.echoledger.mobile.translate.WatchPrefs

/**
 * The panels of You (since v1.3, plan B5/C7): General, then one per mode of the Record sheet. The console and the
 * desktop app use the same names.
 */
enum class SettingsGroup(val label: String, val summary: String) {
    General("General", "This phone, look, lock, privacy, help"),
    VoiceNotes("Voice notes & files", "Sharing voice notes, the voice keyboard"),
    Calls("Calls & meetings", "Call apps, after a call, captions, microphone"),
    Game("Game translate", "Games, languages, the box, monthly budget"),
    Watch("Watch translate", "Apps, languages, subtitles")
}

/** One setting (or a card of related settings) on a group screen; [keywords] are what search also matches. */
data class SettingsEntry(val id: String, val group: SettingsGroup, val title: String, val keywords: String)

object SettingsCatalogue {
    /** Settings of call auto-record, which the Google Play build does not have (since v1.5). */
    private val CALLS_ONLY = setOf("auto-apps", "after-call")

    val entries: List<SettingsEntry> = listOf(
        SettingsEntry("appearance", SettingsGroup.General, "Appearance", "theme dark light system colours wallpaper dynamic font typeface"),
        SettingsEntry("this-phone", SettingsGroup.General, "This phone", "account server unpair name certificate pinned setup guide"),
        SettingsEntry("plan", SettingsGroup.General, "Plan & usage", "plan free pro business upgrade limits minutes devices storage price"),
        SettingsEntry("transcription-key", SettingsGroup.General, "Transcription key", "groq key free own transcription"),
        SettingsEntry("transcription", SettingsGroup.General, "Transcription", "language english urdu arabic roman view vocabulary terms"),
        SettingsEntry("client", SettingsGroup.General, "Project keyterms", "client names jargon accuracy"),
        SettingsEntry("notifications", SettingsGroup.General, "Notifications", "quiet hours bell activity alerts"),
        SettingsEntry(
            "app-lock",
            SettingsGroup.General,
            "App lock",
            "lock fingerprint face screen lock recents screenshots hide content security widget titles home screen"
        ),
        SettingsEntry("consent", SettingsGroup.General, "Privacy & consent", "consent law participants understand"),
        SettingsEntry(
            "screen-share",
            SettingsGroup.General,
            "Screenshots and screen sharing",
            "screenshot screenshots block screen share sharing recording cast meeting floating windows live words black box"
        ),
        SettingsEntry("devices", SettingsGroup.General, "Devices", "revoke paired activity audit security"),
        SettingsEntry("storage", SettingsGroup.General, "Storage and retention", "storage disk space retention deleted bin days"),
        SettingsEntry(
            "help",
            SettingsGroup.General,
            "Help & diagnostics",
            "capture test diagnostics copy support helper"
        ),
        SettingsEntry("about", SettingsGroup.General, "About", "version server export import backup settings file json"),
        SettingsEntry("after-share", SettingsGroup.VoiceNotes, "After sharing", "share whatsapp voice note file open stay notification"),
        SettingsEntry(
            "dictation",
            SettingsGroup.VoiceNotes,
            "Dictation",
            "voice keyboard push to talk hold clean up sounds replacements snippets history"
        ),
        SettingsEntry(
            "auto-apps",
            SettingsGroup.Calls,
            "Auto-record apps",
            "whatsapp zoom teams meet calls apps phone sim record samsung recordings"
        ),
        SettingsEntry(
            "after-call",
            SettingsGroup.Calls,
            "After a call",
            "keep discard wait decision timeout 60 seconds ask before saving undecided calls 24 hours 3 days never"
        ),
        SettingsEntry(
            "microphone",
            SettingsGroup.Calls,
            "Microphone",
            "source echo cancelled raw test recording permissions overlay battery helper silent far side caller names notification access"
        ),
        SettingsEntry("captions", SettingsGroup.Calls, "Captions", "live bubble overlay floating"),
        SettingsEntry("caption-style", SettingsGroup.Calls, "Caption style", "captions size lines position opacity colour compact hide"),
        SettingsEntry("game", SettingsGroup.Game, "Games and languages", "pubg codm call of duty voice chat arabic english auto start"),
        SettingsEntry("game-box", SettingsGroup.Game, "Box style", "box size lines opacity background original fade grip"),
        SettingsEntry("game-more", SettingsGroup.Game, "Privacy and budget", "budget cost dollars month profanity save session text debug"),
        SettingsEntry("watch", SettingsGroup.Watch, "Apps and languages", "youtube netflix chrome vlc films videos urdu subtitles"),
        SettingsEntry("watch-style", SettingsGroup.Watch, "Subtitle style", "subtitles size lines box offset original srt save")
    ).filter { BuildConfig.CAPTURE_HELPER || it.id !in CALLS_ONLY }

    fun inGroup(group: SettingsGroup): List<SettingsEntry> = entries.filter { it.group == group }

    /** The entries whose name, group or keywords contain every word of [query]; nothing for a blank query. */
    fun search(query: String): List<SettingsEntry> {
        val words = query.lowercase().split(' ', '\t').filter { it.isNotBlank() }
        if (words.isEmpty()) return emptyList()
        return entries.filter { entry ->
            val haystack = "${entry.title} ${entry.keywords} ${entry.group.label}".lowercase()
            words.all { haystack.contains(it) }
        }
    }
}

/**
 * "Reset this panel" (plan B5): the panel's choices go back to their defaults. What the person made or picked stays:
 * pairing, auto-record on or off, replacements and snippets, added call apps, the picked games and video apps. App lock goes
 * off only with its own page's reset, which asks for an unlock first.
 */
object SettingsReset {
    /**
     * "Reset to defaults" on one Settings page (since v1.7): only that page's choices; picked apps, games, words and the
     * pairing stay. Pages not listed reset as their old panel did.
     */
    fun resetPage(page: String, group: SettingsGroup, s: AppSettings): AppSettings {
        val d = AppSettings()
        return when (page) {
            "appearance" -> s.copy(
                themeMode = d.themeMode,
                dynamicColour = d.dynamicColour,
                phoneFont = d.phoneFont,
                textSize = d.textSize,
                appLanguage = d.appLanguage,
                librarySwipes = d.librarySwipes
            )

            "notifications" -> s.copy(
                activityNotifications = d.activityNotifications,
                quietHours = d.quietHours,
                quietFrom = d.quietFrom,
                quietTo = d.quietTo,
                notifyOff = d.notifyOff
            )

            "lock" -> s.copy(
                appLockEnabled = d.appLockEnabled,
                lockAfterMs = d.lockAfterMs,
                secureScreen = d.secureScreen,
                // Hide EchoLedger's live words lives on Privacy & data (2.0.5), so the lock's Reset leaves it alone.
                widgetHideTitles = d.widgetHideTitles
            )

            "language" -> s.copy(transcriptionLanguage = d.transcriptionLanguage)

            "calls" -> s.copy(
                decisionTimeout = d.decisionTimeout,
                decisionTimeoutChosen = d.decisionTimeoutChosen,
                afterEachCall = d.afterEachCall,
                whenToAsk = d.whenToAsk
            )

            // Microphone & audio's own choices only: SIM calls and the Phone app's recordings live on Calls & meetings.
            "mic" -> s.copy(
                recordingKbps = d.recordingKbps,
                micSource = d.micSource,
                inputDevice = d.inputDevice,
                farSideWarning = d.farSideWarning
            )

            "captions" -> s.copy(captionsEnabled = d.captionsEnabled, captionStyle = CaptionStyle())

            else -> reset(group, s)
        }
    }

    fun reset(group: SettingsGroup, s: AppSettings): AppSettings {
        val d = AppSettings()
        return when (group) {
            SettingsGroup.General -> s.copy(
                themeMode = d.themeMode,
                dynamicColour = d.dynamicColour,
                phoneFont = d.phoneFont,
                lockAfterMs = d.lockAfterMs,
                secureScreen = d.secureScreen,
                blockScreens = d.blockScreens,
                widgetHideTitles = d.widgetHideTitles,
                hideLiveWords = d.hideLiveWords,
                // The one-time line about 2.1 turning the switch off goes with the switch's reset (MOM-02).
                liveWordsTurnedOff = d.liveWordsTurnedOff,
                activityNotifications = d.activityNotifications,
                quietHours = d.quietHours,
                quietFrom = d.quietFrom,
                quietTo = d.quietTo,
                notifyOff = d.notifyOff,
                transcriptionLanguage = d.transcriptionLanguage
            )

            SettingsGroup.VoiceNotes -> s.copy(
                afterShare = d.afterShare,
                dictationMode = d.dictationMode,
                dictationCleanup = d.dictationCleanup,
                dictationSounds = d.dictationSounds
            )

            SettingsGroup.Calls -> s.copy(
                autoRecordApps = d.autoRecordApps,
                decisionTimeout = d.decisionTimeout,
                decisionTimeoutChosen = d.decisionTimeoutChosen,
                afterEachCall = d.afterEachCall,
                whenToAsk = d.whenToAsk,
                captionsEnabled = d.captionsEnabled,
                captionsDuringCalls = d.captionsDuringCalls,
                captionStyle = CaptionStyle(),
                pillEdge = d.pillEdge,
                pillY = d.pillY,
                pillYLandscape = d.pillYLandscape,
                pillDot = d.pillDot,
                recordingKbps = d.recordingKbps,
                phoneCalls = d.phoneCalls,
                phoneAppImport = d.phoneAppImport,
                deletePhoneAppCopy = d.deletePhoneAppCopy,
                micSource = d.micSource,
                inputDevice = d.inputDevice,
                farSideWarning = d.farSideWarning
            )

            SettingsGroup.Game -> s.copy(
                liveTranslate = s.liveTranslate.copy(
                    game = GamePrefs(games = s.liveTranslate.game.games),
                    monthlyBudgetUsd = LiveTranslatePrefs().monthlyBudgetUsd,
                    showGrip = LiveTranslatePrefs().showGrip,
                    debugHud = LiveTranslatePrefs().debugHud
                )
            )

            SettingsGroup.Watch -> s.copy(liveTranslate = s.liveTranslate.copy(watch = WatchPrefs(apps = s.liveTranslate.watch.apps)))
        }
    }
}
