package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.layout.Column
import androidx.compose.runtime.Composable
import androidx.compose.ui.test.onAllNodesWithText
import com.echoledger.mobile.core.StorageRules
import com.echoledger.mobile.data.FreeUpDto
import com.echoledger.mobile.data.FreeUpItemDto
import com.echoledger.mobile.data.FreeUpItemsDto
import com.echoledger.mobile.data.StorageInfoDto
import com.echoledger.mobile.data.StoragePlanDto
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.storage.FreeUpBody
import com.echoledger.mobile.ui.v2.storage.FreeUpView
import com.echoledger.mobile.ui.v2.storage.HeaderStorageBanner
import com.echoledger.mobile.ui.v2.storage.StorageFullBody
import com.echoledger.mobile.ui.v2.storage.StorageOverview
import com.echoledger.mobile.ui.v2.storage.freedWords
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/** The storage words (STO-C, second round): the desktop's words, the safety net on and off, Unlimited, the percent. */
class StorageWordsTest : ScreenTest() {
    private val gb = StorageRules.GB

    private fun info(
        level: String,
        days: Int = 7,
        total: Long? = 2 * gb,
        percent: Double? = null,
        hours: Double? = 0.4,
        used: Long = 2 * gb
    ) = StorageInfoDto(
        usedBytes = used,
        totalBytes = total,
        freeBytes = total?.let { it - used },
        percent = percent,
        level = level,
        hoursLeft = hours,
        plan = StoragePlanDto("free", "Free", total),
        fullDeviceDays = days
    )

    private fun has(words: String) = compose.onAllNodesWithText(words, substring = true).fetchSemanticsNodes().isNotEmpty()

    private fun draw(content: @Composable () -> Unit) {
        show { EchoV2Theme(darkTheme = false) { Column { content() } } }
        compose.waitForIdle()
    }

    @Test
    fun `the full banner says recordings stay on this phone, or with the safety net off that calls aren't recorded`() {
        draw { HeaderStorageBanner(StorageRules.Banner.FULL, info("full"), {}, {}, null) }
        assertTrue(has("Storage full: new recordings can't be saved to your account. They stay on this phone."))
    }

    @Test
    fun `with the safety net off the full banner, the sheet and the page say calls aren't recorded`() {
        draw {
            HeaderStorageBanner(StorageRules.Banner.FULL, info("full", days = 0), {}, {}, null)
            StorageFullBody("Upgrade", {}, {}, {}, safetyNet = false)
            StorageOverview(info("full", days = 0), null, {}, {})
        }
        assertTrue(has("Storage full: new calls aren't recorded until there's space."))
        assertTrue(has("New calls aren't recorded until you free up space or get more storage."))
        assertTrue(has("When storage is full, new calls aren't recorded until there's space."))
    }

    @Test
    fun `at full there are no hours left to show, and the desktop's section name`() {
        draw { StorageOverview(info("full"), null, {}, {}) }
        assertTrue(!has("less than an hour"))
        assertTrue(has("What's using space"))
        assertTrue(has("2 GB of 2 GB used"))
    }

    @Test
    fun `unlimited storage has no Get more storage and no safety net line`() {
        draw { StorageOverview(info("ok", total = null, hours = null, used = gb), null, {}, {}) }
        assertTrue(has("Unlimited"))
        assertTrue(has("Free up space"))
        assertTrue(!has("Upgrade") && !has("Get more storage"))
        assertTrue(!has("When storage is full"))
    }

    @Test
    fun `the notice percent is rounded to a tenth then down`() {
        draw { StorageOverview(info("notice", percent = 79.96, hours = 40.0, used = gb), null, {}, {}) }
        assertTrue(has("You've used 80% of your storage"))
    }

    @Test
    fun `a choice with nothing says Nothing to free, old audio starts at 30 days, and the toast says what was freed`() {
        assertEquals(30, FreeUpView().days)
        val preview = FreeUpDto(
            preview = true,
            items = FreeUpItemsDto(
                oldAudio = FreeUpItemDto(0, 0),
                largeImports = FreeUpItemDto(2, 10 * StorageRules.MB),
                emptyTrash = FreeUpItemDto(0, 0, permanent = true)
            )
        )
        draw { FreeUpBody(FreeUpView(preview = preview, loading = false), {}, {}, {}, {}, {}, {}) }
        assertTrue(has("Nothing to free"))
        val done = FreeUpDto(
            preview = false,
            items = FreeUpItemsDto(
                oldAudio = FreeUpItemDto(0, 0),
                largeImports = FreeUpItemDto(0, 0),
                emptyTrash = FreeUpItemDto(6, 1_503_238_554, freesNow = true, permanent = true)
            )
        )
        assertEquals("1.4 GB freed", freedWords(app.resources, done))
    }

    @Test
    fun `storage has the desktop's drive icon`() {
        assertEquals("HardDrive", EchoIcons.Storage.name)
    }
}
