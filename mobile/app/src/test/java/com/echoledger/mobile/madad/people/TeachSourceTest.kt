package com.echoledger.mobile.madad.people

import android.net.Uri
import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.net.ApiException
import com.echoledger.mobile.net.NotPairedException
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.FakeServer
import java.io.ByteArrayInputStream
import java.io.InputStream
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.Shadows.shadowOf

/** What exactly "Teach Madad" sends to the server, above all where it costs money, and which files it takes. */
class TeachSourceTest : AppTest() {
    private val teach by lazy { ServerTeach(app, tries = true) { ApiClient(server.baseUrl, emptyList(), "7|token") } }

    private fun <T> asked(work: suspend TeachSource.() -> T): T = runBlocking { teach.work() }

    /** The one request that went out: its address and its words. */
    private fun sent(): Pair<String, String> = server.requests.single().let {
        "${it.method} ${it.url.encodedPath}" to it.body?.utf8().orEmpty()
    }

    private fun answers(json: String, status: Int = 200) = server.onAny(FakeServer.json(status, json))

    @Test
    fun `the yes takes exactly the calls and the sum of the offer with it`() {
        answers(TeachSample.GOING)
        val next = asked { readOldCalls("james", TeachSample.calls().offer!!) }
        assertEquals("POST /api/madad/projects/james/old-calls/read" to """{"calls":12,"usd":2.54}""", sent())
        assertTrue(next.asked)
    }

    @Test
    fun `a dearer sum is a refusal with its code, and nothing is sent again`() {
        answers("""{"message": "The price changed.", "code": "price_changed"}""", 409)
        val refused = runCatching { asked { readOldCalls("james", TeachSample.calls().offer!!) } }.exceptionOrNull()
        assertEquals(WhyNot.PriceChanged, WhyNot.of(refused as ApiException))
        assertEquals(1, server.requests.size)
    }

    @Test
    fun `stop is sent to its own address`() {
        answers(TeachSample.OFFER)
        asked { stopOldCalls("james") }
        assertEquals("POST /api/madad/projects/james/old-calls/stop" to "{}", sent())
    }

    @Test
    fun `my voice goes with the sum that stood on it`() {
        answers(TeachSample.DONE)
        asked { myVoice("james", TeachSample.calls(TeachSample.ASKS).asks!!, "2") }
        assertEquals("POST /api/madad/projects/james/old-calls/voice" to """{"recording_id":"r7","voice":"2","usd":0.21}""", sent())
    }

    @Test
    fun `not sure is an answer that costs nothing`() {
        answers(TeachSample.DONE)
        asked { myVoice("james", TeachSample.calls(TeachSample.ASKS).asks!!, null) }
        assertEquals("""{"recording_id":"r7","voice":null,"usd":0.0}""", sent().second)
    }

    @Test
    fun `a pasted text goes out as it was typed`() {
        answers("""{"id": "s9", "kind": "text", "state": "reading"}""", 201)
        asked { addText("james", "James: \"4,000\"\nMe: no") }
        assertEquals("POST /api/madad/projects/james/sources/text" to """{"text":"James: \"4,000\"\nMe: no"}""", sent())
    }

    @Test
    fun `a sentence is tried in any language`() {
        answers(TeachSample.QUIET)
        assertEquals("quiet", asked { trySentence("james", "چار ہزار ریال") }.answer)
        assertEquals("POST /api/madad/projects/james/try" to """{"text":"چار ہزار ریال"}""", sent())
    }

    @Test
    fun `a part that the server does not have is left out, and one that failed is not`() {
        answers("""{"message": "no"}""", 404)
        assertNull(asked { sources("james") })
        assertNull(asked { oldCalls("james") })
        answers("""{"message": "no"}""", 403)
        val refused = runCatching { asked { sources("james") } }.exceptionOrNull()
        assertEquals(403, (refused as? ApiException)?.status)
    }

    @Test
    fun `a phone that is signed out sends nothing`() {
        val out = ServerTeach(app, tries = true) { null }
        val refused = runCatching { runBlocking { out.sources("james") } }.exceptionOrNull()
        assertTrue("$refused", refused is NotPairedException)
        assertTrue(server.requests.isEmpty())
    }

    private fun file(name: String, stream: InputStream): Uri {
        val file = Uri.parse("content://docs.test/$name")
        shadowOf(app.contentResolver).registerInputStream(file, stream)
        return file
    }

    private fun refusal(file: Uri) = runCatching { asked { addFile("james", file) } }.exceptionOrNull() as? FileRefused

    @Test
    fun `a file goes to the project's files with its name`() {
        answers("""{"data": {"id": "d1", "name": "Quotation.pdf"}}""", 201)
        asked { addFile("james", file("Quotation.pdf", ByteArrayInputStream("%PDF-1.7".toByteArray()))) }
        val (address, body) = sent()
        assertEquals("POST /api/clients/james/files", address)
        for (part in listOf("filename=\"Quotation.pdf\"", "application/pdf", "%PDF-1.7")) assertTrue(part, part in body)
    }

    @Test
    fun `another kind of file and one that is too large do not leave the phone`() {
        val picture = refusal(file("Board.png", ByteArrayInputStream(ByteArray(4))))
        assertEquals("Board.png" to WhyNot.WrongFile, picture?.name to picture?.why)
        // It has no end, and does not say so beforehand.
        val endless = object : InputStream() {
            override fun read() = 'a'.code

            override fun read(into: ByteArray, from: Int, length: Int): Int = length.also { into.fill('a'.code.toByte(), from, from + it) }
        }
        assertEquals(WhyNot.LargeFile, refusal(file("Chat.txt", endless))?.why)
        assertTrue(server.requests.isEmpty())
    }

    @Test
    fun `why the server did not take a file is said with its name`() {
        val cases = listOf(
            (422 to "{}") to WhyNot.WrongFile,
            (507 to """{"code": "storage_full"}""") to WhyNot.StorageFull,
            (429 to "{}") to WhyNot.TooOften
        )
        for ((answer, why) in cases) {
            answers(answer.second, answer.first)
            val refused = refusal(file("Plan.docx", ByteArrayInputStream(ByteArray(4))))
            assertEquals("Plan.docx" to why, refused?.name to refused?.why)
        }
    }
}
