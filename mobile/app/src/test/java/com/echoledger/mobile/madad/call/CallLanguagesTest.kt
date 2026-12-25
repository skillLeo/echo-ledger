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
