package com.echoledger.mobile.madad

import java.io.File
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.int
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import kotlinx.serialization.json.put
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertSame
import org.junit.Assert.assertTrue
import org.junit.Test

/** docs/MADAD_CONTRACT.md 1.2.0 sections 3 and 8, on the samples the computer's window reads too. */
class CallReaderTest {
    /** A reader with a clock of its own. [asked] holds what it asked for: a number, or null for a snapshot. */
    private class Open {
        val asked = ArrayList<Int?>()
        private val waiting = ArrayList<Pair<Long, () -> Unit>>()
        private var now = 0L
        var ended = 0
        val reader = CallReader(
            clock = { now },
            later = { ms, task -> waiting += now + ms to task },
            needs = { asked += it },
            ended = { ended++ }
        )

        fun pass(ms: Long) {
            val end = now + ms
            while (true) {
                val next = waiting.filter { it.first <= end }.minByOrNull { it.first } ?: break
                waiting.remove(next)
                now = next.first
                next.second()
            }
            now = end
        }

        fun say(type: String, data: String, seq: Int = reader.last + 1, call: String = "c1", v: Int = 1, at: Int = seq * 100): Boolean =
            reader.take("""{"v":$v,"seq":$seq,"type":"$type","call":"$call","at_ms":$at,"data":$data}""")

        fun part(number: Int, seq: Int, lines: String, end: String = """"last":false""", more: String = FIRST): Boolean =
            say("call.snapshot", """{"part":$number,$end${if (number == 1) more else ""},"lines":[$lines]}""", seq)

        val ids get() = reader.now().lines.filter { !it.gone }.map { it.line.id }
        fun stored(id: String) = reader.now().lines.first { it.line.id == id }
        fun line(id: String) = stored(id).line
    }

    private fun sample(path: String) = File(SAMPLES, "$path.json").readText()

    private fun messageFiles() = listOf(SAMPLES, File(SAMPLES, "cards"), File(SAMPLES, "kinds"))
        .flatMap { it.listFiles { f -> f.extension == "json" }!!.sorted() }

    /** The sample as the next message of a call of its own. */
    private fun Open.takeAlone(text: String): Boolean {
        val message = CallJson.parseToJsonElement(text).jsonObject
        val before = message.getValue("seq").jsonPrimitive.int - 1
        // The call so far: a snapshot that ends just before it.
        if (before > 0) reader.take(snapshotOf(before, message.getValue("call").jsonPrimitive.content))
        return reader.take(text)
    }

    @Test
    fun `a line that was cut stays one after a tap took that away, for the values that still wait for theirs`() {
        val open = Open()
        fun line(id: String, rev: Int, more: String) =
            """{"line":{"id":"$id","side":"them","rev":$rev,"state":"not_checked","start_ms":100,$more"shown":{"text":"15%"},"facts":[]}}"""
        assertTrue(open.say("line.settled", line("them-1", 1, "\"cut\":true,")))
        assertTrue(open.stored("them-1").wasCut)
        assertTrue(open.say("fact.clear", line("them-1", 2, "")))
        assertFalse(open.line("them-1").cut)
        assertTrue(open.stored("them-1").wasCut)
        assertTrue(open.say("line.settled", line("them-2", 1, "")))
        assertFalse(open.stored("them-2").wasCut)
    }

    @Test
    fun `reads every sample of the contract, whole`() {
        val files = messageFiles()
        assertTrue("only ${files.size} samples", files.size >= 48)
        for (file in files.filter { it.name != "call.snapshot-part-2.json" }) {
            val open = Open()
            open.takeAlone(file.readText())
            assertEquals("${file.name} was not read", 0, open.reader.skipped)
            assertEquals(file.name, emptyList<Int?>(), open.asked)
        }
    }

    @Test
    fun `a line in a sample keeps its words, places and facts`() {
        val open = Open()
        assertTrue(open.takeAlone(sample("fact.ask-price-or-time")))
        val line = open.line("them-109")
        val fact = line.facts.single()
        assertEquals("five riyals or five AM?", line.shown.text.substring(fact.inShown!![0], fact.inShown[1]))
        val translated = line.translation!!.text.substring(fact.inTranslation!![0], fact.inTranslation[1])
        assertEquals("بخمسة ريالات أو الخامسة صباحًا؟", translated)
        assertEquals(FactState.ASK, fact.look)
        assertEquals(listOf("The price or the time?", "السعر أم الوقت؟"), fact.question!!.run { listOf(text, meaning!!.text) })
        assertEquals(listOf(null, "time"), fact.readings.map { it.kind })
        assertFalse(fact.neverSaid)
    }

    @Test
    fun `each card of the nine checks is shown, one of an unknown check or title is not`() {
        for (file in File(SAMPLES, "cards").listFiles()!!.sorted()) {
            val open = Open()
            open.takeAlone(file.readText())
            assertNotNull(file.name, open.reader.now().card)
            assertEquals(file.name, file.name.startsWith("6-"), open.reader.now().card!!.isPrivate)
        }
        for ((check, title) in listOf(12 to "check.promise", 5 to "check.new_one", 5 to "check.both_yes")) {
            val open = Open()
            open.say("check.card", """{"card":{"id":"card-1","check":$check,"title_key":"$title","level":"amber"}}""")
            assertNull("$check $title", open.reader.now().card)
            assertEquals("an unknown card is no fault of the message", 0, open.reader.skipped)
        }
    }

    @Test
    fun `the record with the higher rev replaces the line, an older one never does`() {
        val open = Open()
        assertTrue(open.say("line.words", record("them-1", 1_000, rev = 3, text = "seven")))
        assertFalse(open.say("line.words", record("them-1", 1_000, rev = 2, text = "six")))
        assertFalse(open.say("line.words", record("them-1", 1_000, rev = 3, text = "eight")))
        assertEquals("seven", open.line("them-1").shown.text)
        for ((i, type) in LINE_MESSAGES.withIndex()) {
            assertTrue(type, open.say(type, record("them-1", 1_000, rev = 4 + i, text = type)))
            assertEquals(type, open.line("them-1").shown.text)
        }
        assertEquals(1, open.reader.now().lines.size)
    }

    /** Contract 1.13.0: the ears may still doubt a number that nobody checked. */
    @Test
    fun `a number that stood grey turns red and is asked when an ear heard another one after all`() {
        val open = Open()
        assertTrue(open.say("call.state", STATE.replace("1.2.0", "1.13.0")))
        val steps = listOf("line.settled" to FactState.NOT_CHECKED, "fact.checking" to FactState.CHECKING, "fact.ask" to FactState.ASK)
        for ((i, step) in steps.withIndex()) {
            val (type, state) = step
            val line = facts("them-1", i + 1, state.name.lowercase())
            assertTrue(type, open.say(type, """{"line":$line,"fact_id":"them-1/f1","by":"ears"}"""))
            assertEquals(type, state, open.line("them-1").facts.single().look)
        }
        assertEquals("everything was read", 0, open.reader.skipped)
        assertEquals("nothing was asked for again", emptyList<Int?>(), open.asked)
    }

    @Test
    fun `both sides stand in the order they spoke, a late line in its place`() {
        val open = Open()
        for ((id, start) in listOf("me-1" to 1_000, "them-1" to 3_000, "me-2" to 5_000, "them-2" to 2_000, "me-3" to 3_000)) {
            open.say("line.final", record(id, start))
        }
        assertEquals(listOf("me-1", "them-2", "me-3", "them-1", "me-2"), open.ids)
    }

    @Test
    fun `a line taken back keeps its place until the next new line, and never comes again`() {
        val open = Open()
        open.say("line.final", record("me-1", 1_000))
        open.say("line.final", record("them-1", 2_000))
        assertTrue(open.say("line.gone", """{"line_id":"me-1","reason":"echo"}"""))
        assertEquals(listOf(true, false), open.reader.now().lines.map { it.gone })
        assertFalse(open.say("line.settled", record("me-1", 1_000, rev = 9)))
        assertEquals(listOf("them-1"), open.ids)
        open.say("line.words", record("me-2", 3_000))
        assertEquals(listOf("them-1", "me-2"), open.reader.now().lines.map { it.line.id })
        assertFalse("nobody has this line", open.say("line.gone", """{"line_id":"me-77","reason":"echo"}"""))
    }

    @Test
    fun `a card and a sentence go only with their own id`() {
        val open = Open()
        open.say("check.card", CARD)
        open.say("say.text", """{"id":"say-1","purpose":"answer","lang":"en","text":"Yes."}""")
        assertFalse(open.say("check.gone", """{"card_id":"card-2","reason":"answered"}"""))
        assertFalse(open.say("say.gone", """{"id":"say-2","reason":"closed"}"""))
        assertEquals(listOf("card-1", "say-1"), open.reader.now().run { listOf(card?.id, say?.id) })
        assertTrue(open.say("check.gone", """{"card_id":"card-1","reason":"answered"}"""))
        assertTrue(open.say("say.gone", """{"id":"say-1","reason":"closed"}"""))
        assertEquals(listOf(null, null), open.reader.now().run { listOf(card, say) })
    }

    @Test
    fun `a repeat changes nothing`() {
        val open = Open()
        open.say("line.final", record("me-1", 1_000))
        open.say("check.card", CARD)
        val before = open.reader.now()
        assertFalse(open.say("line.final", record("me-1", 1_000, rev = 8), seq = 1))
        assertFalse(open.say("check.gone", """{"card_id":"card-1","reason":"closed"}""", seq = 2))
        assertEquals(before, open.reader.now())
        assertSame(before.lines[0].line, open.reader.now().lines[0].line)
        assertEquals(emptyList<Int?>(), open.asked)
    }

    @Test
    fun `what is missing is asked for once, what comes meanwhile is dropped, and nothing is lost`() {
        val open = Open()
        open.say("line.final", record("me-1", 1_000))
        for (seq in 3..6) assertFalse(open.say("line.final", record("me-$seq", seq * 1_000), seq))
        open.pass(CallReader.ASK_AGAIN_MS - 1)
        assertEquals(listOf<Int?>(2), open.asked)
        assertEquals(listOf("me-1"), open.ids)
        for (seq in 2..6) assertTrue(open.say("line.final", record("me-$seq", seq * 1_000), seq))
        open.pass(CallReader.ASK_AGAIN_MS * 3)
        assertEquals(listOf<Int?>(2), open.asked)
        assertEquals((1..6).map { "me-$it" }, open.ids)
    }

    @Test
    fun `it asks again every two seconds until the answer is there`() {
        val open = Open()
        open.say("line.final", record("me-2", 2_000), seq = 2)
        open.pass(CallReader.ASK_AGAIN_MS * 2 + 100)
        assertEquals(listOf<Int?>(1, 1, 1), open.asked)
        open.say("line.final", record("me-1", 1_000), seq = 1)
        open.pass(CallReader.ASK_AGAIN_MS * 3)
        assertEquals(3, open.asked.size)
    }

    @Test
    fun `a message it does not know or cannot read is skipped and counts as received`() {
        val open = Open()
        open.say("line.final", record("me-1", 1_000))
        val before = open.reader.now()
        val bad = listOf(
            "line.new_kind" to "{}",
            "line.final" to """{"line":{"id":"me-2"}}""",
            "line.final" to "[]",
            "check.gone" to """{"card_id":{}}""",
            "agreed.changed" to """{"state":"draft","items":[{"id":1}]}""",
            "call.state" to """{"state":"live"}"""
        )
        for ((type, data) in bad) assertFalse(type, open.say(type, data))
        assertFalse("not a message at all", open.reader.take("{\"v\":1,"))
        assertFalse("another first number would be misread", open.say("line.final", record("me-1", 1_000, rev = 5), v = 2))
        assertEquals(before, open.reader.now())
        assertEquals(listOf(bad.size + 2, 8), listOf(open.reader.skipped, open.reader.last))
        assertTrue(open.say("line.final", record("me-3", 3_000)))
        assertEquals(emptyList<Int?>(), open.asked)
    }

    @Test
    fun `a message whose head cannot be read counts as received too, so the captions go on`() {
        val open = Open()
        open.say("line.final", record("me-1", 1_000))
        assertFalse(open.reader.take("""{"v":1,"seq":2,"type":{},"call":"c1","at_ms":200,"data":{}}"""))
        assertEquals(listOf(2, 1), listOf(open.reader.last, open.reader.skipped))
        assertTrue(open.say("line.final", record("me-2", 2_000)))
        assertFalse("of another call", open.reader.take("""{"v":1,"seq":4,"type":{},"call":"c2","at_ms":200,"data":{}}"""))
        assertFalse("a snapshot is not one of the numbers", open.reader.take("""{"v":{},"seq":4,"type":"call.snapshot","call":"c1"}"""))
        assertEquals(3, open.reader.last)
        assertEquals(emptyList<Int?>(), open.asked)
    }

    @Test
    fun `a card this version cannot show is known to be open until it goes`() {
        val open = Open()
        fun card(id: String, title: String = "check.new_one") =
            open.say("check.card", """{"card":{"id":"$id","check":5,"title_key":"$title","level":"amber"}}""")
        fun gone(id: String) = open.say("check.gone", """{"card_id":"$id"}""")
        assertFalse(open.reader.now().unknownCard)
        card("card-1")
        assertTrue(open.reader.now().unknownCard)
        gone("card-0")
        assertTrue("another card's end", open.reader.now().unknownCard)
        gone("card-1")
        assertFalse(open.reader.now().unknownCard)

        card("card-2", "check.promise")
        assertTrue(open.say("check.card", """{"card":{"id":7}}"""))
        assertEquals(listOf("card-2", true), open.reader.now().run { listOf(card?.id, unknownCard) })
        gone("card-3")
        assertEquals(listOf("card-2", false), open.reader.now().run { listOf(card?.id, unknownCard) })
    }

    @Test
    fun `a message of another call starts empty`() {
        val open = Open()
        open.say("line.final", record("me-1", 1_000))
        open.say("check.card", CARD)
        assertTrue(open.say("call.state", STATE, seq = 1, call = "c2"))
        val now = open.reader.now()
        assertEquals(CallNow(state = now.state), now)
        assertEquals(1, open.reader.last)
        // It comes in the middle of a call: the old one is gone all the same, and the start is asked for.
        assertTrue(open.say("line.final", record("me-9", 9_000), seq = 40, call = "c3"))
        assertEquals(CallNow(), open.reader.now())
        assertEquals(listOf<Int?>(1), open.asked)
    }

    @Test
    fun `the contract's snapshot in two parts gives the call, the deal, the card and the lines`() {
        val open = Open()
        assertTrue(open.reader.take(sample("call.snapshot")))
        assertEquals(listOf("them-188", "me-97"), open.ids)
        assertNull("a snapshot under way is asked for whole", open.reader.askFrom())
        assertTrue(open.reader.take(sample("call.snapshot-part-2")))
        val now = open.reader.now()
        assertEquals(listOf("them-187", "them-188", "me-97"), open.ids)
        assertEquals(now.lines.map { it.line.startMs }.sorted(), now.lines.map { it.line.startMs })
        assertEquals(listOf("live", "James", "draft"), listOf(now.state!!.state, now.state.sides.them.name, now.agreed.state))
        assertEquals(listOf(true, true, 1421, 0), listOf(now.card != null, now.say != null, open.reader.askFrom(), open.reader.skipped))
    }

    @Test
    fun `old lines stay until the last part, and then only those the call still has`() {
        for (older in listOf(0, 7)) {
            val open = Open()
            open.say("line.final", """{"line":${line("me-0", 100)}}""")
            open.part(1, 50, line("me-3", 3_000))
            open.part(2, 50, line("me-2", 2_000))
            assertEquals(listOf("me-0", "me-2", "me-3"), open.ids)
            open.part(3, 50, line("me-1", 1_000), """"last":true,"older":$older""")
            assertEquals(if (older == 0) listOf("me-1", "me-2", "me-3") else listOf("me-0", "me-1", "me-2", "me-3"), open.ids)
            assertEquals(51, open.reader.askFrom())
        }
    }

    @Test
    fun `a snapshot leaves a line of the same rev as the same object, and takes the card away that is not in it`() {
        val open = Open()
        open.say("line.final", record("me-1", 1_000))
        open.say("check.card", CARD)
        val mine = open.line("me-1")
        open.part(1, 9, line("me-1", 1_000) + "," + line("me-2", 2_000), WHOLE)
        assertSame(mine, open.line("me-1"))
        assertNull(open.reader.now().card)
        assertEquals("live", open.reader.now().state!!.state)
    }

    @Test
    fun `a part that does not come is asked for with the whole snapshot`() {
        val open = Open()
        open.part(1, 50, line("me-3", 3_000))
        assertFalse(open.part(3, 50, line("me-1", 1_000), """"last":true,"older":0"""))
        open.pass(CallReader.ASK_AGAIN_MS)
        assertEquals(listOf<Int?>(null), open.asked)
        open.part(1, 60, line("me-3", 3_000))
        open.part(2, 60, line("me-2", 2_000), """"last":true,"older":0""")
        open.pass(CallReader.ASK_AGAIN_MS * 2)
        assertEquals(listOf(1, 61), listOf(open.asked.size, open.reader.askFrom()))
        assertEquals(listOf("me-2", "me-3"), open.ids)
    }

    @Test
    fun `parts of two snapshots are never mixed, and a later part alone is not taken`() {
        val open = Open()
        open.part(2, 5, line("me-1", 1_000), """"last":true,"older":0""")
        assertEquals(CallNow(), open.reader.now())
        assertEquals(listOf<Int?>(1), open.asked)
        open.part(1, 5, line("me-5", 5_000))
        assertFalse(open.part(2, 8, line("me-1", 1_000), """"last":true,"older":0"""))
        assertEquals(listOf("me-5"), open.ids)
        // A new first part in the middle starts over.
        open.part(1, 8, line("me-6", 6_000))
        open.part(2, 8, line("me-1", 1_000), """"last":true,"older":0""")
        assertEquals(listOf("me-1", "me-6"), open.ids)
    }

    @Test
    fun `one line of a snapshot that cannot be read is lost alone, a first part that cannot be read changes nothing`() {
        val open = Open()
        open.part(1, 5, line("me-2", 2_000) + ",{}," + line("me-1", 1_000), WHOLE)
        assertEquals(listOf("me-1", "me-2"), open.ids)
        assertEquals(1, open.reader.skipped)
        // The call still has a line of which this copy cannot be read, so the one from before stays.
        open.part(1, 5, line("me-2", 2_000) + """,{"id":"me-1","rev":2}""", WHOLE)
        assertEquals(listOf("me-1", "me-2"), open.ids)
        val before = open.reader.now()
        assertFalse(open.part(1, 9, line("me-3", 3_000), more = ""))
        assertEquals(before, open.reader.now())
        assertEquals(6, open.reader.askFrom())
    }

    @Test
    fun `a part of a snapshot without its lines is skipped, and the call goes on`() {
        fun without(number: Int, more: String) =
            """{"v":1,"seq":9,"type":"call.snapshot","call":"c1","at_ms":900,"data":{"part":$number,$WHOLE$more}}"""
        val open = Open()
        open.part(1, 5, line("me-1", 1_000), WHOLE)
        val before = open.reader.now()
        assertFalse(open.reader.take(without(1, FIRST)))
        assertEquals("a first part that cannot be read changes nothing", before, open.reader.now())
        assertEquals(listOf(6, 1), listOf(open.reader.askFrom(), open.reader.skipped))

        open.part(1, 9, line("me-2", 2_000))
        assertFalse(open.reader.take(without(2, "")))
        assertEquals("the lines from before are still there", listOf("me-1", "me-2"), open.ids)
        assertTrue("and the same part can still come", open.part(2, 9, line("me-3", 3_000), WHOLE))
        assertEquals(listOf("me-2", "me-3"), open.ids)
    }

    @Test
    fun `no card and no sentence come as null, and one that cannot be read is lost alone`() {
        val open = Open()
        open.say("check.card", CARD)
        assertTrue(open.part(1, 5, line("me-1", 1_000), WHOLE, more = """$FIRST,"card":null,"say":null"""))
        fun seen() = open.reader.run { now().run { listOf(card, say, unknownCard) } + skipped }
        assertEquals(listOf(null, null, false, 0), seen())
        assertTrue(open.part(1, 6, line("me-2", 2_000), WHOLE, more = """$FIRST,"card":{"id":1},"say":{"text":"x"}"""))
        assertEquals(listOf("me-2"), open.ids)
        assertEquals("a card is open, whatever it says", listOf(null, null, true, 2), seen())
        assertTrue(open.part(1, 7, line("me-2", 2_000), WHOLE))
        assertFalse(open.reader.now().unknownCard)
    }

    @Test
    fun `messages that come while the parts come are taken in their order`() {
        val open = Open()
        open.part(1, 50, line("me-3", 3_000))
        assertTrue(open.say("line.words", record("me-4", 4_000), seq = 51))
        open.part(2, 50, line("me-2", 2_000), """"last":true,"older":0""")
        assertEquals(listOf("me-2", "me-3", "me-4"), open.ids)
        assertEquals(52, open.reader.askFrom())
    }

    @Test
    fun `'Clear' stays a second and a half, the corrected word 1,2 seconds, and both go without a message`() {
        val open = Open()
        open.say("fact.checking", """{"line":${facts("me-1", 1, "checking")},"fact_id":"me-1/f1","by":"ears"}""")
        open.say("fact.clear", """{"line":${facts("me-1", 2, "clear")},"fact_id":"me-1/f1","changed":true,"by":"listen_again"}""")
        fun kinds() = open.stored("me-1").moments.map { it::class.simpleName }
        assertEquals(listOf("Corrected", "Cleared"), kinds())
        open.pass(1_199)
        assertEquals(listOf("Corrected", "Cleared"), kinds())
        assertEquals("nothing to paint yet", 0, open.ended)
        open.pass(1)
        assertTrue("the screen is told", open.ended > 0)
        assertEquals(listOf("Cleared"), kinds())
        open.pass(300)
        assertEquals(emptyList<String>(), kinds())
    }

    @Test
    fun `nothing is said when the fact was not red here and did not change, and an old moment is never seen`() {
        val open = Open()
        open.say("line.settled", """{"line":${facts("me-1", 1, "held")},"changed":false}""")
        open.say("fact.clear", """{"line":${facts("me-1", 2, "clear")},"fact_id":"me-1/f1","changed":false,"by":"ear2"}""")
        assertEquals(emptyList<Moment>(), open.stored("me-1").moments)
        // It became clear while the screen was away: two seconds of the call later nobody is told.
        open.say("fact.checking", """{"line":${facts("me-1", 3, "checking")},"fact_id":"me-1/f1","by":"ears"}""", at = 1_000)
        open.say("fact.clear", """{"line":${facts("me-1", 4, "clear")},"fact_id":"me-1/f1","changed":true,"by":"ears"}""", at = 1_100)
        open.say("call.state", STATE, at = 3_100)
        assertEquals(emptyList<Moment>(), open.stored("me-1").moments)
    }

    @Test
    fun `better words are soft for a moment, also in the next record while the text stays`() {
        fun softs(open: Open) = open.stored("me-1").moments.filterIsInstance<Moment.Soft>().flatMap { it.at }
        val open = Open()
        open.say("line.final", record("me-1", 100, 1, "we meet at the bank on Monday"))
        open.say("line.settled", """{"line":${line("me-1", 100, 2, "we meet at the bakery on Monday")},"changed":true}""")
        open.say("line.translation", record("me-1", 100, 3, "we meet at the bakery on Monday"))
        assertEquals(listOf(15..20), softs(open))
        open.pass(150)
        assertEquals(emptyList<IntRange>(), softs(open))
        open.say("line.settled", """{"line":${line("me-1", 100, 4, "we meet at the bank on Monday")},"changed":true}""")
        open.say("line.translation", record("me-1", 100, 5, "we meet on Monday"))
        assertEquals("a place belongs to one exact text", emptyList<IntRange>(), softs(open))
    }

    @Test
    fun `the fact a card is about wears its colour until the card goes, and the proof of the deal is green`() {
        fun card(level: String, line: String, fact: String, id: String = "c1") =
            """{"card":{"id":"$id","check":5,"level":"$level","title_key":"check.promise","why":{"line_id":"$line","fact_id":"$fact"}}}"""
        val open = Open()
        open.say("line.final", """{"line":${facts("me-1", 1, "clear")}}""")
        fun marks(id: String = "me-1") = open.stored(id).marks
        for ((level, mark) in listOf("amber" to CallMark.DIFF, "teal" to CallMark.HINT, "green" to CallMark.AGREED)) {
            open.say("check.card", card(level, "me-1", "me-1/f1"))
            assertEquals(level, mapOf("me-1/f1" to mark), marks())
        }
        open.say("check.card", card("red", "me-1", "me-1/f1"))
        assertEquals("red is the fact's own look", emptyMap<String, CallMark>(), marks())
        val proof = """{"kind":"this_call","line_id":"me-1","fact_id":"me-1/f1","start_ms":0,"end_ms":1,"said_by":"me"}"""
        val topic = """"topic":{"id":"t","names":{"en":"","ar":"","ur":""}}"""
        val deal = """{"id":"ag-1","version":1,$topic,"deal":{"value":{"kind":"percent","value":15},"proof":[$proof]}}"""
        open.say("agreed.changed", """{"state":"draft","items":[$deal]}""")
        assertEquals(mapOf("me-1/f1" to CallMark.AGREED), marks())
        open.say("check.card", card("amber", "me-1", "me-1/f1"))
        assertEquals("the open card comes first", mapOf("me-1/f1" to CallMark.DIFF), marks())
        open.say("check.gone", """{"card_id":"c1","reason":"closed"}""")
        assertEquals(mapOf("me-1/f1" to CallMark.AGREED), marks())
        // A line that comes after its card.
        open.say("check.card", card("amber", "me-3", "me-3/f1", "c2"))
        open.say("line.final", """{"line":${facts("me-3", 1, "clear")}}""")
        assertEquals(mapOf("me-3/f1" to CallMark.DIFF), marks("me-3"))
    }

    @Test
    fun `new words are found word by word, and words side by side are one place`() {
        fun found(before: String, after: String) = newWords(before, after).map { after.substring(it) }
        assertEquals(listOf("x", "y"), found("a b c d e", "a x c d y"))
        assertEquals(listOf("can", "fifty now"), found("we pay fifteen for it", "we can pay fifty now for it"))
        assertEquals(listOf("تسعة"), found("السعر سبعة آلاف ريال", "السعر تسعة آلاف ريال"))
        assertEquals(emptyList<String>(), found("one word less now", "one word now"))
        assertEquals(listOf("all new"), found("", "all new"))
        assertEquals("counted in UTF-16", listOf(5..5), newWords("👍🏽 b", "👍🏽 c"))
    }

    /** The comparison grows with the product of both texts: 30,000 units each would need close to a gigabyte. */
    @Test
    fun `a text longer than the contract allows is not compared`() {
        val long = "word ".repeat(6_000)
        assertEquals(emptyList<IntRange>(), newWords(long, long + "more"))
        assertEquals(emptyList<IntRange>(), newWords("one", long))
        assertEquals(1, newWords("word ".repeat(390), "word ".repeat(390) + "more").size)
    }

    @Test
    fun `a value that was never said, one nobody could read, and one that was read are three things`() {
        fun fact(value: String) = CallJson.decodeFromString<Fact>("""{"id":"me-1/f1","kind":"amount",$value"state":"clear"}""")
        assertTrue(fact(""""value":null,""").neverSaid)
        assertFalse(fact("").neverSaid)
        assertSame(UNREADABLE, fact("").value)
        assertEquals(5, fact(""""value":5,""").value.jsonPrimitive.int)
        assertEquals("a state of a later version is painted as held", FactState.HELD, FactState.of("sure"))
    }

    private companion object {
        val SAMPLES = File("../../docs/madad-samples")
        const val CARD = """{"card":{"id":"card-1","check":5,"level":"teal","title_key":"check.promise"}}"""
        const val STATE = """{"contract":"1.2.0","state":"live","captions":"on","checks":"on","level":"needed",""" +
            """"sides":{"me":{"lang":"ur"},"them":{"lang":"ar"}}}"""
        const val FIRST = ""","call":$STATE,"agreed":{"state":"none","items":[]}"""
        const val WHOLE = """"last":true,"older":0"""

        /** Every message that carries a whole line. */
        val LINE_MESSAGES = listOf(
            "line.words",
            "line.final",
            "line.settled",
            "line.translation",
            "fact.checking",
            "fact.clear",
            "fact.ask",
            "fact.unsure",
            "fact.not_checked"
        )

        fun line(id: String, start: Int, rev: Int = 1, text: String = id): String {
            val (side, n) = id.split("-")
            return """{"id":"$id","side":"$side","n":$n,"rev":$rev,"state":"clear","start_ms":$start,"end_ms":${start + 900},""" +
                """"lang":"en","ears":2,"heard":{"text":"$text"},"shown":{"text":"$text","from":"ear1"},"facts":[]}"""
        }

        /** A line that says 9,000, with that as its one fact. */
        fun facts(id: String, rev: Int, state: String) = line(id, 100, rev, "The rent is 9,000.").replace(
            """"facts":[]""",
            """"facts":[{"id":"$id/f1","kind":"number","value":9000,"state":"$state","in_shown":[12,17]}]"""
        )

        fun record(id: String, start: Int, rev: Int = 1, text: String = id) = """{"line":${line(id, start, rev, text)}}"""

        fun snapshotOf(seq: Int, call: String): String {
            val data: JsonObject = CallJson.parseToJsonElement("""{"part":1,$WHOLE$FIRST,"lines":[]}""").jsonObject
            return buildJsonObject {
                put("v", 1)
                put("seq", seq)
                put("type", "call.snapshot")
                put("call", call)
                put("at_ms", 0)
                put("data", data)
            }.toString()
        }
    }
}
