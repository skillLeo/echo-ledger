package com.echoledger.mobile.madad.call

import com.echoledger.mobile.core.Owner
import com.echoledger.mobile.data.RecordingCipher
import com.echoledger.mobile.testsupport.AesGcmSecretCipher
import java.io.ByteArrayOutputStream
import java.io.File
import java.io.InputStream
import java.io.OutputStream
import java.nio.channels.SeekableByteChannel
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.rules.TemporaryFolder

/**
 * The file with the last lines of a call: when it is written, where it waits, whose it is and when it goes. The computer's
 * tests are desktop/src-tauri/tests/madad_last_records.rs. All words are invented.
 */
class LastLinesTest {
    @get:Rule val folder = TemporaryFolder()
    private val dir by lazy { File(folder.root, "last-lines") }
    private val cipher = Sealed()
    private val lines by lazy { LastLines(dir, cipher) }
    private val me = Whose(Owner("https://echoledger.test", "a@x.test"), 7)

    /** Sealed as a whole when it is closed, and bound to its name. */
    private class Sealed : RecordingCipher {
        private val aes = AesGcmSecretCipher()

        override fun encrypting(out: OutputStream, recordingId: String) = object : ByteArrayOutputStream() {
            override fun close() {
                out.write(aes.encrypt(toByteArray(), recordingId.toByteArray()))
                out.close()
            }
        }

        override fun decrypting(input: InputStream, recordingId: String): InputStream =
            aes.decrypt(input.readBytes(), recordingId.toByteArray()).inputStream()

        override fun seekableDecrypting(channel: SeekableByteChannel, recordingId: String) = error("nobody asks for a part")
    }

    private fun files() = dir.list().orEmpty().sorted()

    private fun line(n: Int, text: String = "One") =
        """{"id":"them-$n","side":"them","n":$n,"rev":2,"state":"settled","shown":{"text":"$text","from":"ear1"},"facts":[]}"""

    /** A record in its parts, with what else stands in the first one. */
    private fun record(vararg lines: String, most: Int = 5): List<String> = lines.toList().chunked(most).mapIndexed { i, some ->
        val private = """"card":{"text":"PRIVATE-RULE"},"say":{"text":"PRIVATE-SENTENCE"},"agreed":{"items":["PRIVATE-DEAL"]},"""
        val first = private.takeIf { i == 0 }.orEmpty()
        """{"v":1,"type":"call.snapshot","call":"c_1","at_ms":9000,"data":{"part":${i + 1},$first"lines":[${some.joinToString()}]}}"""
    }

    private fun keep(recording: String = "r1", text: String = "One") = lines.keep(recording, "1.3.0", record(line(1, text)))

    private fun upload(recording: String = "r1", session: String = "S1", wanted: Boolean = true, whose: Whose = me) =
        lines.uploaded(recording, session, whose, wanted)

    /** The last record of every line of a story call, a line that was taken back left out. */
    private fun story(name: String): List<JsonObject> {
        val last = LinkedHashMap<String, JsonObject>()
        for (row in File("../../tools/madad-pretend-call/calls/story-$name.jsonl").readLines()) {
            val message = Json.parseToJsonElement(row).jsonObject
            val data = message["data"] as? JsonObject ?: continue
            if (message["type"] == JsonPrimitive("line.gone")) last.remove(data.getValue("line_id").jsonPrimitive.content)
            val line = data["line"] as? JsonObject ?: continue
            last[line.getValue("id").jsonPrimitive.content] = line
        }
        return last.values.toList()
    }

    @Test
    fun `each story call goes to its session record by record, and nothing of it stays here`() {
        for (name in listOf("en", "ar", "ur")) {
            val said = story(name)
            assertTrue("$name: ${said.size} lines", said.size > 10)
            assertNull("it waits for its recording first", lines.keep(name, "1.3.0", record(*said.map { "$it" }.toTypedArray(), most = 7)))
            assertEquals(listOf("$name.recording"), files())
            assertTrue(upload(name, "S-$name"))
            assertEquals(listOf("S-$name.session"), files())
            val body = Json.parseToJsonElement(lines.waiting("S-$name")!!.body)
            assertEquals(name, JsonObject(mapOf("contract" to JsonPrimitive("1.3.0"), "lines" to JsonArray(said))), body)
            lines.done("S-$name")
            assertEquals(emptyList<String>(), files())
        }
    }

    @Test
    fun `only lines are kept, never the card, the sentence or the deal`() {
        lines.keep("r1", "1.3.0", record(line(1, "One"), line(2, "Two"), most = 1))
        upload()
        val body = lines.waiting("S1")!!.body
        assertTrue(body, "One" in body && "Two" in body && "PRIVATE" !in body)
        assertEquals(setOf("contract", "lines"), Json.parseToJsonElement(body).jsonObject.keys)
    }

    @Test
    fun `a call in which nobody spoke leaves no file`() {
        lines.keep("r1", "1.3.0", listOf("""{"type":"call.snapshot","data":{"part":1,"lines":[]}}"""))
        assertFalse(upload())
        assertEquals(emptyList<String>(), files())
    }

    @Test
    fun `on the phone's storage nothing of it can be read, before the upload and after it`() {
        keep(text = "Salaam")
        fun open() = dir.listFiles()!!.single().readBytes().toString(Charsets.ISO_8859_1)
        for (word in listOf("Salaam", "them-1", "1.3.0")) assertFalse(word, word in open())
        upload()
        for (word in listOf("Salaam", "them-1", "1.3.0", "a@x.test")) assertFalse(word, word in open())
    }

    @Test
    fun `an app that was ended by force still has them, with their account and their workspace`() {
        keep()
        val next = LastLines(dir, cipher)
        assertTrue(next.uploaded("r1", "S1", me, wanted = true))
        assertEquals(me, LastLines(dir, cipher).waiting("S1")!!.whose)
        // Ended between the upload and the job that sends them: the upload runs again and finds them.
        assertTrue(LastLines(dir, cipher).uploaded("r1", "S1", me, wanted = true))
    }

    @Test
    fun `a short call can be on the server before its last words are done`() {
        assertFalse("nothing to send yet", upload())
        assertEquals("somebody has to send them now", "S1", keep())
        assertEquals(me, lines.waiting("S1")!!.whose)
        assertEquals(listOf("S1.session"), files())
    }

    @Test
    fun `a recording that is deleted takes its lines with it, whenever that is`() {
        // After they were kept, before they were, after the upload, and after the upload but before the last words.
        keep("r1")
        lines.forget("r1")
        assertEquals(emptyList<String>(), files())

        lines.forget("r2")
        assertNull(keep("r2"))
        assertFalse(upload("r2", "S2"))

        keep("r3")
        upload("r3", "S3")
        lines.forget("r3")

        upload("r4", "S4")
        lines.forget("r4")
        assertNull(keep("r4"))
        assertEquals(emptyList<String>(), files())
    }

    @Test
    fun `a call that is deleted in the library takes them with it, also when they come late`() {
        keep("r1")
        upload("r1", "S1")
        upload("r2", "S2")
        keep("r3")
        upload("r3", "S3")
        lines.forgetSessions(listOf("S1", "S2"))
        assertNull(keep("r2"))
        assertEquals("the others stay", listOf("S3.session"), files())
        // Also in the next process, which remembers no upload.
        LastLines(dir, cipher).forgetSessions(listOf("S3"))
        assertEquals(emptyList<String>(), files())
    }

    @Test
    fun `what the server can keep with nothing is not kept here either`() {
        keep("r1")
        assertFalse(upload("r1", wanted = false))
        assertNull("and when they come late", keep("r1"))
        assertEquals(emptyList<String>(), files())
    }

    @Test
    fun `after fourteen days they go wherever they wait, counted from the end of the call`() {
        val day = 24 * 60 * 60_000L
        val now = System.currentTimeMillis()
        keep("r1")
        keep("r2")
        // This call was thirteen days ago when its recording was sent.
        assertTrue(File(dir, "r2.recording").setLastModified(now - 13 * day))
        upload("r2", "S2")
        assertEquals(listOf("S2"), lines.tidy(now))
        assertNotNull(lines.waiting("S2", now))
        assertNull("too old to be sent", lines.waiting("S2", now + 2 * day))
        assertEquals(listOf("r1.recording"), files())
        assertEquals(emptyList<String>(), lines.tidy(now + 2 * day))
        assertEquals(listOf("r1.recording"), files())
        lines.tidy(now + 15 * day)
        assertEquals(emptyList<String>(), files())
    }

    @Test
    fun `what is no file of lines goes, and a name that is no id is never one`() {
        dir.mkdirs()
        for (name in listOf("S1.recording.half", "a b.session", "S2.txt")) File(dir, name).writeText("{")
        assertEquals(emptyList<String>(), lines.tidy())
        assertEquals(emptyList<String>(), files())

        File(dir, "S1.session").writeBytes(byteArrayOf(1))
        assertNull(lines.waiting("S1"))
        assertEquals(emptyList<String>(), files())

        keep("r1")
        assertFalse(upload("r1", "../../S1"))
        assertNull(lines.waiting("../last-lines/S1"))
        assertNull(keep("../r2"))
        assertEquals(listOf("r1.recording"), files())
        assertEquals(listOf("last-lines"), folder.root.list()!!.toList())
    }

    @Test
    fun `a file that can't be opened for now is not thrown away`() {
        keep()
        upload()
        // The phone's keys are not there: another cipher.
        val locked = LastLines(dir, Sealed())
        assertThrows(Exception::class.java) { locked.waiting("S1") }
        assertEquals(listOf("S1"), locked.tidy())
        assertNotNull(lines.waiting("S1"))
    }

    @Test
    fun `they are sent as their own account and in their own workspace only`() {
        val other = Whose(Owner("https://echoledger.test", "b@x.test"), 7)
        val elsewhere = me.copy(workspace = 8)
        val unknown = me.copy(workspace = null)
        assertTrue(me.mayGoAs(me) && me.isHomeOf(me))
        for (now in listOf(other, elsewhere, me.copy(owner = null))) assertFalse("$now", me.mayGoAs(now) || me.isHomeOf(now))
        // A workspace nobody knows is no other one, and a refusal there is not the last word.
        assertTrue(me.mayGoAs(unknown) && unknown.mayGoAs(me))
        assertFalse(me.isHomeOf(unknown) || unknown.isHomeOf(me))
    }
}
