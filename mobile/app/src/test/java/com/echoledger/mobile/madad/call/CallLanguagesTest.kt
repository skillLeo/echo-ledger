package com.echoledger.mobile.madad.call

import com.echoledger.mobile.madad.ear.EarLanguages
import com.echoledger.mobile.madad.ear.SideLanguages
import com.echoledger.mobile.madad.keeper.Recorded
import org.junit.Assert.assertEquals
import org.junit.Test

class CallLanguagesTest {
    private fun asked(reads: String, speaks: String?, picked: Boolean) = languagesOf(
        Recorded(paused = false, captions = "on", app = null, reads = reads, speaks = speaks, with = null, picked = picked)
    )

    /** The computer's rule too (`ours` in hearing/app.rs). It is for the engine: the server is told that nobody listens for it. */
    @Test
    fun `what our user speaks is known only when they read the language of the call`() {
        fun ours(reads: String, speaks: String?) = oursOf(Recorded(false, "on", null, reads, speaks, null, picked = true))
        assertEquals("en", ours("en", "en"))
        assertEquals(null, ours("ur", "en"))
        assertEquals(null, ours("ur", null))
    }

    /** One that is left out could be any language, and a call in it would be opened with the last of ours. */
    @Test
    fun `a language that nobody translates is named to the server too`() {
        for (named in listOf("en", "ar", "ur", "fr", "ar-AE", "ur-Latn-PK", "es-419")) assertEquals(named, inTicket(named))
        for (none in listOf(null, "", "auto", "ur+en", "Arabic", "ar_AE", "x")) assertEquals(none, null, inTicket(none))
    }

    private fun side(speaks: String?, chosen: Boolean, into: String) = SideLanguages(speaks, chosen, into)

    /** The computer's rows (desktop/src-tauri/src/hearing/app.rs): the two must ask for the same. */
    @Test
    fun `each side is translated into what the record shows it in`() {
        // Our user reads Urdu and picked Arabic for the call: nobody knows what they speak themselves.
        assertEquals(EarLanguages(side(null, false, "ar"), side("ar", true, "ur")), asked("ur", "ar", picked = true))
        // The same from the settings for all recordings: a hint, other words are heard too.
        assertEquals(EarLanguages(side(null, false, "ar"), side("ar", false, "ur")), asked("ur", "ar", picked = false))
        assertEquals(EarLanguages(side("en", true, "en"), side("en", true, "en")), asked("en", "en", picked = true))
        // Nobody knows theirs: a line in another language than our user's is shown in that one, on both sides.
        assertEquals(EarLanguages(side(null, false, "ur"), side(null, false, "ur")), asked("ur", null, picked = false))
        assertEquals("set back to every language", EarLanguages(side(null, false, "en"), side(null, false, "en")), asked("en", null, true))
        // The engine's own translations are never in French, and never said to be.
        assertEquals(null, asked("ur", "fr", picked = true))
        assertEquals(null, asked("fr", "ur", picked = true))
    }
}
