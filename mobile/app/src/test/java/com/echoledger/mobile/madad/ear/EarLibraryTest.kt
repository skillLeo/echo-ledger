package com.echoledger.mobile.madad.ear

import java.io.File
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.boolean
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.float
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import kotlinx.serialization.json.long
import kotlinx.serialization.json.put
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Assume.assumeTrue
import org.junit.Before
import org.junit.Test

/**
 * The ear's rules as Kotlin sees them, on the computer the tests run on (`services/madad-phone/build.sh --here`). Without
 * Robolectric: it has several class loaders in one run, and a library belongs to the first one that loads it.
 *
 * Where nobody built the library this is skipped; that it must be there on GitHub is `KeeperLibraryTest`'s to say. A
 * library without the ear is red.
 */
class EarLibraryTest {
    private val folder = File(System.getProperty("madad.library") ?: "none")
    private val streams = File(folder, "../../../madad-ear/tests/streams")

    @Before
    fun library() {
        val file = File(folder, System.mapLibraryName("madad_phone"))
        assumeTrue("nobody built the library here", file.exists())
        System.load(file.absolutePath)
    }

    private fun JsonObject.text(key: String): String = getValue(key).jsonPrimitive.content

    private fun JsonObject.number(key: String): Long = getValue(key).jsonPrimitive.long

    /** One step of a call, as the app does it. */
    private fun LibraryEar.take(step: JsonObject): EarAnswer {
        val at = EarTime(step.number("at"), step.number("rec"))
        val side = if (step["side"]?.jsonPrimitive?.contentOrNull == "me") EarSide.ME else EarSide.THEM
        return when (step.text("do")) {
            "names" -> names(
                at,
                buildJsonObject {
                    put("in", "names")
                    put("data", step.getValue("names"))
                }.toString()
            )

            "opened" -> {
                val protocol = when (step.text("engine")) {
                    "soniox" -> "soniox_rt_header"
                    "assemblyai" -> "assemblyai_v3"
                    else -> "elevenlabs_realtime"
                }
                opened(at, side, step.number("run"), protocol)
            }

            "level" -> level(at, side, step.getValue("rms").jsonPrimitive.float)

            "heard" -> heard(at, side, step.number("run"), step.number("base_ms"), step.getValue("raw").toString())

            "moved" -> moved(at, side, step.number("from"), step.number("to"))

            "ended" -> ended(at, side, step.number("run"), step.getValue("lost").jsonPrimitive.boolean)

            else -> tick(at)
        }
    }

    /** What the computer's own code told the call's record for the same calls: the same, byte for byte. */
    @Test
    fun `the phone tells the record what the computer tells it`() {
        for (name in listOf("hand_over", "loudspeaker", "engines", "long")) {
            val told = LibraryEar(everybody = false).use { ear ->
                File(streams, "$name.play.jsonl").readLines().flatMap { row -> ear.take(Json.parseToJsonElement(row).jsonObject).told }
            }
            val computer = File(streams, "$name.inputs.jsonl").readText()
            assertEquals(name, computer, told.joinToString("") { it.input + "\n" })
            for (one in told.filterIsInstance<Told.Words>()) {
                val data = Json.parseToJsonElement(one.input).jsonObject.getValue("data").jsonObject
                assertEquals("the number the record sorts it by", data.number("ear_line"), one.line)
            }
        }
    }

    @Test
    fun `the recorded streams with their translations are the computer's too`() {
        for (name in listOf("soniox_translated", "soniox_translated_late", "soniox_words_only")) {
            val told = LibraryEar(everybody = false).use { ear ->
                ear.opened(EarTime(0, 60_000), EarSide.THEM, 0, "soniox_rt_header")
                val heard = File(streams, "$name.jsonl").readLines().flatMap { row ->
                    val reply = Json.parseToJsonElement(row).jsonObject
                    val at = reply.number("at_ms")
                    ear.heard(EarTime(at, 60_000 + at), EarSide.THEM, 0, 60_000, reply.getValue("reply").toString()).told
                }
                heard + ear.tick(EarTime(3_600_000, 3_660_000)).told
            }
            assertEquals(name, File(streams, "$name.inputs.jsonl").readText(), told.joinToString("") { it.input + "\n" })
        }
    }

    @Test
    fun `on the loudspeaker their sentence does not stand as ours, and a side that breaks says so`() {
        fun message(from: Long) = buildJsonObject {
            val words = "We can give you the whole office for ninety thousand.".split(" ").mapIndexed { n, word ->
                """{"text":" $word","start_ms":${from + n * 250},"end_ms":${from + n * 250 + 240},"is_final":true}"""
            }
            put("tokens", Json.parseToJsonElement(words.joinToString(",", "[", """,{"text":"<end>","is_final":true}]""")))
        }.toString()
        LibraryEar(everybody = false).use { ear ->
            ear.loudspeaker(EarTime(0, 0), true)
            for (side in EarSide.entries) ear.opened(EarTime(0, 0), side, 0, "soniox_rt_header")
            for (ms in 0L..4_000 step 100) {
                // The microphone lies beside the loudspeaker.
                ear.level(EarTime(ms, ms), EarSide.ME, 0.3f)
                ear.level(EarTime(ms, ms), EarSide.THEM, 0.05f)
            }
            val theirs = ear.heard(EarTime(4_000, 4_000), EarSide.THEM, 0, 0, message(1_000))
            assertTrue(theirs.told.single().input.startsWith("""{"in":"end","data":{"side":"them""""))
            assertEquals(emptyList<Told>(), ear.heard(EarTime(4_200, 4_200), EarSide.ME, 0, 0, message(1_120)).told)
            val broke = ear.ended(EarTime(5_000, 5_000), EarSide.THEM, 0, lost = true).told.single()
            assertEquals("""{"in":"break","data":{"side":"them"}}""", (broke as Told.App).input)
            assertNull(ear.tick(EarTime(6_000, 6_000)).broke)
        }
    }

    @Test
    fun `with one track every line is said by both`() {
        LibraryEar(everybody = true).use { ear ->
            ear.opened(EarTime(0, 0), EarSide.ME, 0, "assemblyai_v3")
            val turn = """{"type":"Turn","transcript":"Good morning, everybody.","end_of_turn":true,"turn_is_formatted":true,"words":[]}"""
            val end = Json.parseToJsonElement(ear.heard(EarTime(2_000, 2_000), EarSide.ME, 0, 0, turn).told.last().input).jsonObject
            assertEquals(JsonPrimitive("both"), end.getValue("data").jsonObject["side"])
        }
    }
}
