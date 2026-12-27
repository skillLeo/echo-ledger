package com.echoledger.mobile.madad.call

import com.echoledger.mobile.madad.Added
import com.echoledger.mobile.madad.CallPerson
import com.echoledger.mobile.net.ApiException
import java.io.IOException
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.awaitCancellation
import kotlinx.coroutines.test.TestScope
import kotlinx.coroutines.test.advanceTimeBy
import kotlinx.coroutines.test.runCurrent
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** The list behind "Who is this call with?": what stands first, what a slow server does to it, and who may see it. */
@OptIn(ExperimentalCoroutinesApi::class)
class CallPeopleTest {
    private var unlocks: suspend () -> Boolean = { true }
    private var everybody: suspend () -> List<CallPerson> = { listOf("a", "b", "c").map { CallPerson(it, "name $it") } }
    private var maybe: suspend () -> WhoAnswer = { WhoAnswer(listOf(file("c", "number"))) }
    private var adds: suspend (String) -> CallPerson = { CallPerson("new", it) }
    private var asked = 0

    private fun file(id: String, why: String) = WhoAnswer.File(id, "name $id", null, why)

    private fun TestScope.people() = CallPeople(
        object : PeopleHost {
            override suspend fun unlocked() = unlocks()

            override suspend fun everybody(): List<CallPerson> {
                asked++
                return this@CallPeopleTest.everybody()
            }

            override suspend fun maybe() = this@CallPeopleTest.maybe()

            override suspend fun add(name: String) = adds(name)
        },
        backgroundScope
    )

    private val CallPeople.ids get() = now.value.people?.map { it.id }

    @Test
    fun `who it may be stands first with the reason, and everybody is there once`() = runTest {
        val people = people()
        assertFalse(people.now.value.open)
        people.open()
        runCurrent()
        assertEquals(listOf("c", "a", "b"), people.ids)
        assertEquals(listOf("pick.why.number", null, null), people.now.value.people?.map { it.why })
        assertEquals("name b", people.now.value.names["b"])

        val all = everybody()
        val who = WhoAnswer(listOf(file("c", "title"), file("b", "a new reason"), file("a", "last")))
        val first = CallPeople.inOrder(all, who).map { it.id to it.why }
        // Two at most, and a reason this app does not know is not shown.
        assertEquals(listOf("c" to "pick.why.title", "b" to null, "a" to null), first)
    }

    @Test
    fun `the list waits a moment for the suggestions and no longer, and one that is late moves nothing`() = runTest {
        val late = CompletableDeferred<WhoAnswer>()
        maybe = { late.await() }
        val people = people()
        people.open()
        runCurrent()
        assertTrue(people.now.value.open)
        assertNull("on its way", people.ids)
        advanceTimeBy(CallPeople.WHO_MS - 1)
        assertNull(people.ids)
        advanceTimeBy(2)
        assertEquals(listOf("a", "b", "c"), people.ids)
        late.complete(WhoAnswer(listOf(file("c", "number"))))
        runCurrent()
        assertEquals(listOf("a", "b", "c"), people.ids)

        maybe = { throw IOException("no network") }
        people.open()
        runCurrent()
        assertEquals("without suggestions", listOf("a", "b", "c"), people.ids)
    }

    @Test
    fun `without the unlock nothing is asked for and nothing is shown`() = runTest {
        unlocks = { false }
        val people = people()
        people.open()
        runCurrent()
        assertFalse(people.now.value.open)
        assertEquals(0, asked)

        // Closed while the lock is still on the screen.
        val lock = CompletableDeferred<Boolean>()
        unlocks = { lock.await() }
        people.open()
        runCurrent()
        people.close()
        lock.complete(true)
        runCurrent()
        assertFalse(people.now.value.open)
        assertEquals(0, asked)
    }

    @Test
    fun `a list that did not come is asked for again, and closing keeps the names only`() = runTest {
        everybody = { throw IOException("no network") }
        val people = people()
        people.open()
        runCurrent()
        advanceTimeBy(CallPeople.WHO_MS + 1)
        assertTrue(people.now.value.failed && people.now.value.open)
        everybody = { listOf(CallPerson("a", "name a")) }
        people.again()
        runCurrent()
        assertFalse(people.now.value.failed)
        assertEquals(listOf("c", "a"), people.ids)
        people.close()
        assertFalse(people.now.value.open)
        assertNull(people.ids)
        assertEquals("name a", people.now.value.names["a"])

        // Closed while the list is on its way: it does not open by itself.
        everybody = { awaitCancellation() }
        people.open()
        runCurrent()
        people.close()
        runCurrent()
        assertFalse(people.now.value.open)
    }

    @Test
    fun `somebody new is picked at once, and one who is there already is said`() = runTest {
        val people = people()
        people.open()
        runCurrent()
        val picked = mutableListOf<String>()
        assertEquals(Added.DONE, people.add("Ana", picked::add))
        assertEquals(listOf("new"), picked)
        assertEquals("Ana", people.now.value.names["new"])

        adds = { throw ApiException(422, "taken", code = "validation_failed") }
        assertEquals(Added.TAKEN, people.add("Ana", picked::add))
        adds = { throw IOException("no network") }
        assertEquals(Added.FAILED, people.add("Ana", picked::add))
        assertEquals("nobody is picked with a no", 1, picked.size)
    }
}
