package com.echoledger.mobile.net

import java.util.concurrent.atomic.AtomicReference
import kotlin.concurrent.thread
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import kotlinx.serialization.json.long
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * A Call Assistant session's names on the recording's captions (V23-32, docs/API_ASSIST.md 1.9.0-w): the update at its
 * start and each refresh, the restore at its end and always last, and what a socket owes at its Begin, as the
 * desktop's (stt/terms.rs).
 */
class AssistTermsTest {
    private fun captions(vararg terms: String = arrayOf("Mehran Foods", "Sara Khan"), silence: String = "128"): JsonElement {
        val list = terms.joinToString(",") { "\"$it\"" }
        return Json.parseToJsonElement(
            """{"keyterms":[$list],"assemblyai":{
                "update":{"type":"UpdateConfiguration","keyterms_prompt":[$list],"min_turn_silence":$silence},
                "restore":{"type":"UpdateConfiguration","keyterms_prompt":["Acme Holdings"],"min_turn_silence":80}}}"""
        )
    }

    /**
     * A 1.10.8 block: the messages carry the turn silence of the recording's language's model ([update], [restore]) and
     * `turn_silence` each streaming model's own, as the server sends them with its default settings.
     */
    private fun perModel(update: Int, restore: Int, listed: String = LISTED): JsonElement = Json.parseToJsonElement(
        """{"keyterms":["Mehran Foods"],"assemblyai":{
                "update":{"type":"UpdateConfiguration","keyterms_prompt":["Mehran Foods"],"min_turn_silence":$update},
                "restore":{"type":"UpdateConfiguration","keyterms_prompt":["Acme Holdings"],"min_turn_silence":$restore},
                "turn_silence":{$listed}}}"""
    )

    /** One stream of [model] on rec-1 beside a session started with [captions], then ended: what it heard. */
    private fun heardBy(model: String?, captions: JsonElement): List<String> {
        val terms = AssistTerms()
        val heard = mutableListOf<String>()
        terms.listen("rec-1").begin(model) { heard += it }
        assertTrue(terms.sessionStarted("s1", captions, recording = "rec-1"))
        assertTrue(terms.sessionEnded("s1"))
        assertEquals(2, heard.size)
        assertEquals("""["Mehran Foods"]""", names(heard[0]))
        assertEquals("""["Acme Holdings"]""", names(heard[1]))
        return heard
    }

    private fun sent(text: String): JsonObject = Json.parseToJsonElement(text).jsonObject

    private fun silence(text: String) = sent(text)["min_turn_silence"]!!.jsonPrimitive.long

    private fun names(text: String) = sent(text)["keyterms_prompt"].toString()

    @Test
    fun `a reply's assemblyai block gives the update and the restore, the update's turn silence at least 128 ms`() {
        val (update, restore) = AssistTerms.assemblyAiFrames(captions())!!
        assertEquals(
            sent("""{"type":"UpdateConfiguration","keyterms_prompt":["Mehran Foods","Sara Khan"],"min_turn_silence":128}"""),
            sent(update)
        )
        assertEquals(sent("""{"type":"UpdateConfiguration","keyterms_prompt":["Acme Holdings"],"min_turn_silence":80}"""), sent(restore))
        assertEquals(128, silence(AssistTerms.assemblyAiFrames(captions(silence = "80"))!!.first))
        assertEquals("a slower one the server chose stays", 400, silence(AssistTerms.assemblyAiFrames(captions(silence = "400"))!!.first))
        val none = Json.parseToJsonElement(
            """{"assemblyai":{"update":{"type":"UpdateConfiguration","keyterms_prompt":["A"]},
                "restore":{"type":"UpdateConfiguration","keyterms_prompt":[],"min_turn_silence":80}}}"""
        )
        assertEquals(128, silence(AssistTerms.assemblyAiFrames(none)!!.first))
        // No block, another engine, or something else: nothing.
        assertNull(AssistTerms.assemblyAiFrames(null))
        assertNull(AssistTerms.assemblyAiFrames(JsonNull))
        assertNull(AssistTerms.assemblyAiFrames(Json.parseToJsonElement("""{"keyterms":["Mehran Foods"],"assemblyai":null}""")))
        val odd = Json.parseToJsonElement(
            """{"assemblyai":{"update":{"type":"Terminate"},"restore":{"type":"UpdateConfiguration","keyterms_prompt":[]}}}"""
        )
        assertNull("only an UpdateConfiguration is ever sent", AssistTerms.assemblyAiFrames(odd))
        val half = Json.parseToJsonElement("""{"assemblyai":{"update":{"type":"UpdateConfiguration","keyterms_prompt":["A"]}}}""")
        assertNull("never names it can't put back", AssistTerms.assemblyAiFrames(half))
    }

    /** A Universal-3.6 Pro stream on a recording whose language picks Fast English gets back its own 80 ms, not 320. */
    @Test
    fun `a Universal-3-6 Pro stream hears its own model's turn silence, 128 ms while the assistant listens and 80 ms after`() {
        val heard = heardBy(PRO, perModel(update = 320, restore = 320))
        assertEquals(128, silence(heard[0]))
        assertEquals(80, silence(heard[1]))
        assertEquals(
            "the rest of each message as the server sent it",
            "UpdateConfiguration",
            sent(heard[0])["type"]!!.jsonPrimitive.content
        )
    }

    /** A Fast English stream on a recording whose language picks Universal-3.6 Pro gets back its own 320 ms, not 80. */
    @Test
    fun `a Fast English stream hears its own model's turn silence, 320 ms while the assistant listens and after`() {
        val heard = heardBy(FAST, perModel(update = 128, restore = 80))
        assertEquals(320, silence(heard[0]))
        assertEquals(320, silence(heard[1]))
    }

    @Test
    fun `a model the server didn't list, or a stream with none, keeps the messages' own turn silence`() {
        for (model in listOf("universal-streaming-multilingual", null)) {
            val heard = heardBy(model, perModel(update = 128, restore = 80))
            assertEquals("$model", listOf(128L, 80L), heard.map(::silence))
        }
        val older = heardBy(FAST, captions("Mehran Foods"))
        assertEquals("a reply before 1.10.8 sends the messages as before", listOf(128L, 80L), older.map(::silence))
        val odd = heardBy(FAST, perModel(update = 128, restore = 80, listed = """"$FAST":{"update":"soon"},"$PRO":7"""))
        assertEquals("a value that isn't a number keeps the message's own", listOf(128L, 80L), odd.map(::silence))
        val quick = heardBy(PRO, perModel(update = 320, restore = 320, listed = """"$PRO":{"update":60,"restore":60}"""))
        assertEquals("the update's at least 128 ms, as the message's own", listOf(128L, 60L), quick.map(::silence))
    }

    /** Two streams of one recording, one per model: each frame goes to each with its own turn silence, also a refresh. */
    @Test
    fun `each stream of a recording hears every frame with its own model's turn silence`() {
        val terms = AssistTerms()
        val pro = mutableListOf<String>()
        val fast = mutableListOf<String>()
        terms.listen("rec-1").begin(PRO) { pro += it }
        terms.sessionStarted("s1", perModel(update = 128, restore = 80), recording = "rec-1")
        val late = terms.listen("rec-1")
        late.begin(FAST) { fast += it }
        assertTrue(terms.sessionRefreshed("s1", perModel(update = 320, restore = 320)))
        terms.sessionEnded("s1")
        assertEquals(listOf(128L, 128L, 80L), pro.map(::silence))
        assertEquals("at its Begin, the refresh, the end", listOf(320L, 320L, 320L), fast.map(::silence))
    }

    @Test
    fun `a captions stream's model is the speech_model in its address`() {
        assertEquals(
            PRO,
            AssistTerms.modelOf("wss://streaming.assemblyai.com/v3/ws?sample_rate=16000&speech_model=$PRO&encoding=pcm_s16le")
        )
        assertEquals(FAST, AssistTerms.modelOf("wss://streaming.assemblyai.com/v3/ws?speech_model=$FAST"))
        assertEquals("u3 pro", AssistTerms.modelOf("wss://x/ws?speech_model=u3%20pro"))
        assertNull(AssistTerms.modelOf("wss://streaming.assemblyai.com/v3/ws?sample_rate=16000"))
        assertNull(AssistTerms.modelOf("wss://streaming.assemblyai.com/v3/ws?speech_model="))
        assertNull(AssistTerms.modelOf("wss://x/ws?not_speech_model=$PRO"))
        assertNull(AssistTerms.modelOf(null))
    }

    @Test
    fun `a session's names go at its start and each refresh, and its restore at its end`() {
        val terms = AssistTerms()
        // No captions block: nothing, and its end sends nothing either.
        assertFalse(terms.sessionStarted("s0", null))
        assertFalse(terms.sessionEnded("s0"))
        assertNull(terms.frame())
        assertTrue(terms.sessionStarted("s1", captions()))
        val update = terms.frame()!!
        assertTrue("a stream that opens during the session hears them too", update.onBegin)
        assertEquals("""["Mehran Foods","Sara Khan"]""", names(update.text))
        // The same names again send nothing; new ones go; another session's refresh changes nothing.
        assertFalse(terms.sessionRefreshed("s1", captions()))
        assertTrue(terms.sessionRefreshed("s1", captions("Mehran Foods", "Sara Khan", "Laravel")))
        assertEquals("""["Mehran Foods","Sara Khan","Laravel"]""", names(terms.frame()!!.text))
        assertFalse(terms.sessionRefreshed("s2", captions()))
        assertFalse("a refresh with no block changes nothing", terms.sessionRefreshed("s1", null))
        assertFalse("another session's end", terms.sessionEnded("s2"))
        // The end: the restore, which a stream opening later doesn't send (its token has the plain terms).
        assertTrue(terms.sessionEnded("s1"))
        val restore = terms.frame()!!
        assertEquals(80, silence(restore.text))
        assertFalse(restore.onBegin)
        assertFalse("once", terms.sessionEnded("s1"))
        assertFalse("a refresh answered after the end", terms.sessionRefreshed("s1", captions("Laravel")))
        assertEquals(restore, terms.frame())
        // A session whose end never came here: the next one's names replace its own, or with none, its restore goes.
        assertTrue(terms.sessionStarted("s3", captions("Laravel")))
        assertTrue(terms.sessionStarted("s4", null))
        assertEquals(AssistTerms.Frame(AssistTerms.assemblyAiFrames(captions("Laravel"))!!.second, onBegin = false), terms.frame())
        assertFalse("s3 is over", terms.sessionEnded("s3"))
        assertFalse("s4 brought no names to put back", terms.sessionEnded("s4"))
    }

    @Test
    fun `an end that lands while a refresh sends still puts the terms back last`() {
        val terms = AssistTerms()
        val socket = terms.listen()
        val frames = java.util.concurrent.CopyOnWriteArrayList<String>()
        socket.begin { frames += it }
        assertTrue(terms.sessionStarted("s1", captions()))
        // The session's end comes between the refresh's check and its send.
        val ended = AtomicReference<Thread>()
        val endResult = AtomicReference<Boolean>()
        terms.gap = {
            ended.set(thread { endResult.set(terms.sessionEnded("s1")) })
            Thread.sleep(150)
        }
        assertTrue("the refresh it was already sending", terms.sessionRefreshed("s1", captions("Mehran Foods", "Sara Khan", "Laravel")))
        ended.get().join(5_000)
        assertEquals("the end puts the terms back after it", true, endResult.get())
        assertEquals(3, frames.size)
        assertEquals("""["Mehran Foods","Sara Khan","Laravel"]""", names(frames[1]))
        assertEquals("the restore is the last frame", 80, silence(frames.last()))
        assertFalse(terms.frame()!!.onBegin)
        assertFalse("and nothing of the session after it", terms.sessionRefreshed("s1", captions("Laravel")))
        assertEquals(3, frames.size)
    }

    @Test
    fun `a socket owes at its begin the update of a running session, or the restore of one built into its token`() {
        val terms = AssistTerms()
        // Asked for while the session ran, begun after its end: the restore.
        assertTrue(terms.sessionStarted("s1", captions()))
        val during = terms.listen()
        assertTrue(terms.sessionEnded("s1"))
        val restore = during.atBegin()
        assertNotNull("the restore", restore)
        assertFalse(restore!!.onBegin)
        assertEquals(80, silence(restore.text))
        // Asked for after the server answered the end: its token has the plain terms, nothing to send.
        terms.sessionEndConfirmed("s1")
        assertNull(terms.listen().atBegin())
        // Asked for with no session, one that started and ended before it began: maybe in its token, so the restore.
        val between = terms.listen()
        assertTrue(terms.sessionStarted("s2", captions()))
        assertTrue(terms.sessionEnded("s2"))
        assertEquals(false, between.atBegin()?.onBegin)
        // Each socket of one run keeps the note taken before its token was asked for.
        val pair = terms.listen()
        val second = pair.forSocket()
        assertTrue(terms.sessionStarted("s3", captions()))
        assertTrue(terms.sessionEnded("s3"))
        assertEquals(false, pair.atBegin()?.onBegin)
        assertEquals(false, second.atBegin()?.onBegin)
        // Begun while a session runs: its update, whenever it was asked for.
        val before = terms.listen()
        assertTrue(terms.sessionStarted("s4", captions()))
        assertEquals(true, before.atBegin()?.onBegin)
        assertEquals(true, terms.listen().atBegin()?.onBegin)
    }

    @Test
    fun `a socket that began hears each frame in order, and a closed one nothing more`() {
        val terms = AssistTerms()
        val heard = mutableListOf<String>()
        val socket = terms.listen()
        assertTrue(terms.sessionStarted("s1", captions()))
        socket.begin { heard += it }
        assertEquals("its update at its begin", 1, heard.size)
        assertTrue(terms.sessionRefreshed("s1", captions("Laravel")))
        assertTrue(terms.sessionEnded("s1"))
        assertEquals(listOf(128L, 128L, 80L), heard.map(::silence))
        socket.close()
        assertTrue(terms.sessionStarted("s2", captions()))
        assertEquals(3, heard.size)
    }

    @Test
    fun `a session that started without an AssemblyAI block takes a refresh's block and puts the terms back last`() {
        val terms = AssistTerms()
        val heard = mutableListOf<String>()
        terms.listen().begin { heard += it }
        assertFalse(terms.sessionStarted("s1", null))
        assertTrue(terms.sessionRefreshed("s1", captions("Laravel")))
        assertTrue(terms.sessionEnded("s1"))
        assertEquals(listOf(128L, 80L), heard.map(::silence))
        assertEquals("""["Laravel"]""", names(heard[0]))
    }

    @Test
    fun `a stream that begins while a session has no names yet asks for them, once a stream`() {
        val terms = AssistTerms()
        val asked = mutableListOf<String>()
        terms.wantsNames = { asked += it }
        terms.listen().begin {}
        assertEquals("no session: nothing to ask", emptyList<String>(), asked)
        terms.sessionStarted("s1", null)
        terms.listen().begin {}
        assertEquals(listOf("s1"), asked)
        // A session with its names has its restore: nothing to ask.
        terms.sessionRefreshed("s1", captions())
        terms.listen().begin {}
        assertEquals(listOf("s1"), asked)
        terms.sessionEnded("s1")
        terms.listen().begin {}
        assertEquals(listOf("s1"), asked)
    }

    /**
     * Ended here, the session still runs on the server until its end is answered: a token asked then has its names, so
     * the stream puts the terms back at its Begin; once the server answered, a token has the plain terms.
     */
    @Test
    fun `a token asked before the server answered the session's end gets the restore at Begin`() {
        val terms = AssistTerms()
        terms.sessionStarted("s1", captions())
        terms.sessionEnded("s1")
        val window = terms.listen()
        terms.sessionEndConfirmed("s1")
        assertEquals(false, window.atBegin()?.onBegin)
        assertNull("asked after the server's answer", terms.listen().atBegin())
        terms.sessionEndConfirmed("s2")
    }

    @Test
    fun `a stream closed before its Begin never begins`() {
        val terms = AssistTerms()
        val heard = mutableListOf<String>()
        val socket = terms.listen()
        terms.sessionStarted("s1", captions())
        socket.close()
        socket.begin { heard += it }
        terms.sessionEnded("s1")
        assertEquals(emptyList<String>(), heard)
    }

    /**
     * A session's frames belong to the recording beside it: only that recording's streams hear them or owe them at
     * their Begin. The next recording's captions never say the last session's restore, even while its end is on its way,
     * and the note of an end never answered goes when its recording ends.
     */
    @Test
    fun `a session's frames and its ending note are its own recording's only`() {
        val terms = AssistTerms()
        val one = mutableListOf<String>()
        val two = mutableListOf<String>()
        terms.listen("rec-1").begin { one += it }
        terms.listen("rec-2").begin { two += it }
        terms.sessionStarted("s1", captions(), recording = "rec-1")
        val early = terms.listen("rec-2")
        terms.sessionEnded("s1")
        assertEquals(2, one.size)
        assertTrue(one[1], one[1].contains("Acme Holdings"))
        assertEquals("another recording's streams hear nothing of it", emptyList<String>(), two)
        assertNull("asked during the session, on another recording", early.atBegin())

        // The server hasn't answered the end: the next recording's captions owe nothing, this recording's the restore.
        val next = mutableListOf<String>()
        terms.listen("rec-2").begin { next += it }
        assertEquals(emptyList<String>(), next)
        assertEquals(false, terms.listen("rec-1").atBegin()?.onBegin)
        terms.recordingEnded("rec-1")
        assertNull("its recording ended: the note went with it", terms.listen("rec-1").atBegin())

        // The next recording's session says its names on its own streams only.
        terms.sessionStarted("s2", captions("Laravel"), recording = "rec-2")
        assertTrue(two.joinToString(), two.single().contains("Laravel"))
        assertEquals(2, one.size)
        assertEquals(true, terms.listen("rec-2").atBegin()?.onBegin)
        assertNull(terms.listen("rec-1").atBegin())
    }

    private companion object {
        const val PRO = "universal-3-6-pro"
        const val FAST = "assemblyai-stt-3-7-realtime"
        const val LISTED = """"$PRO":{"update":128,"restore":80},"$FAST":{"update":320,"restore":320}"""
    }
}
