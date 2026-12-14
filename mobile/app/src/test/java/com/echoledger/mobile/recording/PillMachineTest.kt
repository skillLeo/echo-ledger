package com.echoledger.mobile.recording

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class PillMachineTest {
    private fun run(start: PillState, vararg events: PillEvent): Pair<PillState, List<PillEffect>> {
        var state = start
        val effects = mutableListOf<PillEffect>()
        for (event in events) {
            val (next, out) = PillMachine.reduce(state, event)
            state = next
            effects += out
        }
        return state to effects
    }

    @Test
    fun `a tap opens the controls, another or a tap outside closes them`() {
        val (open, _) = run(PillState(), PillEvent.Tap)
        assertEquals(PillState.Mode.MENU, open.mode)
        assertEquals(PillState.Mode.PILL, run(open, PillEvent.Tap).first.mode)
        assertEquals(PillState.Mode.PILL, run(open, PillEvent.CloseMenu).first.mode)
        assertEquals(PillState.Mode.MENU, run(PillState(mode = PillState.Mode.DOT), PillEvent.Tap).first.mode)
    }

    @Test
    fun `hiding the controls or closing captions never stops the recording`() {
        val (hidden, effects) = run(PillState(captions = true), PillEvent.HideControls, PillEvent.CaptionsClosed)
        assertEquals(PillState.Mode.HIDDEN, hidden.mode)
        assertFalse(hidden.captions)
        assertTrue(effects.isEmpty())
        assertEquals(PillState.Mode.HIDDEN, run(hidden, PillEvent.Tap).first.mode)
        assertEquals(PillState.Mode.PILL, run(hidden, PillEvent.ShowControls).first.mode)
    }

    @Test
    fun `pause, resume and captions ask the recorder`() {
        val (paused, first) = run(PillState(), PillEvent.TogglePause)
        assertTrue(paused.paused)
        assertEquals(listOf(PillEffect.Pause), first)
        assertEquals(listOf(PillEffect.Resume), run(paused, PillEvent.TogglePause).second)
        assertEquals(
            listOf(PillEffect.ShowCaptions, PillEffect.HideCaptions),
            run(PillState(), PillEvent.ToggleCaptions, PillEvent.ToggleCaptions).second
        )
        assertEquals(listOf(PillEffect.NextLanguage), run(PillState(), PillEvent.NextLanguage).second)
    }

    @Test
    fun `discard now pauses at once and deletes only after the 8-second undo, as on the desktop`() {
        val (discarding, effects) = run(PillState(mode = PillState.Mode.MENU), PillEvent.DiscardNow(1_000))
        assertEquals(listOf(PillEffect.Pause), effects)
        assertTrue(discarding.discarding)
        assertEquals(PillState.Mode.PILL, discarding.mode)
        assertEquals(8, discarding.undoSeconds(1_000))
        assertEquals(1, discarding.undoSeconds(8_500))
        assertTrue(run(discarding, PillEvent.Tick(10_000, 8_999)).second.isEmpty())
        val (gone, last) = run(discarding, PillEvent.Tick(10_000, 9_000))
        assertEquals(listOf(PillEffect.Discard), last)
        assertEquals(PillState.Mode.HIDDEN, gone.mode)
        assertNull(gone.discardAtMs)
    }

    @Test
    fun `undo puts things back as they were, paused or not`() {
        val (running, resumed) = run(PillState(), PillEvent.DiscardNow(0), PillEvent.Undo)
        assertFalse(running.discarding)
        assertFalse(running.paused)
        assertEquals(listOf(PillEffect.Pause, PillEffect.Resume), resumed)
        val (stillPaused, effects) = run(PillState(paused = true), PillEvent.DiscardNow(0), PillEvent.Undo)
        assertTrue(stillPaused.paused)
        assertTrue(effects.isEmpty())
        assertTrue(run(stillPaused, PillEvent.Tick(1, 60_000)).second.isEmpty())
    }

    @Test
    fun `while a discard is pending, stop, pause and the language wait`() {
        val discarding = run(PillState(), PillEvent.DiscardNow(0)).first
        assertTrue(
            run(discarding, PillEvent.Stop, PillEvent.TogglePause, PillEvent.NextLanguage, PillEvent.DiscardNow(10)).second.isEmpty()
        )
        assertTrue(run(discarding, PillEvent.Paused(false)).first.paused)
    }

    @Test
    fun `stop takes a second tap, then asks for the after-call card and hides the pill`() {
        val (armed, first) = run(PillState(mode = PillState.Mode.MENU), PillEvent.Stop)
        assertTrue(first.isEmpty())
        assertTrue(armed.stopArmed)
        assertEquals(PillState.Mode.MENU, armed.mode)
        val (stopped, effects) = run(armed, PillEvent.Tick(1_000, 1_000), PillEvent.Stop)
        assertEquals(listOf(PillEffect.Stop), effects)
        assertEquals(PillState.Mode.HIDDEN, stopped.mode)
        assertFalse(stopped.stopArmed)
    }

    @Test
    fun `a single stray tap on stop never stops, the second tap must come within 4 s`() {
        val ticks = Array(PillMachine.STOP_CONFIRM_TICKS) { PillEvent.Tick(it * 1_000L, it * 1_000L) }
        val (expired, effects) = run(PillState(mode = PillState.Mode.MENU), PillEvent.Stop, *ticks, PillEvent.Stop)
        assertTrue(effects.isEmpty())
        // The late tap only arms Stop again.
        assertTrue(expired.stopArmed)
        // Closing the menu forgets the first tap.
        assertFalse(run(PillState(mode = PillState.Mode.MENU), PillEvent.Stop, PillEvent.CloseMenu).first.stopArmed)
        assertTrue(
            run(PillState(mode = PillState.Mode.MENU), PillEvent.Stop, PillEvent.CloseMenu, PillEvent.Tap, PillEvent.Stop).second.isEmpty()
        )
    }

    @Test
    fun `an open menu closes by itself after 6 s without a touch, and a touch keeps it open`() {
        val tick = { n: Int -> Array(n) { PillEvent.Tick(it * 1_000L, it * 1_000L) } }
        val open = run(PillState(), PillEvent.Tap).first
        assertEquals(PillState.Mode.MENU, run(open, *tick(PillMachine.MENU_IDLE_TICKS - 1)).first.mode)
        assertEquals(PillState.Mode.PILL, run(open, *tick(PillMachine.MENU_IDLE_TICKS)).first.mode)
        val touched = run(open, *tick(4), PillEvent.NextLanguage, *tick(4)).first
        assertEquals(PillState.Mode.MENU, touched.mode)
        // A warning arriving is not a touch.
        assertEquals(PillState.Mode.PILL, run(open, *tick(3), PillEvent.Warning("x"), *tick(3)).first.mode)
        // The pill itself (not the menu) never closes on its own.
        assertEquals(PillState.Mode.PILL, run(PillState(), *tick(20)).first.mode)
    }

    @Test
    fun `the clock and the snap to the nearer edge`() {
        assertEquals("02:14", PillMachine.clock(134_000))
        assertEquals("1:02:03", PillMachine.clock(3_723_000))
        assertEquals("00:00", PillMachine.clock(-5))
        assertEquals(Triple("right", 1440 - 200 - 16, 300), PillMachine.snap(900, 300, 200, 1440, 100, 1400, 16))
        assertEquals(Triple("left", 16, 100), PillMachine.snap(300, 20, 200, 1440, 100, 1400, 16))
        assertEquals(Triple("left", 16, 1400), PillMachine.snap(10, 3000, 200, 1440, 100, 1400, 16))
    }

    private fun ticks(n: Int) = Array<PillEvent>(n) { PillEvent.Tick(0, 0) }

    @Test
    fun `More opens and closes the open pill's menu, and closing the pill closes it too`() {
        val open = run(PillState(), PillEvent.Tap).first
        assertFalse(open.more)
        val more = run(open, PillEvent.More).first
        assertTrue(more.more)
        assertEquals(PillState.Mode.MENU, more.mode)
        assertFalse(run(more, PillEvent.More).first.more)
        assertFalse(run(more, PillEvent.CloseMore).first.more)
        assertEquals(PillState.Mode.MENU, run(more, PillEvent.CloseMore).first.mode)
        run(more, PillEvent.CloseMenu).first.let {
            assertEquals(PillState.Mode.PILL, it.mode)
            assertFalse(it.more)
        }
        assertFalse("a tap on the small pill opens it without the menu", run(more, PillEvent.Tap, PillEvent.Tap).first.more)
        assertFalse("More does nothing on the small pill", run(PillState(), PillEvent.More).first.more)
        assertFalse(run(more, PillEvent.ShrinkToDot).first.more)
        assertFalse(run(more, PillEvent.HideControls).first.more)
        assertFalse(run(more, PillEvent.DiscardNow(0)).first.more)
    }

    @Test
    fun `the open pill never closes by itself while its More menu is open, and counts again once it closes`() {
        val more = run(PillState(), PillEvent.Tap, PillEvent.More).first
        val read = run(more, *ticks(PillMachine.MENU_IDLE_TICKS * 5)).first
        assertEquals("someone is reading the menu", PillState.Mode.MENU, read.mode)
        assertTrue(read.more)
        assertEquals(0, read.menuIdleTicks)
        // A touch outside the menu closes it; the open pill then waits its 6 s again, from nothing.
        val closed = run(read, PillEvent.CloseMore).first
        assertEquals(PillState.Mode.MENU, run(closed, *ticks(PillMachine.MENU_IDLE_TICKS - 1)).first.mode)
        assertEquals(PillState.Mode.PILL, run(closed, *ticks(PillMachine.MENU_IDLE_TICKS)).first.mode)
        // Stop's second tap still runs out while the menu is open.
        val armed = run(more, PillEvent.Stop).first
        assertTrue(armed.more && armed.stopArmed)
        assertFalse(run(armed, *ticks(PillMachine.STOP_CONFIRM_TICKS)).first.stopArmed)
    }

    @Test
    fun `a screenshot is offered on a call only, and the open pill closes for it`() {
        val call = PillState(mode = PillState.Mode.MENU, inCall = true, more = true)
        val (taking, effects) = run(call, PillEvent.CaptureScreen)
        assertEquals(listOf<PillEffect>(PillEffect.CaptureScreen), effects)
        assertEquals(PillState.Mode.PILL, taking.mode)
        assertFalse(taking.more)
        assertTrue("a voice note has no screenshot", run(PillState(mode = PillState.Mode.MENU), PillEvent.CaptureScreen).second.isEmpty())
        assertTrue(
            "nor a call being deleted",
            run(call.copy(discardAtMs = 5_000), PillEvent.CaptureScreen).second.isEmpty()
        )
        assertTrue("nor hidden controls", run(call.copy(mode = PillState.Mode.HIDDEN), PillEvent.CaptureScreen).second.isEmpty())
        assertEquals(PillState.Mode.DOT, run(call.copy(mode = PillState.Mode.DOT), PillEvent.CaptureScreen).first.mode)
    }

    @Test
    fun `a saved screenshot counts and says so for 3 s, a failed one only says so`() {
        val saved = run(PillState(inCall = true), PillEvent.Captured(true), PillEvent.Captured(true)).first
        assertEquals(2, saved.shots)
        assertEquals(PillState.Notice.SHOT_SAVED, saved.notice)
        assertEquals(PillState.Notice.SHOT_SAVED, run(saved, *ticks(PillMachine.NOTICE_TICKS - 1)).first.notice)
        assertNull(run(saved, *ticks(PillMachine.NOTICE_TICKS)).first.notice)
        val failed = run(saved, PillEvent.Captured(false)).first
        assertEquals(2, failed.shots)
        assertEquals(PillState.Notice.SHOT_FAILED, failed.notice)
        assertEquals(PillState.Notice.VOICE_NOTE_SAVED, run(PillState(), PillEvent.Note(PillState.Notice.VOICE_NOTE_SAVED)).first.notice)
    }

    @Test
    fun `who the recording is with arrives later and a blank name never wipes it`() {
        val named = run(PillState(), PillEvent.Who("  Muneeb ")).first
        assertEquals("Muneeb", named.who)
        assertEquals("Muneeb", run(named, PillEvent.Who(null), PillEvent.Who(" ")).first.who)
    }

    @Test
    fun `a voice note chooses Transcribe or Save audio only too, a plain recording does not`() {
        val note = PillState(mode = PillState.Mode.MENU, source = "voice_note")
        assertTrue(note.voiceNote)
        val (chosen, effects) = run(note, PillEvent.Choose(com.echoledger.mobile.calls.CallChoice.Pick.AUDIO))
        assertEquals("audio", chosen.choice)
        assertEquals(1, effects.size)
        val plain = PillState(mode = PillState.Mode.MENU, source = "other")
        assertTrue(run(plain, PillEvent.Choose(com.echoledger.mobile.calls.CallChoice.Pick.AUDIO)).second.isEmpty())
    }

    @Test
    fun `the new timer reads 0 02, 1 40 and 1 02 33`() {
        assertEquals("0:02", PillMachine.timer(2_400))
        assertEquals("1:40", PillMachine.timer(100_000))
        assertEquals("1:02:33", PillMachine.timer(3_753_000))
        assertEquals("0:00", PillMachine.timer(-1))
    }
}
