package com.echoledger.mobile.ui

import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.performClick
import com.echoledger.mobile.data.StorageDto
import com.echoledger.mobile.data.TrashConfig
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.V2Testing
import com.echoledger.mobile.ui.v2.library.keepWords
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.annotation.Config

/**
 * The Trash time is the server's `trash.keep_hours` on every screen, in the web's words: whole days as days ("1 day",
 * "7 days"), anything else as hours ("1 hour", "36 hours"); never a fixed 48 hours.
 */
class ClassicTrashTimeTest : ScreenTest() {
    private fun exists(text: String, substring: Boolean = false) =
        compose.onAllNodesWithText(text, substring = substring).fetchSemanticsNodes().isNotEmpty()

    private val hours = listOf(1, 24, 36, 48, 168)

    @Test
    fun theWordsInEnglish() {
        val res = V2Testing.resources(EchoLanguage.English)
        assertEquals(listOf("1 hour", "1 day", "36 hours", "2 days", "7 days"), hours.map { keepWords(res, it) })
    }

    @Test
    fun theWordsInUrdu() {
        val res = V2Testing.resources(EchoLanguage.Urdu)
        assertEquals(listOf("1 گھنٹہ", "1 دن", "36 گھنٹے", "2 دن", "7 دن"), hours.map { keepWords(res, it) })
    }

    @Test
    fun theServersDefaultIsSevenDays() {
        assertEquals(168, TrashConfig.DEFAULT_HOURS)
        assertEquals(168, TrashConfig().keepHours)
    }

    private fun bin(keepHours: Int) = show {
        BinSection(load = { Result.success(emptyList()) }, restore = { true }, erase = { true }, onClose = {}, keepHours = keepHours)
    }

    @Test
    fun recentlyDeletedSaysOneDay() {
        bin(24)
        pumpUntil("an empty bin") { exists("Nothing deleted in the last 1 day.") }
        assertTrue(exists("Deleted recordings stay here for 1 day, then their audio and transcripts are erased."))
        assertFalse(exists("48 hours", substring = true))
    }

    @Test
    fun recentlyDeletedSaysSevenDays() {
        bin(168)
        pumpUntil("an empty bin") { exists("Nothing deleted in the last 7 days.") }
        assertTrue(exists("Deleted recordings stay here for 7 days, then their audio and transcripts are erased."))
        assertFalse(exists("48 hours", substring = true))
    }

    @Test
    @Config(qualifiers = "ur")
    fun recentlyDeletedInUrdu() {
        bin(24)
        pumpUntil("an empty bin") { exists("پچھلے 1 دن میں کچھ حذف نہیں ہوا۔") }
        assertTrue(exists("حذف کی ہوئی ریکارڈنگز یہاں 1 دن رہتی ہیں، پھر ان کی آڈیو اور ٹرانسکرپٹ مٹا دیے جاتے ہیں۔"))
    }

    private fun selection(keepHours: Int) {
        show {
            com.echoledger.mobile.ui.design.SelectionBar(2, onClose = {}) {
                SelectionActions(
                    count = 2,
                    folders = emptyList(),
                    labels = emptyList(),
                    onSelectAll = {},
                    onMove = {},
                    onCreateClient = {},
                    onLabel = { _, _ -> },
                    onPin = {},
                    onKeep = {},
                    onExport = {},
                    onDelete = {},
                    keepHours = keepHours
                )
            }
        }
        compose.onNodeWithContentDescription("Delete").performClick()
        compose.waitForIdle()
    }

    @Test
    fun deleteSaysOneDay() {
        selection(24)
        assertTrue(exists("Delete 2 (restorable for 1 day)"))
        assertFalse(exists("48 hours", substring = true))
    }

    @Test
    fun deleteSaysSevenDays() {
        selection(168)
        assertTrue(exists("Delete 2 (restorable for 7 days)"))
    }

    @Test
    fun deleteSaysHoursWhenNotWholeDays() {
        selection(36)
        assertTrue(exists("Delete 2 (restorable for 36 hours)"))
    }

    @Test
    @Config(qualifiers = "ur")
    fun deleteInUrdu() {
        selection(168)
        assertTrue(exists("2 حذف کریں (7 دن تک واپس لائی جا سکتی ہیں)"))
    }

    private fun storage(keepHours: Int) = show {
        StorageSection(load = { StorageDto(1_000_000, 3, null, null, 14) }, planStorage = null, keepHours = keepHours)
    }

    @Test
    fun storageSaysOneDay() {
        storage(24)
        pumpUntil("storage") { exists("Deleted recordings can be restored for", substring = true) }
        assertTrue(exists("Recordings are deleted after 14 days unless kept. Deleted recordings can be restored for 1 day."))
    }

    @Test
    fun storageSaysOneHour() {
        storage(1)
        pumpUntil("storage") { exists("Deleted recordings can be restored for", substring = true) }
        assertTrue(exists("Recordings are deleted after 14 days unless kept. Deleted recordings can be restored for 1 hour."))
    }

    @Test
    fun storageSaysSevenDays() {
        storage(168)
        pumpUntil("storage") { exists("Deleted recordings can be restored for", substring = true) }
        assertTrue(exists("Recordings are deleted after 14 days unless kept. Deleted recordings can be restored for 7 days."))
    }

    @Test
    @Config(qualifiers = "ur")
    fun storageInUrdu() {
        storage(24)
        pumpUntil("storage") { exists("حذف کی ہوئی ریکارڈنگز 1 دن تک واپس لائی جا سکتی ہیں۔", substring = true) }
    }
}
