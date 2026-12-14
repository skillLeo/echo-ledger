package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.layout.Column
import androidx.compose.ui.test.onAllNodesWithText
import com.echoledger.mobile.core.StorageRules
import com.echoledger.mobile.data.StorageInfoDto
import com.echoledger.mobile.net.StorageWatch
import com.echoledger.mobile.overlay.PillView
import com.echoledger.mobile.recording.PillEvent
import com.echoledger.mobile.recording.PillMachine
import com.echoledger.mobile.recording.PillState
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.ui.v2.shell.RecordSheetActions
import com.echoledger.mobile.ui.v2.shell.RecordSheetState
import com.echoledger.mobile.ui.v2.shell.V2RecordSheetBody
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** Record and the recording pill say "Storage almost full" at urgent and "Storage full" while calls are still recorded. */
class StorageRecordNoteTest : ScreenTest() {
    private val gb = StorageRules.GB

    private fun info(level: String, days: Int = 7) =
        StorageInfoDto(usedBytes = 2 * gb, totalBytes = 2 * gb, level = level, fullDeviceDays = days)

    private fun has(words: String) = compose.onAllNodesWithText(words, substring = true).fetchSemanticsNodes().isNotEmpty()

    @Test
    fun `the words follow the storage this phone knows`() {
        assertNull(StorageWatch.recordNote(app))
        StorageWatch.take(app, info("warning"))
        assertNull(StorageWatch.recordNote(app))
        StorageWatch.take(app, info("urgent"))
        assertEquals("Storage almost full", StorageWatch.recordNote(app))
        StorageWatch.take(app, info("full"))
        assertEquals("Storage full", StorageWatch.recordNote(app))
    }

    @Test
    fun `the pill carries them for the whole recording and shows them`() {
        val state = PillMachine.reduce(PillState(), PillEvent.Storage("Storage full")).first
        assertEquals("Storage full", state.storage)
        show { EchoV2Theme(darkTheme = false) { PillView(state) } }
        compose.waitForIdle()
        assertTrue(has("Storage full"))
    }

    @Test
    fun `the Record sheet says it under Record now`() {
        val actions = RecordSheetActions({}, {}, {}, {}, {}, {}, {})
        show {
            EchoV2Theme(darkTheme = false) {
                Column { V2RecordSheetBody(RecordSheetState(false, false, null, storage = "Storage almost full"), actions, {}) }
            }
        }
        compose.waitForIdle()
        assertTrue(has("Storage almost full"))
    }
}
