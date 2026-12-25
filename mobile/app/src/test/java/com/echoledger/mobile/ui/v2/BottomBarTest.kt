package com.echoledger.mobile.ui.v2

import com.echoledger.mobile.data.ApiJson
import com.echoledger.mobile.data.ServerConfig
import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.ui.v2.shell.BottomBar
import com.echoledger.mobile.ui.v2.shell.BottomBarSync
import com.echoledger.mobile.ui.v2.shell.UiFlags
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * The phone's bottom bar (2.0.0-cg, behind `sidebar_custom`): which tabs it draws from what the account keeps, what More
 * lists, the choices Settings › Bottom bar makes, and the tabs kept in step with the server (read when the config's
 * sidebar version moved, one `PUT {phone_tabs}` per change, sent again when it failed, forgotten with the flag off).
 */
class BottomBarTest : AppTest() {
    private val path = "/api/settings/sidebar"
    private var version = 0
    private var tabs = BottomBar.DEFAULT

    private fun answer() = """{"order":["record","library","projects","live","coach","ask","activity","help","settings","account"],
        "hidden":[],"names":true,"seen":[],"new":[],"phone_tabs":${tabs.joinToString(",", "[", "]") { "\"$it\"" }},
        "is_default":false,"version":$version,"updated_at":null,
        "default":{"order":[],"hidden":[],"names":true,"phone_tabs":["library","projects","live","ask"]}}"""

    /** The server's SidebarController: normalizes phone_tabs as the contract says, and counts the version up. */
    private fun serve(fail: Boolean = false) {
        server.on("GET", path) { FakeServer.json(200, answer()) }
        server.on("PUT", path) { request ->
            if (fail) return@on FakeServer.json(500, """{"message":"Server error"}""")
            val sent = Regex("\"([a-z_]+)\"").findAll(request.bodyText().substringAfter("phone_tabs")).map { it.groupValues[1] }.toList()
            val phone = listOf("library", "projects", "live", "coach", "ask", "activity")
            tabs = sent.filter { it in phone }.distinct().take(4).ifEmpty { BottomBar.DEFAULT }
            version++
            FakeServer.json(200, answer())
        }
    }

    private fun api() = ApiClient(server.baseUrl, pins = emptyList(), token = "eld_test")

    private fun config(flag: Boolean, sidebar: Int? = null): ServerConfig = ApiJson.decodeFromString(
        ServerConfig.serializer(),
        """
        {
          "device": {"id":"dev_1","name":"Pixel","platform":"android","source_device":"phone"},
          "server_time": "2026-12-25T00:00:00Z",
          "retention_days": 30,
          "upload": {"chunk_size_bytes": 1048576, "max_recording_bytes": 2147483648, "accepted_mimes": ["audio/ogg"]},
          "ui_flags": {"sidebar_custom": $flag}
          ${sidebar?.let { ""","sidebar": {"version": $it}""" } ?: ""}
        }
        """.trimIndent()
    )

    @Test
    fun `the bar draws the account's tabs the phone has, each once, at most four, else today's four`() {
        assertEquals(listOf("library", "projects", "live", "ask"), BottomBar.tabs(null))
        assertEquals(BottomBar.DEFAULT, BottomBar.tabs(emptyList()))
        assertEquals(
            "coach has no page on the phone; unknown ids are skipped",
            listOf("ask", "activity"),
            BottomBar.tabs(listOf("coach", "ask", "future", "activity"))
        )
        assertEquals(listOf("ask", "library"), BottomBar.tabs(listOf("ask", "library", "ask")))
        assertEquals(
            listOf("activity", "ask", "live", "projects"),
            BottomBar.tabs(listOf("activity", "ask", "live", "projects", "library"))
        )
        assertEquals("nothing the phone has: the default", BottomBar.DEFAULT, BottomBar.tabs(listOf("coach", "help", "settings")))
    }

    @Test
    fun `More lists what is not on the bar, and the choices keep one to four tabs`() {
        assertEquals(listOf("activity"), BottomBar.more(BottomBar.DEFAULT))
        assertEquals(listOf("library", "projects", "live"), BottomBar.more(listOf("ask", "activity")))
        // Moving.
        assertEquals(listOf("projects", "library", "live", "ask"), BottomBar.moved(BottomBar.DEFAULT, 0, 1))
        assertEquals(listOf("ask", "library", "projects", "live"), BottomBar.moved(BottomBar.DEFAULT, 3, 0))
        assertEquals(BottomBar.DEFAULT, BottomBar.moved(BottomBar.DEFAULT, 2, 7))
        // Adding: never past four, never twice, only a tab the phone has.
        assertEquals(BottomBar.DEFAULT, BottomBar.added(BottomBar.DEFAULT, "activity"))
        assertEquals(listOf("ask", "activity"), BottomBar.added(listOf("ask"), "activity"))
        assertEquals(listOf("ask"), BottomBar.added(listOf("ask"), "ask"))
        assertEquals(listOf("ask"), BottomBar.added(listOf("ask"), "coach"))
        // Taking off: the last tab stays.
        assertEquals(listOf("library", "projects", "live"), BottomBar.removed(BottomBar.DEFAULT, "ask"))
        assertEquals(listOf("ask"), BottomBar.removed(listOf("ask"), "ask"))
        assertTrue(BottomBar.isDefault(listOf("library", "projects", "live", "ask")))
        assertFalse(BottomBar.isDefault(listOf("projects", "library", "live", "ask")))
    }

    @Test
    fun `the flag is the person's sidebar_custom, off by default and on an older server`() {
        assertFalse(BottomBar.on(UiFlags.Off))
        assertFalse(BottomBar.on(UiFlags(mapOf("ui_v2.shell" to true))))
        assertTrue(BottomBar.on(UiFlags(mapOf("sidebar_custom" to true))))
        assertNull("an older server's config has no sidebar", config(false).sidebar)
        assertEquals(4, config(true, sidebar = 4).sidebar?.version)
    }

    @Test
    fun `the tabs are read once, and again only when the config's version moved`() = runBlocking {
        serve()
        tabs = listOf("ask", "activity")
        version = 3
        val store = app.graph.settings
        BottomBarSync.follow(store, api(), config(true, sidebar = 3))
        assertEquals(listOf("ask", "activity"), store.current().phoneTabs)
        assertEquals(3, store.current().sidebarVersion)
        BottomBarSync.follow(store, api(), config(true, sidebar = 3))
        assertEquals("the same version: not read again", 1, server.requestsTo("GET", path).size)
        // Changed on another phone.
        tabs = listOf("projects")
        version = 4
        BottomBarSync.follow(store, api(), config(true, sidebar = 4))
        assertEquals(2, server.requestsTo("GET", path).size)
        assertEquals(listOf("projects"), store.current().phoneTabs)
        assertTrue("nothing is ever sent by a read", server.requestsTo("PUT", path).isEmpty())
    }

    @Test
    fun `a choice shows at once and goes as one PUT of phone_tabs only`() = runBlocking {
        serve()
        val store = app.graph.settings
        BottomBarSync.choose(store, api(), listOf("ask", "library", "activity"))
        val sent = server.requestsTo("PUT", path).map { it.bodyText() }
        assertEquals(listOf("""{"phone_tabs":["ask","library","activity"]}"""), sent)
        val now = store.current()
        assertEquals(listOf("ask", "library", "activity"), now.phoneTabs)
        assertNull("the server has it", now.phoneTabsPending)
        assertEquals(1, now.sidebarVersion)
    }

    @Test
    fun `a choice that could not be sent waits, is drawn meanwhile, and goes with the next config`() = runBlocking {
        serve(fail = true)
        val store = app.graph.settings
        BottomBarSync.choose(store, api(), listOf("activity"))
        assertEquals(listOf("activity"), store.current().phoneTabs)
        assertEquals("still waiting", listOf("activity"), store.current().phoneTabsPending)
        serve()
        BottomBarSync.follow(store, api(), config(true, sidebar = 9))
        assertEquals(2, server.requestsTo("PUT", path).size)
        assertTrue("the waiting choice wins over a read", server.requestsTo("GET", path).isEmpty())
        val now = store.current()
        assertEquals(listOf("activity"), now.phoneTabs)
        assertNull(now.phoneTabsPending)
        assertEquals(listOf("activity"), tabs)
    }

    @Test
    fun `with the flag off the tabs are forgotten and nothing is asked`() = runBlocking {
        serve()
        val store = app.graph.settings
        store.update { it.copy(phoneTabs = listOf("ask"), phoneTabsPending = listOf("ask"), sidebarVersion = 2) }
        BottomBarSync.follow(store, api(), config(false))
        val now = store.current()
        assertNull(now.phoneTabs)
        assertNull(now.phoneTabsPending)
        assertNull(now.sidebarVersion)
        assertTrue(server.requestsTo("GET", path).isEmpty() && server.requestsTo("PUT", path).isEmpty())
        assertEquals("the bar is today's again", BottomBar.DEFAULT, BottomBar.tabs(now.phoneTabs))
    }

    @Test
    fun `signing out forgets the tabs, so a choice not sent yet never goes for the next account`() = runBlocking {
        serve(fail = true)
        val store = app.graph.settings
        BottomBarSync.choose(store, api(), listOf("activity"))
        assertEquals(listOf("activity"), store.current().phoneTabsPending)
        store.clearPairing()
        val now = store.current()
        assertNull(now.phoneTabs)
        assertNull(now.phoneTabsPending)
        assertNull(now.sidebarVersion)
        serve()
        BottomBarSync.follow(store, api(), config(true, sidebar = 1))
        assertEquals("only the failed send of the first account", 1, server.requestsTo("PUT", path).size)
    }

    @Test
    fun `an answer that lands after another sign-in is dropped`() = runBlocking {
        val store = app.graph.settings
        tabs = listOf("ask")
        version = 5
        // Another account signs in while the read is on its way.
        server.on("GET", path) {
            runBlocking { store.update { s -> s.copy(signIns = s.signIns + 1) } }
            FakeServer.json(200, answer())
        }
        BottomBarSync.follow(store, api(), config(true, sidebar = 5))
        assertEquals(1, server.requestsTo("GET", path).size)
        assertNull("the last account's tabs are not kept", store.current().phoneTabs)
        assertNull(store.current().sidebarVersion)
    }

    @Test
    fun `a config read before a sign-out or another sign-in is left alone`() = runBlocking {
        serve()
        val store = app.graph.settings
        val readFor = store.current().signIns
        store.clearPairing()
        BottomBarSync.follow(store, api(), config(true, sidebar = 5), readFor)
        assertEquals("nothing read for the last account", 0, server.requestsTo("GET", path).size)
        assertNull(store.current().phoneTabs)
    }
}
