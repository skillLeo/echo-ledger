package com.echoledger.mobile.ui.v2

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.onAllNodesWithText
import com.echoledger.mobile.R
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.data.RetentionDto
import com.echoledger.mobile.data.RetentionOptionDto
import com.echoledger.mobile.data.RetentionRangeDto
import com.echoledger.mobile.data.StorageDto
import com.echoledger.mobile.data.StorageInfoDto
import com.echoledger.mobile.data.TrashConfig
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.library.DEFAULT_TRASH_HOURS
import com.echoledger.mobile.ui.v2.library.keepWords
import com.echoledger.mobile.ui.v2.library.trashKeepHours
import com.echoledger.mobile.ui.v2.settings.StoragePage
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.storage.StorageOverview
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import java.io.File
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Trash in the new design (RET-01, as on the computer and the website): named "Trash" ("ردی" in Urdu), its time always
 * the server's (7 days by default, never a fixed 48 hours), RET-01's words under Keep recordings for with the 3 days'
 * warning, and the hours of calls left only as the server counts them.
 */
class TrashWordsTest : ScreenTest() {
    private val en get() = V2Testing.resources(EchoLanguage.English)
    private val ur get() = V2Testing.resources(EchoLanguage.Urdu)
    private val res = File("src/main/res")

    /** The new design's lines (`strings_v2*`), each string and each plural's item, by name. */
    private fun lines(folder: String): Map<String, List<String>> = res.resolve(folder).listFiles { f -> f.name.startsWith("strings_v2") }!!
        .flatMap { f ->
            val text = f.readText()
            Regex("""<string name="([^"]+)"[^>]*>(.*?)</string>""").findAll(text).map { it.groupValues[1] to listOf(it.groupValues[2]) } +
                Regex("""<plurals name="([^"]+)"[^>]*>(.*?)</plurals>""", RegexOption.DOT_MATCHES_ALL).findAll(text).map { p ->
                    p.groupValues[1] to Regex("""<item[^>]*>(.*?)</item>""").findAll(p.groupValues[2]).map { it.groupValues[1] }.toList()
                }
        }
        .toMap()

    @Test
    fun `every line names Trash with a capital, and ردی in Urdu`() {
        val urdu = lines("values-ur")
        val named = lines("values").filterValues { words ->
            words.any { Regex("""\btrash\b""", RegexOption.IGNORE_CASE).containsMatchIn(it) }
        }
        assertTrue(named.isNotEmpty())
        for ((name, words) in named) {
            for (w in words) assertFalse("$name: “$w”", Regex("""\btrash\b""").containsMatchIn(w))
            assertTrue("$name in Urdu", urdu[name].orEmpty().all { "ردی" in it })
        }
    }

    @Test
    fun `the actions say the desktop's words`() {
        assertEquals("Move to Trash", en.getString(R.string.v2_act_move_to_trash))
        assertEquals("Move to Trash…", en.getString(R.string.v2_act_move_to_trash_ask))
        assertEquals(
            "Delete immediately? It can't be brought back from the Trash.",
            en.getString(R.string.v2_act_delete_now_title) + " " + en.getString(R.string.v2_act_delete_now_body)
        )
    }

    @Test
    fun `Trash's time is always the server's, 7 days when nothing says otherwise, never a fixed 48 hours`() {
        assertEquals(168, TrashConfig.DEFAULT_HOURS)
        assertEquals(168, DEFAULT_TRASH_HOURS)
        assertEquals(168, AppSettings().trashKeepHours)
        assertEquals(168, trashKeepHours(null, null))
        assertEquals(36, trashKeepHours(36, null))
        assertEquals(listOf("1 hour", "1 day", "7 days", "36 hours"), listOf(1, 24, 168, 36).map { keepWords(en, it) })
        assertEquals(listOf("1 دن", "7 دن"), listOf(24, 168).map { keepWords(ur, it) })
        val everything = (lines("values").values + lines("values-ur").values).flatten().joinToString("\n") +
            File("src/main/java").walkTopDown().filter { it.extension == "kt" }.joinToString("\n") { it.readText() }
        assertFalse(Regex("""48\s*(hours|گھنٹے)""").containsMatchIn(everything))
    }

    private val retention = RetentionDto(
        days = 30,
        scope = "audio",
        effectiveDays = 30,
        defaultDays = 30,
        maxDays = 60,
        neverAllowed = false,
        options = listOf(7, 14, 30, 60).map { RetentionOptionDto(it, available = true) },
        custom = RetentionRangeDto(1, 60),
        trashDays = 7,
        trashHours = 168
    )

    @Test
    fun `under Keep recordings for, RET-01's words and that we tell you 3 days before`() {
        val cases = listOf(
            EchoLanguage.English to listOf(
                "Recordings you keep forever, projects kept forever, and recordings still uploading or transcribing are never deleted automatically.",
                "We tell you 3 days before anything moves to Trash.",
                "Deleted recordings can be restored for 7 days."
            ),
            EchoLanguage.Urdu to listOf(
                "ہمیشہ کے لیے رکھی گئی ریکارڈنگز، ہمیشہ رکھے گئے پروجیکٹ، اور اپ لوڈ یا ٹرانسکرائب ہوتی ریکارڈنگز خود بخود کبھی حذف نہیں ہوتیں۔",
                "کچھ بھی ردی میں جانے سے 3 دن پہلے ہم آپ کو بتاتے ہیں۔"
            )
        )
        var language by mutableStateOf(EchoLanguage.English)
        show {
            EchoV2Theme(darkTheme = false, language = language) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    StoragePage(
                        load = { StorageDto(recordingsBytes = 1, recordingsCount = 1, retentionDays = 30) },
                        planStorage = null,
                        keepHours = 168,
                        highlight = null,
                        onBack = {},
                        retention = retention
                    )
                }
            }
        }
        for ((said, words) in cases) {
            language = said
            pumpUntil("the page ($said)") { compose.onAllNodesWithText(words.last(), substring = true).fetchSemanticsNodes().isNotEmpty() }
            for (w in words) assertTrue("$said: $w", compose.onAllNodesWithText(w, substring = true).fetchSemanticsNodes().isNotEmpty())
        }
    }

    @Test
    fun `the hours of calls left are the server's, never worked out from a rate on the phone`() {
        // The server says 3 hours however much is free and whatever its rate: the phone says 3.
        val info = StorageInfoDto(
            usedBytes = 1,
            totalBytes = 100L * 1024 * 1024 * 1024,
            freeBytes = 100L * 1024 * 1024 * 1024 - 1,
            percent = 85.0,
            level = "warning",
            hoursLeft = 3.0,
            bytesPerHour = 1
        )
        show { EchoV2Theme(darkTheme = false) { StorageOverview(info, null, {}, {}) } }
        assertTrue(compose.onAllNodesWithText("about 3 hours of calls left", substring = true).fetchSemanticsNodes().isNotEmpty())
        // No rate in the app's code: the server's bytes_per_hour is read, never used to count.
        val code = File("src/main/java").walkTopDown().filter { it.extension == "kt" && it.name != "StorageModels.kt" }
        for (f in code) {
            assertFalse(
                f.name,
                Regex("""\bbytesPerHour\b|14\s*\*\s*1024\s*\*\s*1024|14_?680_?064|MB_PER_HOUR_RECORDING""").containsMatchIn(f.readText())
            )
        }
    }
}
