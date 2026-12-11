package com.echoledger.mobile.shortcuts

import android.content.Intent
import androidx.core.content.pm.ShortcutManagerCompat
import com.echoledger.mobile.MainActivity
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.notify.AppWords
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.tile.TileTrampolineActivity
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * v2.1 UX-24: the app icon's shortcuts (Record, Voice note, Assist, Search) in the app's language, with Google's label
 * lengths, where each one goes, and the Record tile's one-time offer.
 */
class AppShortcutsTest : AppTest() {
    private fun labels(choice: String, assist: Boolean = true) = AppShortcuts.build(app, AppWords.resources(app, choice), assist)
        .map { it.id to (it.shortLabel.toString() to it.longLabel.toString()) }

    @Test
    fun `the four shortcuts in the plan's order and words`() {
        assertEquals(
            listOf(
                AppShortcuts.RECORD to ("Record" to "Start a new recording"),
                AppShortcuts.VOICE_NOTE to ("Voice note" to "Record a voice note"),
                AppShortcuts.ASSIST to ("Assist" to "Start Live Assist"),
                AppShortcuts.SEARCH to ("Search" to "Search recordings")
            ),
            labels("en")
        )
    }

    @Test
    fun `in Urdu when the app speaks Urdu, whatever the phone's language`() {
        assertEquals(
            listOf("ریکارڈ", "وائس نوٹ", "اسسٹ", "تلاش"),
            labels("ur").map { it.second.first }
        )
        assertEquals("ریکارڈنگز تلاش کریں", labels("ur").last().second.second)
    }

    @Test
    fun `labels stay within Google's lengths in both languages`() {
        for (choice in listOf("en", "ur")) {
            labels(choice).forEach { (id, words) ->
                assertTrue("$choice $id short: ${words.first}", words.first.length <= 10)
                assertTrue("$choice $id long: ${words.second}", words.second.length <= 25)
            }
        }
    }

    @Test
    fun `Assist is left out while Live Assist is off for the person`() {
        val ids = labels("en", assist = false).map { it.first }
        assertEquals(listOf(AppShortcuts.RECORD, AppShortcuts.VOICE_NOTE, AppShortcuts.SEARCH), ids)
    }

    @Test
    fun `Record starts Record now through the tile's trampoline, the others open their page in the app`() {
        val shortcuts = AppShortcuts.build(app, app.resources, assist = true).associateBy { it.id }
        val record = shortcuts.getValue(AppShortcuts.RECORD).intent
        assertEquals(TileTrampolineActivity::class.java.name, record.component?.className)
        assertEquals(AppShortcuts.FROM, record.getStringExtra(TileTrampolineActivity.EXTRA_FROM))
        assertEquals(Intent.ACTION_VIEW, record.action)
        mapOf(
            AppShortcuts.VOICE_NOTE to AppShortcuts.OPEN_VOICE_NOTE,
            AppShortcuts.ASSIST to AppShortcuts.OPEN_ASSIST,
            AppShortcuts.SEARCH to AppShortcuts.OPEN_SEARCH
        ).forEach { (id, page) ->
            val intent = shortcuts.getValue(id).intent
            assertEquals(MainActivity::class.java.name, intent.component?.className)
            assertEquals(page, intent.getStringExtra(MainActivity.EXTRA_OPEN))
        }
        // Each page name is one MainActivity does not use for anything else.
        val taken = listOf(
            MainActivity.OPEN_LIVE,
            MainActivity.OPEN_PENDING,
            MainActivity.OPEN_LIBRARY,
            MainActivity.OPEN_SETUP,
            MainActivity.OPEN_ACTIVITY,
            MainActivity.OPEN_READY
        )
        assertTrue(AppShortcuts.OPENS.none { it in taken })
    }

    @Test
    fun `publishing replaces the shortcuts, again in the language chosen now`() {
        AppShortcuts.publish(app, "en", assist = true)
        assertEquals(4, ShortcutManagerCompat.getDynamicShortcuts(app).size)
        AppShortcuts.publish(app, "ur", assist = false)
        val now = ShortcutManagerCompat.getDynamicShortcuts(app)
        assertEquals(listOf(AppShortcuts.RECORD, AppShortcuts.VOICE_NOTE, AppShortcuts.SEARCH), now.sortedBy { it.rank }.map { it.id })
        assertEquals("ریکارڈ", now.first { it.id == AppShortcuts.RECORD }.shortLabel.toString())
    }

    @Test
    fun `the Record tile is offered after the first recording, from Android 13, never while recording or once answered`() {
        val signedIn = AppSettings(serverUrl = "https://echo.example", deviceId = "01JDEVICE")
        val after = signedIn.copy(recordedOnce = true)
        assertTrue(RecordTileOffer.due(after, recording = false, sdk = 33))
        assertFalse("never at install", RecordTileOffer.due(signedIn, recording = false, sdk = 33))
        assertFalse("Android 12 cannot ask", RecordTileOffer.due(after, recording = false, sdk = 32))
        assertFalse("not over a recording", RecordTileOffer.due(after, recording = true, sdk = 34))
        assertFalse("answered", RecordTileOffer.due(after.copy(recordTileAnswered = true), recording = false, sdk = 34))
        assertFalse("signed out", RecordTileOffer.due(after.copy(deviceId = null), recording = false, sdk = 34))
    }
}
