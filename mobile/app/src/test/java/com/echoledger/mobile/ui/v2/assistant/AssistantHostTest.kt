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
