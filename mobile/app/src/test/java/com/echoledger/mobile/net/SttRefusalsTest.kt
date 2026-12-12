package com.echoledger.mobile.net

import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.bodyText
import java.io.IOException
import java.util.concurrent.CopyOnWriteArrayList
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/** ADM-01: the phone tells the server when AssemblyAI refuses its live session, with the desktop's kinds. */
class SttRefusalsTest {
    private val sent = CopyOnWriteArrayList<String>()
    private var now = 1_000_000L
    private var failWith: Throwable? = null

    @Before
    fun install() {
        SttRefusals.resetForTest()
        SttRefusals.clock = { now }
        SttRefusals.install(CoroutineScope(Dispatchers.Unconfined)) { kind ->
            failWith?.let { throw it }
            sent += kind
        }
    }

    @After
    fun reset() = SttRefusals.resetForTest()

    @Test
    fun `assemblyAI's Error messages are read with the desktop's kinds`() {
        // Universal-Streaming's Error messages before it closes with 1008 (AssemblyAI's "common session errors").
        assertEquals(SttRefusals.NO_CREDIT, SttRefusals.kindOf("Unauthorized Connection: Insufficient funds"))
        assertEquals("no_credit", SttRefusals.kindOf("Unauthorized Connection: Account has a negative balance"))
        assertEquals("no_credit", SttRefusals.kindOf("Unauthorized Connection: Payment required"))
        assertEquals(SttRefusals.BAD_KEY, SttRefusals.kindOf("Unauthorized Connection: Invalid API key"))
        assertEquals(SttRefusals.BAD_KEY, SttRefusals.kindOf("Unauthorized Connection: API key is disabled"))
        // As the desktop: too many sessions this minute, and any other refusal (a billing account it can't find).
        assertEquals("too_many", SttRefusals.kindOf("Unauthorized Connection: Too many concurrent sessions"))
        assertEquals("other", SttRefusals.kindOf("Unauthorized Connection: No metronome account found"))
        // No refusal: a token that expired before it was used, a session that ended otherwise, nothing at all.
        assertNull(SttRefusals.kindOf("Unauthorized Connection: Signature has expired"))
        assertNull(SttRefusals.kindOf("Session Cancelled: An error occurred"))
        assertNull(SttRefusals.kindOf(null))
    }

    @Test
    fun `a close is read by its code and its words, as the desktop reads it`() {
        assertEquals("no_credit", SttRefusals.kindOf(1008, "Insufficient funds"))
        assertEquals("bad_key", SttRefusals.kindOf(1008, "Invalid API key"))
        assertEquals("other", SttRefusals.kindOf(1008, "Session Cancelled: An error occurred"))
        assertEquals("other", SttRefusals.kindOf(3007, "Input duration violation"))
        assertEquals("too_many", SttRefusals.kindOf(1008, "Too many concurrent sessions"))
        assertEquals("other", SttRefusals.kindOf(3006, "Unknown error"))
        assertNull(SttRefusals.kindOf(3006, "Session idle for too long: inactivity"))
        assertNull(SttRefusals.kindOf(1000, ""))
        assertNull(SttRefusals.kindOf(1006, "Insufficient funds"))
        assertNull(SttRefusals.kindOf(1008, "Signature has expired"))
    }

    @Test
    fun `signed out, a refusal is not sent and starts no quiet time`() = runBlocking {
        val server = FakeServer()
        try {
            server.on("POST", "/api/v1/stt/refusals", FakeServer.empty(204))
            var api: ApiClient? = null
            SttRefusals.resetForTest()
            SttRefusals.clock = { now }
            SttRefusals.install(CoroutineScope(Dispatchers.Unconfined), send = SttRefusals.through { api })
            SttRefusals.report(SttRefusals.NO_CREDIT)
            assertTrue(server.requestsTo("POST", "/api/v1/stt/refusals").isEmpty())
            // Signed in a moment later: the next refusal is told at once, not after ten minutes.
            api = ApiClient(server.baseUrl, pins = emptyList(), token = "7|eld_0123456789abcdef")
            SttRefusals.report(SttRefusals.NO_CREDIT)
            val deadline = System.nanoTime() + 5_000_000_000L
            while (server.requestsTo("POST", "/api/v1/stt/refusals").isEmpty() && System.nanoTime() < deadline) Thread.sleep(10)
            assertEquals(1, server.requestsTo("POST", "/api/v1/stt/refusals").size)
        } finally {
            server.close()
        }
    }

    @Test
    fun `another account starts afresh, its quiet times and a server that did not know the call forgotten`() {
        var epoch = 1
        SttRefusals.resetForTest()
        SttRefusals.clock = { now }
        SttRefusals.install(CoroutineScope(Dispatchers.Unconfined), { epoch }) { kind ->
            failWith?.let { throw it }
            sent += kind
        }
        SttRefusals.report(SttRefusals.NO_CREDIT)
        epoch++
        SttRefusals.report(SttRefusals.NO_CREDIT)
        assertEquals("a sign-out or sign-in ends the quiet time", listOf(SttRefusals.NO_CREDIT, SttRefusals.NO_CREDIT), sent)

        failWith = ApiException(404, "Not found", "not_found")
        epoch++
        SttRefusals.report(SttRefusals.BAD_KEY)
        failWith = null
        SttRefusals.report(SttRefusals.OTHER)
        assertEquals(2, sent.size)
        epoch++
        SttRefusals.report(SttRefusals.OTHER)
        assertEquals("the next account's server is asked again", SttRefusals.OTHER, sent.last())
    }

    @Test
    fun `a stream refused again and again is reported once every ten minutes per kind`() {
        repeat(5) { SttRefusals.onProviderError("Unauthorized Connection: Insufficient funds") }
        SttRefusals.onProviderError("Unauthorized Connection: Invalid API key")
        assertEquals(listOf(SttRefusals.NO_CREDIT, SttRefusals.BAD_KEY), sent)

        now += SttRefusals.QUIET_MS - 1
        SttRefusals.report(SttRefusals.NO_CREDIT)
        assertEquals(2, sent.size)

        now += 1
        SttRefusals.report(SttRefusals.NO_CREDIT)
        assertEquals(listOf(SttRefusals.NO_CREDIT, SttRefusals.BAD_KEY, SttRefusals.NO_CREDIT), sent)
    }

    @Test
    fun `a server that does not know the call is left alone for the rest of the process`() {
        failWith = ApiException(404, "Not found", "not_found")
        SttRefusals.report(SttRefusals.NO_CREDIT)
        failWith = null
        now += SttRefusals.QUIET_MS * 2
        SttRefusals.report(SttRefusals.NO_CREDIT)
        SttRefusals.report(SttRefusals.BAD_KEY)
        assertEquals(emptyList<String>(), sent)
    }

    @Test
    fun `a report the server answered but would not take is dropped, not sent again at the next refusal`() {
        // 403 (a role that cannot record), 422 (a kind or source it does not take), 429 (too many): as the desktop does.
        for (status in listOf(403, 422, 429)) {
            SttRefusals.resetForTest()
            sent.clear()
            SttRefusals.clock = { now }
            SttRefusals.install(CoroutineScope(Dispatchers.Unconfined)) { kind ->
                failWith?.let { throw it }
                sent += kind
            }
            failWith = ApiException(status, "Refused", "refused")
            SttRefusals.report(SttRefusals.NO_CREDIT)
            failWith = null
            SttRefusals.report(SttRefusals.NO_CREDIT)
            assertEquals("after $status", emptyList<String>(), sent)
            // A refusal after the quiet time is a new report, sent as any other.
            now += SttRefusals.QUIET_MS
            SttRefusals.report(SttRefusals.NO_CREDIT)
            assertEquals("after $status and the quiet time", listOf(SttRefusals.NO_CREDIT), sent)
        }
    }

    @Test
    fun `a server problem is tried again with the next refusal`() {
        failWith = ApiException(500, "Server error", null)
        SttRefusals.report(SttRefusals.NO_CREDIT)
        failWith = null
        SttRefusals.report(SttRefusals.NO_CREDIT)
        assertEquals(listOf(SttRefusals.NO_CREDIT), sent)
    }

    @Test
    fun `a report that did not arrive is tried again with the next refusal`() {
        failWith = IOException("offline")
        SttRefusals.report(SttRefusals.NO_CREDIT)
        failWith = null
        SttRefusals.report(SttRefusals.NO_CREDIT)
        assertEquals(listOf(SttRefusals.NO_CREDIT), sent)
    }

    @Test
    fun `nothing is sent before the app installs how`() {
        SttRefusals.resetForTest()
        SttRefusals.report(SttRefusals.NO_CREDIT)
        assertTrue(sent.isEmpty())
    }

    @Test
    fun `the report is the kind and the source only, to stt refusals, and a 404 is an ApiException`() = runBlocking {
        val server = FakeServer()
        try {
            server.on("POST", "/api/v1/stt/refusals", FakeServer.empty(204))
            val api = ApiClient(server.baseUrl, pins = emptyList(), token = "7|eld_0123456789abcdef")
            api.reportSttRefusal(SttRefusals.NO_CREDIT)
            val request = server.requestsTo("POST", "/api/v1/stt/refusals").single()
            val body = Json.parseToJsonElement(request.bodyText()).jsonObject
            assertEquals(setOf("kind", "source"), body.keys)
            assertEquals("no_credit", body["kind"]!!.jsonPrimitive.content)
            assertEquals("phone", body["source"]!!.jsonPrimitive.content)
            assertEquals("Bearer 7|eld_0123456789abcdef", request.headers["Authorization"])

            server.on("POST", "/api/v1/stt/refusals", FakeServer.json(404, """{"message":"Not found."}"""))
            val refused = runCatching { api.reportSttRefusal(SttRefusals.BAD_KEY) }.exceptionOrNull()
            assertEquals(404, (refused as ApiException).status)
        } finally {
            server.close()
        }
    }
}
