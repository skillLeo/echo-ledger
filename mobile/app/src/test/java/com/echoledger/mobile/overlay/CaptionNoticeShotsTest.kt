package com.echoledger.mobile.overlay

import android.app.Application
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.material3.Surface
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.test.junit4.createComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.unit.dp
import androidx.test.core.app.ApplicationProvider
import com.echoledger.mobile.R
import com.echoledger.mobile.data.CaptionStyle
import com.echoledger.mobile.net.CaptionTokens
import com.echoledger.mobile.ui.EchoLedgerTheme
import com.echoledger.mobile.ui.LiveTranscript
import com.github.takahirom.roborazzi.captureRoboImage
import java.io.File
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * The server queuing a caption start (429 streaming_busy) or a busy provider (CA-A9), live captions that lost their
 * stream, and captions unavailable for now, are calm: "Starting…", "Captions paused · reconnecting" and the unavailable
 * line are drawn muted in the caption bubble and in the Live view, light and dark, never in the warning colour, in
 * English and in Urdu (right to left). Recorded to docs/design/screens/phone/pill-05/
 * (`-Proborazzi.test.record=true`); a plain run renders them.
 */
@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w393dp-h852dp-hdpi", application = Application::class)
class CaptionNoticeShotsTest {
    @get:Rule
    val compose = createComposeRule()

    private val outDir = File(System.getProperty("screenshots.dir") ?: "build/screenshots", "phone/pill-05")

    private var theme by mutableStateOf("light")
    private var feed by mutableStateOf(CaptionFeed())
    private var where by mutableStateOf("panel")

    @Test
    fun `Starting, paused and unavailable for now are muted in the caption bubble and the Live view, light and dark`() {
        shots(suffix = "")
    }

    @Test
    @Config(qualifiers = "ur-ldrtl-w393dp-h852dp-hdpi")
    fun `the same lines in Urdu, right to left`() {
        shots(suffix = "-ur")
        compose.onNodeWithText("کیپشنز ابھی دستیاب نہیں۔ آپ کی ریکارڈنگ محفوظ ہے۔", substring = true).assertExists()
    }

    @Test
    fun `live captions refused for the plan name the plan with See plans in the caption bubble, light and dark`() {
        planShots(suffix = "")
    }

    @Test
    @Config(qualifiers = "ur-ldrtl-w393dp-h852dp-hdpi")
    fun `the plan line and See plans in Urdu, right to left`() {
        planShots(suffix = "-ur")
        compose.onNodeWithText("پلان دیکھیں").assertExists()
    }

    private fun planShots(suffix: String) {
        val words = ApplicationProvider.getApplicationContext<Application>().resources
        val refused = CaptionTokens.Outcome.Refused(CaptionTokens.Why.NOT_IN_PLAN, null, "pro")
        feed = CaptionRefusal.feed(CaptionFeed(), refused, words, emptyList())
        compose.setContent {
            EchoLedgerTheme(themeMode = theme) {
                Surface {
                    Box(Modifier.testTag("shot").width(393.dp).padding(16.dp)) {
                        CaptionPanelBody(feed, "EN", CaptionStyle(), 240.dp, false, { _, _ -> }, {}, {})
                    }
                }
            }
        }
        for (t in listOf("light", "dark")) {
            theme = t
            compose.waitForIdle()
            compose.onNodeWithTag("shot").captureRoboImage(File(outDir, "caption-panel-plan-$t$suffix.png"))
        }
    }

    private fun shots(suffix: String) {
        val words = ApplicationProvider.getApplicationContext<Application>().resources
        val feeds = listOf(
            "starting" to CaptionFeed(notice = words.getString(R.string.v2_cap_notice_starting), calm = true),
            "reconnecting" to CaptionFeed(notice = words.getString(R.string.v2_cap_notice_reconnecting), calm = true),
            "unavailable" to CaptionFeed(notice = words.getString(R.string.v2_cap_notice_unavailable), calm = true)
        )
        compose.setContent {
            EchoLedgerTheme(themeMode = theme) {
                Surface {
                    Box(Modifier.testTag("shot").width(393.dp).padding(16.dp)) {
                        if (where == "panel") {
                            CaptionPanelBody(feed, "EN", CaptionStyle(), 240.dp, false, { _, _ -> }, {}, {})
                        } else {
                            LiveTranscript(feed, captionsOn = true)
                        }
                    }
                }
            }
        }
        for (t in listOf("light", "dark")) {
            for ((name, f) in feeds) {
                for (w in listOf("panel", "live")) {
                    theme = t
                    feed = f
                    where = w
                    compose.waitForIdle()
                    val file = if (w == "panel") "caption-panel-$name-$t$suffix.png" else "live-view-$name-$t$suffix.png"
                    compose.onNodeWithTag("shot").captureRoboImage(File(outDir, file))
                }
            }
        }
    }
}
