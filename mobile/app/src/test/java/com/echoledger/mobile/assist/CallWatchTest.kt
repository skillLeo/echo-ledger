package com.echoledger.mobile.assist

import com.echoledger.mobile.ui.v2.assist.AssistMessage
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.jsonObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * V23-27's rules on the phone, as the desktop's: the card's "I can't hear the other person yet" after 10 s of a call that
 * listens with nothing from them, Your notes after 5 s down, the notes kept from Get ready, and Check my setup's tally.
 */
class CallWatchTest {
    @Test
    fun `the other side unheard after 10 s of listening is said once, and goes when they are heard`() {
        val watch = CallWatch()
        for (s in 0L..9L) assertEquals("$s s listened: nothing yet", emptyList<AssistMessage>(), watch.look(s * 1_000, true, false))
        assertEquals(listOf(AssistMessage.OtherSilent(true)), watch.look(10_000, true, false))
        assertTrue("said once", watch.look(11_000, true, false).isEmpty())
        assertEquals(listOf(AssistMessage.OtherSilent(false)), watch.look(12_000, true, true))
        assertTrue(watch.look(13_000, true, true).isEmpty())
    }

    @Test
    fun `paused time is not listening, and a late look counts at most 2 s`() {
        val watch = CallWatch()
        watch.look(0, true, false)
        // Paused for a minute: nothing counts, nothing is said.
        assertTrue(watch.look(60_000, false, false).isEmpty())
        // A look 30 s late (the phone slept) counts 2 s.
        assertTrue(watch.look(90_000, true, false).isEmpty())
        for (s in 1L..7L) assertTrue("${2 + s} s listened", watch.look(90_000 + s * 1_000, true, false).isEmpty())
        assertEquals(listOf(AssistMessage.OtherSilent(true)), watch.look(98_000, true, false))
        // Paused while it is said: it goes, and comes back once listening again.
        assertEquals(listOf(AssistMessage.OtherSilent(false)), watch.look(99_000, false, false))
        assertEquals(listOf(AssistMessage.OtherSilent(true)), watch.look(100_000, true, false))
    }

    @Test
    fun `the change rule is the desktop's`() {
        assertNull(CallWatch.otherSilentChange(9_000, true, false, false))
        assertEquals(true, CallWatch.otherSilentChange(CallWatch.NO_AUDIO_AFTER_MS, true, false, false))
        assertNull("never said while paused", CallWatch.otherSilentChange(CallWatch.NO_AUDIO_AFTER_MS, false, false, false))
        assertEquals(false, CallWatch.otherSilentChange(0, true, true, true))
        assertEquals("paused: hidden", false, CallWatch.otherSilentChange(60_000, false, false, true))
        assertNull(CallWatch.otherSilentChange(60_000, true, false, true))
        assertNull(CallWatch.offlineChange(null, false))
        assertNull(CallWatch.offlineChange(CallWatch.NOTES_AFTER_MS, true))
        assertEquals(true, CallWatch.offlineChange(CallWatch.NOTES_AFTER_MS, false))
        assertEquals(false, CallWatch.offlineChange(null, true))
    }

    @Test
    fun `your notes are offered after 5 s down and go once connected again, the first drop's moment kept`() {
        val watch = CallWatch()
        assertTrue(watch.look(0, false, true).isEmpty())
        watch.connection(500)
        assertTrue(watch.look(1_000, false, true).isEmpty())
        // A second drop while down keeps the first moment.
        watch.connection(3_000)
        assertTrue("4.9 s down: not yet", watch.look(5_400, false, true).isEmpty())
        assertEquals("5 s down: Your notes", listOf(AssistMessage.Offline(true)), watch.look(5_500, false, true))
        assertTrue("said once", watch.look(9_000, false, true).isEmpty())
        watch.connection(null)
        assertEquals(listOf(AssistMessage.Offline(false)), watch.look(10_000, false, true))
        assertFalse(watch.offline)
    }

    @Test
    fun `your notes keep the opening, the introduction, three stories with their one line, and five questions`() {
        val long = "x".repeat(700)
        val result = Json.parseToJsonElement(
            """{"opening":" Thanks for the time today. ","intro":"I build payment systems.","stories":[
            {"title":"Cut checkout time","situation":"Slow page","action":"Cached prices","result":"Two seconds faster"},
            {"title":"Moved to cards","situation":"Cash only"},
            {"title":"  "},
            {"title":"Hired a team","action":"Ran the interviews"},
            {"title":"Fourth story","result":"Cut"}],
            "ask_them":["What does success look like?","",1,"Who is on the team?","q3","q4","q5","q6","$long"]}"""
        ).jsonObject
        val notes = CallNotes.of(result)!!
        assertEquals("Thanks for the time today.", notes.opening)
        assertEquals("I build payment systems.", notes.intro)
        assertEquals(
            listOf(
                CallNotes.Story("Cut checkout time", "Two seconds faster"),
                CallNotes.Story("Moved to cards", "Cash only"),
                CallNotes.Story("Hired a team", "Ran the interviews")
            ),
            notes.stories
        )
        assertEquals(listOf("What does success look like?", "Who is on the team?", "q3", "q4", "q5"), notes.ask)
        val cut = CallNotes.of(Json.parseToJsonElement("""{"intro":"$long"}""").jsonObject)!!
        assertEquals(CallNotes.LINE_CHARS, cut.intro!!.length)
        assertNull("nothing to show", CallNotes.of(Json.parseToJsonElement("""{"summary":"x","stories":[]}""").jsonObject))
        assertNull(CallNotes.of(null))
    }

    @Test
    fun `a long line is cut whole letters, never half of one`() {
        val emoji = "😀".repeat(CallNotes.LINE_CHARS + 5)
        val notes = CallNotes.of(Json.parseToJsonElement("""{"opening":"$emoji"}""").jsonObject)!!
        assertEquals(CallNotes.LINE_CHARS, notes.opening!!.codePointCount(0, notes.opening!!.length))
    }

    @Test
    fun `check my setup hears the person after 600 ms voiced, ends after 1200, and tells quiet from nothing`() {
        val voice = SpeechConfig().voiceRms
        val heard = SetupTally()
        repeat(5) { heard.look(voice) }
        assertEquals("500 ms", SetupSide.Quiet, heard.me)
        heard.look(voice)
        assertEquals(SetupSide.Heard, heard.me)
        assertFalse(heard.enough)
        repeat(6) { heard.look(voice) }
        assertTrue(heard.enough)

        val quiet = SetupTally()
        repeat(50) { quiet.look(voice / 4) }
        assertEquals(SetupSide.Quiet, quiet.me)

        val nothing = SetupTally()
        repeat(50) { nothing.look(0f) }
        assertEquals(SetupSide.Nothing, nothing.me)
    }

    @Test
    fun `each look counts its own audio, a short last read too`() {
        val tally = SetupTally()
        tally.look(1f)
        tally.look(1f, ms = 40)
        assertEquals(140L, tally.meMs)
    }

    @Test
    fun `calls record the other side apart only with the helper on Android 14 and later`() {
        assertEquals(CallCapture.Ready, CallCapture.of(inBuild = true, sdk = 34, helperConnected = true))
        assertEquals(CallCapture.NeedsSetup, CallCapture.of(inBuild = true, sdk = 35, helperConnected = false))
        assertEquals(CallCapture.OneTrack, CallCapture.of(inBuild = true, sdk = 33, helperConnected = true))
        assertEquals("the Google Play build", CallCapture.OneTrack, CallCapture.of(inBuild = false, sdk = 35, helperConnected = false))
        assertTrue(SetupResult(SetupSide.Heard, CallCapture.Ready).ready)
        assertFalse(SetupResult(SetupSide.Heard, CallCapture.NeedsSetup).ready)
        assertFalse(SetupResult(SetupSide.Quiet, CallCapture.Ready).ready)
    }
}
