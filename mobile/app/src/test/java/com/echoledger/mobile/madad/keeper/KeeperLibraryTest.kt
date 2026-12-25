package com.echoledger.mobile.madad.keeper

import java.io.File
import java.nio.file.Files
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import kotlinx.serialization.json.long
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Assume.assumeTrue
import org.junit.Before
import org.junit.Test

/**
 * The library as Kotlin sees it, on the computer the tests run on (`services/madad-phone/build.sh --here`). Without
 * Robolectric: it has several class loaders in one run, and a library belongs to the first one that loads it.
 */
class KeeperLibraryTest {
    @Before
    fun library() = MadadLibrary.need()

    /** Two hundred inputs of an invented call in three languages, and what the crate itself answers to them. */
    @Test
    fun `every answer is the crate's own, byte for byte`() {
        val steps = File(MadadLibrary.folder, "../../tests/call.jsonl").readLines().map { Json.parseToJsonElement(it).jsonObject }
        val handle = KeeperLibrary.create()
        val answers = steps.joinToString("") { step ->
            val at = step.getValue("at").jsonPrimitive.long
            val text = step.getValue("text").jsonPrimitive.content.encodeToByteArray()
            val answer = when (step.getValue("from").jsonPrimitive.content) {
                "open" -> KeeperLibrary.open(handle, "c_1".encodeToByteArray(), START + at, at, text, true)
                "app" -> KeeperLibrary.app(handle, START + at, at, text)
                "relay" -> KeeperLibrary.relay(handle, START + at, at, text)
                else -> KeeperLibrary.tick(handle, START + at, at)
            }
            answer!!.decodeToString()
        }
        KeeperLibrary.close(handle)
        val own = File(MadadLibrary.folder, "call.answers").readText()
        assertTrue("${steps.size} steps", steps.size > 150)
        // Line by line first: a whole text of a megabyte says nothing when it fails.
        own.lines().zip(answers.lines()).forEachIndexed { i, (theirs, ours) -> assertEquals("line $i", theirs, ours) }
        assertEquals(own, answers)
    }

    @Test
    fun `messages, jobs and the time come apart and in order`() {
        Keeper(hearAllOfMe = true).use { keeper ->
            val opened = keeper.open("c_1", CallTime(START, 0), STATE) as KeeperAnswer.Given
            assertEquals(listOf("call.state"), opened.leaves.map { (it as KeptMessage).type })
            assertEquals(null, opened.dueMs)
            val end = keeper.app(CallTime(START + 2_100, 2_100), end(1, "مجھے پندرہ فیصد پہلے چاہیے 😀")) as KeeperAnswer.Given
            // Another language than our user's: the line is translated, and the second ear hears it too.
            val jobs = end.leaves.drop(1).map {
                Json.parseToJsonElement((it as KeptJob).json).jsonObject.getValue("do").jsonPrimitive.content
            }
            assertEquals(listOf("translate", "second_ear"), jobs)
            val message = end.leaves.first() as KeptMessage
            assertEquals("line.final", message.type)
            assertEquals(message.seq, json(message)["seq"]!!.jsonPrimitive.long)
            assertTrue(message.json, "پندرہ فیصد پہلے چاہیے 😀" in message.json)
            assertTrue("${end.dueMs}", end.dueMs!! > START + 2_100)
        }
    }

    @Test
    fun `a fault is an answer, and the next call is as always`() {
        Keeper().use { keeper ->
            keeper.open("c_1", CallTime(START, 0), STATE)
            val handle = Keeper::class.java.getDeclaredField("handle").apply { isAccessible = true }.getLong(keeper)
            val broke = KeeperAnswer.read(KeeperLibrary.breakDown(handle, "fifty percent on Sunday".encodeToByteArray(), false))
            assertTrue((broke as KeeperAnswer.Broke).place, Regex("src/call\\.rs:\\d+").matches(broke.place))
            assertTrue(keeper.tick(CallTime(START + 10, 10)) is KeeperAnswer.Broke)
            assertTrue(keeper.open("c_2", CallTime(START + 20, 20), STATE) is KeeperAnswer.Given)
        }
    }

    /** Three hours of two people, a line every four seconds: an answer for each step, and none slower at the end. */
    @Test
    fun `a long call does not slow down and leaves nothing behind`() {
        val runtime = Runtime.getRuntime()
        fun used(): Long {
            repeat(3) { System.gc() }
            return runtime.totalMemory() - runtime.freeMemory()
        }

        fun call(lines: Int): Long {
            val last = ArrayList<Long>()
            Keeper().use { keeper ->
                keeper.open("c_1", CallTime(START, 0), STATE)
                for (n in 1..lines) {
                    val at = n * 4_000L
                    val before = System.nanoTime()
                    keeper.app(CallTime(START + at, at), end(n.toLong(), "I can pay $n riyals on Sunday.", at))
                    keeper.tick(CallTime(START + at + 3_000, at + 3_000))
                    if (n > lines - 100) last += System.nanoTime() - before
                }
            }
            // The usual one: a busy machine can hold up any single line.
            return last.sorted()[last.size / 2]
        }
        call(200)
        val before = used()
        val usual = call(2_700)
        assertTrue("one of the last lines takes ${usual / 1_000} us", usual < 100_000_000)
        assertTrue("${(used() - before) / 1024} KB stayed", used() - before < 4L * 1024 * 1024)
    }

    private fun json(message: KeptMessage): JsonObject = Json.parseToJsonElement(message.json).jsonObject

    companion object {
        const val START = 5_000_000L
        const val STATE =
            """{"contract":"1.3.0","state":"live","captions":"on","checks":"on","wall":"2026-12-22T11:00:00+03:00","level":"needed","sides":{"me":{"lang":"ur"},"them":{"lang":"en"}}}"""

        fun end(line: Long, text: String, endMs: Long = 2_000): String =
            """{"in":"end","data":{"side":"them","ear_line":$line,"start_ms":${endMs - 1_000},"end_ms":$endMs,"text":"$text","lang":"en"}}"""
    }
}

/**
 * The library for the computer the tests run on. A library's file belongs to the class loader that loads it first, and
 * Robolectric's tests have loaders of their own: each one gets a copy, and the app's code in it finds that one too.
 */
internal object MadadLibrary {
    /** services/madad-phone/out/here, from the build file. */
    val folder = File(System.getProperty("madad.library") ?: "none")
    private val there: Boolean by lazy {
        val file = File(folder, System.mapLibraryName("madad_phone"))
        if (file.exists()) {
            val own = Files.createTempDirectory("madad").toFile().apply { deleteOnExit() }
            val copy = file.copyTo(File(own, file.name)).apply { deleteOnExit() }
            Keeper.library = { System.load(copy.absolutePath) }
        }
        file.exists() && Keeper.load()
    }

    /** On GitHub a run without it is red, never skipped: a test that does not run proves nothing. */
    fun need() {
        if (System.getenv("CI") != null) assertTrue("no library in $folder: services/madad-phone/build.sh --here", there)
        assumeTrue("no library here: services/madad-phone/build.sh --here makes it", there)
    }
}
