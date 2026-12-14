package com.echoledger.mobile.net

import com.echoledger.mobile.testsupport.FakeServer
import java.io.File
import java.nio.file.Files
import kotlinx.coroutines.runBlocking
import mockwebserver3.MockResponse
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Before
import org.junit.Test

/**
 * Export ▸ For AI, with screens (docs/API.md, since 2.1, AIX-01): `GET /api/transcripts/{id}/export?format=ai_zip|ai_pdf`
 * gives the file at once, or `202` with an export made on the server's queue, asked after at `GET /api/ai-exports/{id}`
 * until ready (its signed link, fetched without the token and only from this server) or failed.
 */
class ApiClientAiExportTest {
    private lateinit var server: FakeServer
    private lateinit var dir: File

    private val token = "7|eld_0123456789abcdef"

    @Before
    fun setUp() {
        server = FakeServer()
        dir = Files.createTempDirectory("ai-export").toFile()
    }

    @After
    fun tearDown() {
        server.close()
        dir.deleteRecursively()
    }

    private fun client() = ApiClient(server.baseUrl, pins = emptyList(), token = token)

    private fun file(name: String, body: String) = MockResponse.Builder().code(200).addHeader("Content-Type", "application/zip")
        .addHeader("Content-Disposition", "attachment; filename=\"$name\"").body(body).build()

    private fun job(
        status: String,
        url: String? = null,
        error: String? = null,
        code: Int = if (status ==
            "making"
        ) {
            202
        } else {
            200
        }
    ) = FakeServer.json(
        code,
        """{"id":"01JFAIEXPORT0000000000000A","status":"$status","url":${url?.let { "\"$it\"" } ?: "null"},""" +
            """"filename":"Acme kickoff 2026-10-24 (for AI).pdf","expires_at":null${error?.let { ",\"error\":\"$it\"" } ?: ""}}"""
    )

    @Test
    fun `a small recording's file comes at once, under the server's name, with the token`() = runBlocking {
        server.on("GET", "/api/transcripts/01JT/export", file("Acme kickoff 2026-10-24 (for AI).zip", "PK-zip"))
        var queued = false

        val saved = client().exportForAi("01JT", "ai_zip", dir, pollMs = 10) { queued = true }

        val asked = server.requestsTo("GET", "/api/transcripts/01JT/export").single()
        assertEquals("ai_zip", asked.url.queryParameter("format"))
        assertEquals("Bearer $token", asked.headers["Authorization"])
        assertEquals("Acme kickoff 2026-10-24 (for AI).zip", saved.name)
        assertEquals("PK-zip", saved.readText())
        assertFalse("nothing waited on the queue", queued)
        assertFalse("no half file left", File(dir, "${saved.name}.part").exists())
    }

    @Test
    fun `a large one is asked after until ready, then fetched from its signed link without the token`() = runBlocking {
        server.on("GET", "/api/transcripts/01JT/export", job("making"))
        var polls = 0
        server.on("GET", "/api/ai-exports/01JFAIEXPORT0000000000000A") {
            polls++
            if (polls < 3) job("making", code = 200) else job("ready", "${server.baseUrl}/ai-exports/01JF/download?signature=abc")
        }
        server.on("GET", "/ai-exports/01JF/download", MockResponse.Builder().code(200).body("%PDF-1.7").build())
        var queued = 0

        val saved = client().exportForAi("01JT", "ai_pdf", dir, pollMs = 10) { queued++ }

        assertEquals("the export said it was queued, once", 1, queued)
        assertEquals(3, polls)
        val download = server.requestsTo("GET", "/ai-exports/01JF/download").single()
        assertNull("a signed link is fetched without the token", download.headers["Authorization"])
        assertEquals("the job's own name when the link gives none", "Acme kickoff 2026-10-24 (for AI).pdf", saved.name)
        assertEquals("%PDF-1.7", saved.readText())
    }

    @Test
    fun `a failed export says so, with the server's words`() = runBlocking {
        server.on("GET", "/api/transcripts/01JT/export", job("making"))
        server.on("GET", "/api/ai-exports/.+", job("failed", error = "The pictures could not be read."))
        try {
            client().exportForAi("01JT", "ai_zip", dir, pollMs = 10)
            fail("a failed export must throw")
        } catch (e: AiExportException) {
            assertEquals(AiExportException.Reason.Failed, e.reason)
            assertEquals("The pictures could not be read.", e.serverWords)
        }
    }

    @Test
    fun `a link that is not on this server is never fetched`() = runBlocking {
        server.on("GET", "/api/transcripts/01JT/export", job("making"))
        server.on("GET", "/api/ai-exports/.+", job("ready", "https://elsewhere.example/ai-exports/01JF/download"))
        try {
            client().exportForAi("01JT", "ai_zip", dir, pollMs = 10)
            fail("a link elsewhere must be refused")
        } catch (e: AiExportException) {
            assertEquals(AiExportException.Reason.OffServer, e.reason)
        }
        assertTrue("nothing written", dir.listFiles().orEmpty().isEmpty())
    }

    @Test
    fun `an export that never finishes gives up after the wait`() = runBlocking {
        server.on("GET", "/api/transcripts/01JT/export", job("making"))
        server.on("GET", "/api/ai-exports/.+", FakeServer.json(200, """{"id":"01JFAIEXPORT0000000000000A","status":"making"}"""))
        try {
            client().exportForAi("01JT", "ai_zip", dir, pollMs = 10, waitMs = 50)
            fail("a stuck export must give up")
        } catch (e: AiExportException) {
            assertEquals(AiExportException.Reason.TooSlow, e.reason)
        }
        assertTrue("it asked a few times", server.requestsTo("GET", "/api/ai-exports/.+").size in 3..8)
    }

    @Test
    fun `the server's refusal is an ApiException as for any export`() = runBlocking {
        server.on(
            "GET",
            "/api/transcripts/01JT/export",
            FakeServer.json(404, """{"code":"transcript_not_found","message":"Transcript not found."}""")
        )
        try {
            client().exportForAi("01JT", "ai_zip", dir)
            fail("a 404 must throw")
        } catch (e: ApiException) {
            assertEquals(404, e.status)
            assertEquals("transcript_not_found", e.code)
        }
    }

    @Test
    fun `only the two formats for AI are asked`() {
        assertEquals(listOf("ai_zip", "ai_pdf"), AI_EXPORT_FORMATS)
        try {
            runBlocking { client().exportForAi("01JT", "docx", dir) }
            fail("docx is not an export for AI")
        } catch (_: IllegalArgumentException) {
        }
        assertTrue(server.requests.isEmpty())
    }
}
