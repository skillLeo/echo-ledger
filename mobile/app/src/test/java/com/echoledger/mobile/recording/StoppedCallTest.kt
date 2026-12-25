package com.echoledger.mobile.recording

import android.media.AudioManager
import com.echoledger.mobile.core.AfterCallCheck
import com.echoledger.mobile.core.SourceApp
import com.echoledger.mobile.recording.StoppedCall.Mark
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** When a call whose recording was ended by hand is over, and which call it is (BW-165). */
class StoppedCallTest {
    private val mark = Mark("whatsapp")
    private val quiet = AudioManager.MODE_NORMAL

    @Test
    fun `it is over once the phone was in no call for two seconds`() {
        val first = StoppedCall.look(mark, quiet, nowMs = 10_000)
        assertEquals(mark.copy(quietSinceMs = 10_000), first)
        assertEquals("the first quiet look counts", first, StoppedCall.look(first!!, quiet, nowMs = 11_999))
        assertNull(StoppedCall.look(first, quiet, nowMs = 12_000))
        assertNull("the next call has begun meanwhile", StoppedCall.look(first, AudioManager.MODE_IN_COMMUNICATION, nowMs = 60_000))
    }

    @Test
    fun `a short gap or another call that rings does not end it`() {
        val gap = StoppedCall.look(mark, quiet, nowMs = 10_000)!!
        assertEquals(mark, StoppedCall.look(gap, AudioManager.MODE_IN_COMMUNICATION, nowMs = 11_000))
        for (mode in listOf(AudioManager.MODE_RINGTONE, AudioManager.MODE_IN_CALL, AudioManager.MODE_CALL_SCREENING)) {
            assertEquals("mode $mode", mark, StoppedCall.look(mark, mode, nowMs = 3_600_000))
        }
    }

    @Test
    fun `a call in another app is another call`() {
        assertTrue(StoppedCall.same(mark, SourceApp.WHATSAPP))
        assertTrue("WhatsApp and its Business app are taken for each other", StoppedCall.same(mark, SourceApp.WHATSAPP_BUSINESS))
        assertTrue("an app nobody can name", StoppedCall.same(mark, SourceApp.OTHER))
        assertTrue(StoppedCall.same(Mark("other"), SourceApp.ZOOM))
        assertFalse(StoppedCall.same(mark, SourceApp.PHONE_CALL))
        assertFalse(StoppedCall.same(Mark("phone_call"), SourceApp.WHATSAPP))
    }

    @Test
    fun `a backup start takes a new id once a recording has begun under the call's own`() {
        assertEquals("c1", AfterCallCheck.backupId("c1", begun = setOf("c0")))
        assertNotEquals("c1", AfterCallCheck.backupId("c1", begun = setOf("c0", "c1")))
    }
}
