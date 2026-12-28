package com.echoledger.mobile.madad.relay

import com.echoledger.mobile.madad.keeper.CallTime
import com.echoledger.mobile.madad.keeper.Keeper
import com.echoledger.mobile.madad.keeper.KeptCall
import com.echoledger.mobile.madad.keeper.KeptJob
import com.echoledger.mobile.madad.keeper.KeptMessage
import com.echoledger.mobile.madad.keeper.Leaves
import com.echoledger.mobile.madad.keeper.MadadLibrary
import com.echoledger.mobile.madad.keeper.Recorded
import com.echoledger.mobile.madad.keeper.ToRelay
import java.util.concurrent.ConcurrentHashMap
import java.util.concurrent.CopyOnWriteArrayList
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/** A call's record and the relay, joined by the real rules on both sides of the connection (MA-15d). */
class RelayTalkTest {
    private val relay = PretendRelay()
    private val startedAt = System.nanoTime()
    private val steady = { 5_000_000 + (System.nanoTime() - startedAt) / 1_000_000 }
    private val news = CopyOnWriteArrayList<CallNews>()
    private val shown = CopyOnWriteArrayList<KeptMessage>()
    private val sound = PretendSound()

    /** Each record that began, with its talk; only the first one gets a connection here. */
    private val talks = ConcurrentHashMap<String, RelayTalk>()

    /** What the server says to each question for a ticket. */
    private var tickets: () -> TicketAnswer = { TicketAnswer.Here(CallTicket(relay.url, "t1", 900_000, emptyList())) }

    @Volatile private var connection: CallRelay? = null
    private var kept: KeptCall? = null

    private val toRecord = object : RelayTalk.ToRecord {
        override fun result(call: String, result: String) {
            kept?.result(call, result)
        }

        override fun relayIs(call: String, now: String) {
            kept?.relayIs(call, now)
        }

        override fun whole(call: String) {
            kept?.whole(call)
        }
    }

    @Before
    fun library() = MadadLibrary.need()

    @After
    fun tearDown() {
        connection?.let {
            it.leave()
            waitFor("the end") { news.lastOrNull() is CallNews.Ended }
        }
        kept?.forget()
        kept?.join(5_000)
        talks.values.forEach { it.close() }
        relay.close()
    }

    private fun waitFor(what: String, check: () -> Boolean) {
        val until = System.nanoTime() + 10_000_000_000
        while (!check()) {
            check(System.nanoTime() < until) { "timed out waiting: $what; ${relay.connections.map { it.came }}; ${shown.map { it.type }}" }
            Thread.sleep(5)
        }
    }

    private fun record(): KeptCall {
        val first = Recorded(paused = false, captions = "on", app = "WhatsApp", reads = "ur", speaks = "en", with = null)
        return KeptCall(
            first,
            recordedMs = { steady() - 5_000_000 },
            relay = object : ToRelay {
                override fun give(call: String, at: CallTime, leaves: Leaves) =
                    talks.getOrPut(call) { connect(RelayTalk(call, toRecord, steady)) }.give(at, leaves)

                override fun whole(call: String, parts: List<KeptMessage>) = talks.getValue(call).whole(parts)
            },
            make = { Keeper() },
            steadyMs = steady,
            wall = { "2026-12-25T17:00:00+05:00" }
        ).also {
            kept = it
            it.follow({ message -> shown.add(message) })
        }
    }

    private fun connect(talk: RelayTalk) = talk.also {
        if (connection != null) return@also
        val call = CallRelay(
            tickets = { tickets() },
            talk = talk,
            sound = sound,
            networks = { AutoCloseable {} },
            policy = CallPolicy(backoffMs = listOf(10, 20, 40), ticketRetryMs = 50, notYetMs = 10, pingMs = 150),
            clock = steady,
            awake = steady
        ) { news += it }
        talk.wake = call::wake
        connection = call
        call.start()
    }

    private fun said(line: Long, text: String): String {
        val end = steady() - 5_000_000
        return """{"in":"end","data":{"side":"them","ear_line":$line,"start_ms":${maxOf(0, end - 900)},"end_ms":$end,""" +
            """"text":"$text","lang":"en"}}"""
    }

    private fun Connection.all(type: String): List<JsonObject> =
        texts.map { Json.parseToJsonElement(it).jsonObject }.filter { it["type"]?.jsonPrimitive?.content == type }

    private fun JsonObject.data() = getValue("data").jsonObject
    private fun JsonObject.word(name: String) = get(name)?.jsonPrimitive?.content

    /** What the screens know of the call by now; nothing before its first word came. */
    private fun state(): JsonObject =
        shown.lastOrNull { it.type == "call.state" }?.let { Json.parseToJsonElement(it.json).jsonObject.data() } ?: JsonObject(emptyMap())

    @Test
    fun `the call's words and jobs reach the relay in the name of the record, and what it says reaches the screens`() {
        val call = record()
        waitFor("the first message") { relay.connections.firstOrNull()?.came?.isNotEmpty() == true }
        val there = relay.connections[0]
        val state = there.all("call.state").first()
        assertEquals("call.state", there.came[0])
        assertEquals("the relay is there, so the checks are on", "on", state.data().word("checks"))
        val id = talks.keys.single()
        assertEquals(id, state.word("call"))

        talks.getValue(id).names("""[{"id":"n1","forms":["Sara"]}]""")
        Thread.sleep(1_000)
        call.heard(1, said(1, "I need fifteen percent first."))
        waitFor("the line and its job") { there.all("job").any { it.word("do") == "second_ear" } }
        assertTrue("the names first", there.came.indexOf("names") < there.came.indexOf("line.final"))
        assertTrue("the line before its job", there.came.indexOf("line.final") < there.came.indexOf("job"))
        val job = there.all("job").first { it.word("do") == "second_ear" }
        assertEquals(id, job.word("call"))
        val line = job.data().word("line_id")

        val before = steady()
        there.socket!!.send("""{"type":"not_here","call":"$id","do":"second_ear","line_id":"$line"}""")
        waitFor("the line settles") { shown.any { it.type == "line.settled" && "\"$line\"" in it.json } }
        assertTrue("by the relay's word, not by its time", steady() - before < 1_000)
    }

    @Test
    fun `sound goes once the relay knows the call, and after a break the state goes first again`() {
        val call = record()
        waitFor("the first message") { relay.connections.firstOrNull()?.came?.isNotEmpty() == true }
        for (at in 0L until 500 step 100) for (side in 0..1) sound.put(side, at)
        connection!!.wake()
        waitFor("the sound") { relay.connections[0].sound().size == 10 }
        assertEquals("call.state", relay.connections[0].came[0])

        relay.saysReady = false
        relay.cut()
        waitFor("the screens hear of it") { shown.any { it.type == "call.state" && "\"checks\":\"paused\"" in it.json } }
        waitFor("the second connection") { relay.connections.size == 2 }
        for (at in 500L until 800 step 100) sound.put(1, at)
        connection!!.wake()
        call.heard(1, said(1, "Two hundred boxes on Sunday."))
        Thread.sleep(200)
        assertEquals(emptyList<String>(), relay.connections[1].came.toList())
        relay.connections[1].socket!!.send(PretendRelay.READY)
        waitFor("the sound again") { relay.connections[1].sound().size == 3 }
        val state = relay.connections[1].all("call.state").first()
        assertEquals("call.state", relay.connections[1].came[0])
        assertEquals("on", state.data().word("checks"))
    }

    @Test
    fun `a pause goes after the sound from before it, and then nobody gets any`() {
        val call = record()
        waitFor("the first message") { relay.connections.firstOrNull()?.came?.isNotEmpty() == true }
        for (at in 0L until 1_000 step 100) sound.put(0, at)
        call.now(Recorded(paused = true, captions = "on", app = "WhatsApp", reads = "ur", speaks = "en", with = null))
        waitFor("the pause") { relay.connections[0].all("call.state").any { it.data().word("state") == "paused" } }
        sound.put(0, 1_000)
        connection!!.wake()
        Thread.sleep(200)
        val came = relay.connections[0].came.toList()
        assertEquals("all of it before the pause, nothing after", (0L until 1_000 step 100).map { "me@$it" }, came.filter { '@' in it })
        assertTrue(came.indexOfLast { '@' in it } < came.lastIndexOf("call.state"))
    }

    @Test
    fun `a language that is not open says so until the relay is there again`() {
        val open = tickets
        record()
        waitFor("the relay") { connection != null && relay.connections.isNotEmpty() }
        waitFor("the checks") { state().word("checks") == "on" }
        tickets = { TicketAnswer.NotOpen }
        connection!!.wantsAnother()
        waitFor("why") { state().word("checks_why") == "language" }
        assertEquals("paused", state().word("checks"))
        assertEquals("the captions go on", "on", state().word("captions"))

        tickets = open
        connection!!.wantsAnother()
        waitFor("the relay again") { relay.connections.size == 2 }
        waitFor("the checks again") { state().word("checks") == "on" }
        assertNull(state().word("checks_why"))
    }

    @Test
    fun `checks that are used up say so until a ticket brings more`() {
        record()
        fun says(state: String, code: String) = relay.connections[0].socket!!.send("""{"type":"checks","state":"$state","code":"$code"}""")
        waitFor("the first message") { relay.connections.firstOrNull()?.came?.isNotEmpty() == true }
        says("paused", "too_much_sound")
        waitFor("a pause") { state().word("checks") == "paused" }
        assertNull("for a moment", state().word("checks_why"))
        says("on", "resumed")
        waitFor("the checks again") { state().word("checks") == "on" }
        says("paused", "no_money")
        waitFor("used up") { state().word("checks_why") == "used_up" }
        assertEquals("paused", state().word("checks"))
        assertEquals("the captions go on", "on", state().word("captions"))
        says("on", "resumed")
        waitFor("a ticket brought more") { state().word("checks") == "on" }
        assertNull(state().word("checks_why"))
    }

    @Test
    fun `a web page that follows the call gets all of it, and then every message with its number`() {
        val call = record()
        waitFor("the first message") { relay.connections.firstOrNull()?.came?.isNotEmpty() == true }
        val there = relay.connections[0]
        val id = talks.keys.single()
        call.heard(1, said(1, "I need fifteen percent first."))
        waitFor("the line") { there.all("line.final").isNotEmpty() }
        assertEquals("nobody asked", 0, there.all("call.snapshot").size)

        there.socket!!.send("""{"type":"viewers","call":"$id","count":1,"whole":true}""")
        waitFor("the whole call") { there.all("call.snapshot").any { it.data().getValue("last").jsonPrimitive.content == "true" } }
        val whole = there.all("call.snapshot")
        assertTrue("with what was said", whole.any { "I need fifteen percent first." in it.toString() })
        assertTrue(whole.all { it.word("call") == id })

        val upTo = whole.last().word("seq")!!.toLong()
        call.heard(2, said(2, "Two hundred boxes on Sunday."))
        waitFor("the next line") { there.all("line.final").size == 2 }
        assertTrue("the numbers go on after it", there.all("line.final").last().word("seq")!!.toLong() > upTo)
    }

    @Test
    fun `whether anybody can write a sentence comes with ready, and used up stays so through a new connection`() {
        relay.saysReady = false
        val call = record()
        waitFor("the connection") { relay.connections.size == 1 }
        relay.connections[0].socket!!.send("""{"type":"ready","resumed":false,"rights":["ear2"],"sound":true,"sentences":"off"}""")
        waitFor("nobody can write one") { state().word("sentences") == "off" }
        assertNull("not used up", state().word("sentences_why"))
        relay.connections[0].socket!!.send("""{"type":"sentences","state":"on"}""")
        waitFor("somebody can") { state().word("sentences") == "on" }

        relay.connections[0].socket!!.send("""{"type":"checks","state":"on","code":"no_more_answers"}""")
        waitFor("used up") { state().word("sentences_why") == "used_up" }
        assertEquals("off", state().word("sentences"))
        assertEquals("the checks go on", "on", state().word("checks"))

        relay.cut()
        waitFor("the second connection") { relay.connections.size == 2 }
        relay.connections[1].socket!!.send("""{"type":"ready","resumed":true,"rights":["ear2"],"sound":true,"sentences":"on"}""")
        waitFor("the checks again") { state().word("checks") == "on" && relay.connections[1].came.isNotEmpty() }
        call.heard(1, said(1, "I need fifteen percent first."))
        waitFor("a line") { shown.any { it.type == "line.final" } }
        assertEquals("used_up", state().word("sentences_why"))
    }

    @Test
    fun `a talk that is closed is a relay that is away`() {
        val talk = RelayTalk("c_1", toRecord, steady)
        assertEquals(Sound.Waits, talk.sound())
        talk.close()
        assertEquals(Sound.Unwanted, talk.sound())
        assertEquals(Next.Nothing, talk.next())
        assertNull(talk.take())
        assertFalse(talk.give(CallTime(steady(), 0), KeptMessage(1, "line.final", "{}")))
        assertFalse(talk.give(CallTime(steady(), 0), KeptJob("{}")))
        talk.heard("{}")
        talk.lost()
        talk.names("[]")
        talk.whole(emptyList())
        talk.close()
    }
}
