package com.echoledger.mobile.madad.after

import com.echoledger.mobile.net.ApiException
import java.io.IOException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** What goes with a press on "Send". */
class SendDeskTest {
    private val server = FakeAfter()
    private val door = FakeDoor()
    private val two = AfterSample.send("next").let { page ->
        val one = page.people.single()
        page.copy(people = listOf(one, one.copy(id = "second", name = "Noor", first = "Noor")))
    }

    private fun desk(page: SendPage = server.send): SendDesk {
        server.send = page
        return SendDesk("p1", server, door, CoroutineScope(Dispatchers.Unconfined)).also { runBlocking { it.paper.again() } }
    }

    private fun orders() = server.pressed.filter { it.first == "send" }.map { it.second }

    @Test
    fun `the digits of one person never go out for another`() {
        val desk = desk(two)
        server.fails["send"] = ApiException(422, "Type the last 4 digits.", "last4_needed")
        desk.send(How.WhatsApp, "them")
        checkNotNull(desk.letter.asked).typed = "4711"

        desk.send(How.WhatsApp, "second")
        assertFalse("not the digits of the first one", "last4" in orders().last())
        assertNull("and they are gone after any press that went out", desk.letter.asked)

        server.fails["send"] = ApiException(422, "Type the last 4 digits.", "last4_needed")
        desk.send(How.WhatsApp, "them")
        checkNotNull(desk.letter.asked).typed = "4711"
        desk.send(How.WhatsApp, "them")
        assertEquals("4711", orders().last().text("last4"))
        desk.send(How.WhatsApp, "them")
        assertFalse("they are asked for each time", "last4" in orders().last())
    }

    @Test
    fun `with the lock off no digits go, and it is said each time`() {
        val desk = desk()
        server.fails["send"] = ApiException(422, "Type the last 4 digits.", "last4_needed")
        desk.send(How.WhatsApp)
        checkNotNull(desk.letter.asked).typed = "4711"
        desk.letter.locks = false
        desk.send(How.WhatsApp)
        assertEquals("false", orders().last().text("locks"))
        assertFalse("last4" in orders().last())
    }

    @Test
    fun `a line that broke is the same press, the next one is another`() {
        val desk = desk()
        server.fails["send"] = IOException("no line")
        desk.send(How.WhatsApp)
        assertTrue(door.opened.isEmpty())
        desk.send(How.WhatsApp)
        desk.send(How.WhatsApp)
        val (broke, same, next) = orders().map { it.text("press") }
        assertEquals(broke, same)
        assertNotEquals(same, next)
        assertEquals(2, door.opened.size)
    }

    @Test
    fun `a reminder goes with its own words, not with what was typed for the page`() {
        val desk = desk(AfterSample.send("waiting"))
        desk.letter.typed = "My own text"
        desk.send(How.WhatsApp, "them", reminder = true)
        assertEquals("true", orders().last().text("reminder"))
        assertFalse("message" in orders().last())
    }
}
