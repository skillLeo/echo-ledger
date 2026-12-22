package com.echoledger.mobile.assist

import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.launch
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.yield
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/** "Help on every call automatically" (as the desktop's help_on_every_call): when it starts, and the month it stops. */
class EveryCallTest {
    @Test
    fun `it starts only on a call recorded by itself, with the setting and Live Assist on`() {
        assertTrue(EveryCall.assists(auto = true, setting = true, liveAssist = true))
        assertFalse("a recording by hand: the person starts it", EveryCall.assists(auto = false, setting = true, liveAssist = true))
        assertFalse("off unless turned on", EveryCall.assists(auto = true, setting = false, liveAssist = true))
        assertFalse("no Live Assist for this person", EveryCall.assists(auto = true, setting = true, liveAssist = false))
        assertFalse(com.echoledger.mobile.data.AppSettings().assistEveryCall)
    }

    @Test
    fun `it waits for the answer and the start banner's 5 s, and leaves a call stopped or chosen to be deleted`() {
        val banner = 5_000L
        assertFalse("still ringing", EveryCall.due(answered = false, bannerAsks = false, bannerAtMs = null, nowMs = 0, bannerMs = banner))
        assertTrue(
            "no banner asks: at once",
            EveryCall.due(answered = true, bannerAsks = false, bannerAtMs = null, nowMs = 0, bannerMs = banner)
        )
        assertFalse(
            "the banner hasn't shown yet",
            EveryCall.due(answered = true, bannerAsks = true, bannerAtMs = null, nowMs = 9_000, bannerMs = banner)
        )
        assertFalse(EveryCall.due(answered = true, bannerAsks = true, bannerAtMs = 1_000, nowMs = 5_999, bannerMs = banner))
        assertTrue(EveryCall.due(answered = true, bannerAsks = true, bannerAtMs = 1_000, nowMs = 6_000, bannerMs = banner))
        assertTrue(EveryCall.wanted(sameCall = true, running = true, discarded = false))
        assertFalse("Don't record", EveryCall.wanted(sameCall = true, running = true, discarded = true))
        assertFalse("stopped meanwhile", EveryCall.wanted(sameCall = true, running = false, discarded = false))
        assertFalse("another call now", EveryCall.wanted(sameCall = false, running = true, discarded = false))
    }

    @Test
    fun `a month whose minutes are used starts nothing more and is said once, a session started clears it`() {
        val kept = mutableMapOf<String, String>()
        val budget = EveryCall.Budget({ kept[it] }, { key, value -> if (value == null) kept.remove(key) else kept[key] = value })
        val month = EveryCall.month(1_766_361_600_000) // 2025-12-22 UTC
        assertEquals("2025-12", month)
        assertTrue(budget.mayStart(month))
        assertTrue("another refusal is said each time", budget.refused("consent_required", month))
        assertTrue(budget.mayStart(month))
        assertTrue("the first time the minutes are used: said", budget.refused("budget_exhausted", month))
        assertFalse(budget.mayStart(month))
        assertFalse("known used: not said again", budget.refused("budget_exhausted", month))
        assertTrue("the next month tries again", budget.mayStart("2026-01"))
        budget.minutesLeft()
        assertTrue(budget.mayStart(month))
        assertTrue("a plan without Call Assistant on calls: said once", budget.refused("feature_not_in_plan", month))
        assertFalse(budget.mayStart(month))
        assertFalse(budget.refused("feature_not_in_plan", month))
        budget.started()
        assertTrue("a session started on this phone clears it", budget.mayStart(month))
    }

    @Test
    fun `no card over the call or captions off starts nothing, said once until a session starts`() {
        assertEquals(EveryCall.Blocked.Overlay, EveryCall.blocked(overlays = false, captionsOn = true))
        assertEquals(EveryCall.Blocked.Overlay, EveryCall.blocked(overlays = false, captionsOn = false))
        assertEquals(EveryCall.Blocked.CaptionsOff, EveryCall.blocked(overlays = true, captionsOn = false))
        assertEquals(null, EveryCall.blocked(overlays = true, captionsOn = true))
        val kept = mutableMapOf<String, String>()
        val budget = EveryCall.Budget({ kept[it] }, { key, value -> if (value == null) kept.remove(key) else kept[key] = value })
        assertTrue(budget.tellOnce(EveryCall.Blocked.Overlay))
        assertFalse("said once", budget.tellOnce(EveryCall.Blocked.Overlay))
        assertTrue("another reason is its own", budget.tellOnce(EveryCall.Blocked.CaptionsOff))
        budget.started()
        assertTrue(budget.tellOnce(EveryCall.Blocked.Overlay))
    }

    /** [help]'s steps, each recorded in [done]; [session]: the session running now, as the hub has it. */
    private class Run(
        var recording: String? = "rec-1",
        var wanted: Boolean = true,
        var cardShows: Boolean = true,
        var result: AssistHub.Start = AssistHub.Start.Busy,
        var running: Boolean = false
    ) {
        val done = mutableListOf<String>()
        val ended = CompletableDeferred<Unit>()

        val steps = EveryCall.Steps(
            captions = { done += "captions" },
            recordingSession = { recording },
            wanted = { wanted },
            sessionRuns = { running },
            cardShows = { cardShows },
            start = {
                done += "start"
                result
            },
            sessionEnds = {
                ended.await()
                done += "session ended"
            },
            dropCaptions = { done += "captions stop" },
            started = { done += "card" },
            notStarted = { done += "not started" },
            blocked = { done += "blocked ${it.name}" }
        )
    }

    @Test
    fun `a start that fails stops the captions it started, at once`() = runBlocking {
        val refused = Run(result = AssistHub.Start.Refused("This month's Call Assistant minutes are used.", "budget_exhausted"))
        EveryCall.help(refused.steps)
        assertEquals(listOf("captions", "start", "captions stop", "not started"), refused.done)

        val busy = Run(result = AssistHub.Start.Busy)
        EveryCall.help(busy.steps)
        assertEquals("a session elsewhere", listOf("captions", "start", "captions stop", "not started"), busy.done)

        val late = Run(recording = null)
        EveryCall.help(late.steps)
        assertEquals("no session in time: nothing asked", listOf("captions", "captions stop"), late.done)

        val gone = Run(wanted = false)
        EveryCall.help(gone.steps)
        assertEquals("the call stopped or chosen to be deleted", listOf("captions", "captions stop"), gone.done)

        val noCard = Run(cardShows = false)
        EveryCall.help(noCard.steps)
        assertEquals("the card no longer allowed", listOf("captions", "captions stop", "blocked Overlay"), noCard.done)
    }

    @Test
    fun `a session on them keeps the captions until it ends before the call`() = runBlocking {
        val assist = Run(result = AssistHub.Start.Started(org.mockito.kotlin.mock()))
        val running = launch { EveryCall.help(assist.steps) }
        yield()
        assertEquals("started: the captions stay", listOf("captions", "start", "card"), assist.done)
        assist.ended.complete(Unit)
        running.join()
        assertEquals(listOf("captions", "start", "card", "session ended", "captions stop"), assist.done)

        val own = Run(running = true)
        val waiting = launch { EveryCall.help(own.steps) }
        yield()
        assertEquals("the person's own session uses them: nothing started, nothing stopped", listOf("captions"), own.done)
        own.ended.complete(Unit)
        waiting.join()
        assertEquals(listOf("captions", "session ended", "captions stop"), own.done)
    }
}
