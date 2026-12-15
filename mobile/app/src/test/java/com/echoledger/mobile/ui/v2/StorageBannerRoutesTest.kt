package com.echoledger.mobile.ui.v2

import androidx.compose.material3.Text
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.onAllNodesWithText
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.live.LiveEntry
import com.echoledger.mobile.ui.v2.shell.ClassicScreens
import com.echoledger.mobile.ui.v2.shell.EchoV2Shell
import com.echoledger.mobile.ui.v2.shell.UiFlags
import com.echoledger.mobile.ui.v2.shell.V2Route
import com.echoledger.mobile.ui.v2.shell.storageBannerOn
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.annotation.Config

/**
 * The storage banner (STO-C) under the header of every new-design page, not only the main tabs: the recording page,
 * Projects, Settings and its pages, Activity, the Trash, Requests, the check-up and Live Translate. Classic pages draw
 * none of it.
 */
@Config(qualifiers = "w393dp-h852dp")
class StorageBannerRoutesTest : ScreenTest() {
    private val classic = ClassicScreens(
        home = { Text("Classic activity") },
        library = { Text("Classic library") },
        live = { Text("Classic live") },
        ask = { Text("Classic projects") },
        settings = { Text("Classic settings") },
        upgrade = {},
        liveEntry = { entry, _ -> Text("Classic ${entry.name}") },
        settingsPage = { id, _ -> Text("Classic page $id") }
    )

    private val flags = UiFlags(
        listOf(
            UiFlags.SHELL,
            UiFlags.LIBRARY,
            UiFlags.LIVE,
            UiFlags.ASK,
            UiFlags.SETTINGS,
            UiFlags.SETUP_HEALTH,
            UiFlags.HOME
        ).associateWith { true }
    )

    private var route by mutableStateOf<V2Route>(V2Route.Tabs)

    private val banner = "Storage almost full"

    private fun seed() {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(listOf(ServerFixtures.libraryItem("01K001")))))
        server.on("GET", "/api/activity", FakeServer.json(200, """{"data": [], "unread_count": 0}"""))
        server.on(
            "GET",
            "/api/v1/storage",
            FakeServer.json(
                200,
                """{"data":{"used_bytes":2040109465,"total_bytes":2147483648,"free_bytes":107374183,"percent":95.0,"level":"urgent",
                "hours_left":7.2,"full_device_days":7,"addons_allowed":false}}"""
            )
        )
        runBlocking { app.graph.library.refresh() }
    }

    private fun shell() = show {
        key(route) {
            EchoV2Shell(
                vm,
                flags,
                darkTheme = false,
                classic = classic,
                onSwitchToClassic = {},
                language = EchoLanguage.English,
                onRecordNow = { true },
                startRoute = route
            )
        }
    }

    private fun has(words: String) =
        compose.onAllNodesWithText(words, substring = true, useUnmergedTree = true).fetchSemanticsNodes().isNotEmpty()

    @Test
    fun `every new-design page shows the banner under its header`() {
        seed()
        shell()
        val pages = listOf(
            V2Route.Tabs,
            V2Route.Recording("01K001"),
            V2Route.Projects,
            V2Route.Settings,
            V2Route.SettingsPage("language"),
            V2Route.SettingsPage("plan"),
            // Privacy & data, now that Storage is its own row (and page) beside it.
            V2Route.SettingsPage("privacy"),
            V2Route.Activity,
            V2Route.Trash,
            V2Route.Requests(),
            V2Route.Setup,
            V2Route.Live(LiveEntry.WatchTranslate)
        )
        pages.forEach { page ->
            route = page
            pumpUntil("the banner on $page") { has(banner) }
        }
    }

    @Test
    fun `the Storage page itself has no banner over it`() {
        seed()
        route = V2Route.SettingsPage("storage")
        shell()
        pumpUntil("the Storage page") { has("What's using space") }
        assertFalse(has(banner))
    }

    @Test
    fun `classic pages show nothing of it`() {
        seed()
        route = V2Route.ClassicPage("devices")
        shell()
        pumpUntil("the classic page") { has("Classic page devices") }
        assertFalse(has(banner))
    }

    @Test
    fun `the banner's routes`() {
        assertTrue(storageBannerOn(V2Route.Recording("x")))
        assertTrue(storageBannerOn(V2Route.SettingsPage("plan")))
        assertFalse(storageBannerOn(V2Route.ClassicSettings))
        assertFalse(storageBannerOn(V2Route.ClassicPage("devices")))
    }
}
