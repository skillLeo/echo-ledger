package com.echoledger.mobile.madad.keeper

import java.io.File
import java.util.concurrent.CopyOnWriteArrayList
import java.util.concurrent.CountDownLatch
import java.util.concurrent.atomic.AtomicInteger
import java.util.concurrent.atomic.AtomicLong
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/** The thread that owns a call: its order, its end, a fault in the rules, and that nobody who gives it something waits. */
class KeptCallTest {
    private val clock = AtomicLong(5_000_000)
    private val recorded = AtomicLong(0)
    private val toRelay = CopyOnWriteArrayList<Pair<String, Leaves>>()

    @Volatile
    private var relayThere = true
    private val done = AtomicInteger()
    private val calls = mutableListOf<KeptCall>()

    @After
    fun close() = calls.forEach {
        it.forget()
        it.join(5_000)
    }

    /** Rules that say back what they get, and break on the word "break". */
    private inner class Rules : CallRecord {
        val got = CopyOnWriteArrayList<String>()
        val times = CopyOnWriteArrayList<CallTime>()

        @Volatile
        var dueMs: Long? = null
        val hold = AtomicInteger()
        val go = CountDownLatch(1)

        @Volatile
        var closed = false

        /** The whole record can't be had any more. */
        @Volatile
        var unreadable = false
        private var call: String? = null
        private val sent = mutableListOf<KeptMessage>()

        private fun say(type: String, data: String): KeeperAnswer {
            val seq = sent.size + 1L
            val message = KeptMessage(seq, type, """{"v":1,"seq":$seq,"type":"$type","call":"$call","data":$data}""")
            sent += message
            return KeeperAnswer.Given(listOf(message, KeptJob("""{"do":"job","data":$seq}""")), dueMs)
        }

        override fun open(call: String, at: CallTime, state: String): KeeperAnswer {
            got += "open"
            if (BROKEN_FROM_THE_START in state) return KeeperAnswer.Broke("a/state.rs:1")
            this.call = call
            sent.clear()
            return say("call.state", state)
        }

        override fun app(at: CallTime, input: String): KeeperAnswer {
            if (hold.get() > 0) go.await()
            got += input
            times += at
            if ("break" in input) {
                call = null
                return KeeperAnswer.Broke("a/line.rs:7")
            }
            if (call == null) return KeeperAnswer.Broke("no call is open")
            if (input.startsWith("""{"in":"call"""")) return say("call.state", Json.parseToJsonElement(input).jsonObject["data"].toString())
            return say("line.words", JsonPrimitive(input).toString())
        }

        override fun relay(at: CallTime, result: String): KeeperAnswer = app(at, result)

        override fun tick(at: CallTime): KeeperAnswer {
            dueMs = null
            times += at
            return say("line.settled", "{}")
        }

        override fun catchUp(from: Long?, lines: Int?) =
            if (unreadable) KeeperAnswer.Broke("a/late.rs:3") else KeeperAnswer.Given(sent.filter { it.seq >= (from ?: 1) }, dueMs)

        override fun counts() = "counts"

        override fun close() {
            closed = true
        }
    }

    private class Screen : Follower {
        val got = CopyOnWriteArrayList<KeptMessage>()

        override fun give(message: KeptMessage) = got.add(message)

        fun last(name: String): String? = states().mapNotNull { it[name] }.lastOrNull()?.jsonPrimitive?.content

        fun states(): List<JsonObject> =
            got.filter { it.type == "call.state" }.map { Json.parseToJsonElement(it.json).jsonObject.getValue("data").jsonObject }
    }

    /** What the end of a call is, in its order. */
    private class Ends : Watcher {
        val got = CopyOnWriteArrayList<String>()

        override fun noWords() {
            got += "no words"
        }

        override fun lines(contract: String, snapshot: List<String>) {
            got += "${snapshot.size} messages by $contract"
        }

        override fun over() {
            got += "over"
        }
    }

    private fun start(
        rules: CallRecord?,
        first: Recorded = now(),
        watcher: Watcher? = null,
        relay: ToRelay = ToRelay { call, _, leaves -> relayThere && toRelay.add(call to leaves) }
    ): KeptCall = KeptCall(
        first,
        recorded::get,
        relay,
        { rules },
        { done.incrementAndGet() },
        clock::get,
        { "2026-12-25T15:00:00+05:00" },
        watcher
    ).also { calls += it }

    private fun now(paused: Boolean = false, with: String? = null, app: String? = "WhatsApp") =
        Recorded(paused, "on", app, "ur", "en", with)

    private fun until(what: String, condition: () -> Boolean) {
        val end = System.nanoTime() + 10_000_000_000
        while (!condition()) {
            assertTrue("waited for $what", System.nanoTime() < end)
            Thread.sleep(5)
        }
    }

    private fun words(n: Int, text: String = "word") = """{"in":"words","data":{"ear_line":$n,"text":"$text"}}"""

    private fun callOf(message: KeptMessage) = Json.parseToJsonElement(message.json).jsonObject.getValue("call").jsonPrimitive.content

    @Test
    fun `every screen gets the same in the same order, and one that comes late first what it missed`() {
        val call = start(Rules())
        val first = Screen()
        call.follow(first)
        for (n in 1..50) call.heard(n.toLong(), words(n))
        until("fifty lines") { first.got.size == 51 }
        val late = Screen()
        call.follow(late, from = 41)
        for (n in 51..60) call.heard(n.toLong(), words(n))
        until("the last ones") { late.got.size == 21 && first.got.size == 61 }
        assertEquals((1L..61L).toList(), first.got.map { it.seq })
        assertEquals((41L..61L).toList(), late.got.map { it.seq })
        until("messages and jobs, in their order") { toRelay.size == 122 }
        assertTrue(toRelay[0].second is KeptMessage && toRelay[1].second is KeptJob)

        call.leave(first)
        call.heard(61, words(61))
        until("one more") { late.got.size == 22 }
        assertEquals(61, first.got.size)
    }

    @Test
    fun `a call says which contract its messages follow`() {
        val title = File("../../docs/MADAD_CONTRACT.md").useLines { it.first() }
        val screen = Screen()
        start(Rules()).follow(screen)
        until("the first message") { screen.got.isNotEmpty() }
        assertEquals(title.substringAfterLast(" version "), screen.last("contract"))
    }

    @Test
    fun `the relay gets the whole call when it asks, and only for the call that is open`() {
        val wholes = CopyOnWriteArrayList<Pair<String, List<KeptMessage>>>()
        val call = start(
            Rules(),
            relay = object : ToRelay {
                override fun give(call: String, at: CallTime, leaves: Leaves) = toRelay.add(call to leaves)

                override fun whole(call: String, parts: List<KeptMessage>) {
                    wholes += call to parts
                    error("the connection just went")
                }
            }
        )
        for (n in 1..5) call.heard(n.toLong(), words(n))
        until("the lines") { toRelay.size == 12 }
        val id = toRelay[0].first
        call.whole("c_other")
        call.whole(id)
        until("the whole call") { wholes.size == 1 }
        assertEquals(id, wholes.single().first)
        assertEquals((1L..6L).toList(), wholes.single().second.map { it.seq })
        call.heard(6, words(6))
        until("the record goes on after a fault there") { toRelay.size == 14 }
        assertEquals(1, wholes.size)
    }

    @Test
    fun `a screen that fails is gone, and the others go on`() {
        val call = start(Rules())
        val screen = Screen()
        val failed = AtomicInteger()
        call.follow({ if (failed.incrementAndGet() > 1) error("a word of the call") else true })
        call.follow(screen)
        for (n in 1..5) call.heard(n.toLong(), words(n))
        until("all of it") { screen.got.size == 6 }
        assertEquals(2, failed.get())
    }

    @Test
    fun `whoever gives words never waits, and only words are dropped`() {
        val rules = Rules()
        val call = start(rules)
        rules.hold.set(1)
        val took = LongArray(10_000) { n ->
            val start = System.nanoTime()
            call.heard(n + 1L, words(n + 1))
            System.nanoTime() - start
        }
        call.app("""{"in":"command","data":{}}""")
        took.sort()
        assertTrue("99 of 100 in ${took[9_900]} ns", took[9_900] < 1_000_000)
        rules.hold.set(0)
        rules.go.countDown()
        until("the command after them") { rules.got.any { "command" in it } }
        assertTrue("${rules.got.size} went in", rules.got.size in KeptCall.MOST_WORDS..KeptCall.MOST_WORDS + 5)
    }

    @Test
    fun `a fault begins a new record, without the lines that had begun`() {
        val rules = Rules()
        val call = start(rules)
        val screen = Screen()
        call.follow(screen)
        call.now(now(with = "Sara"))
        call.heard(1, words(1))
        call.heard(3, words(3, "break"))
        call.heard(2, words(2, "of the line that broke it, perhaps"))
        call.heard(3, words(3, "again"))
        call.heard(4, words(4, "after it"))
        until("the line after it") { screen.got.lastOrNull()?.json?.contains("after it") == true }
        val (old, new) = screen.got.map(::callOf).distinct()
        assertNotEquals(old, new)
        assertEquals(listOf(1L, 2L, 3L, 1L, 2L), screen.got.map { it.seq })
        val them = screen.states().last().getValue("sides").jsonObject.getValue("them").jsonObject
        assertEquals("what the app knew stays", "Sara", them.getValue("name").jsonPrimitive.content)
        assertTrue(rules.got.none { "perhaps" in it || "again" in it })

        call.result(old, words(9, "for the old one"))
        call.result(new, words(9, "for the new one"))
        until("the result") { screen.got.last().json.contains("for the new one") }
        assertTrue(rules.got.none { "for the old one" in it })
    }

    @Test
    fun `after three new beginnings the call takes no more words and says so`() {
        val rules = Rules()
        val call = start(rules)
        val screen = Screen()
        call.follow(screen)
        for (n in 1..4) {
            assertEquals(null, screen.states().lastOrNull()?.get("captions")?.jsonPrimitive?.content?.takeIf { it == "off" })
            call.heard(n.toLong(), words(n, "break"))
            until("beginning $n") { screen.states().size == n + 1 }
        }
        assertEquals("off", screen.last("captions"))
        call.heard(9, words(9))
        call.now(now(paused = true))
        until("the pause") { screen.last("state") == "paused" }
        assertTrue(rules.got.none { """"ear_line":9""" in it })
    }

    @Test
    fun `rules that can't even begin leave a call without checks`() {
        val rules = Rules()
        val call = start(rules, now(app = BROKEN_FROM_THE_START))
        val screen = Screen()
        call.follow(screen)
        until("how the call stands") { screen.last("checks") == "paused" }
        assertEquals(5, rules.got.size)
        assertTrue(rules.closed)
        assertEquals(1, done.get())
        call.ended(1_000)
        until("the last step") { screen.last("state") == "after" }
    }

    @Test
    fun `the recording ends, the last words still come, then the call says so`() {
        val rules = Rules()
        val call = start(rules)
        val screen = Screen()
        call.follow(screen)
        recorded.set(61_000)
        call.heard(1, words(1))
        until("a line") { screen.got.size == 2 }
        assertEquals(CallTime(5_000_000, 61_000), rules.times.last())
        call.ended(61_500)
        call.heard(2, words(2, "the last words"))
        until("the last words") { screen.got.last().json.contains("the last words") }
        recorded.set(99_000)
        assertEquals("after", screen.last("state"))
        assertEquals("off", screen.last("captions"))
        assertEquals("the place stands still", 61_500, rules.times.last().recMs)
        clock.addAndGet(9_000)
        call.heard(3, words(3, "one more"))
        until("one more") { screen.got.last().json.contains("one more") }
        assertEquals("after", screen.last("state"))
        assertEquals(0, done.get())
        clock.addAndGet(1_000)
        until("the end") { screen.last("state") == "ended" }
        assertEquals("off", screen.last("checks"))
        until("the rules to be done") { done.get() == 1 }

        // Ten minutes later nobody looks any more.
        val late = Screen()
        call.follow(late, from = 1)
        until("a late screen") { late.got.size == screen.got.size }
        call.leave(late)
        call.leave(screen)
        clock.addAndGet(KeptCall.KEPT_MS)
        call.leave(late)
        call.join(5_000)
        assertTrue(rules.closed)
        assertEquals("said once", 1, done.get())
    }

    /** A call with [word] in it, from its beginning to its end. */
    private fun ends(rules: Rules?, word: String = "word", last: (KeptCall) -> Unit = {}): List<String> {
        val ends = Ends()
        val call = start(rules, watcher = ends)
        val screen = Screen()
        call.follow(screen)
        call.heard(1, words(1, word))
        call.ended(5_000)
        until("the recording's end") { screen.last("state") == "after" }
        last(call)
        clock.addAndGet(KeptCall.LAST_RESULTS_MS)
        until("the end") { "over" in ends.got }
        return ends.got.toList()
    }

    @Test
    fun `its whole record comes once, just before the end`() {
        // How it stands, a line, the recording's end and its own.
        assertEquals(listOf("4 messages by 1.3.0", "over"), ends(Rules()))
    }

    @Test
    fun `half a call, a deleted one and one without rules give no record`() {
        assertEquals("the rules broke in it", listOf("over"), ends(Rules(), "break"))
        assertEquals("deleted", listOf("over"), ends(Rules()) { it.forget() })
        assertEquals("no library", listOf("no words", "over"), ends(null))
        val rules = Rules()
        assertEquals("they break at the very end", listOf("over"), ends(rules) { rules.unreadable = true })
        assertTrue(rules.closed)
    }

    @Test
    fun `the end comes in time while words keep coming`() {
        lateinit var call: KeptCall
        var n = 0
        // Each answer brings the next words before the queue is empty.
        val rules = Rules()
        val busy = object : CallRecord by rules {
            override fun app(at: CallTime, input: String): KeeperAnswer {
                if (n in 1..2_000_000) call.heard(1, words(n++))
                return rules.app(at, input)
            }
        }
        call = start(busy)
        val screen = Screen()
        call.follow(screen)
        call.ended(5_000)
        until("the recording's end") { screen.last("state") == "after" }
        n = 1
        call.heard(1, words(0))
        until("words that keep coming") { n > 20 }
        clock.addAndGet(KeptCall.LAST_RESULTS_MS)
        until("the end") { screen.last("state") == "ended" }
    }

    @Test
    fun `the end comes in time while words keep coming`() {
        lateinit var call: KeptCall
        var n = 0
        // Each answer brings the next words before the queue is empty.
        val rules = Rules()
        val busy = object : CallRecord by rules {
            override fun app(at: CallTime, input: String): KeeperAnswer {
                if (n in 1..2_000_000) call.heard(1, words(n++))
                return rules.app(at, input)
            }
        }
        call = start(busy)
        val screen = Screen()
        call.follow(screen)
        call.ended(5_000)
        until("the recording's end") { screen.last("state") == "after" }
        n = 1
        call.heard(1, words(0))
        until("words that keep coming") { n > 20 }
        clock.addAndGet(KeptCall.LAST_RESULTS_MS)
        until("the end") { screen.last("state") == "ended" }
    }

    @Test
    fun `without a relay the end comes after two seconds`() {
        val rules = Rules()
        val call = start(rules)
        val screen = Screen()
        call.follow(screen)
        until("the beginning") { screen.got.isNotEmpty() }
        relayThere = false
        call.heard(1, words(1))
        until("the relay to be missed") { rules.got.any { "away" in it } }
        call.heard(2, words(2))
        until("two lines") { screen.got.count { "ear_line" in it.json } == 2 }
        assertEquals("told once", 1, rules.got.count { "away" in it })
        call.ended(5_000)
        until("the recording's end") { screen.last("state") == "after" }
        clock.addAndGet(2_000)
        until("the end") { screen.last("state") == "ended" }
    }

    @Test
    fun `a deleted recording says nothing more, to nobody`() {
        val rules = Rules()
        val call = start(rules)
        val screen = Screen()
        call.follow(screen)
        until("the beginning") { screen.got.size == 1 && toRelay.size == 2 }
        rules.hold.set(1)
        for (n in 1..20) call.heard(n.toLong(), words(n))
        call.forget()
        rules.go.countDown()
        call.join(5_000)
        assertTrue(rules.closed)
        assertEquals(1, screen.got.size)
        assertEquals(2, toRelay.size)
        assertEquals(1, done.get())
    }

    @Test
    fun `without the library the call says that its checks are paused, and how it stands`() {
        val call = start(null, now(with = "Sara"))
        val screen = Screen()
        call.follow(screen)
        until("the beginning") { screen.got.size == 1 }
        assertEquals("paused", screen.last("checks"))
        assertEquals("captions go on", "on", screen.last("captions"))
        call.heard(1, words(1))
        call.now(now(paused = true))
        until("a pause") { screen.last("state") == "paused" }
        assertEquals("paused", screen.last("checks"))
        call.now(now())
        call.ended(9_000)
        until("the recording's end") { screen.last("state") == "after" }
        clock.addAndGet(2_000)
        until("the end") { screen.last("state") == "ended" }
        assertEquals("off", screen.last("checks"))
        assertEquals((1L..5L).toList(), screen.got.map { it.seq })
        assertEquals(1, screen.got.map(::callOf).distinct().size)
        assertTrue("no name is left where one was taken away", screen.states().none { state -> state.values.any { it == JsonNull } })
        val late = Screen()
        call.follow(late)
        until("a late screen") { late.got.map { it.seq } == listOf(5L) }
        assertEquals("the relay hears of no such call", 0, toRelay.size)
        assertEquals("no library was used", 0, done.get())
    }

    /** The phone slept for a minute: the first look at the clock does everything that was due. */
    @Test
    fun `a clock that jumped is seen within a second`() {
        MadadLibrary.need()
        val call = start(Keeper())
        val screen = Screen()
        call.follow(screen)
        recorded.set(2_100)
        call.heard(1, KeeperLibraryTest.end(1, "I can pay fifteen percent first."))
        until("the line") { screen.got.any { it.type == "line.final" } }
        assertTrue(screen.got.none { it.type == "line.settled" })
        clock.addAndGet(60_000)
        until("everything that was due") { screen.got.any { it.type == "line.settled" } }
        assertEquals(screen.got.indices.map { it + 1L }, screen.got.map { it.seq })
    }

    private companion object {
        const val BROKEN_FROM_THE_START = "an app whose name breaks everything"
    }
}
