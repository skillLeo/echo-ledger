package com.echoledger.mobile.net

import com.echoledger.mobile.testsupport.FakeServer
import java.io.File
import java.nio.file.Files
import kotlinx.coroutines.runBlocking
import mockwebserver3.MockResponse
import okhttp3.MediaType
import okhttp3.OkHttpClient
import okhttp3.ResponseBody
import okio.BufferedSource
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/**
 * A request submission's ZIP (`GET /api/request-submissions/{id}/zip`, R4): the originals inside can be large, so the
 * phone writes it straight to its file and never holds it in memory (a whole ZIP read at once closed the app).
 */
class ApiClientSubmissionZipTest {
    private lateinit var server: FakeServer
    private lateinit var dir: File

    @Before
    fun setUp() {
        server = FakeServer()
        dir = Files.createTempDirectory("submission-zip").toFile()
    }

    @After
    fun tearDown() {
        server.close()
        dir.deleteRecursively()
    }

    private fun zip(name: String) = MockResponse.Builder().code(200).addHeader("Content-Type", "application/zip")
        .addHeader("Content-Disposition", "attachment; filename=\"$name\"").body("PK-originals").build()

    /**
     * Says the body is 3 GB, as a big submission's would be: OkHttp refuses to read a body that size into memory at
     * once ("Cannot buffer entire body"), and a stream reads it as it comes.
     */
    private fun big(): OkHttpClient = OkHttpClient.Builder().addNetworkInterceptor { chain ->
        val resp = chain.proceed(chain.request())
        val body = resp.body
        resp.newBuilder().body(
            object : ResponseBody() {
                override fun contentType(): MediaType? = body.contentType()

                override fun contentLength(): Long = 3L * 1024 * 1024 * 1024

                override fun source(): BufferedSource = body.source()
            }
        ).build()
    }.build()

    @Test
    fun `a big submission's ZIP is streamed to its file, not read into memory`() = runBlocking {
        server.on("GET", "/api/request-submissions/sub1/zip", zip("Ahmed 2026-12-24.zip"))

        val saved = ApiClient(server.baseUrl, pins = emptyList(), token = "7|eld_x", client = big()).submissionZip("sub1", dir)

        assertEquals(File(dir, "Ahmed 2026-12-24.zip"), saved)
        assertEquals("PK-originals", saved.readText())
        // No half file left behind.
        assertEquals(listOf(saved.name), dir.list()!!.toList())
    }

    @Test
    fun `the server's name never puts the file in another folder`() = runBlocking {
        server.on("GET", "/api/request-submissions/sub1/zip", zip("../../evil.zip"))

        val saved = ApiClient(server.baseUrl, pins = emptyList(), token = "7|eld_x").submissionZip("sub1", dir)

        assertEquals(dir, saved.parentFile)
        assertTrue(saved.name, !saved.name.contains('/'))
    }
}
