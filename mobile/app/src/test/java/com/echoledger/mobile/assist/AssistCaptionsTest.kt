package com.echoledger.mobile.assist

import com.echoledger.mobile.assist.AssistCaptions.Refusal
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/** API 2.0.0-ch: captions a plan gives only during the person's own Call Assistant session are asked for again once. */
class AssistCaptionsTest {
    private var now = 0L
    private val clock = { now }

    @Test
    fun captionsForAStartAreRefusedQuietlyThenTheSessionStartsThenAskedAgainAndRun() {
        val captions = AssistCaptions(clock)
        now = 10
        assertEquals("nothing is said while the start is on its way", Refusal.QUIET, captions.refused(captions.asking(), forAStart = true))
        now = 20
        assertTrue("the session's start asks once more", captions.sessionStarted())
        now = 30
        captions.asking()
        captions.running()
        assertFalse("a later session asks nothing", captions.sessionStarted())
    }

    @Test
    fun refusedTwiceIsSaidOnceAndNeverLoops() {
        val captions = AssistCaptions(clock)
        now = 10
        val said = mutableListOf<Refusal>()
        said += captions.refused(captions.asking(), forAStart = true)
        now = 20
        assertTrue(captions.sessionStarted())
        now = 30
        said += captions.refused(captions.asking(), forAStart = true)
        assertEquals(listOf(Refusal.QUIET, Refusal.SAY), said)
        now = 40
        assertFalse("another session asks nothing more", captions.sessionStarted())
        assertEquals(Refusal.SAY, captions.refused(captions.asking(), forAStart = false))
    }

    @Test
    fun captionsTheRecordingTurnedOnAreRefusedOutLoudThenAskedAgainOnceWhenASessionStarts() {
        val captions = AssistCaptions(clock)
        now = 10
        assertEquals(Refusal.SAY, captions.refused(captions.asking(), forAStart = false))
        now = 20
        assertTrue(captions.sessionStarted())
        now = 30
        assertEquals("final", Refusal.SAY, captions.refused(captions.asking(), forAStart = false))
        assertFalse(captions.sessionStarted())
    }

    @Test
    fun aTokenOnItsWayWhileTheSessionStartedIsAskedAgainOnceWhenRefusedAfter() {
        val captions = AssistCaptions(clock)
        now = 10
        val askedAt = captions.asking()
        now = 20
        assertFalse("nothing was refused yet", captions.sessionStarted())
        now = 30
        assertEquals("asked before the session started: once more", Refusal.ASK_AGAIN, captions.refused(askedAt, forAStart = true))
        now = 40
        assertEquals("asked after it started: final", Refusal.SAY, captions.refused(captions.asking(), forAStart = true))
    }

    @Test
    fun aRefusalAfterTheSessionStartedIsFinalAtOnce() {
        val captions = AssistCaptions(clock)
        now = 10
        captions.sessionStarted()
        now = 20
        assertEquals(Refusal.SAY, captions.refused(captions.asking(), forAStart = true))
        assertFalse(captions.sessionStarted())
    }

    @Test
    fun captionsThatRunAreNeverAskedAgain() {
        val captions = AssistCaptions(clock)
        now = 10
        captions.asking()
        captions.running()
        now = 20
        assertFalse(captions.sessionStarted())
    }
}
