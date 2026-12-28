package com.echoledger.mobile.madad.relay

import com.echoledger.mobile.net.ApiException
import com.echoledger.mobile.net.NotPairedException
import java.util.concurrent.CopyOnWriteArrayList
import java.util.concurrent.atomic.AtomicInteger
import kotlinx.coroutines.CompletableDeferred
import mockwebserver3.MockWebServer
import okhttp3.OkHttpClient
import okhttp3.tls.HandshakeCertificates
import okhttp3.tls.HeldCertificate
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/** The connection of one call against a pretend relay, over a cable that can be cut or frozen. */
class CallRelayTest {
    private val relay = PretendRelay()
    private val talk = PretendTalk()
    private var sound = PretendSound()
    private val news = CopyOnWriteArrayList<CallNews>()
    private val asked = AtomicInteger()
    private var newNetwork: () -> Unit = {}
    private val watches = AtomicInteger()
    private val started = mutableListOf<CallRelay>()

    /** Everything ten to a hundred times as fast as in the app. */
    private val quick = CallPolicy(backoffMs = listOf(10, 20, 40), ticketRetryMs = 50, notYetMs = 10, pingMs = 150, heldMs = 0)

    /** Time the phone slept, on top of the real one. */
    @Volatile private var slept = 0L

    /** What no thread caught. On a phone one of these closes the app, and the recording with it. */
    private val uncaught = CopyOnWriteArrayList<Throwable>()
    private val before = Thread.getDefaultUncaughtExceptionHandler()

    @Before
    fun setUp() {
        Thread.setDefaultUncaughtExceptionHandler { _, e -> uncaught += e }
    }

    @After
    fun tearDown() {
        started.forEach { it.leave() }
        relay.close()
        Thread.setDefaultUncaughtExceptionHandler(before)
        assertEquals("a fault that would close the app", emptyList<Throwable>(), uncaught.toList())
    }

    private fun ticket(n: Int, lastsMs: Long = 900_000) = TicketAnswer.Here(CallTicket(relay.url, "t$n", lastsMs, emptyList()))

    private fun call(
        policy: CallPolicy = quick,
        http: OkHttpClient? = null,
        tickets: suspend (Int) -> TicketAnswer = { ticket(it) }
    ): CallRelay {
        val call = CallRelay(
            tickets = { tickets(asked.incrementAndGet()) },
            talk = talk,
            sound = sound,
            networks = { onNew ->
                newNetwork = onNew
                watches.incrementAndGet()
                AutoCloseable { watches.decrementAndGet() }
            },
            policy = policy,
            clock = { System.nanoTime() / 1_000_000 + slept },
            awake = { System.nanoTime() / 1_000_000 },
            http = http
        ) { news += it }
        started += call
        call.start()
        return call
    }

    private fun waitFor(what: String, seconds: Int = 10, check: () -> Boolean) {
        val until = System.nanoTime() + seconds * 1_000_000_000L
        while (!check()) {
            check(System.nanoTime() < until) { "timed out waiting: $what; ${relay.connections.map { it.came }}; $news" }
            Thread.sleep(5)
        }
    }

    private fun connected(n: Int): Connection {
        waitFor("connection $n") { relay.connections.size >= n && relay.connections[n - 1].came.isNotEmpty() }
        return relay.connections[n - 1]
    }

    /** Both sides from [from] to [to], as they come from the recording. */
    private fun CallRelay.speak(from: Long, to: Long) {
        for (at in from until to step 100) {
            sound.put(0, at)
            sound.put(1, at)
            wake()
        }
    }

    private fun both(from: Long, to: Long) = (from until to step 100).flatMap { listOf("me@$it", "them@$it") }

    private fun ended() = news.lastOrNull() as? CallNews.Ended

    private fun end(): CallEnd {
        waitFor("the end") { ended() != null }
        return ended()!!.why
    }

    @Test
    fun `nothing leaves before ready, and how the call stands goes first on every connection`() {
        relay.saysReady = false
        val call = call()
        call.speak(0, 1_000)
        waitFor("the connection") { relay.connections.size == 1 }
        Thread.sleep(200)
        assertEquals(emptyList<String>(), relay.connections[0].came.toList())
        assertEquals("Bearer t1", relay.connections[0].ticket)
        assertEquals("the ticket is not in the address", false, "t1" in relay.connections[0].path)

        relay.saysReady = true
        relay.connections[0].socket!!.send(PretendRelay.READY)
        waitFor("all of it") { relay.connections[0].came.size == 21 }
        assertEquals(listOf("call.state") + both(0, 1_000), relay.connections[0].came.toList())

        // Spoken while the second connection is not ready yet. (What went into the broken one in the moment before
        // the phone knew of the break is lost with it; the packets' own times say so to the ear.)
        relay.saysReady = false
        relay.cut()
        waitFor("the second connection") { relay.connections.size == 2 }
        call.speak(1_000, 1_300)
        Thread.sleep(200)
        assertEquals(emptyList<String>(), relay.connections[1].came.toList())
        relay.connections[1].socket!!.send(PretendRelay.READY)
        waitFor("the rest") { relay.connections[1].came.size == 7 }
        assertEquals(listOf("call.state") + both(1_000, 1_300), relay.connections[1].came.toList())
        assertEquals("one ticket is enough", 1, asked.get())
        assertEquals("a short break tells nobody", emptyList<CallNews>(), news.toList())
    }

    @Test
    fun `a text that waits goes only after ready, behind how the call stands`() {
        relay.saysReady = false
        talk.waiting += """{"type":"memory"}"""
        call()
        waitFor("the connection") { relay.connections.size == 1 }
        Thread.sleep(200)
        assertEquals(emptyList<String>(), relay.connections[0].came.toList())
        relay.connections[0].socket!!.send(PretendRelay.READY)
        waitFor("both") { relay.connections[0].came.size == 2 }
        assertEquals(listOf("call.state", "memory"), relay.connections[0].came.toList())
    }

    @Test
    fun `text and sound take turns, each in its order`() {
        relay.saysReady = false
        val call = call()
        waitFor("the connection") { relay.connections.size == 1 }
        call.speak(0, 1_000)
        repeat(10) { talk.waiting.addLast("""{"type":"text$it"}""") }
        relay.connections[0].socket!!.send(PretendRelay.READY)
        waitFor("all of it") { relay.connections[0].came.size == 31 }

        val came = relay.connections[0].came.toList()
        assertEquals("call.state", came[0])
        assertEquals(both(0, 1_000), came.filter { '@' in it })
        assertEquals((0..9).map { "text$it" }, came.filter { it.startsWith("text") })
        // From the second one on: sound, text, sound, text … until the texts are out.
        assertEquals((0..9).map { 2 * it + 2 }, came.indices.filter { came[it].startsWith("text") })
    }

    @Test
    fun `the whole call for a web page goes behind all sound and every other text`() {
        relay.saysReady = false
        val call = call()
        waitFor("the connection") { relay.connections.size == 1 }
        call.speak(0, 1_000)
        repeat(3) { talk.parts.addLast("""{"type":"part$it"}""") }
        repeat(3) { talk.waiting.addLast("""{"type":"text$it"}""") }
        relay.connections[0].socket!!.send(PretendRelay.READY)
        waitFor("all of it") { relay.connections[0].came.size == 27 }

        val came = relay.connections[0].came.toList()
        assertEquals(both(0, 1_000), came.filter { '@' in it })
        assertEquals(listOf("part0", "part1", "part2"), came.takeLast(3))
    }

    /** 60 parts of 64 KB on a line that takes nothing: were they all in its queue, the next sentence would wait behind them. */
    @Test
    fun `one part of the whole call is on its way at a time, and none after the end`() {
        val call = call(quick.copy(pingMs = 600_000))
        connected(1)
        relay.freeze()
        val part = """{"type":"part","is":"${"x".repeat(60_000)}"}"""
        repeat(60) { talk.parts.addLast(part) }
        call.wake()
        // The system takes some of them (its buffers here and on the other side), then the line is full.
        var left = 0
        waitFor("a full line") {
            val before = left
            left = talk.parts.size
            Thread.sleep(300)
            left < 60 && left == before
        }
        assertTrue("$left still wait here", left > 30)
        call.stop()
        assertEquals(CallEnd.Stopped, end())
        assertEquals("the call is over, and its pages with it", left, talk.parts.size)
    }

    @Test
    fun `the sound from before a pause goes before the word of it`() {
        val call = call()
        connected(1)
        talk.then = Sound.Waits
        call.speak(0, 500)
        talk.waiting.addLast("""{"type":"paused"}""")
        talk.then = Sound.Goes
        call.wake()
        waitFor("the pause") { "paused" in relay.connections[0].came }
        assertEquals(both(0, 500) + "paused", relay.connections[0].came.drop(1))
    }

    @Test
    fun `after a long break the last 5 seconds go, and the person hears of it once each way`() {
        val call = call()
        connected(1)
        call.speak(0, 1_000)
        waitFor("the first second") { relay.connections[0].sound().size == 20 }
        relay.away(true)
        waitFor("the loss") { talk.losses == 1 }
        call.speak(1_000, 61_000)
        waitFor("the word of it") { news.isNotEmpty() }
        assertEquals(listOf(CallNews.Paused), news.toList())
        relay.away(false)

        waitFor("the last 5 seconds") { relay.connections.size == 2 && relay.connections[1].sound().size == 100 }
        assertEquals(both(56_000, 61_000), relay.connections[1].sound())
        waitFor("back") { news.size == 2 }
        call.speak(61_000, 62_000)
        waitFor("the next second") { relay.connections[1].sound().size == 120 }
        assertEquals(listOf(CallNews.Paused, CallNews.Back), news.toList())
    }

    @Test
    fun `a break of 3 seconds loses nothing and tells nobody`() {
        val call = call()
        connected(1)
        relay.away(true)
        waitFor("the loss") { talk.losses == 1 }
        call.speak(0, 3_000)
        relay.away(false)
        waitFor("all of it") { relay.connections.size == 2 && relay.connections[1].sound().size == 60 }
        assertEquals(both(0, 3_000), relay.connections[1].sound())
        assertEquals(emptyList<CallNews>(), news.toList())
    }

    @Test
    fun `a line that dies without a word is noticed`() {
        val call = call()
        connected(1)
        relay.freeze()
        waitFor("a new connection") { relay.connections.size == 2 }
        call.speak(0, 500)
        waitFor("the sound") { relay.connections[1].sound().size == 10 }
        assertEquals(1, talk.losses)
    }

    /** The ping waits behind the sound that nobody takes: without a limit for a message OkHttp notices it after 10 seconds. */
    @Test
    fun `a line that dies while sound goes is noticed as soon`() {
        sound = PretendSound(messageBytes = 3_000)
        val call = call(quick.copy(pingMs = 400, heldMs = 60_000))
        connected(1)
        relay.freeze()
        var at = 0L
        waitFor("a new connection", seconds = 4) {
            call.speak(at, at + 500)
            at += 500
            relay.connections.size == 2
        }
        // Had the dead line taken all of it, no message would have stood in the way of the ping.
        assertTrue("the sound stood here", sound.thrownMs() > 0)
    }

    @Test
    fun `a relay that says ready and closes at once is asked less and less often`() {
        call(quick.copy(backoffMs = listOf(10, 100, 700, 5_000), heldMs = 60_000))
        repeat(3) { connected(it + 1).socket!!.close(1011, null) }
        val third = System.nanoTime()
        connected(4)
        assertTrue("the third pause", System.nanoTime() - third > 500_000_000L)
        assertNull(ended())
    }

    /** A new ticket is no reason to come back without a pause, unless the connection before it was a good one. */
    @Test
    fun `a relay that says ready and then refuses the ticket costs few tickets`() {
        call(quick.copy(backoffMs = listOf(100, 5_000), heldMs = 60_000))
        repeat(3) { connected(it + 1).socket!!.close(4401, null) }
        waitFor("the ticket after the third no") { asked.get() == 4 }
        Thread.sleep(700)
        assertEquals("connections", 3, relay.connections.size)
        assertEquals("tickets", 4, asked.get())
        assertNull(ended())
    }

    @Test
    fun `a relay that opens and never says ready is given up and tried again`() {
        relay.saysReady = false
        call(quick.copy(readyMs = 100))
        waitFor("three tries") { relay.connections.size >= 3 }
        assertEquals(0, talk.readies)
        assertEquals("nobody asks for another ticket because of it", 1, asked.get())
    }

    /** OkHttp takes 16 MB without a word: the 5 seconds would be minutes, and old sound would arrive late. */
    @Test
    fun `a relay that reads nothing makes the sound wait here, and the oldest goes`() {
        sound = PretendSound(messageBytes = 3_000)
        val call = call(quick.copy(pingMs = 600_000))
        connected(1)
        relay.freeze()
        var at = 0L
        waitFor("sound to be thrown away") {
            call.speak(at, at + 500)
            at += 500
            news.isNotEmpty() || at > 200_000
        }
        assertEquals(listOf(CallNews.Paused), news.toList())
        assertEquals(1, relay.connections.size)
    }

    @Test
    fun `4401 gets a new ticket, and one that is refused again and again waits between its tries`() {
        call()
        connected(1).socket!!.close(4401, null)
        assertEquals("Bearer t2", connected(2).ticket)
        assertEquals(2, asked.get())

        repeat(3) { relay.refusals += 401 }
        relay.connections[1].socket!!.close(4401, null)
        assertEquals("Bearer t6", connected(3).ticket)
        assertEquals(6, asked.get())
        assertNull(ended())
    }

    @Test
    fun `what the relay says before it lets anybody in - later is not the end, and 403 is`() {
        relay.refusals += listOf(429, 503, 404, 500)
        call()
        assertEquals("Bearer t1", connected(1).ticket)
        assertEquals("the same ticket", 1, asked.get())

        relay.refusals += 403
        relay.cut()
        assertEquals(CallEnd.Refused, end())
        assertEquals(1, asked.get())
    }

    @Test
    fun `4409 and 4410 are the end, without another ticket`() {
        for ((code, why) in listOf(4409 to CallEnd.Replaced, 4410 to CallEnd.Over, 4403 to CallEnd.Refused, 1000 to CallEnd.Over)) {
            news.clear()
            val (before, tickets) = relay.connections.size to asked.get()
            call()
            connected(before + 1).socket!!.close(code, null)
            assertEquals("$code", why, end())
            assertEquals("$code", listOf(CallNews.Paused, CallNews.Ended(why)), news.toList())
            Thread.sleep(60)
            assertEquals("$code", before + 1, relay.connections.size)
            assertEquals("$code", tickets + 1, asked.get())
        }
        assertEquals("nobody watches the network any more", 0, watches.get())
    }

    @Test
    fun `the next ticket comes before the old one ends, over the open connection`() {
        val answers = mapOf(1 to ticket(1, 120_100), 2 to TicketAnswer.Later, 3 to ticket(3))
        call { answers.getValue(it) }
        val first = connected(1)
        waitFor("the next ticket") { "ticket" in first.came }
        assertEquals(listOf("t3"), talk.tickets.toList())
        assertEquals(1, relay.connections.size)

        // The old one ends later than the new one came: nothing is asked for.
        first.socket!!.close(4401, null)
        assertEquals("Bearer t3", connected(2).ticket)
        assertEquals(3, asked.get())
    }

    @Test
    fun `a no of the server is the end, at the start and in the middle of a call`() {
        call { TicketAnswer.Never }
        assertEquals(CallEnd.Refused, end())
        assertEquals(0, relay.connections.size)

        news.clear()
        asked.set(0)
        call { if (it == 1) ticket(1, 0) else TicketAnswer.Never }
        assertEquals(CallEnd.Refused, end())
        waitFor("the goodbye") { relay.connections.single().closed == 1000 }
    }

    @Test
    fun `a call in a language that is not open connects nothing and keeps no sound, until it speaks another one`() {
        val call = call { if (it == 1) TicketAnswer.NotOpen else ticket(it) }
        waitFor("our user knows why") { talk.notOpens == 1 }
        call.speak(0, 1_000)
        waitFor("its sound is gone") { sound.waitingMs() == 0L }
        Thread.sleep(200)
        assertEquals("nobody asks again and again", 1, asked.get())
        assertEquals("nobody is told that the relay is slow", emptyList<CallNews>(), news.toList())

        call.wantsAnother()
        val first = connected(1)
        assertEquals("Bearer t2", first.ticket)
        waitFor("ready") { talk.readies == 1 }
        call.speak(1_000, 2_000)
        waitFor("the sound from then on") { "them@1900" in first.came }
        assertEquals("not one second from before", both(1_000, 2_000).toSet(), first.came.filter { '@' in it }.toSet())
        assertEquals(1, talk.notOpens)
    }

    @Test
    fun `a call that changes to a language that is not open loses its connection at once, and gets a new one with the next`() {
        val call = call { if (it == 2) TicketAnswer.NotOpen else ticket(it) }
        val first = connected(1)
        waitFor("ready") { talk.readies == 1 }
        call.wantsAnother()
        waitFor("the goodbye") { first.closed == 1000 }
        waitFor("our user knows why") { talk.notOpens == 1 }
        assertEquals("the word of the lost connection comes before it", 1, talk.losses)
        call.speak(5_000, 6_000)
        waitFor("its sound is gone") { sound.waitingMs() == 0L }
        assertEquals(1, relay.connections.size)
        assertNull(ended())

        call.wantsAnother()
        assertEquals("a new ticket, never the one from before", "Bearer t3", connected(2).ticket)
        waitFor("ready again") { talk.readies == 2 }
        assertTrue(relay.connections.flatMap { it.came }.none { it.endsWith("@5000") })
    }

    @Test
    fun `a language may be opened while the call runs, so it is asked for again now and then`() {
        call(quick.copy(openAgainMs = 60)) { if (it < 4) TicketAnswer.NotOpen else ticket(it) }
        assertEquals("Bearer t4", connected(1).ticket)
        assertEquals(3, talk.notOpens)
        assertEquals("ten minutes in the app", 600_000L, CallPolicy().openAgainMs)
    }

    @Test
    fun `what the call changes to while the no is on its way is asked for at once`() {
        val gate = CompletableDeferred<Unit>()
        val call = call { n ->
            if (n == 1) {
                gate.await()
                TicketAnswer.NotOpen
            } else {
                ticket(n)
            }
        }
        waitFor("the first question") { asked.get() == 1 }
        call.wantsAnother()
        gate.complete(Unit)
        assertEquals("Bearer t2", connected(1).ticket)
    }

    @Test
    fun `a no for the language that comes between two connections takes the ticket too`() {
        val gate = CompletableDeferred<Unit>()
        val call = call(quick.copy(backoffMs = listOf(400))) { n ->
            if (n == 2) gate.await()
            if (n == 1) ticket(n) else TicketAnswer.NotOpen
        }
        connected(1)
        waitFor("ready") { talk.readies == 1 }
        call.wantsAnother()
        waitFor("the second question") { asked.get() == 2 }
        relay.connections[0].socket!!.close(1011, null)
        waitFor("the connection is gone") { talk.losses == 1 }
        gate.complete(Unit)
        waitFor("our user knows why") { talk.notOpens == 1 }
        Thread.sleep(200)
        assertEquals("nothing is opened with the ticket from before", 1, relay.connections.size)
        assertNull(ended())
    }

    @Test
    fun `a call that ends in a language that is not open ends at once`() {
        val call = call { TicketAnswer.NotOpen }
        waitFor("our user knows why") { talk.notOpens == 1 }
        call.stop()
        assertEquals(CallEnd.Stopped, end())
        assertEquals(0, relay.connections.size)
    }

    @Test
    fun `when something else has to stand in the ticket the next one comes at once, over the open connection`() {
        val call = call()
        val first = connected(1)
        waitFor("ready") { talk.readies == 1 }
        assertEquals(1, asked.get())
        call.wantsAnother()
        waitFor("the next ticket") { "ticket" in first.came }
        assertEquals(listOf("t2"), talk.tickets.toList())
        assertEquals(1, relay.connections.size)
        Thread.sleep(200)
        assertEquals("once", 2, asked.get())
    }

    @Test
    fun `what is wanted while a ticket is on its way stands in the one after it`() {
        val gate = CompletableDeferred<Unit>()
        val call = call { n ->
            if (n == 2) gate.await()
            ticket(n)
        }
        val first = connected(1)
        waitFor("ready") { talk.readies == 1 }
        call.wantsAnother()
        waitFor("the second question") { asked.get() == 2 }
        call.wantsAnother()
        gate.complete(Unit)
        waitFor("the third ticket") { first.came.count { it == "ticket" } == 2 }
        assertEquals(listOf("t2", "t3"), talk.tickets.toList())
        assertEquals(3, asked.get())
    }

    @Test
    fun `what is wanted before the relay is there is not lost`() {
        val gate = CompletableDeferred<Unit>()
        val call = call { n ->
            if (n == 1) gate.await()
            ticket(n)
        }
        waitFor("the first question") { asked.get() == 1 }
        call.wantsAnother()
        gate.complete(Unit)
        waitFor("the ticket after it") { talk.tickets.toList() == listOf("t2") }
        assertEquals(1, relay.connections.size)
    }

    @Test
    fun `a no to that leaves the ticket that is still good, and the checks go on`() {
        val call = call { if (it == 2) TicketAnswer.Never else ticket(it) }
        val first = connected(1)
        waitFor("ready") { talk.readies == 1 }
        call.wantsAnother()
        waitFor("the no") { asked.get() == 2 }
        Thread.sleep(200)
        assertEquals("nobody asks again and again", 2, asked.get())
        assertEquals(null, ended())
        call.speak(0, 1_000)
        waitFor("its sound") { "them@900" in first.came }
        // The next pick is a new question.
        call.wantsAnother()
        waitFor("the next ticket") { talk.tickets.toList() == listOf("t3") }
    }

    @Test
    fun `another network opens a new connection at once, also in a long pause between two tries`() {
        val call = call(quick.copy(backoffMs = listOf(600_000)))
        connected(1)
        newNetwork()
        connected(2)
        assertEquals("the old one is not left behind", 1, talk.losses)

        relay.away(true)
        waitFor("the loss") { talk.losses == 2 }
        Thread.sleep(100)
        relay.away(false)
        newNetwork()
        connected(3)
        call.speak(0, 200)
        waitFor("the sound") { relay.connections[2].sound().size == 4 }
    }

    @Test
    fun `after the phone slept the clock counts and not the waiting`() {
        call(quick.copy(backoffMs = listOf(600_000), pingMs = 600_000))
        connected(1)
        slept += 5_000
        Thread.sleep(1_200)
        assertEquals("a short sleep", 1, relay.connections.size)

        slept += 12_000
        connected(2)
        assertEquals(1, talk.losses)
        relay.cut()
        waitFor("the loss") { talk.losses == 2 }
        // The wait for the next try is counted from a moment after the loss was told, so one jump may be too early for it.
        // The phone looks at the clock once a second, and a jump while it opens a connection would lose that one too.
        waitFor("the next try", seconds = 30) {
            slept += 600_000
            val until = System.nanoTime() + 3_000_000_000L
            while (relay.connections.size < 3 && System.nanoTime() < until) Thread.sleep(5)
            relay.connections.size >= 3
        }
        connected(relay.connections.size)
    }

    @Test
    fun `while the call is on hold the connection stays and no sound goes`() {
        val call = call()
        connected(1)
        talk.then = Sound.Waits
        call.speak(0, 1_000)
        talk.waiting.addLast("""{"type":"held"}""")
        call.wake()
        // Several pings long.
        Thread.sleep(700)
        assertEquals(listOf("call.state", "held"), relay.connections.single().came.toList())

        talk.then = Sound.Goes
        call.wake()
        waitFor("the sound") { relay.connections.single().sound().size == 20 }
    }

    @Test
    fun `sound that nobody may have is gone, also while no relay is there`() {
        relay.away(true)
        talk.then = Sound.Unwanted
        val call = call()
        call.speak(0, 3_000)
        waitFor("it is gone") { sound.waitingMs() == 0L }
        relay.away(false)
        connected(1)
        call.speak(3_000, 4_000)
        waitFor("it is gone") { sound.waitingMs() == 0L }
        assertEquals(emptyList<String>(), relay.connections[0].sound())
        assertEquals(emptyList<CallNews>(), news.toList())
    }

    @Test
    fun `at the end of the call what is here still goes, then the goodbye`() {
        val call = call()
        connected(1)
        talk.then = Sound.Waits
        call.speak(0, 4_000)
        talk.waiting.addLast("""{"type":"ended"}""")
        talk.then = Sound.Goes
        call.stop()
        assertEquals(CallEnd.Stopped, end())
        waitFor("the goodbye") { relay.connections[0].closed == 1000 }
        assertEquals(both(0, 4_000).toSet() + "ended", relay.connections[0].came.drop(1).toSet())
        assertEquals("nobody is told anything", listOf<CallNews>(CallNews.Ended(CallEnd.Stopped)), news.toList())
    }

    @Test
    fun `leaving sends nothing but the goodbye`() {
        val call = call()
        connected(1)
        talk.then = Sound.Waits
        call.speak(0, 4_000)
        call.leave()
        assertEquals(CallEnd.Stopped, end())
        waitFor("the goodbye") { relay.connections[0].closed == 1000 }
        assertEquals(listOf("call.state"), relay.connections[0].came.toList())
        assertEquals("what waited is gone", 0L, sound.waitingMs())
    }

    @Test
    fun `a goodbye on a dead line does not hold the call for longer than a second`() {
        val call = call(quick.copy(pingMs = 600_000))
        connected(1)
        relay.freeze()
        call.speak(0, 2_000)
        val from = System.nanoTime()
        call.stop()
        assertEquals(CallEnd.Stopped, end())
        val took = (System.nanoTime() - from) / 1_000_000
        assertTrue("$took ms", took < 2_500)
        waitFor("the socket is gone") { threads("call-relay") == 0 }
    }

    @Test
    fun `stopped before anything was there, and in the middle of a pause`() {
        call { TicketAnswer.NotYet }.stop()
        assertEquals(CallEnd.Stopped, end())
        assertEquals(0, relay.connections.size)

        news.clear()
        relay.away(true)
        val call = call(quick.copy(backoffMs = listOf(600_000)))
        waitFor("a ticket") { asked.get() > 0 }
        Thread.sleep(100)
        call.stop()
        assertEquals(CallEnd.Stopped, end())
    }

    @Test
    fun `a fault in the text's rules ends the checks and nothing else`() {
        talk.failsOn = "secret words"
        call()
        connected(1).socket!!.send("""{"type":"result","text":"secret words"}""")
        assertEquals(CallEnd.Broken, end())
        assertEquals(listOf(CallNews.Paused, CallNews.Ended(CallEnd.Broken)), news.toList())
        waitFor("the thread is gone") { threads("call-relay") == 0 }
        waitFor("the connection is gone") { relay.open == 0 }
    }

    @Test
    fun `a ticket that can't be asked for is asked for again, whatever went wrong`() {
        call {
            when (it) {
                1 -> error("no")
                2 -> throw LinkageError("no")
                else -> ticket(it)
            }
        }
        assertEquals("Bearer t3", connected(1).ticket)
        assertNull(ended())
    }

    @Test
    fun `a relay whose key is not pinned is never connected`() {
        val held = HeldCertificate.Builder().commonName("localhost").addSubjectAlternativeName("localhost").build()
        val tls = MockWebServer()
        tls.useHttps(HandshakeCertificates.Builder().heldCertificate(held).build().sslSocketFactory())
        tls.start()
        try {
            val trust = HandshakeCertificates.Builder().addTrustedCertificate(held.certificate).build()
            val http = OkHttpClient.Builder().sslSocketFactory(trust.sslSocketFactory(), trust.trustManager).build()
            val url = tls.url("/v1/call").toString().replaceFirst("https", "wss")
            for (pins in listOf(emptyList(), listOf("sha256/" + "A".repeat(43) + "="))) {
                news.clear()
                asked.set(0)
                call(http = http) { TicketAnswer.Here(CallTicket(url, "t1", 900_000, pins)) }
                assertEquals(CallEnd.NotTrusted, end())
                assertEquals(1, asked.get())
            }
            assertEquals("no request, so no ticket, ever left", 0, tls.requestCount)
        } finally {
            tls.close()
        }
    }

    @Test
    fun `a thousand breaks leave no thread and no socket behind`() {
        val call = call(quick.copy(backoffMs = listOf(0)))
        connected(1)
        val before = threads("OkHttp")
        for (n in 1..1_000) {
            relay.cut()
            waitFor("connection ${n + 1}") { relay.connections.size > n && relay.connections[n].came.isNotEmpty() }
        }
        assertEquals("one for the whole call", 1, threads("call-relay"))
        waitFor("the old sockets are gone") { relay.open == 1 }
        val after = threads("OkHttp")
        assertTrue("$before threads before, $after after", after <= before + 10)
        assertEquals(1, asked.get())

        call.stop()
        assertEquals(CallEnd.Stopped, end())
        waitFor("everything is gone") { relay.open == 0 && threads("call-relay") == 0 }
        assertEquals(0, watches.get())
    }

    private fun threads(name: String) = Thread.getAllStackTraces().keys.count { it.isAlive && it.name.startsWith(name) }

    @Test
    fun `nothing is asked for while nobody turned the checks on, or while the server does not know the call`() {
        var wanted = false
        var session: String? = null
        val fetched = CopyOnWriteArrayList<String>()
        val tickets = ServerTickets({ wanted }, { session }, { emptyList() }) { id, _, _ ->
            fetched += id
            CallTicketAnswer(relay.url, "t1", "2030-01-01T00:15:00+00:00") to 1_893_456_000_000
        }
        call { tickets.ask() }
        session = "s1"
        Thread.sleep(200)
        assertEquals(emptyList<String>(), fetched.toList())
        session = null
        wanted = true
        Thread.sleep(200)
        assertEquals(emptyList<String>(), fetched.toList())
        assertEquals(0, relay.server.requestCount)

        session = "s1"
        connected(1)
        assertEquals(listOf("s1"), fetched.toList())
    }

    @Test
    fun `what the server's answers mean`() {
        fun of(status: Int) = TicketAnswer.of(ApiException(status, "words"))
        for (status in listOf(402, 403, 404, 409, 422)) assertEquals("$status", TicketAnswer.Never, of(status))
        for (status in listOf(429, 500, 503)) assertEquals("$status", TicketAnswer.Later, of(status))
        assertEquals(TicketAnswer.Never, TicketAnswer.of(NotPairedException()))
        assertEquals(TicketAnswer.Later, TicketAnswer.of(java.io.IOException("no network")))
    }

    @Test
    fun `a ticket lasts as long as the server says, whatever the phone's clock says`() {
        val answer = CallTicketAnswer("wss://relay.example.com/v1/call", "secret-ticket", "2026-12-25T12:15:00+00:00")
        val noon = java.time.Instant.parse("2026-12-25T12:00:00Z").toEpochMilli()
        assertEquals(900_000L, answer.lastsMs(noon))
        assertEquals(60_000L, answer.lastsMs(noon + 840_000))
        assertEquals("over", 0L, answer.lastsMs(noon + 1_000_000))
        assertEquals("never more than a ticket's life", 900_000L, answer.lastsMs(noon - 7_200_000))
        assertNull(CallTicketAnswer("wss://relay.example.com", "t", "tomorrow").lastsMs(noon))

        val policy = CallPolicy()
        assertEquals("2 minutes early", 780_000L, policy.ticketIn(900_000))
        assertEquals("never at once again", 10_000L, policy.ticketIn(0))
        val ticket = CallTicket(answer.url, answer.token, 1, emptyList())
        val shown = "$answer $ticket ${TicketAnswer.Here(ticket)}"
        assertFalse(shown, "secret-ticket" in shown || "example" in shown)
    }

    @Test
    fun `the pauses are the computer's`() {
        val policy = CallPolicy()
        assertEquals(listOf(250L, 500L, 1_000L, 2_000L, 4_000L, 8_000L, 15_000L, 30_000L, 30_000L), (1..9).map(policy::pause))
        assertEquals(listOf(10_000L, 20_000L, 30_000L, 30_000L), (0..3).map(policy::openWithin))
        assertTrue("noticed within 12 seconds", policy.pingMs * 2 <= policy.lostAfterMs)
        assertTrue("a connection that held is a good one", policy.heldMs in 1_000..30_000)
    }
}
