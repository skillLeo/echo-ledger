package com.echoledger.mobile.ui.v2

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import com.echoledger.mobile.R
import com.echoledger.mobile.core.PlanState
import com.echoledger.mobile.core.StorageRules
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.data.LimitDto
import com.echoledger.mobile.data.PlanOfferDto
import com.echoledger.mobile.data.StorageAddonDto
import com.echoledger.mobile.data.StorageAddonsDto
import com.echoledger.mobile.data.StorageDto
import com.echoledger.mobile.data.StorageInfoDto
import com.echoledger.mobile.data.StoragePlanDto
import com.echoledger.mobile.net.StorageWatch
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.settings.SettingsGoal
import com.echoledger.mobile.ui.v2.settings.SettingsSearch
import com.echoledger.mobile.ui.v2.settings.SettingsTree
import com.echoledger.mobile.ui.v2.settings.StoragePage
import com.echoledger.mobile.ui.v2.settings.V2SettingsRoot
import com.echoledger.mobile.ui.v2.settings.V2SettingsScreen
import com.echoledger.mobile.ui.v2.settings.planLimitWords
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.Profile
import com.echoledger.mobile.ui.v2.shell.ProfileState
import com.echoledger.mobile.ui.v2.shell.UiFlags
import com.echoledger.mobile.ui.v2.storage.HeldSummary
import com.echoledger.mobile.ui.v2.storage.StorageRowTone
import com.echoledger.mobile.ui.v2.storage.storageRowLine
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import kotlinx.coroutines.runBlocking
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
        // 1.2 GB counted in 1024s (1.3 GB in 1000s): every screen says 1.2 GB.
        storageBytes = 1_288_490_189,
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
        assertEquals("1.2\u00A0GB of 10\u00A0GB used · kept 30 days", normal.text)
        assertEquals(StorageRowTone.NORMAL, normal.tone)
        assertEquals(StorageRowTone.WARNING, storageRowLine(en, info("warning"), profile())!!.tone)
        assertEquals(StorageRowTone.WARNING, storageRowLine(en, info("urgent"), profile())!!.tone)
        assertEquals(StorageRowTone.DANGER, storageRowLine(en, info("full", used = 10 * gb), profile())!!.tone)
        assertEquals("1.2\u00A0GB used · kept 30 days", storageRowLine(en, info("ok", total = null), profile())!!.text)
        assertEquals(
            "nothing deleted: no days",
            "1.2\u00A0GB of 10\u00A0GB used",
            storageRowLine(en, info("ok"), profile(retention = null))!!.text
        )
        // An older server (no `GET /api/v1/storage`): the recordings' size line, as on the card.
        val older = storageRowLine(en, null, profile())!!
        assertEquals("1.2\u00A0GB in 318 recordings · kept 30 days", older.text)
        assertEquals(StorageRowTone.NORMAL, older.tone)
        assertNull("nothing known yet", storageRowLine(en, null, null))
        assertEquals(
            ur.getString(R.string.sto_used_of, "1.2\u00A0GB", "10\u00A0GB") + " · 30 دن تک رکھی جاتی ہیں",
            storageRowLine(ur, info("ok"), profile())!!.text
        )

        StorageWatch.take(app, info("full", used = 10 * gb))
        show {
            EchoV2Theme(darkTheme = false) {
                V2SettingsRoot(AppSettings(), ProfileState.Ready(profile()), true, {}, {}, { _, _ -> }, {}, {})
            }
        }
        pumpUntil("the live line") {
            compose.onAllNodesWithText("10\u00A0GB of 10\u00A0GB used · kept 30 days").fetchSemanticsNodes().isNotEmpty()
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

    @Test
    fun `in Urdu the add-ons' days are in Urdu, as every other date on the Urdu screens`() {
        val running = StorageAddonDto(7, "+5 GB", 5 * gb, "month", "2026-12-15T10:00:00+00:00", "2027-01-15T10:00:00+00:00")
        val upcoming = running.copy(id = 8, startsAt = "2027-01-15T10:00:00+00:00", endsAt = "2027-02-15T10:00:00+00:00")
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.Urdu) {
                StoragePage(
                    load = { StorageDto(recordingsBytes = 900 * mb, recordingsCount = 12, retentionDays = 30) },
                    planStorage = null,
                    keepHours = 48,
                    highlight = null,
                    onBack = {},
                    storage = info("ok").copy(addonBytes = 5 * gb, addons = listOf(running)),
                    loadAddons = { StorageAddonsDto(allowed = true, active = listOf(running), upcoming = listOf(upcoming)) }
                )
            }
        }
        val until = ur.getString(R.string.sto_addon_until, "15 جنوری 2027")
        val starts = ur.getString(R.string.sto_addon_starts, "15 جنوری 2027")
        pumpUntil("the add-ons") { compose.onAllNodesWithText(starts).fetchSemanticsNodes().isNotEmpty() }
        compose.onNodeWithText(until).assertExists()
        assertTrue(compose.onAllNodesWithText("Jan", substring = true).fetchSemanticsNodes().isEmpty())
    }

    @Test
    fun `one size unit on every screen, counted in 1024s, so the card and the row both say 1_2 GB`() {
        // Plan & usage's storage meter: "286.1 MB of 5 GB", as the storage line counts.
        assertEquals("286.1 MB of 5 GB", planLimitWords(en, "storage_bytes", 300_000_000, 5 * gb))
        assertEquals(StorageRules.size(5 * gb), planLimitWords(en, "storage_bytes", null, 5 * gb))
        // In Urdu each size stays left to right inside the line, so its unit stays after its number.
        assertEquals("\u20665 GB\u2069 میں سے \u2066286.1 MB\u2069", planLimitWords(ur, "storage_bytes", 300_000_000, 5 * gb))

        StorageWatch.take(app, info("ok"))
        show {
            EchoV2Theme(darkTheme = false) {
                V2SettingsRoot(AppSettings(), ProfileState.Ready(profile()), true, {}, {}, { _, _ -> }, {}, {})
            }
        }
        pumpUntil("the row's line") {
            compose.onAllNodesWithText("1.2\u00A0GB of 10\u00A0GB used", substring = true).fetchSemanticsNodes().isNotEmpty()
        }
        // The profile card leaves storage to this row.
        assertTrue("the card", compose.onAllNodesWithText("318 recordings", substring = true).fetchSemanticsNodes().isEmpty())
        assertTrue("never 1.3 GB", compose.onAllNodesWithText("1.3\u00A0GB", substring = true).fetchSemanticsNodes().isEmpty())
    }

    @Test
    fun `an older server's Storage page counts in 1024s too`() {
        show {
            EchoV2Theme(darkTheme = false) {
                StoragePage(
                    load = { StorageDto(recordingsBytes = 1_288_490_189, recordingsCount = 12, retentionDays = 30) },
                    planStorage = LimitDto(limit = 5 * gb, used = 1_288_490_189),
                    keepHours = 48,
                    highlight = null,
                    onBack = {},
                    storage = null
                )
            }
        }
        pumpUntil("the page") { compose.onAllNodesWithText("1.2 GB of 5 GB").fetchSemanticsNodes().isNotEmpty() }
        assertTrue(compose.onAllNodesWithText("1.2 GB", substring = true).fetchSemanticsNodes().size >= 2)
        assertTrue(compose.onAllNodesWithText("1.3 GB", substring = true).fetchSemanticsNodes().isEmpty())
        assertTrue(compose.onAllNodesWithText("5.4 GB", substring = true).fetchSemanticsNodes().isEmpty())
    }

    private fun press(words: String) {
        val node = compose.onAllNodes(hasText(words) and hasClickAction()).onFirst()
        runCatching { node.performScrollTo() }
        node.performClick()
        compose.waitForIdle()
    }

    private fun waitFor(words: String) = pumpUntil(words) { compose.onAllNodes(hasText(words)).fetchSemanticsNodes().isNotEmpty() }

    @Test
    fun `Change plan is there on any plan the server has, the top one too, and opens Plan & usage`() {
        runBlocking { app.pairLocally(server) }
        val offers = listOf(
            PlanOfferDto("free", "Free"),
            PlanOfferDto("pro", "Pro", pricePkr = 2_999),
            PlanOfferDto("business", "Business", pricePkr = 9_999)
        )
        // The top plan: nothing above it, yet the plan can be changed (down) from Plan & usage.
        vm.updateSettings { it.copy(plan = PlanState(key = "business", name = "Business", offers = offers)) }
        pumpUntil("the plan") { vm.settings.value.plan.key == "business" }
        // The page reads the storage again as it opens.
        server.on(
            "GET",
            "/api/v1/storage",
            FakeServer.json(
                200,
                """{"data":{"used_bytes":1288490189,"total_bytes":10737418240,"level":"ok","full_device_days":7,
                "plan":{"key":"business","name":"Business","storage_bytes":10737418240}}}"""
            )
        )
        server.on(
            "GET",
            "/api/storage",
            FakeServer.json(200, """{"recordings_bytes": 1288490189, "recordings_count": 12, "retention_days": 30}""")
        )
        StorageWatch.take(app, info("ok"))
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    V2SettingsScreen(vm, UiFlags.Off, {}, {}, { p, _ -> androidx.compose.material3.Text("classic $p") }, { _, _ -> }, {})
                }
            }
        }
        press("Storage")
        waitFor("Change plan")
        press("Change plan")
        waitFor("Plan & usage")
        assertTrue("left Storage", compose.onAllNodes(hasText("Change plan")).fetchSemanticsNodes().isEmpty())
    }

    @Test
    fun `no Change plan without the server's plans or signed out`() {
        assertFalse(com.echoledger.mobile.ui.v2.storage.canChangePlan(PlanState(key = "pro"), signedIn = true))
        assertFalse(
            com.echoledger.mobile.ui.v2.storage.canChangePlan(
                PlanState(key = "pro", offers = listOf(PlanOfferDto("pro", "Pro"))),
                signedIn = false
            )
        )
        assertTrue(
            com.echoledger.mobile.ui.v2.storage.canChangePlan(
                PlanState(key = "pro", offers = listOf(PlanOfferDto("pro", "Pro"))),
                signedIn = true
            )
        )
        assertFalse(
            "a workspace member's plan isn't theirs",
            com.echoledger.mobile.ui.v2.storage.canChangePlan(
                PlanState(key = "pro", role = "member", offers = listOf(PlanOfferDto("pro", "Pro"))),
                signedIn = true
            )
        )
    }

    private fun answer(retention: String?) = com.echoledger.mobile.data.ApiJson.decodeFromString(
        com.echoledger.mobile.data.StorageAnswer.serializer(),
        """{"data":{"used_bytes":1288490189,"total_bytes":10737418240,"level":"ok"""" +
            (retention?.let { ""","retention_days":$it""" } ?: "") + "}}"
    ).data

    @Test
    fun `the row says the person's own Keep recordings for from the storage answer, null is kept forever`() {
        // 2.0.0-ao: GET /api/v1/storage says the effective days; the plan's default (the profile's 30) gives way.
        assertEquals("1.2\u00A0GB of 10\u00A0GB used · kept 60 days", storageRowLine(en, answer("60"), profile(retention = 30))!!.text)
        assertEquals("1.2\u00A0GB of 10\u00A0GB used · kept forever", storageRowLine(en, answer("null"), profile(retention = 30))!!.text)
        assertEquals(
            ur.getString(R.string.sto_used_of, "1.2\u00A0GB", "10\u00A0GB") + " · ہمیشہ رکھی جاتی ہیں",
            storageRowLine(ur, answer("null"), profile())!!.text
        )
        // An older server says nothing: GET /api/storage's days, 0 there being never.
        assertEquals("1.2\u00A0GB of 10\u00A0GB used · kept 30 days", storageRowLine(en, answer(null), profile(retention = 30))!!.text)
        assertEquals(
            "1.2\u00A0GB of 10\u00A0GB used · kept forever",
            storageRowLine(en, answer(null), profile(retention = null).copy(retentionNever = true))!!.text
        )
        assertEquals(
            "1.2\u00A0GB in 318 recordings · kept forever",
            storageRowLine(en, null, profile(retention = null).copy(retentionNever = true))!!.text
        )
        // Kept as read, also across the app's own copy (the last storage answer it keeps).
        val store = kotlinx.serialization.json.Json {
            ignoreUnknownKeys = true
            encodeDefaults = true
        }
        for (json in listOf(store, com.echoledger.mobile.data.ApiJson)) {
            for (read in listOf(answer("60"), answer("null"), answer(null))) {
                val again = json.decodeFromString(StorageInfoDto.serializer(), json.encodeToString(StorageInfoDto.serializer(), read))
                assertEquals(storageRowLine(en, read, profile())!!.text, storageRowLine(en, again, profile())!!.text)
            }
        }
    }
}
