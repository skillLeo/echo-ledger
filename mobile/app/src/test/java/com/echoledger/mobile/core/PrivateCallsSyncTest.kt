package com.echoledger.mobile.core

import com.echoledger.mobile.data.ApiJson
import com.echoledger.mobile.data.ServerConfig
import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.bodyText
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * The account's switch kept in step with the server (V23-12): read with `GET /api/config` under `ca_privacy_v2`, each
 * key sent on its own with `PATCH /api/call-rules/preferences`, a change that could not be sent kept waiting, and the
 * flag off forgetting the account's value (every window starts Private again).
 */
class PrivateCallsSyncTest : AppTest() {
    private val path = "/api/call-rules/preferences"

    private fun api() = ApiClient(server.baseUrl, pins = emptyList(), token = "eld_test")

    private fun sent(): List<String> = server.requestsTo("PATCH", path).map { it.bodyText() }

    private fun config(flag: Boolean, preferences: String?): ServerConfig = ApiJson.decodeFromString(
        ServerConfig.serializer(),
        """
        {
          "device": {"id":"dev_1","name":"Pixel","platform":"android","source_device":"phone"},
          "server_time": "2026-12-20T00:00:00Z",
          "retention_days": 30,
          "upload": {"chunk_size_bytes": 1048576, "max_recording_bytes": 2147483648, "accepted_mimes": ["audio/ogg"]},
          "ui_flags": {"ca_privacy_v2": $flag}
          ${if (preferences != null) ""","call_rules": {"preferences": $preferences}""" else ""}
        }
        """.trimIndent()
    )

    @Test
    fun `the one-time turn-on sends the switch and the marker, each on its own`() = runBlocking {
        server.on("PATCH", path, FakeServer.json(200, "{}"))
        val store = app.graph.settings
        PrivateCallsSync.follow(store, api(), config(true, """{"hide_live_words": false}"""))
        assertEquals(listOf("""{"hide_live_words":true}""", """{"private_calls_migrated":true}"""), sent())
        val kept = store.current()
        assertEquals(true, kept.accountPrivateCalls)
        assertTrue(kept.privateCallsNotice)
    }

    @Test
    fun `a change that could not be sent waits, and goes with the next config`() = runBlocking {
        server.on("PATCH", path, FakeServer.json(500, "{}"))
        val store = app.graph.settings
        store.update { it.copy(privateCallsMigrated = true, accountPrivateCalls = true) }
        PrivateCallsSync.turn(store, api(), on = false)
        assertEquals(1, sent().size)
        assertEquals("not sent: still waiting", false, store.current().privateCallsPending)
        server.on("PATCH", path, FakeServer.json(200, "{}"))
        PrivateCallsSync.follow(store, api(), config(true, """{"hide_live_words": true, "private_calls_migrated": true}"""))
        assertEquals(listOf("""{"hide_live_words":false}""", """{"hide_live_words":false}"""), sent())
        val kept = store.current()
        assertEquals("this phone's change won", false, kept.accountPrivateCalls)
        assertNull("the server has it now", kept.privateCallsPending)
    }

    @Test
    fun `the flag off forgets the account's value, and nothing is sent`() = runBlocking {
        val store = app.graph.settings
        store.update { it.copy(accountPrivateCalls = false, privateCallsMigrated = true) }
        PrivateCallsSync.follow(store, api(), config(false, """{"hide_live_words": false}"""))
        assertNull(store.current().accountPrivateCalls)
        assertTrue(PrivateCalls.default(store.current()))
        assertEquals(emptyList<String>(), sent())
        assertFalse(store.current().privateCallsNotice)
    }
}
