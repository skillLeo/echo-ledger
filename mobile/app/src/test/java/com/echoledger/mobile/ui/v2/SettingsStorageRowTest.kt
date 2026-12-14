package com.echoledger.mobile.ui.v2

import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithText
import com.echoledger.mobile.R
import com.echoledger.mobile.core.StorageRules
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.data.StorageAddonDto
import com.echoledger.mobile.data.StorageAddonsDto
import com.echoledger.mobile.data.StorageDto
import com.echoledger.mobile.data.StorageInfoDto
import com.echoledger.mobile.data.StoragePlanDto
import com.echoledger.mobile.net.StorageWatch
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.settings.SettingsGoal
import com.echoledger.mobile.ui.v2.settings.SettingsSearch
import com.echoledger.mobile.ui.v2.settings.SettingsTree
import com.echoledger.mobile.ui.v2.settings.StoragePage
import com.echoledger.mobile.ui.v2.settings.V2SettingsRoot
import com.echoledger.mobile.ui.v2.shell.Profile
import com.echoledger.mobile.ui.v2.shell.ProfileState
import com.echoledger.mobile.ui.v2.storage.HeldSummary
import com.echoledger.mobile.ui.v2.storage.StorageRowTone
import com.echoledger.mobile.ui.v2.storage.storageRowLine
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Storage as its own row in Settings (as WhatsApp's "Storage and data"), right after Privacy & data, with a live line;
 * its one page in the order: space used, the plan, extra storage, Free up space, how long recordings are kept, and the
 * phone's safety net.
 */
class SettingsStorageRowTest : ScreenTest() {
    private val gb = StorageRules.GB
    private val mb = StorageRules.MB
    private val en get() = V2Testing.resources(EchoLanguage.English)
    private val ur get() = V2Testing.resources(EchoLanguage.Urdu)

    private fun info(level: String, used: Long = 1_288_490_189, total: Long? = 10 * gb) = StorageInfoDto(
        usedBytes = used,
        totalBytes = total,
        freeBytes = total?.let { it - used },
        level = level,
        plan = StoragePlanDto("pro", "Pro", total),
        addonsAllowed = true,
        fullDeviceDays = 7
    )

    private fun profile(retention: Int? = 30) = Profile(
        name = "Ali",
        email = "ali@example.com",
        plan = "Pro",
        usedMinutes = null,
        monthlyMinutes = null,
        storageBytes = 2_100_000_000,
        recordings = 318,
        retentionDays = retention
    )

    @Test
    fun `storage is its own row right after Privacy & data, no longer inside it`() {
        val goals = SettingsTree.goals.map { it.first }
        assertEquals(goals.indexOf(SettingsGoal.Privacy) + 1, goals.indexOf(SettingsGoal.Storage))
        assertEquals(listOf("storage"), SettingsTree.goals.first { it.first == SettingsGoal.Storage }.second)
        assertFalse("storage" in SettingsTree.goals.first { it.first == SettingsGoal.Privacy }.second)
        assertEquals(SettingsGoal.Storage, SettingsTree.goalOf("storage"))
        assertEquals("Storage", en.getString(SettingsGoal.Storage.title))
        assertEquals("اسٹوریج", ur.getString(SettingsGoal.Storage.title))
        assertFalse(en.getString(R.string.v2_set_desc_privacy).contains("storage", ignoreCase = true))
        assertFalse(ur.getString(R.string.v2_set_desc_privacy).contains("اسٹوریج"))

        show {
            EchoV2Theme(darkTheme = false) {
                V2SettingsRoot(AppSettings(), ProfileState.Ready(profile()), true, {}, {}, { _, _ -> }, {}, {})
            }
        }
        val privacy = compose.onNodeWithText(en.getString(SettingsGoal.Privacy.title)).fetchSemanticsNode().boundsInRoot.top
        val storage = compose.onNodeWithText("Storage").fetchSemanticsNode().boundsInRoot.top
        val notifications = compose.onNodeWithText(en.getString(SettingsGoal.Notifications.title)).fetchSemanticsNode().boundsInRoot.top
        assertTrue(privacy < storage && storage < notifications)
    }

    @Test
    fun `the row's line is the storage now, in the level's colour, with how long recordings are kept`() {
        val normal = storageRowLine(en, info("ok"), profile())!!
        assertEquals("1.2 GB of 10 GB used · kept 30 days", normal.text)
        assertEquals(StorageRowTone.NORMAL, normal.tone)
        assertEquals(StorageRowTone.WARNING, storageRowLine(en, info("warning"), profile())!!.tone)
        assertEquals(StorageRowTone.WARNING, storageRowLine(en, info("urgent"), profile())!!.tone)
        assertEquals(StorageRowTone.DANGER, storageRowLine(en, info("full", used = 10 * gb), profile())!!.tone)
        assertEquals("1.2 GB used · kept 30 days", storageRowLine(en, info("ok", total = null), profile())!!.text)
        assertEquals("nothing deleted: no days", "1.2 GB of 10 GB used", storageRowLine(en, info("ok"), profile(retention = null))!!.text)
        // An older server (no `GET /api/v1/storage`): the recordings' size line, as on the card.
        val older = storageRowLine(en, null, profile())!!
        assertEquals("2.1 GB in 318 recordings · kept 30 days", older.text)
        assertEquals(StorageRowTone.NORMAL, older.tone)
        assertNull("nothing known yet", storageRowLine(en, null, null))
        assertEquals(
            ur.getString(R.string.sto_used_of, "1.2 GB", "10 GB") + " · 30 دن تک رکھی جاتی ہیں",
            storageRowLine(ur, info("ok"), profile())!!.text
        )

        StorageWatch.take(app, info("full", used = 10 * gb))
        show {
            EchoV2Theme(darkTheme = false) {
                V2SettingsRoot(AppSettings(), ProfileState.Ready(profile()), true, {}, {}, { _, _ -> }, {}, {})
            }
        }
        pumpUntil("the live line") {
            compose.onAllNodesWithText("10 GB of 10 GB used · kept 30 days").fetchSemanticsNodes().isNotEmpty()
        }
    }

    @Test
    fun `search finds storage by its words in English and Urdu`() {
        for ((res, words) in listOf(en to listOf("storage", "space"), ur to listOf("اسٹوریج", "جگہ"))) {
            for (w in words) assertTrue(w, SettingsSearch.search(res, w).any { it.item.page == "storage" })
        }
    }

    @Test
    fun `the page goes space used, plan, extra storage, free up space, how long recordings are kept, the safety net`() {
        val running = StorageAddonDto(7, "+5 GB", 5 * gb, "month", "2026-12-15T10:00:00+00:00", "2027-01-15T10:00:00+00:00")
        val upcoming = running.copy(id = 8, startsAt = "2027-01-15T10:00:00+00:00", endsAt = "2027-02-15T10:00:00+00:00")
        show {
            EchoV2Theme(darkTheme = false) {
                StoragePage(
                    load = { StorageDto(recordingsBytes = 900 * mb, recordingsCount = 12, retentionDays = 30) },
                    planStorage = null,
                    keepHours = 48,
                    highlight = null,
                    onBack = {},
                    storage = info("ok").copy(addonBytes = 5 * gb, addons = listOf(running)),
                    held = HeldSummary(2, 40 * mb),
                    onFreeUp = {},
                    onGetMore = {},
                    onChangePlan = {},
                    loadAddons = { StorageAddonsDto(allowed = true, active = listOf(running), upcoming = listOf(upcoming)) }
                )
            }
        }
        pumpUntil("the page") { compose.onAllNodesWithText("Starts 15 Jan 2027").fetchSemanticsNodes().isNotEmpty() }
        fun top(words: String) = compose.onAllNodesWithText(words, substring = true).fetchSemanticsNodes().first().boundsInRoot.top
        val order = listOf(
            "What's using space",
            "Change plan",
            "Extra storage",
            "Until 15 Jan 2027",
            "Starts 15 Jan 2027",
            "Get more storage",
            "Free up space",
            "How long recordings are kept",
            "When storage is full, new recordings stay on this phone"
        ).map { it to top(it) }
        assertEquals(order.map { it.first }, order.sortedBy { it.second }.map { it.first })
    }
}
