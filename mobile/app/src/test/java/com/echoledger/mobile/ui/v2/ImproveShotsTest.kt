package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onLast
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.NamedRef
import com.echoledger.mobile.data.TranscriptSummary
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.library.V2RecordingScreen
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.github.takahirom.roborazzi.captureScreenRoboImage
import java.io.File
import java.time.Instant
import kotlinx.coroutines.runBlocking
import org.junit.Before
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * Improve a transcript (RTX-01) on the recording page, drawn: the Improve sheet, "Improving transcript… 35%" with Cancel,
 * "Better transcript ready", the failure with Try again, and ⋯ › Versions; light, dark and Urdu dark, at the S25's size.
 * Each state waits for its words before it is drawn; the Roborazzi record task also writes them to
 * docs/v2/gate3/phone/improve.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w393dp-h852dp-hdpi")
class ImproveShotsTest : ScreenTest() {
    private val out =
        File(File(System.getProperty("screenshots.dir") ?: "build/screenshots").parentFile!!.parentFile, "v2/gate3/phone/improve")
    private val record = System.getProperty("roborazzi.test.record") == "true"

    private var dark by mutableStateOf(false)
    private var language by mutableStateOf(EchoLanguage.English)

    private val item = LibraryItem(
        id = ServerFixtures.SESSION_ID,
        sourceDevice = "phone",
        sourceDeviceLabel = "Pixel 9",
        sourceApp = "whatsapp",
        title = "Call with Acme",
        client = NamedRef("01JCLIENT0000000000000000A", "Acme Holdings"),
        startedAt = "2026-10-20T10:00:00+00:00",
        durationMs = 2_530_000,
        status = "completed",
        language = "ur",
        transcript = TranscriptSummary(
            finalStatus = "completed",
            finalTranscriptId = ServerFixtures.TRANSCRIPT_ID,
            finalLanguage = "ur",
            alternateTranscriptId = "01JRUN0000000000000000000B",
            alternateStatus = "completed"
        ),
        updatedAt = "2026-10-20T10:05:00+00:00"
    )

    @Before
    fun pair() {
        runBlocking { app.pairLocally(server) }
        server.on(
            "GET",
            "/api/transcripts/.+",
            FakeServer.json(200, ServerFixtures.transcript().trimEnd().removeSuffix("}") + ""","backup_engine":true}""")
        )
        server.on(
            "GET",
            "/api/sessions/${ServerFixtures.SESSION_ID}",
            FakeServer.json(200, ServerFixtures.sessionDetail(playbackUrl = null))
        )
        // The person's own recording: of one that was sent the page would say why it has no sound.
        val mine = ServerFixtures.libraryItem(ServerFixtures.SESSION_ID)
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(listOf(mine))))
        runBlocking { app.graph.library.refresh() }
        server.on(
            "GET",
            "/api/sessions/.+/versions",
            FakeServer.json(
                200,
                """{"versions":[{"transcript_id":"${ServerFixtures.TRANSCRIPT_ID}","current":true,"language":"ur","provider":"elevenlabs",
                "provider_label":"ElevenLabs","completed_at":"2026-12-11T10:05:00+00:00","kept_until":null},
                {"transcript_id":"01JRUN0000000000000000000B","current":false,"language":"ur","provider":"deepgram",
                "provider_label":"Deepgram","completed_at":"2026-12-10T09:00:00+00:00","kept_until":"2027-01-10T10:05:00+00:00"}]}"""
            )
        )
    }

    /** GET improve answers with [status] (null: no job yet), its estimate and Speakers; [run] and [previous] its transcripts. */
    private fun serveJob(
        status: String?,
        progress: Int = 0,
        run: String = "01JRUN0000000000000000000A",
        previous: String = ServerFixtures.TRANSCRIPT_ID
    ) {
        val ended = if (status == "done" || status == "failed") "\"${Instant.now()}\"" else "null"
        val job = status?.let {
            """{"id":"01JIMPROVE000000000000000A","session_id":"${ServerFixtures.SESSION_ID}","status":"$it","progress":$progress,
            "language":"ur","speakers":null,"minutes":43,"transcript_id":"$run",
            "previous_transcript_id":"$previous","error_code":null,
            "started_at":"2026-12-11T10:00:00+00:00","finished_at":$ended}"""
        } ?: "null"
        server.on(
            "GET",
            "/api/sessions/.+/improve",
            FakeServer.json(200, """{"job":$job,"estimate_minutes":43,"speakers_supported":true}""")
        )
    }

    private fun page() = show {
        EchoV2Theme(darkTheme = dark, language = language) {
            CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                Box(Modifier.fillMaxSize()) { V2RecordingScreen(vm, item, onBack = {}) }
            }
        }
    }

    private fun press(words: String) {
        val node = compose.onAllNodes((hasText(words) or hasContentDescription(words)) and hasClickAction()).onLast()
        runCatching { node.performScrollTo() }
        node.performClick()
        compose.waitForIdle()
    }

    private fun awaitText(words: String) = pumpUntil("\"$words\"", 20_000) {
        compose.waitForIdle()
        compose.onAllNodesWithText(words, substring = true).fetchSemanticsNodes().isNotEmpty()
    }

    private val variants = listOf(
        Triple(EchoLanguage.English, false, "light-en"),
        Triple(EchoLanguage.English, true, "dark-en"),
        Triple(EchoLanguage.Urdu, true, "dark-ur")
    )

    /** Draws [name] in each variant once [english] or [urdu] (words of the state) is on screen. */
    private fun shoot(name: String, english: String, urdu: String) {
        for ((l, d, variant) in variants) {
            language = l
            dark = d
            compose.waitForIdle()
            awaitText(if (l == EchoLanguage.Urdu) urdu else english)
            if (record) {
                out.mkdirs()
                captureScreenRoboImage(File(out, "$name-$variant.png").path)
            }
        }
    }

    @Test
    fun theImproveSheet() {
        serveJob(null)
        page()
        awaitText("This is a quick transcript.")
        press("Improve")
        shoot("sheet", "Uses about 43 min of your plan", "3 یا زیادہ")
    }

    @Test
    fun whileItRuns() {
        serveJob("running", 35)
        page()
        shoot("running", "Improving transcript… 35%", "35%")
    }

    @Test
    fun whenItIsDone() {
        // Said over the better transcript: the transcript is its run (no longer a quick one).
        serveJob("done", 100, run = ServerFixtures.TRANSCRIPT_ID, previous = "01JRUN0000000000000000000B")
        server.on("GET", "/api/transcripts/.+", FakeServer.json(200, ServerFixtures.transcript()))
        page()
        shoot("done", "Better transcript ready", "بہتر ٹرانسکرپٹ تیار ہے")
    }

    @Test
    fun whenItFailed() {
        serveJob("failed", 40)
        page()
        shoot("failed", "Your current transcript is safe.", "آپ کا موجودہ ٹرانسکرپٹ محفوظ ہے")
    }

    @Test
    fun theVersions() {
        // After an Improve: the transcript is its run (no longer a quick one); the quick one is kept 30 days.
        serveJob("done", 100, run = ServerFixtures.TRANSCRIPT_ID, previous = "01JRUN0000000000000000000B")
        server.on("GET", "/api/transcripts/.+", FakeServer.json(200, ServerFixtures.transcript()))
        page()
        awaitText("Better transcript ready")
        press("More")
        press("Versions")
        shoot("versions", "Improved · 11 Dec", "ورژن استعمال کریں")
    }
}
