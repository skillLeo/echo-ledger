package com.echoledger.mobile.ui.v2

import androidx.compose.material3.Text
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.printToString
import com.echoledger.mobile.R
import com.echoledger.mobile.core.PlanState
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.LimitDto
import com.echoledger.mobile.data.NamedRef
import com.echoledger.mobile.data.SegmentDto
import com.echoledger.mobile.data.TranscriptSummary
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.library.RecordingHead
import com.echoledger.mobile.ui.v2.library.TranscriptState
import com.echoledger.mobile.ui.v2.library.V2RecordingContent
import com.echoledger.mobile.ui.v2.shell.ClassicScreens
import com.echoledger.mobile.ui.v2.shell.EchoV2Shell
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.UiFlags
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.github.takahirom.roborazzi.captureScreenRoboImage
import java.io.File
import java.time.OffsetDateTime
import java.time.ZoneOffset
import kotlinx.coroutines.runBlocking
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * The Google Play phone screenshots (docs/LAUNCH.md 5.4): 1,080 × 1,920 px (360 × 640 dp at xxhdpi), the light theme,
 * English, with invented sample content only (no real person). The Library, a recording's transcript, Projects and
 * Settings, written to docs/store/assets/play/phone-<n>-<scene>.png when recording
 * (`./gradlew :app:recordRoborazziFullDebug --tests '*StoreShotsTest*'`); desktop/scripts/storeKit.mjs then drops their
 * alpha channel and checks every Play rule.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w360dp-h640dp-xxhdpi")
class StoreShotsTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots").parentFile!!.parentFile, "store/assets/play")
    private val record = System.getProperty("roborazzi.test.record") == "true"

    private val classic = ClassicScreens(
        home = { Text("") },
        library = { Text("") },
        live = { Text("") },
        ask = { Text("") },
        settings = { Text("") },
        upgrade = {}
    )
    private val v2 = UiFlags(
        mapOf(
            "ui_v2.shell" to true,
            "ui_v2.library" to true,
            "ui_v2.live" to true,
            "ui_v2.ask" to true,
            "ui_v2.settings" to true
        )
    )

    private fun sample(name: String) = File("../../docs/api-samples/$name.json").readText()
    private fun words(id: Int) = V2Testing.resources(EchoLanguage.English).getString(id)
    private fun seen(text: String) = compose.onAllNodes(hasText(text, substring = true)).fetchSemanticsNodes().isNotEmpty()

    /** Waits for [condition]; when it never comes, says what the screen showed instead. */
    private fun waitFor(what: String, condition: () -> Boolean) {
        runCatching { pumpUntil(what, condition = condition) }.onFailure {
            println("StoreShotsTest: no $what on\n" + compose.onRoot(useUnmergedTree = true).printToString())
            throw it
        }
    }

    private fun shoot(name: String) {
        compose.waitForIdle()
        if (record) captureScreenRoboImage(File(out, "$name.png").path)
    }

    /** A morning's calls, meetings and notes: made-up companies and words, as the review account shows. */
    private fun seed() {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        server.on("GET", "/api/account", FakeServer.json(200, sample("account").replace("\"language\": \"en\"", "\"language\": null")))
        server.on("GET", "/api/account/security", FakeServer.json(200, sample("account_security")))
        server.on("GET", "/api/clients", FakeServer.json(200, sample("clients")))
        server.on(
            "GET",
            "/api/storage",
            FakeServer.json(200, """{"recordings_bytes": 1500000000, "recordings_count": 12, "retention_days": 30}""")
        )
        server.on("GET", "/api/activity", FakeServer.json(200, """{"data": [], "unread_count": 0}"""))
        server.on("GET", "/api/library/views", FakeServer.json(200, """{"folders":{"imported":2,"shared":1}}"""))
        val today = OffsetDateTime.now().withHour(9).withMinute(30).withSecond(0).withNano(0)
        fun at(daysAgo: Long, hour: Int) = today.minusDays(daysAgo).withHour(hour).toString()
        server.on(
            "GET",
            "/api/library",
            FakeServer.json(
                200,
                ServerFixtures.libraryPage(
                    listOf(
                        ServerFixtures.libraryItem(
                            "01JA",
                            title = "Invoice questions",
                            startedAt = at(0, 11),
                            preview = "The second half is due on the 30th."
                        )
                            .lasting(742_000),
                        ServerFixtures.libraryItem(
                            "01JB",
                            title = "Weekly sync",
                            sourceApp = "zoom",
                            startedAt = at(0, 9),
                            preview = "Let us go over the roadmap for the next quarter.",
                            client = "Northwind"
                        ).lasting(1_934_000),
                        ServerFixtures.libraryItem(
                            "01JC",
                            title = "Shop ideas",
                            sourceApp = "voice_note",
                            startedAt = at(1, 18),
                            preview = "Bigger windows, and samples by the door.",
                            client = null
                        ).lasting(96_000),
                        ServerFixtures.libraryItem(
                            "01JD",
                            title = "Design check-in",
                            sourceApp = "google_meet",
                            startedAt = at(1, 15),
                            preview = "The new logo goes on the packaging first.",
                            client = "Aria Studio"
                        ).lasting(1_508_000),
                        ServerFixtures.libraryItem(
                            "01JE",
                            title = "Contract review",
                            sourceApp = "whatsapp",
                            startedAt = at(2, 14),
                            preview = "Clause seven needs a change before we sign.",
                            client = "Acme Holdings"
                        ).lasting(1_127_000),
                        ServerFixtures.libraryItem(
                            "01JF",
                            title = "Shipment dates",
                            sourceApp = "whatsapp",
                            startedAt = at(3, 12),
                            preview = "The cargo leaves on Monday morning.",
                            client = "Zed Logistics"
                        ).lasting(305_000)
                    )
                )
            )
        )
        runBlocking {
            app.graph.library.refresh()
            app.graph.settings.update {
                val limits = mapOf(
                    "monthly_minutes" to LimitDto(300, 120),
                    "storage_bytes" to LimitDto(5_000_000_000, 1_500_000_000),
                    "devices" to LimitDto(5, 2)
                )
                val plan = PlanState(name = "Pro", key = "pro", usedMinutes = 120, monthlyMinutes = 300, limits = limits)
                it.copy(setupCardHidden = true, recordHintDone = true, plan = plan)
            }
        }
    }

    /** A library row's length (the fixture gives every row 42:10). */
    private fun String.lasting(ms: Long) = replace("\"duration_ms\":2530000", "\"duration_ms\":$ms")

    private fun shell() = show {
        EchoV2Shell(vm, v2, darkTheme = false, classic = classic, onSwitchToClassic = {}, language = EchoLanguage.English)
    }

    private val call = LibraryItem(
        id = "01JA",
        clientRef = "rec-local",
        sourceDevice = "phone",
        sourceApp = "whatsapp",
        title = "Invoice questions",
        client = NamedRef("01JCLIENT0000000000000000A", "Acme Holdings"),
        // The page draws the time in UTC on the test machine: 11:30, as the Library's row.
        startedAt = OffsetDateTime.now(ZoneOffset.UTC).withHour(11).withMinute(30).withSecond(0).withNano(0).toString(),
        durationMs = 742_000,
        status = "completed",
        transcript = TranscriptSummary(finalStatus = "completed", finalTranscriptId = "01JTRANSCRIPT", finalLanguage = "en"),
        updatedAt = OffsetDateTime.now().toString()
    )

    private val lines = listOf(
        "Thanks for calling. Shall we go over the March invoice?",
        "Yes, please. We paid the first half last week.",
        "Great, I can see it. The second half is due on the 30th.",
        "Could we move it to the 5th? Our shipment is a few days late.",
        "That works. I'll send a new invoice with the 5th on it today.",
        "Thank you. Please copy our accounts team on the email.",
        "Of course. Anything else before Friday's delivery?",
        "Only the packing list. Could you send it with the invoice?"
    ).mapIndexed { i, text ->
        SegmentDto(
            channel = 1 + i % 2,
            speaker = if (i % 2 == 0) "Me" else "Client",
            startMs = 14_000L * i,
            endMs = 14_000L * i + 12_000,
            text = text
        )
    }

    @Test
    fun theStoreScreenshots() {
        seed()
        // The projects (Acme Holdings, Nova Clinics) come with the view model's refresh.
        vm.refresh()
        waitFor("the projects") { vm.clients.value.isNotEmpty() }
        shell()
        waitFor("the Library's rows") { seen("Weekly sync") }
        // Calls recording needs the phone's own setup (not on a test machine): its warning is put away with its ×, as
        // a person may, so the picture is the Library itself.
        val close = hasContentDescription(words(R.string.v2_lib_server_close)) and hasClickAction()
        if (compose.onAllNodes(close).fetchSemanticsNodes().isNotEmpty()) compose.onAllNodes(close).onFirst().performClick()
        waitFor("the Library without a warning") { !seen("set up yet") }
        shoot("phone-1-library")

        compose.onAllNodes(hasText(words(R.string.v2_nav_projects)) and hasClickAction()).onFirst().performClick()
        waitFor("Projects' folders") { seen("Folders") }
        waitFor("Projects' projects") { seen("Acme Holdings") }
        shoot("phone-3-projects")

        // The account sheet › Settings (every avatar opens the account sheet).
        compose.onAllNodes(
            hasContentDescription(words(R.string.v2_account), substring = true) and hasClickAction()
        ).onFirst().performClick()
        compose.waitForIdle()
        compose.onAllNodes(hasText(words(R.string.v2_settings))).onFirst().performClick()
        waitFor("the profile card") { seen("Sample Owner") && seen(words(R.string.v2_set_group_recording)) }
        shoot("phone-4-settings")
    }

    @Test
    fun theTranscriptScreenshot() {
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    V2RecordingContent(
                        item = call,
                        transcript = TranscriptState.Lines(lines),
                        positionMs = 42_000,
                        durationMs = 742_000,
                        playing = false,
                        speed = 1f,
                        onPlayPause = {},
                        onSeek = {},
                        onSpeed = {},
                        onShare = {},
                        onDelete = {},
                        onRetry = {},
                        onBack = {},
                        onCopy = {},
                        onMore = {},
                        head = RecordingHead(device = "Galaxy S25")
                    )
                }
            }
        }
        waitFor("the transcript") { seen("March invoice") }
        shoot("phone-2-recording")
    }
}
