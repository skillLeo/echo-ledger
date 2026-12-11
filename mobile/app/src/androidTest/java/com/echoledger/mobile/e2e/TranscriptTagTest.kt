package com.echoledger.mobile.e2e

import androidx.activity.ComponentActivity
import androidx.activity.compose.setContent
import androidx.compose.foundation.layout.Column
import androidx.compose.material3.Text
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.testTagsAsResourceId
import androidx.test.core.app.ActivityScenario
import androidx.test.ext.junit.runners.AndroidJUnit4
import com.echoledger.mobile.e2e.support.Shell
import com.echoledger.mobile.e2e.support.Ui
import com.echoledger.mobile.ui.TRANSCRIPT_TAG
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith

/**
 * The device tests find a recording's transcript by its tag, not its words (RTX-01: "Final transcript" is gone), as the
 * recording pages mark it: the tag reaches UiAutomator as a resource id. Needs no test backend.
 */
@RunWith(AndroidJUnit4::class)
class TranscriptTagTest {
    @Test
    fun theTranscriptIsFoundByItsTagAsTheRecordingPagesMarkIt() {
        // A freshly booted device may be asleep or locked, as E2eWorld prepares it.
        Shell.run("svc power stayon true")
        Ui.device.wakeUp()
        Shell.run("wm dismiss-keyguard")
        ActivityScenario.launch(ComponentActivity::class.java).use { scenario ->
            scenario.onActivity { activity ->
                activity.setContent {
                    Column(Modifier.semantics { testTagsAsResourceId = true }.testTag(TRANSCRIPT_TAG)) {
                        Text("Hello there.")
                    }
                }
            }
            Ui.awaitTag(TRANSCRIPT_TAG)
            assertTrue(Ui.hasTag(TRANSCRIPT_TAG))
            assertTrue(Ui.has("Hello there."))
            assertFalse(Ui.has("Final transcript"))
        }
    }
}
