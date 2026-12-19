package com.echoledger.mobile.shortcuts

import android.content.Intent
import androidx.core.content.pm.ShortcutManagerCompat
import com.echoledger.mobile.MainActivity
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.notify.AppWords
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.tile.RecordTileService
import com.echoledger.mobile.tile.TileTrampolineActivity
import com.echoledger.mobile.tile.TileWords
import com.echoledger.mobile.tile.TrampolineStep
import kotlinx.coroutines.runBlocking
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
                AppShortcuts.ASSIST to ("Assistant" to "Start Call Assistant"),
                AppShortcuts.SEARCH to ("Search" to "Search recordings")
            ),
            labels("en")
        )
    }

    @Test
    fun `in Urdu when the app speaks Urdu, whatever the phone's language`() {
        assertEquals(
            listOf("ریکارڈ", "وائس نوٹ", "اسسٹنٹ", "تلاش"),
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
        // It only starts: a recording already running is opened, never stopped.
        assertTrue(record.getBooleanExtra(TileTrampolineActivity.EXTRA_START_ONLY, false))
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
        AppShortcuts.publish(app, "en", assist = true, ready = true)
        assertEquals(4, ShortcutManagerCompat.getDynamicShortcuts(app).size)
        AppShortcuts.publish(app, "ur", assist = false, ready = true)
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

    @Test
    fun `none before sign-in and set-up, and all taken away at sign-out`() {
        AppShortcuts.publish(app, "en", assist = true, ready = false)
        assertTrue(ShortcutManagerCompat.getDynamicShortcuts(app).isEmpty())
        AppShortcuts.publish(app, "en", assist = true, ready = true)
        assertEquals(4, ShortcutManagerCompat.getDynamicShortcuts(app).size)
        AppShortcuts.publish(app, "en", assist = true, ready = false)
        assertTrue(ShortcutManagerCompat.getDynamicShortcuts(app).isEmpty())
    }

    @Test
    fun `a pinned Assist is turned off while Live Assist is off, and on again with it`() {
        AppShortcuts.publish(app, "en", assist = true, ready = true)
        val assist = AppShortcuts.build(app, app.resources, assist = true).first { it.id == AppShortcuts.ASSIST }
        ShortcutManagerCompat.requestPinShortcut(app, assist, null)

        // Robolectric keeps a turned-off pinned shortcut in a list of its own (its enabled flag is left as it was).
        fun pinnedOn(): Boolean {
            val off = org.robolectric.shadows.ShadowShortcutManager::class.java.getDeclaredField("disabledPinnedShortcuts")
                .apply { isAccessible = true }.get(null) as Map<*, *>
            val pinned = app.getSystemService(android.content.pm.ShortcutManager::class.java).pinnedShortcuts
            return pinned.any { it.id == AppShortcuts.ASSIST } && AppShortcuts.ASSIST !in off.keys
        }
        assertTrue(pinnedOn())
        AppShortcuts.publish(app, "en", assist = false, ready = true)
        assertFalse(pinnedOn())
        AppShortcuts.publish(app, "en", assist = true, ready = true)
        assertTrue(pinnedOn())
    }

    @Test
    fun `the tile reads Record, or Recording with the time while one runs, in the app's language`() {
        val en = AppWords.resources(app, "en")
        assertEquals(TileWords("Record", null, false), TileWords.of(en, recording = false, elapsedMs = 0))
        assertEquals(TileWords("Recording 12:04", "Tap to stop", true), TileWords.of(en, recording = true, elapsedMs = 724_000))
        val ur = AppWords.resources(app, "ur")
        assertEquals("ریکارڈ", TileWords.of(ur, recording = false, elapsedMs = 0).label)
        assertEquals("ریکارڈنگ 1:02:03", TileWords.of(ur, recording = true, elapsedMs = 3_723_000).label)
    }

    @Test
    fun `the shortcut and the tile record only when the app could, else the app opens on the voice note page`() {
        fun step(mic: Boolean = true, signedIn: Boolean = true, setUp: Boolean = true, recording: Boolean = false, startOnly: Boolean) =
            TrampolineStep.of(mic, signedIn, setUp, recording, startOnly)
        for (startOnly in listOf(true, false)) {
            assertEquals(TrampolineStep.START, step(startOnly = startOnly))
            assertEquals("no microphone: the Ready check asks", TrampolineStep.ASK_MIC, step(mic = false, startOnly = startOnly))
            assertEquals("signed out", TrampolineStep.OPEN_APP, step(signedIn = false, startOnly = startOnly))
            assertEquals("first steps not done", TrampolineStep.OPEN_APP, step(setUp = false, startOnly = startOnly))
        }
        // A recording running: the shortcut opens it, the tile (Stop recording) stops it.
        assertEquals(TrampolineStep.OPEN_RECORDING, step(recording = true, startOnly = true))
        assertEquals(TrampolineStep.START, step(recording = true, startOnly = false))
    }

    @Test
    fun `adding the tile, or Quick Settings showing it, answers the offer`() {
        val service = org.robolectric.Robolectric.buildService(RecordTileService::class.java).create().get()
        service.onTileAdded()
        pumpUntil("answered") { runBlocking { app.graph.settings.current().recordTileAnswered } }
        runBlocking { app.graph.settings.update { it.copy(recordTileAnswered = false) } }
        service.onStartListening()
        pumpUntil("answered again") { runBlocking { app.graph.settings.current().recordTileAnswered } }
        service.onStopListening()
    }

    @Test
    fun `only the person's own Record now ranks the Record shortcut`() {
        listOf("record button", "record button (hold)", "record sheet").forEach { assertTrue(it, MainActivity.reportsRecordNow(it)) }
        // Live Assist's own record button, the recording strip's Stop: not the person asking for Record now.
        listOf("live assist", "recording strip").forEach { assertFalse(it, MainActivity.reportsRecordNow(it)) }
    }
}
