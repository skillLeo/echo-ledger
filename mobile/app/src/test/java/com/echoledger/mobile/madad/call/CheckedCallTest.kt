package com.echoledger.mobile.madad.call

import com.echoledger.mobile.madad.CallCommand
import com.echoledger.mobile.madad.FactState
import com.echoledger.mobile.madad.keeper.CallRecord
import com.echoledger.mobile.madad.keeper.CallTime
import com.echoledger.mobile.madad.keeper.Keeper
import com.echoledger.mobile.madad.keeper.KeeperAnswer
import com.echoledger.mobile.madad.keeper.KeptMessage
import com.echoledger.mobile.madad.keeper.MadadLibrary
import com.echoledger.mobile.madad.keeper.Recorded
import com.echoledger.mobile.madad.people.SpeakAnswer
import java.util.concurrent.CopyOnWriteArrayList
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/** A whole call through its one owner, with the real rules of the library ([PlayedCall]). */
class CheckedCallTest {
    private val calls = mutableListOf<PlayedCall>()

    @Before
    fun library() = MadadLibrary.need()

    @After
    fun close() = calls.forEach {
        it.call.forget()
        it.call.join(5_000)
    }

    private fun play(story: Story = Story(), separate: Boolean = true, first: Recorded = STARTS, rules: () -> CallRecord? = { Keeper() }) =
        PlayedCall(story, separate, first, rules).also { calls += it }

    private fun until(what: String, condition: () -> Boolean) {
        val end = System.nanoTime() + 10_000_000_000
        while (!condition()) {
            assertTrue("waited for $what", System.nanoTime() < end)
            Thread.sleep(5)
        }
    }

    @Test
    fun `a whole call, from its first word to the end`() {
        val story = Story()
        val play = play(story)

        // The first sentence, in both languages.
        play.until(20_000)
        assertEquals("live", play.now.state?.state)
        assertEquals("صبح بخیر خالد۔ آپ کیسے ہیں؟", play.line("them-1").shown.text)
        assertEquals("Good morning Khalid. How are you?", play.line("them-1").translation?.text)

        // The first ear heard 15%, the second one 50%: red, then the question, then the right number in both languages.
        fun percent() = play.line("them-6").facts.single { it.kind == "percent" }
        play.until(293_500)
        assertEquals(FactState.CHECKING, percent().look)
        play.until(297_000)
        assertEquals(FactState.ASK, percent().look)
        assertTrue(play.line("them-6").shown.text, "15% یا 50%؟" in play.line("them-6").shown.text)
        play.until(326_000)
        assertEquals(FactState.CLEAR, percent().look)
        assertTrue(play.line("them-6").shown.corrected)
        assertTrue(play.line("them-6").shown.text, "50%" in play.line("them-6").shown.text && "15%" !in play.line("them-6").shown.text)
        assertEquals("Ah yes, you’re right. Five thousand. I can pay fifty percent first.", play.line("them-6").translation?.text)

        // Three minutes of pause.
        play.until(340_000)
        play.call.paused(true)
        play.settle()
        assertEquals("paused", play.now.state?.state)
        repeat(180) { play.waits(1_000) }
        play.call.paused(false)
        play.settle()
        assertEquals("live", play.now.state?.state)

        // The connection is lost while they speak: the captions go on, and the checks catch up.
        play.until(436_000)
        play.relay(there = false)
        assertEquals("paused", play.now.state?.checks)
        play.until(445_000)
        assertEquals(story.lines.single { it.text("id") == "them-8" }.text("shown", "text"), play.line("them-8").shown.text)
        play.relay(there = true)
        assertEquals("on", play.now.state?.checks)

        // The end: what was said last still becomes right.
        play.until(585_900)
        play.atEnd()
        play.settle()
        assertEquals("after", play.now.state?.state)
        play.until(592_000)
        repeat(12) { play.waits(1_000) }
        assertEquals("ended", play.now.state?.state)

        val said = story.lines.map { Triple(it.text("id"), it.text("shown", "text"), it.text("translation", "text")) }
        assertEquals(said, play.now.lines.filter { !it.gone }.map { Triple(it.line.id, it.line.shown.text, it.line.translation?.text) })
        // The ear and the way begin side by side; the end has one order.
        assertEquals(setOf("ear: begins", "way: begins"), play.log.take(2).toSet())
        assertEquals(
            listOf("ear: pause true", "ear: pause false", "ear: finish", "rules: done", "ear: leave", "way: stop", "news: over"),
            play.log.drop(2)
        )
    }

    @Test
    fun `at its end it gives the last record of every line, once`() {
        val play = play()
        play.until(585_900)
        play.atEnd()
        play.settle()
        assertTrue("not before the last results", play.lastLines.isEmpty())
        play.until(592_000)
        repeat(12) { play.waits(1_000) }
        val shown = LinkedHashMap<String, JsonObject>()
        for (message in play.messages) {
            val data = Json.parseToJsonElement(message.json).jsonObject.getValue("data").jsonObject
            data["line_id"]?.takeIf { message.type == "line.gone" }?.let { shown.remove(it.jsonPrimitive.content) }
            (data["line"] as? JsonObject)?.let { shown[it.getValue("id").jsonPrimitive.content] = it }
        }
        val kept = play.lastLines.single().flatMap { part ->
            Json.parseToJsonElement(part).jsonObject.getValue("data").jsonObject.getValue("lines").jsonArray.map { it.jsonObject }
        }.associateBy { it.getValue("id").jsonPrimitive.content }
        assertTrue("${shown.size} lines", shown.size > 10)
        assertEquals(shown.toMap(), kept)
    }

    @Test
    fun `three minutes of hold in the middle of a sentence give two lines`() {
        val story = Story()
        val play = play(story)
        val whole = story.lines.single { it.text("id") == "them-9" }.text("heard", "text")!!
        val moments = story.rows.filter { it.type == "line.words" && it.line!!.text("id") == "them-9" }
        play.until(moments[moments.size / 2 + 1].atMs)
        play.call.paused(true)
        repeat(180) { play.waits(1_000) }
        val before = play.line("them-9")
        assertTrue("a line that moves while nobody records: ${before.state}", before.state != "moving")
        play.call.paused(false)
        play.until(526_000)
        assertEquals(whole, "${play.line("them-9").shown.text} ${play.line("them-10").shown.text}")
        assertTrue(before.shown.text.isNotEmpty() && play.line("them-9").shown.text == before.shown.text)
        assertEquals("live", play.now.state?.state)
    }

    @Test
    fun `a deleted recording says nothing more, to nobody`() {
        val play = play()
        play.until(293_500)
        val messages = play.messages.size
        val given = play.ways.single().got.size
        play.sound()
        play.call.forget()
        // What was on its way still arrives here.
        play.ears.single().heard.words(99, """{"in":"words","data":{"side":"me","ear_line":99,"start_ms":1,"fixed":["one"],"moving":[]}}""")
        play.ways.single().back.relayIs("on")
        play.call.join(5_000)
        play.sound()
        assertEquals(messages, play.messages.size)
        assertEquals(given, play.ways.single().got.size)
        assertFalse("sound is left", play.ways.single().tap.take { })
        assertEquals(listOf("ear: leave", "way: leave", "rules: done", "news: over"), play.log.drop(2))
        // A second end changes nothing.
        play.call.over()
        play.call.forget()
        assertEquals(1, play.log.count { it == "news: over" })
    }

    @Test
    fun `without the library nobody waits for words, and nothing goes to the relay`() {
        val play = play(rules = { null })
        until("the news") { "news: without words" in play.log }
        play.sound()
        play.settle()
        assertEquals(NoChecks.NOT_HERE, play.call.noChecks.value)
        // "This call has no checks. Captions continue."
        assertEquals("paused on", "${play.now.state?.checks} ${play.now.state?.captions}")
        assertTrue(play.ways.isEmpty())
        // The captions of before get their words from the same ear.
        assertTrue(play.call.hears && "ear: leave" !in play.log)
        play.call.over()
        repeat(4) { play.waits(1_000) }
        until("the end") { "news: over" in play.log }
        assertEquals("ended", play.now.state?.state)
        assertEquals(1, play.log.count { it == "news: without words" })
    }

    @Test
    fun `a record that begins again gets a new way, and one that breaks for good gives the words back`() {
        val play = play(rules = { Breaks() })
        play.settle()
        play.call.muted(true)
        play.call.names("[]")
        play.call.hole("hole 0 48000 open")
        play.call.hole("hole 0 48000 96000")
        for (line in 1L..3) {
            play.ears.single().heard.words(line, "break")
            play.settle()
        }
        assertEquals(4, play.ways.size)
        assertEquals(3, play.log.count { it == "way: leave" })
        assertTrue("a muted side is open again", play.ways.all { it.tap.muted })
        assertEquals(4, play.ways.map { it.tap }.toSet().size)
        assertTrue("a new way knows the names and the holes", play.ways.drop(1).all { it.told == listOf("[]", "hole 0 48000 96000") })
        assertEquals(null, play.call.noChecks.value)
        play.ears.single().heard.words(4, "break")
        play.settle()
        assertEquals(NoChecks.NOT_HERE, play.call.noChecks.value)
        assertEquals(4, play.ways.size)
        assertEquals(4, play.log.count { it == "way: leave" })
        assertEquals(1, play.log.count { it == "news: without words" })
        assertFalse(play.ways.last().tap.wanted)
    }

    @Test
    fun `two voices in one track are captions without checks`() {
        val play = play(separate = false)
        play.until(20_000)
        assertEquals(NoChecks.ONE_TRACK, play.call.noChecks.value)
        assertEquals("off", play.now.state?.checks)
        assertEquals("on", play.now.state?.captions)
        assertEquals("صبح بخیر خالد۔ آپ کیسے ہیں؟", play.line("them-1").shown.text)
        assertTrue("its sound went to the relay", play.ways.isEmpty())
    }

    @Test
    fun `while my microphone gives nothing the checks are paused`() {
        val play = play()
        play.until(5_000)
        play.call.sideGone(mine = true, gone = true)
        play.settle()
        assertEquals(NoChecks.MY_SIDE_GONE, play.call.noChecks.value)
        assertEquals("paused", play.now.state?.checks)
        play.call.sideGone(mine = true, gone = false)
        play.settle()
        assertEquals(null, play.call.noChecks.value)
        assertEquals("on", play.now.state?.checks)
    }

    @Test
    fun `with the captions switched off nothing is heard and no sound leaves`() {
        val play = play()
        play.until(16_000)
        assertTrue(play.ways.single().tap.wanted)
        play.call.captions(false)
        play.settle()
        assertFalse(play.ways.single().tap.wanted)
        assertEquals("off", play.now.state?.captions)
        assertFalse(play.ears.single().on)
        // Its last words still come, and they do not switch anything on.
        play.ears.single().heard.captions("on")
        play.settle()
        assertEquals("off", play.now.state?.captions)
        play.call.captions(true)
        play.settle()
        assertTrue(play.ways.single().tap.wanted && play.ears.single().on)
        assertEquals("on", play.now.state?.captions)
        // The same ear, so a later line never has the number of an earlier one.
        assertEquals(1, play.ears.size)
        assertTrue("news: without words" !in play.log)
    }

    @Test
    fun `an ear that fails never reaches the recorder`() {
        val play = play()
        play.until(5_000)
        play.earFails = true
        repeat(3) { play.sound() }
        play.earFails = false
        play.sound()
        assertEquals(1, play.ears.single().frames.size)
        assertEquals(null, play.call.noChecks.value)
    }

    @Test
    fun `a web page that follows the call gets all of it over the way that asked`() {
        val play = play()
        play.until(20_000)
        val way = play.ways.single()
        assertEquals("nobody asked", 0, way.whole.size)
        way.back.whole()
        play.settle()
        val parts = way.whole.single()
        assertTrue(parts.all { it.type == "call.snapshot" })
        assertTrue(parts.any { "Good morning Khalid. How are you?" in it.json })

        play.call.forget()
        way.back.whole()
        Thread.sleep(50)
        assertEquals("a deleted recording gives nothing more", 1, way.whole.size)
    }

    @Test
    fun `a recording that is deleted right after its end takes back what still waits for the relay`() {
        val play = play()
        play.until(20_000)
        play.atEnd()
        repeat(12) { play.waits(1_000) }
        until("the end") { "news: over" in play.log }
        assertTrue("way: stop" in play.log && "way: leave" !in play.log)
        play.call.forget()
        assertEquals("way: leave", play.log.last())
        assertFalse(play.ways.single().tap.wanted)
    }

    @Test
    fun `who signs out while the last results still come takes them from the relay, and the call ends`() {
        val play = play(rules = { Breaks() })
        play.sound()
        play.call.over()
        play.call.letGoOfRelay()
        assertEquals("way: leave", play.log.last())
        play.ears.single().heard.words(1, "break")
        until("the end") { "news: over" in play.log }
        assertEquals(1, play.ways.size)
        assertFalse(play.ways.single().tap.wanted)
    }

    @Test
    fun `who signs out takes the call from the relay at once, and its captions stay`() {
        val play = play()
        play.until(16_000)
        play.call.letGoOfRelay()
        play.settle()
        assertEquals("way: leave", play.log.last())
        assertFalse(play.ways.single().tap.wanted)
        assertEquals(NoChecks.LET_GO, play.call.noChecks.value)
        assertEquals("off on", "${play.now.state?.checks} ${play.now.state?.captions}")
        play.until(24_500)
        assertTrue(play.line("me-1").shown.text.isNotEmpty())
        assertEquals(1, play.ways.size)
    }

    @Test
    fun `a call that begins with its captions off or on hold tells its ear`() {
        val play = play(first = Recorded(true, "off", "WhatsApp", "ur", null, null))
        val ear = play.ears.single()
        assertFalse(ear.on)
        assertTrue("ear: pause true" in play.log)
        assertFalse("its sound waits for the relay", play.ways.single().tap.wanted)
        play.call.captions(true)
        play.call.captions(true)
        // Once more on: an ear that got no streams asks again.
        assertEquals(2, ear.asked)
        play.call.muted(true)
        play.call.loudspeaker(true)
        assertTrue(ear.muted && ear.loudspeaker && play.ways.single().tap.muted)
        play.call.muted(false)
        assertFalse(ear.muted || play.ways.single().tap.muted)
    }

    @Test
    fun `whose file it is reaches the relay's ticket and the ear, and every screen`() {
        val play = play()
        play.until(20_000)
        val way = play.ways.single()
        val ear = play.ears.single()
        assertEquals(listOf<String?>(null), way.with.toList())
        for (file in listOf("p_1", "p_2", null)) {
            play.call.send(CallCommand.pickFile(file))
            play.settle()
            assertEquals(file, play.now.state?.fileId)
            assertEquals(file, way.with.last())
            assertEquals(file, ear.with.last())
        }
        assertEquals(listOf(null, "p_1", "p_2", null), way.with.toList())
        assertNull("nobody's, so the recording goes where it always went", play.call.picked)
        assertEquals("the call goes on as before", listOf("live", "on"), play.now.state?.run { listOf(state, checks) })
    }

    @Test
    fun `a record that begins again still knows whose file it is`() {
        val play = play(rules = { PicksAndBreaks() })
        play.settle()
        play.call.send(CallCommand.pickFile("p_1"))
        play.settle()
        play.ears.single().heard.words(1, "break")
        play.settle()
        assertEquals(2, play.ways.size)
        assertEquals("p_1", play.ways.last().with.last())
        assertEquals("the recording goes there too", "p_1", play.call.picked)
    }

    @Test
    fun `how the two are spoken to is asked once for each person, and a late answer about somebody else is not used`() {
        val told = CopyOnWriteArrayList<String>()
        val play = play(rules = { PicksAndBreaks(told = told) })
        play.settle()
        assertEquals("nobody picked yet: our user alone", listOf<String?>(null), play.spokenTo.map { it.first })
        play.call.send(CallCommand.pickFile("p_1"))
        play.settle()
        assertEquals(listOf(null, "p_1"), play.spokenTo.map { it.first })
        play.spokenTo[0].second(SpokenTo.input(null, SpeakAnswer("her")))
        play.settle()
        assertTrue("it is older than the pick", told.isEmpty())
        val sara = SpokenTo.input("p_1", SpeakAnswer("him", listOf(SpeakAnswer.Person("Sara", "her"), SpeakAnswer.Person("Omar"))))
        assertEquals(
            """{"in":"spoken_to","data":{"file_id":"p_1","me":"him","people":[{"name":"Sara","spoken_to_as":"her"},{"name":"Omar","spoken_to_as":null}]}}""",
            sara
        )
        play.spokenTo[1].second(sara)
        play.settle()
        assertEquals(listOf(sara), told.toList())
        // The record breaks: the new one knows it without asking again.
        play.ears.single().heard.words(1, "break")
        // It is told after it has begun, so behind what was waiting already.
        until("the new record knows it") { told.size == 2 }
        play.settle()
        assertEquals(listOf(sara, sara), told.toList())
        assertEquals(2, play.spokenTo.size)
    }

    @Test
    fun `another language gets new streams, and the same one changes nothing`() {
        val play = play()
        play.call.language("ur")
        assertTrue("ear: another language" !in play.log)
        assertTrue("way: another language" !in play.log)
        play.call.language(null)
        play.settle()
        assertEquals(1, play.log.count { it == "ear: another language" })
        assertEquals("the server has to hear of it", 1, play.log.count { it == "way: another language" })
        assertEquals(1, play.ears.size)
    }

    @Test
    fun `captions that are off stay off when the record breaks for good`() {
        val play = play(rules = { Breaks() })
        play.settle()
        play.call.captions(false)
        // What the ear had said before it was let go.
        repeat(4) {
            play.ways.last().back.result("break")
            play.settle()
        }
        assertEquals(NoChecks.NOT_HERE, play.call.noChecks.value)
        assertFalse(play.ears.single().on)
        assertTrue(play.ways.none { it.tap.wanted })
    }

    private companion object {
        val STARTS = Recorded(false, "on", "Google Meet", "en", "ur", null)
    }

    /** As [Breaks], and it takes a pick. */
    private class PicksAndBreaks(private val breaks: Breaks = Breaks(), private val told: MutableList<String> = mutableListOf()) :
        CallRecord by breaks {
        override fun app(at: CallTime, input: String): KeeperAnswer {
            if ("spoken_to" in input) told += input
            if ("file.pick" !in input) return breaks.app(at, input)
            val state = """{"v":1,"seq":2,"type":"call.state","call":"c","at_ms":0,"data":{"state":"live","file_id":"p_1"}}"""
            return KeeperAnswer.Given(listOf(KeptMessage(2, "call.state", state)), null)
        }
    }

    /** Rules that break on every word. */
    private class Breaks : CallRecord {
        override fun open(call: String, at: CallTime, state: String) = KeeperAnswer.Given(
            listOf(KeptMessage(1, "call.state", """{"v":1,"seq":1,"type":"call.state","call":"$call","at_ms":0,"data":$state}""")),
            null
        )

        override fun app(at: CallTime, input: String): KeeperAnswer =
            if (input == "break") KeeperAnswer.Broke("a/line.rs:7") else KeeperAnswer.Given(emptyList(), null)

        override fun relay(at: CallTime, result: String) = app(at, result)

        override fun tick(at: CallTime) = app(at, "")

        override fun catchUp(from: Long?, lines: Int?) = KeeperAnswer.Given(listOf(KeptMessage(1, "none", "{}")), null)

        override fun counts() = "none"

        override fun close() = Unit
    }
}
