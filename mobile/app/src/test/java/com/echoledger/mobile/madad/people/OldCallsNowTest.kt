package com.echoledger.mobile.madad.people

import com.echoledger.mobile.net.ApiException
import java.io.IOException
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.launch
import kotlinx.coroutines.test.TestScope
import kotlinx.coroutines.test.advanceTimeBy
import kotlinx.coroutines.test.runCurrent
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** Earlier calls cost money: one yes goes out once, for the sum that was drawn; nothing is offered while nobody knows what is paid. */
@OptIn(ExperimentalCoroutinesApi::class)
class OldCallsNowTest {
    private val server = FakeTeach().apply { calls = TeachSample.calls() }
    private var read = 0
    private val now = OldCallsNow(server, "james") { read++ }

    private fun TestScope.opened() {
        backgroundScope.launch { now.follow() }
        runCurrent()
    }

    private fun TestScope.press(work: suspend OldCallsNow.() -> Unit) = launch {
        try {
            now.work()
        } catch (_: IOException) {
            // The page says it.
        }
    }

    @Test
    fun `two presses are one yes, for the sum that was drawn`() = runTest {
        opened()
        server.next = TeachSample.calls(TeachSample.GOING)
        server.held = CompletableDeferred()
        val drawn = now.calls!!.offer!!
        press { read(drawn) }
        press { read(drawn) }
        runCurrent()
        assertTrue(now.busy)
        server.held!!.complete(Unit)
        runCurrent()
        assertEquals(listOf("read james: 12 for 2.54"), server.told)
        assertTrue(now.going)
        assertFalse(now.busy)
    }

    @Test
    fun `a dearer sum is shown and not agreed to by itself`() = runTest {
        opened()
        server.calls = TeachSample.calls(TeachSample.DEARER)
        server.refuses = ApiException(409, "x", "price_changed")
        press { read(now.calls!!.offer!!) }
        runCurrent()
        assertEquals(OldNote.Dearer, now.note)
        assertEquals(2.9, now.calls!!.offer!!.usd, 0.0)
        assertFalse(now.unsure)
        advanceTimeBy(10 * OldCallsNow.LOOK_LATER_MS)
        assertEquals("one yes, and no second one", 1, server.told.size)
    }

    @Test
    fun `an answer that got lost may have been paid, so nothing is offered before a look`() = runTest {
        opened()
        server.refuses = IOException("reset")
        server.looksFail = IOException("reset")
        press { read(now.calls!!.offer!!) }
        runCurrent()
        assertTrue(now.unsure)
        advanceTimeBy(3 * OldCallsNow.LOOK_MS)
        assertTrue("no look came through yet", now.unsure)
        server.looksFail = null
        server.calls = TeachSample.calls(TeachSample.GOING)
        advanceTimeBy(OldCallsNow.LOOK_MS + 1)
        assertFalse(now.unsure)
        assertTrue("it was paid, and that is shown", now.going)
        assertEquals(1, server.told.size)
    }

    @Test
    fun `a refusal is known, so the offer stands there again`() = runTest {
        opened()
        server.refuses = ApiException(402, "x", "ai_budget_reached")
        var why: WhyNot? = null
        launch {
            try {
                now.read(now.calls!!.offer!!)
            } catch (e: IOException) {
                why = WhyNot.of(e)
            }
        }
        runCurrent()
        assertEquals(WhyNot.NoCredits, why)
        assertFalse(now.unsure || now.busy)
    }

    @Test
    fun `a yes that is on its way arrives, also when the page closes`() = runTest {
        opened()
        server.next = TeachSample.calls(TeachSample.GOING)
        server.held = CompletableDeferred()
        val pressed = press { read(now.calls!!.offer!!) }
        runCurrent()
        pressed.cancel()
        server.held!!.complete(Unit)
        runCurrent()
        assertEquals(1, server.told.size)
        assertFalse(now.busy)
    }

    @Test
    fun `it looks while calls are read, tells the page of each one, and stops when all are`() = runTest {
        server.calls = TeachSample.calls(TeachSample.GOING)
        opened()
        assertEquals(1, server.looks)
        advanceTimeBy(OldCallsNow.LOOK_MS + 1)
        assertEquals(2, server.looks)
        assertEquals("nothing changed", 0, read)
        server.calls = TeachSample.calls(TeachSample.DONE)
        advanceTimeBy(OldCallsNow.LOOK_MS)
        assertEquals(1, read)
        assertTrue("it stays to say that they are read", now.followed && !now.going)
        advanceTimeBy(10 * OldCallsNow.LOOK_LATER_MS)
        assertEquals(3, server.looks)
    }

    @Test
    fun `it looks less often when it takes long`() = runTest {
        server.calls = TeachSample.calls(TeachSample.GOING)
        opened()
        advanceTimeBy(30 * OldCallsNow.LOOK_MS + 1)
        val often = server.looks
        advanceTimeBy(OldCallsNow.LOOK_LATER_MS)
        assertEquals(often + 1, server.looks)
    }

    @Test
    fun `where the server has no earlier calls nobody asks again`() = runTest {
        server.calls = null
        opened()
        advanceTimeBy(10 * OldCallsNow.LOOK_LATER_MS)
        assertEquals(1, server.looks)
        assertNull(now.calls)
        assertFalse(now.speaks)
    }

    @Test
    fun `a slow look does not bring back what a press has changed`() = runTest {
        server.calls = TeachSample.calls(TeachSample.GOING)
        opened()
        val slow = CompletableDeferred<Unit>()
        server.heldLook = slow
        advanceTimeBy(OldCallsNow.LOOK_MS + 1)
        server.next = TeachSample.calls()
        press { stop() }
        runCurrent()
        assertEquals(OldNote.Stopped, now.note)
        slow.complete(Unit)
        runCurrent()
        assertFalse(now.going)
        assertEquals(12, now.calls!!.offer!!.calls)
    }

    @Test
    fun `which voice is mine is one answer`() = runTest {
        server.calls = TeachSample.calls(TeachSample.ASKS)
        opened()
        val asked = now.calls!!.asks!!
        val taken = mutableListOf<Boolean>()
        server.held = CompletableDeferred()
        launch { taken += now.iAm(asked, "2") }
        launch { taken += now.iAm(asked, "1") }
        runCurrent()
        server.held!!.complete(Unit)
        runCurrent()
        assertEquals(listOf("voice james: r7 2 for 0.21"), server.told)
        assertEquals(listOf(false, true), taken)
    }
}
