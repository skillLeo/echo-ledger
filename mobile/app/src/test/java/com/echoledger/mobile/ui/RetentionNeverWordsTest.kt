package com.echoledger.mobile.ui

import androidx.compose.ui.test.onAllNodesWithText
import com.echoledger.mobile.core.PlanFormat
import com.echoledger.mobile.data.StorageDto
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.V2Testing
import com.echoledger.mobile.ui.v2.settings.planLimitWords
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.annotation.Config

/** `retention_days` 0 is Never delete (STO-A): no screen says "deleted after 0 days" or "0 days". */
class RetentionNeverWordsTest : ScreenTest() {
    private fun exists(text: String, substring: Boolean = false) =
        compose.onAllNodesWithText(text, substring = substring).fetchSemanticsNodes().isNotEmpty()

    private fun classicStorage(days: Int) = show {
        StorageSection(load = { StorageDto(1_000_000, 3, null, null, days) }, planStorage = null, keepHours = 72)
    }

    @Test
    fun classicStorageSaysNeverDeletedInEnglish() {
        classicStorage(0)
        pumpUntil("storage") { exists("Deleted recordings can be restored for 72 hours.", substring = true) }
        assertTrue(exists("Recordings are kept until you delete them. Deleted recordings can be restored for 72 hours."))
        assertTrue("no 0 days", !exists("0 days", substring = true))
    }

    @Test
    @Config(qualifiers = "ur")
    fun classicStorageSaysNeverDeletedInUrdu() {
        classicStorage(0)
        pumpUntil("storage") { exists("72 hours", substring = true) }
        assertTrue(exists("ریکارڈنگز تب تک رہیں گی جب تک آپ حذف نہ کریں۔", substring = true))
        assertTrue("no 0 days", !exists("0 days", substring = true))
    }

    @Test
    fun classicStorageStillSaysTheDays() {
        classicStorage(14)
        pumpUntil("storage") {
            exists("Recordings are deleted after 14 days unless kept. Deleted recordings can be restored for 72 hours.")
        }
    }

    @Test
    fun thePlansKeptRecordingsSayForeverInEnglishAndUrdu() {
        assertEquals("Forever", planLimitWords(V2Testing.resources(EchoLanguage.English), "retention_days", null, 0))
        assertEquals("ہمیشہ کے لیے", planLimitWords(V2Testing.resources(EchoLanguage.Urdu), "retention_days", null, 0))
        assertEquals("30 days", planLimitWords(V2Testing.resources(EchoLanguage.English), "retention_days", null, 30))
        assertEquals("Forever", PlanFormat.limit("retention_days", null, 0))
        assertEquals("14 days", PlanFormat.limit("retention_days", null, 14))
    }
}
