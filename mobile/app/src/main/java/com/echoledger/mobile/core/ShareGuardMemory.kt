package com.echoledger.mobile.core

import android.content.Context

/**
 * [ShareGuard.Memory] in a small preference file of its own (since v1.8.1): Hide EchoLedger's live words (since 2.0.5),
 * read once when the process starts, before any floating window opens and without the settings DataStore, which loads
 * later and only once per process. The person's Hide is not kept.
 *
 * Until 2.0.5 the file kept During screen sharing ("mode": "hide", "black_box" or "show"); a file with only that reads
 * as the new setting (Show is off, Private is on) until the next change writes it.
 *
 * Since 2.1 (MOM-02) every write also keeps the rule it was made under. On Android 14 and older a file kept before reads
 * as off, as the settings read it (SettingsStore's liveWordsRule): this file is read first, so without it the first
 * floating window after the update would still block screenshots.
 */
class ShareGuardMemory(context: Context) : ShareGuard.Memory {
    private val prefs = context.applicationContext.getSharedPreferences(FILE, Context.MODE_PRIVATE)

    override fun read(): ShareGuard.Saved? {
        val kept = when {
            prefs.contains(HIDE_LIVE) -> ShareGuard.Saved(prefs.getBoolean(HIDE_LIVE, true))
            prefs.contains(MODE) -> ShareGuard.Saved(hideLive = prefs.getString(MODE, null) != SHOW)
            else -> return null
        }
        val before21 = prefs.getInt(RULE, 0) < LIVE_WORDS_RULE
        return if (before21 && !ShareGuard.detectsShares()) ShareGuard.Saved(hideLive = false) else kept
    }

    override fun write(saved: ShareGuard.Saved) {
        // "hidden" was kept by the first v1.8.1 builds, "mode" and "block_screens" until 2.0.5: they go with this change.
        prefs.edit().putBoolean(HIDE_LIVE, saved.hideLive).putInt(RULE, LIVE_WORDS_RULE).remove(MODE).remove(OLD_BLOCK)
            .remove(HIDDEN).apply()
    }

    private companion object {
        const val FILE = "screen_share_privacy"
        const val HIDE_LIVE = "hide_live_words"
        const val MODE = "mode"
        const val SHOW = "show"
        const val OLD_BLOCK = "block_screens"
        const val HIDDEN = "hidden"
        const val RULE = "live_words_rule"

        /** The settings' liveWordsRule (2.1, MOM-02). */
        const val LIVE_WORDS_RULE = 2
    }
}
