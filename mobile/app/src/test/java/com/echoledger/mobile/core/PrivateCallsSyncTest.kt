package com.echoledger.mobile.core

import com.echoledger.mobile.data.ApiJson
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.data.ServerConfig
import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pumpUntil
import kotlinx.coroutines.launch
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.booleanOrNull
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * The account's switch kept in step with the server (V23-12): read with `GET /api/config` under `ca_privacy_v2`, each
 * key sent on its own with `PATCH /api/call-rules/preferences`, a change that could not be sent kept waiting, and the
 * flag off forgetting the account's value (every window starts Private again). The fake answers as the server's
 * CallRules does: `preferences` has every key it keeps (with its default), and a key it doesn't keep is a 422.
 */
class PrivateCallsSyncTest : AppTest() {
    private val path = "/api/call-rules/preferences"

    /** The server's CallRules::PREFERENCES and their defaults; [PrivateCalls.MIGRATED] only where the server keeps it. */
    private val kept = linkedMapOf<String, Any?>(
        "hide_live_words" to true,
        "block_screenshots" to false,
        "hint_seen" to false,
        "always_offered" to false,
        "streak" to null
    )

    private fun serve(knowsMarker: Boolean, refuseMarker: Boolean = false, fail: Boolean = false) {
        if (knowsMarker) kept.putIfAbsent(PrivateCalls.MIGRATED, false) else kept.remove(PrivateCalls.MIGRATED)
        server.on("PATCH", path) { request ->
            val body = Json.parseToJsonElement(request.bodyText()).jsonObject
            val unknown = body.keys.filter { it !in kept || (refuseMarker && it == PrivateCalls.MIGRATED) }
            when {
                fail -> FakeServer.json(500, """{"message":"Server error"}""")

                unknown.isNotEmpty() -> FakeServer.json(
                    422,
                    """{"message":"That is not one of the preferences.","errors":{"${unknown.first()}":["That is not one of the preferences."]}}"""
                )

                else -> {
                    body.forEach { (k, v) -> kept[k] = v.jsonPrimitive.booleanOrNull }
                    FakeServer.json(200, """{"preferences":${preferences()}}""")
                }
            }
        }
    }

    private fun preferences(): String = kept.entries.joinToString(",", "{", "}") { (k, v) -> "\"$k\":${v ?: "null"}" }

    private fun api() = ApiClient(server.baseUrl, pins = emptyList(), token = "eld_test")

    private fun sent(): List<String> = server.requestsTo("PATCH", path).map { it.bodyText() }

    private fun config(flag: Boolean, withRules: Boolean = true): ServerConfig = ApiJson.decodeFromString(
        ServerConfig.serializer(),
        """
        {
          "device": {"id":"dev_1","name":"Pixel","platform":"android","source_device":"phone"},
          "server_time": "2026-12-20T00:00:00Z",
          "retention_days": 30,
          "upload": {"chunk_size_bytes": 1048576, "max_recording_bytes": 2147483648, "accepted_mimes": ["audio/ogg"]},
          "ui_flags": {"ca_privacy_v2": $flag}
          ${if (withRules) ""","call_rules": {"preferences": ${preferences()}}""" else ""}
        }
        """.trimIndent()
    )

    @Test
    fun `a server that keeps the marker - the one-time turn-on sends the switch and the marker, each on its own`() = runBlocking {
        serve(knowsMarker = true)
        kept["hide_live_words"] = false
        val store = app.graph.settings
        PrivateCallsSync.follow(store, api(), config(true))
        assertEquals(listOf("""{"hide_live_words":true}""", """{"private_calls_migrated":true}"""), sent())
        assertEquals(true, kept["hide_live_words"])
        assertEquals(true, kept[PrivateCalls.MIGRATED])
        val now = store.current()
        assertEquals(true, now.accountPrivateCalls)
        assertTrue(now.privateCallsNotice)
    }

    @Test
    fun `today's server, without the marker - nothing is turned on or sent, and this phone marks it done`() = runBlocking {
        serve(knowsMarker = false)
        kept["hide_live_words"] = false
        val store = app.graph.settings
        PrivateCallsSync.follow(store, api(), config(true))
        assertEquals(emptyList<String>(), sent())
        assertEquals("the account's off stays", false, kept["hide_live_words"])
        val now = store.current()
        assertEquals(false, now.accountPrivateCalls)
        assertTrue(now.privateCallsMigrated)
        assertFalse(now.privateCallsNotice)
    }

    @Test
    fun `a marker the server refuses (422) is not asked again, and the switch it went with stays sent`() = runBlocking {
        serve(knowsMarker = true, refuseMarker = true)
        kept["hide_live_words"] = false
        val store = app.graph.settings
        PrivateCallsSync.follow(store, api(), config(true))
        assertEquals(listOf("""{"hide_live_words":true}""", """{"private_calls_migrated":true}"""), sent())
        assertEquals(true, kept["hide_live_words"])
        assertEquals("refused: the server still says not done", false, kept[PrivateCalls.MIGRATED])
        assertNull("the switch is not waiting", store.current().privateCallsPending)
        // The next config says not done again: this phone asks nothing more.
        PrivateCallsSync.follow(store, api(), config(true))
        assertEquals(2, sent().size)
    }

    @Test
    fun `a change that could not be sent waits, and goes with the next config`() = runBlocking {
        serve(knowsMarker = false, fail = true)
        val store = app.graph.settings
        store.update { it.copy(privateCallsMigrated = true, accountPrivateCalls = true) }
        PrivateCallsSync.turn(store, api(), on = false)
        assertEquals(1, sent().size)
        assertEquals("not sent: still waiting", false, store.current().privateCallsPending)
        serve(knowsMarker = false)
        PrivateCallsSync.follow(store, api(), config(true))
        assertEquals(listOf("""{"hide_live_words":false}""", """{"hide_live_words":false}"""), sent())
        assertEquals(false, kept["hide_live_words"])
        val now = store.current()
        assertEquals("this phone's change won", false, now.accountPrivateCalls)
        assertNull("the server has it now", now.privateCallsPending)
    }

    @Test
    fun `the flag off forgets the account's value, and nothing is sent`() = runBlocking {
        serve(knowsMarker = false)
        val store = app.graph.settings
        store.update { it.copy(accountPrivateCalls = false, privateCallsMigrated = true) }
        PrivateCallsSync.follow(store, api(), config(false))
        assertNull(store.current().accountPrivateCalls)
        assertTrue(PrivateCalls.default(store.current()))
        assertEquals(emptyList<String>(), sent())
        assertFalse(store.current().privateCallsNotice)
    }

    @Test
    fun `signing out forgets the switch, so a change not sent yet never goes for the next account`() = runBlocking {
        serve(knowsMarker = false, fail = true)
        val store = app.graph.settings
        store.update { it.copy(privateCallsMigrated = true, accountPrivateCalls = true, privateCallsNotice = true) }
        PrivateCallsSync.turn(store, api(), on = false)
        assertEquals(false, store.current().privateCallsPending)
        val readBefore = store.current().signIns
        store.clearPairing()
        val out = store.current()
        assertNull(out.accountPrivateCalls)
        assertNull(out.privateCallsPending)
        assertFalse(out.privateCallsMigrated)
        assertFalse(out.privateCallsNotice)
        assertTrue("every window starts Private again", PrivateCalls.default(out))
        // A config read before the sign-out lands after it: nothing of the last account comes back.
        serve(knowsMarker = false)
        PrivateCallsSync.follow(store, api(), config(true), readBefore)
        assertNull(store.current().accountPrivateCalls)
        PrivateCallsSync.follow(store, api(), config(true), store.current().signIns)
        assertEquals("only the first account's failed send", 1, sent().size)
        assertEquals("the next account's own switch", true, store.current().accountPrivateCalls)
    }

    @Test
    fun `a config read for another sign-in is left alone`() = runBlocking {
        serve(knowsMarker = true)
        val store = app.graph.settings
        val readFor = store.current().signIns
        store.update { it.copy(signIns = it.signIns + 1) }
        PrivateCallsSync.follow(store, api(), config(true), readFor)
        assertEquals("no one-time turn-on for the last account's config", emptyList<String>(), sent())
        assertNull(store.current().accountPrivateCalls)
        assertFalse(store.current().privateCallsMigrated)
    }

    @Test
    fun `settings reach the windows - the account's switch for each new call, Private where none is kept`() {
        PrivateCalls.follow(AppSettings(accountPrivateCalls = false))
        assertEquals(setOf(LiveWindow.TRANSLATE), ShareGuard.captureHidden.value)
        assertEquals(ShareGuard.CALL_WINDOWS, ShareGuard.fromAccount.value)
        PrivateCalls.follow(AppSettings())
        assertEquals(LiveWindow.ALL, ShareGuard.captureHidden.value)
        assertEquals("nothing kept: no reason", emptySet<LiveWindow>(), ShareGuard.fromAccount.value)
        PrivateCalls.follow(null)
        assertEquals(LiveWindow.ALL, ShareGuard.captureHidden.value)
    }

    @Test
    fun `the app follows the stored settings`() {
        app.graph.scope.launch { app.graph.settings.update { it.copy(accountPrivateCalls = false) } }
        pumpUntil("the windows follow") { ShareGuard.captureHidden.value == setOf(LiveWindow.TRANSLATE) }
    }
}
