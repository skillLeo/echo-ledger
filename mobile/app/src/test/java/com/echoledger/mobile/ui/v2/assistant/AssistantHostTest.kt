package com.echoledger.mobile.ui.v2.assistant

import androidx.test.core.app.ApplicationProvider
import com.echoledger.mobile.assist.AssistHub
import com.echoledger.mobile.testsupport.EndsTheApp
import java.time.Instant
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** The Assistant page's hub on the phone: Coming up's Start with nothing recording. */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class AssistantHostTest {
    @get:Rule(order = Int.MIN_VALUE)
    val endsTheApp = EndsTheApp()

    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.Unconfined)

    @Before
    fun setUp() = AssistHub.reset()

    @After
    fun tearDown() {
        AssistHub.reset()
        scope.cancel()
    }

    @Test
    fun `Start on a prep that waits for its call arms it again from its own window, and changes nothing on the server`() {
        val now = System.currentTimeMillis()
        val at = now + 10 * 60_000L
        val until = now + 30 * 60_000L
        val prep = Prep(
            "p1",
            meetingType = "interview",
            status = "armed",
            scheduledAt = Instant.ofEpochMilli(at).toString(),
            armedUntil = Instant.ofEpochMilli(until).toString()
        )
        val data = FakeGetReady()
        data.preps[prep.id] = prep
        // The list the hub reads again afterwards, as the server has it.
        data.upcoming += prep
        val host = AssistantHost(ApplicationProvider.getApplicationContext(), scope, {}, data)
        host.start(prep)
        assertEquals(listOf(AssistHub.Armed("p1", at - PrepSession.ARM_EARLY_MS, until)), AssistHub.armed.value)
        assertTrue("no PATCH and no new arm", data.calls.none { it.startsWith("patch") || it.startsWith("arm") })
    }

    @Test
    fun `Delete takes the prep off the server and off this phone's arms, and Coming up is read again`() {
        val now = System.currentTimeMillis()
        val gone = Prep("p1", meetingType = "interview", status = "armed", armedUntil = Instant.ofEpochMilli(now + 600_000L).toString())
        val next =
            Prep(
                "p2",
                meetingType = "existing_client",
                status = "scheduled",
                scheduledAt = Instant.ofEpochMilli(now + 7_200_000L).toString()
            )
        val data = FakeGetReady()
        data.preps[gone.id] = gone
        data.upcoming += listOf(gone, next)
        val host = AssistantHost(ApplicationProvider.getApplicationContext(), scope, {}, data)
        host.refresh()
        assertEquals(listOf("p1", "p2"), host.hub.comingUp?.map { it.id })
        assertTrue(AssistHub.isArmed("p1"))

        host.delete(gone)
        assertTrue(data.calls.contains("delete p1"))
        assertFalse("it never waits for its call", AssistHub.isArmed("p1"))
        assertEquals(listOf("p2"), host.hub.comingUp?.map { it.id })
        assertNull(host.hub.deleting)
        assertNull(host.hub.problem)
    }

    /** The server answers the page of somebody who has left meanwhile: what it read and armed for them waits for nobody. */
    @Test
    fun `a prep that is read or armed while its person leaves waits for nobody`() {
        val now = System.currentTimeMillis()
        val waits = Prep("p1", status = "armed", armedUntil = Instant.ofEpochMilli(now + 600_000L).toString())
        val over = Prep("p2", status = "armed", armedUntil = Instant.ofEpochMilli(now - 60_000L).toString())
        val theirs = FakeGetReady().apply {
            listOf(waits, over, over.copy(id = "p3")).forEach { preps[it.id] = it }
            upcoming += waits
            armedUntil = now + 600_000L
        }
        var leavesIn = "preps"
        var left = ""
        fun answered(what: String) {
            if (what != leavesIn) return
            AssistHub.personLeft()
            left = what
        }
        val leaves = object : GetReady by theirs {
            override suspend fun preps(status: String?) = theirs.preps(status).also { answered("preps") }
            override suspend fun arm(id: String) = theirs.arm(id).also { answered("arm") }
        }
        val host = AssistantHost(ApplicationProvider.getApplicationContext(), scope, {}, leaves)
        fun waitsForNobody(where: String) {
            assertEquals("they left in the middle of it: ${theirs.calls}", where, left)
            assertEquals("${theirs.calls}", emptyList<AssistHub.Armed>(), AssistHub.armed.value)
            left = ""
        }
        host.refresh()
        waitsForNobody("preps")
        host.delete(over.copy(id = "p3"))
        waitsForNobody("preps")
        // Armed again on the server, and only then they leave: the page read after that, which would tidy up, cannot be read.
        leavesIn = "arm"
        theirs.refuse["preps null"] = com.echoledger.mobile.net.ApiException(500, "Server error")
        host.start(over)
        waitsForNobody("arm")
        assertTrue("${theirs.calls}", theirs.calls.containsAll(listOf("delete p3", "arm p2")) && theirs.refuse.isEmpty())
    }

    @Test
    fun `a Delete the server refuses keeps the row and says why`() {
        val prep = Prep("p1", status = "draft", goals = "Ship it")
        val data = FakeGetReady()
        data.upcoming += prep
        data.refuse["delete p1"] = com.echoledger.mobile.net.ApiException(500, "Server error")
        val host = AssistantHost(ApplicationProvider.getApplicationContext(), scope, {}, data)
        host.refresh()
        host.delete(prep)
        assertEquals(listOf("p1"), host.hub.comingUp?.map { it.id })
        assertNotNull(host.hub.problem)
        assertNull(host.hub.deleting)
    }

    @Test
    fun `Start on one whose wait is over arms it on the server again, from now, still with no PATCH`() {
        val now = System.currentTimeMillis()
        val prep = Prep("p2", status = "armed", armedUntil = Instant.ofEpochMilli(now - 60_000L).toString())
        val data = FakeGetReady()
        data.preps[prep.id] = prep
        data.armedUntil = now + 20 * 60_000L
        // The list the hub reads again afterwards: armed on the server until then.
        data.upcoming += prep.copy(armedUntil = Instant.ofEpochMilli(now + 20 * 60_000L).toString())
        val host = AssistantHost(ApplicationProvider.getApplicationContext(), scope, {}, data)
        host.start(prep)
        assertEquals("p2", AssistHub.armed.value.single().prepId)
        assertEquals(now + 20 * 60_000L, AssistHub.armed.value.single().untilMs)
        assertTrue("armed from now", AssistHub.isArmed("p2"))
        assertTrue(data.calls.contains("arm p2"))
        assertTrue(data.calls.none { it.startsWith("patch") })
    }
}
