package com.echoledger.mobile.ui.v2.assistant

import androidx.test.core.app.ApplicationProvider
import com.echoledger.mobile.assist.AssistHub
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
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** The Assistant page's hub on the phone: Coming up's Start with nothing recording. */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class AssistantHostTest {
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
