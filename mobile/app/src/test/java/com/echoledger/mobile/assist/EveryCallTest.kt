package com.echoledger.mobile.assist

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
        var kept: String? = null
        val budget = EveryCall.Budget({ kept }, { kept = it })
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
    }
}
