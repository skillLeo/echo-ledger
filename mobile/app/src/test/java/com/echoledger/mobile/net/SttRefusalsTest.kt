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

/** ADM-01: the phone tells the server when AssemblyAI refuses its live session for no credit or a bad key. */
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
    fun `assemblyAI's refusal words are read as no credit or a bad key, and nothing else is`() {
        // Universal-Streaming's Error messages before it closes with 1008 (AssemblyAI's "common session errors").
        assertEquals(SttRefusals.NO_CREDIT, SttRefusals.kindOf("Unauthorized Connection: Insufficient funds"))
        assertEquals(SttRefusals.NO_CREDIT, SttRefusals.kindOf("Unauthorized Connection: No metronome account found"))
        assertEquals(SttRefusals.BAD_KEY, SttRefusals.kindOf("Unauthorized Connection: Invalid API key"))
        assertEquals(SttRefusals.BAD_KEY, SttRefusals.kindOf("Unauthorized Connection: API key is disabled"))
        assertNull(SttRefusals.kindOf("Unauthorized Connection: Too many concurrent sessions"))
        assertNull(SttRefusals.kindOf("Unauthorized Connection: Signature has expired"))
        assertNull(SttRefusals.kindOf("Session Cancelled: An error occurred"))
        assertNull(SttRefusals.kindOf(null))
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
