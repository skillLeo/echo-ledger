package com.echoledger.mobile.ui.v2

import android.graphics.Bitmap
import android.graphics.Canvas
import android.graphics.Color
import android.graphics.Paint
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Surface
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import com.echoledger.mobile.R
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.NamedRef
import com.echoledger.mobile.data.TranscriptSummary
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.awaitAppIcons
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.EchoLedgerTheme
import com.echoledger.mobile.ui.SessionScreen
import com.echoledger.mobile.ui.v2.components.EchoToastHost
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.library.V2RecordingScreen
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.util.FixedClockRule
import java.io.File
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * The recording page, classic | v2 side by side (parity plan 1 and 8): the page, the ⋮ menu, Export, Copy and each tab,
 * light and dark, English and Urdu. Classic has no Urdu screen, so its half is English in the Urdu pictures too. Each
 * picture is checked to have drawn both halves; the Roborazzi record task also writes them to
 * docs/v2/gate3/phone/recording-parity.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w393dp-h852dp-hdpi")
class RecordingParityShotsTest : ScreenTest() {
    private val outDir =
        File(File(System.getProperty("screenshots.dir") ?: "build/screenshots").parentFile!!.parentFile, "v2/gate3/phone/recording-parity")
    private val record = System.getProperty("roborazzi.test.record") == "true"

    private var classic by mutableStateOf(true)
    private var open by mutableStateOf(true)
    private var dark by mutableStateOf(false)
    private var language by mutableStateOf(EchoLanguage.English)

    /** The call's date shows the same on every day the test runs. */
    @get:Rule
    val clock = FixedClockRule()

    @Before
    fun pair() {
        runBlocking { app.pairLocally(server) }
        server.on(
            "GET",
            "/api/transcripts/.+",
            FakeServer.json(
                200,
                ServerFixtures.transcript().trimEnd().removeSuffix("}") +
                    ""","views":{"available":["roman","english"],"status":"ready","default":"original"}}"""
            )
        )
        server.on(
            "GET",
            "/api/sessions/${ServerFixtures.SESSION_ID}",
            FakeServer.json(
                200,
                ServerFixtures.sessionDetail(playbackUrl = null).trimEnd().removeSuffix("}") +
                    ""","markers":[{"id":"m1","at_ms":12400,"tag":"Price"}]}"""
            )
        )
        // The person's own recording: of one that was sent the page would say why it has no sound.
        val mine = ServerFixtures.libraryItem(ServerFixtures.SESSION_ID)
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(listOf(mine))))
        runBlocking { app.graph.library.refresh() }
        server.on("DELETE", "/api/sessions/.+", FakeServer.empty(204))
    }

    private var item = LibraryItem(
        id = ServerFixtures.SESSION_ID,
        sourceDevice = "phone",
        sourceDeviceLabel = "Pixel 9",
        sourceApp = "whatsapp",
        title = "Call with Acme",
        client = NamedRef("01JCLIENT0000000000000000A", "Acme Holdings"),
        startedAt = "2026-10-20T10:00:00+00:00",
        durationMs = 2_530_000,
        status = "completed",
        transcript = TranscriptSummary(finalStatus = "completed", finalTranscriptId = ServerFixtures.TRANSCRIPT_ID, finalLanguage = "en"),
        updatedAt = "2026-10-20T10:05:00+00:00",
        labels = listOf("pricing"),
        markerCount = 1
    )

    private fun page() = show {
        if (classic) {
            EchoLedgerTheme(themeMode = if (dark) "dark" else "light") {
                Surface(Modifier.fillMaxSize(), color = MaterialTheme.colorScheme.background) { SessionScreen(vm, item, onBack = {}) }
            }
        } else {
            EchoV2Theme(darkTheme = dark, language = language) {
                val toasts = rememberEchoToastState()
                CompositionLocalProvider(LocalEchoToasts provides toasts) {
                    // As the shell: Back shows the Library, and the toast sits at the bottom over whatever is open.
                    Box(Modifier.fillMaxSize()) {
                        if (open) {
                            V2RecordingScreen(vm, item, onBack = { open = false })
                        } else {
                            com.echoledger.mobile.ui.v2.library.V2LibraryScreen(vm, "AS", onOpen = {}, onTrash = {}, onAccount = {})
                        }
                        EchoToastHost(toasts, Modifier.align(androidx.compose.ui.Alignment.BottomCenter))
                    }
                }
            }
        }
    }

    private fun press(words: String) {
        val node = compose.onAllNodes((hasText(words) or hasContentDescription(words)) and hasClickAction()).onFirst()
        runCatching { node.performScrollTo() }
        node.performClick()
        compose.waitForIdle()
    }

    private fun awaitText(words: String) = pumpUntil("\"$words\"", 20_000) {
        compose.onAllNodesWithText(words, substring = true).fetchSemanticsNodes().isNotEmpty()
    }

    /** Every window on screen (the page, and a menu, sheet or dialog over it), as Android draws them. */
    private fun screen(name: String): Bitmap? {
        awaitAppIcons()
        compose.waitForIdle()
        if (!record) return null
        val file = File(tmp, "$name.png")
        com.github.takahirom.roborazzi.captureScreenRoboImage(file)
        return android.graphics.BitmapFactory.decodeFile(file.absolutePath)
    }

    private val tmp = File("build/recording-parity-tmp")

    /** Classic | v2 on one picture, each half on its own background; both must have drawn. */
    private fun sideBySide(name: String, left: Bitmap?, right: Bitmap?) {
        if (left == null || right == null) return
        assertTrue("$name: classic drew nothing", distinct(left) > 2)
        assertTrue("$name: v2 drew nothing", distinct(right) > 2)
        val gap = 24
        val out = Bitmap.createBitmap(left.width + gap + right.width, maxOf(left.height, right.height), Bitmap.Config.ARGB_8888)
        Canvas(out).apply {
            drawColor(if (dark) Color.rgb(40, 40, 40) else Color.rgb(220, 220, 220))
            drawBitmap(left, 0f, 0f, Paint())
            drawBitmap(right, (left.width + gap).toFloat(), 0f, Paint())
        }
        if (!record) return
        outDir.mkdirs()
        val file = File(outDir, "$name-${if (dark) "dark" else "light"}-${if (language == EchoLanguage.Urdu) "ur" else "en"}.png")
        file.outputStream().use { out.compress(Bitmap.CompressFormat.PNG, 100, it) }
    }

    private fun distinct(bitmap: Bitmap): Int {
        val seen = HashSet<Int>()
        for (y in 0 until bitmap.height step 16) for (x in 0 until bitmap.width step 16) seen += bitmap.getPixel(x, y)
        return seen.size
    }

    /** One view: classic after [classicSteps], v2 after [v2Steps]. */
    private var shown = false

    /** The words each half waits for before its steps (the transcript's first line, or a state's). */
    private var ready = "Hi, thanks for calling."
    private var readyV2: String? = null

    /**
     * The parts each half loads after the transcript, waited for so a picture never catches the page half loaded: the
     * call's marker (with the call's details), and classic's call notes (only under a finished transcript).
     */
    private val marker = "0:12 Price"
    private var classicNotes = true

    private fun view(name: String, classicSteps: () -> Unit, v2Steps: () -> Unit) {
        classic = true
        if (!shown) {
            page()
            shown = true
        }
        awaitText(ready)
        awaitText(marker)
        if (classicNotes) awaitText("Write call notes")
        classicSteps()
        val left = screen("classic")
        classic = false
        open = true
        compose.waitForIdle()
        awaitText(readyV2 ?: ready)
        awaitText(marker)
        v2Steps()
        sideBySide(name, left, screen("v2"))
    }

    private fun everyVariant(name: String, classicSteps: () -> Unit, v2Steps: () -> Unit) {
        for (l in EchoLanguage.entries) {
            for (d in listOf(false, true)) {
                language = l
                dark = d
                view(name, classicSteps, v2Steps)
            }
        }
    }

    private val urdu get() = language == EchoLanguage.Urdu

    // Classic loads its call notes after the transcript; the picture waits for them so it shows the whole page.
    @Test
    fun thePage() = everyVariant("page", { awaitText("Write call notes") }, {})

    @Test
    fun theMoreMenu() = everyVariant("more-menu", { press("More") }, { press(if (urdu) "مزید" else "More") })

    @Test
    fun theExportMenu() = everyVariant("export-menu", { press("Export") }, {
        press(if (urdu) "مزید" else "More")
        press(if (urdu) "ایکسپورٹ" else "Export")
    })

    @Test
    fun theCopyMenu() = everyVariant("copy-menu", {}, { press(if (urdu) "کاپی کے مزید طریقے" else "More ways to copy") })

    @Test
    fun theTabs() {
        for ((name, en, ur) in listOf(
            Triple("summary", "Summary", "خلاصہ"),
            Triple("moments", "Moments", "لمحات"),
            Triple("details", "Details", "تفصیلات")
        )) {
            everyVariant("tab-$name", {}, {
                press(if (urdu) ur else en)
                // The summary's call notes load once the tab opens.
                if (name == "summary") awaitText(V2Testing.resources(language).getString(R.string.v2_rec_write_notes))
            })
        }
    }

    private fun transcript(json: String) = server.on("GET", "/api/transcripts/.+", FakeServer.json(200, json))

    private fun failed(code: String) = ServerFixtures.transcript(status = "failed", errorCode = code, segments = "[]")

    @Test
    fun noAudio() {
        item = item.copy(transcript = item.transcript!!.copy(finalStatus = "failed"))
        transcript(failed("no_audio"))
        ready = "Nothing was heard"
        classicNotes = false
        readyV2 = if (urdu) "کوئی آواز نہیں" else "Nothing was heard"
        for (l in EchoLanguage.entries) {
            for (d in listOf(false, true)) {
                language = l
                dark = d
                readyV2 = if (urdu) "کوئی آواز نہیں" else "Nothing was heard"
                view("state-no-audio", {}, {})
            }
        }
    }

    @Test
    fun failedTranscription() {
        item = item.copy(transcript = item.transcript!!.copy(finalStatus = "failed"))
        transcript(failed("provider_timeout"))
        ready = "Transcription failed."
        classicNotes = false
        for (l in EchoLanguage.entries) {
            for (d in listOf(false, true)) {
                language = l
                dark = d
                readyV2 = if (urdu) "ٹرانسکرپشن نہیں ہو سکی" else "Transcription failed"
                view("state-failed", {}, {})
            }
        }
    }

    @Test
    fun onItsWay() {
        server.on("GET", "/api/transcripts/.+", FakeServer.json(404, """{"message":"No query results."}"""))
        item = item.copy(transcript = item.transcript!!.copy(finalStatus = "processing"))
        ready = "Notify me when ready"
        classicNotes = false
        for (l in EchoLanguage.entries) {
            for (d in listOf(false, true)) {
                language = l
                dark = d
                readyV2 = if (urdu) "تیار ہونے پر مجھے بتائیں" else "Notify me when ready"
                view("state-steps", {}, {})
            }
        }
    }

    @Test
    fun backupEngine() {
        transcript(ServerFixtures.transcript(backupEngine = true))
        ready = "This is a quick transcript"
        for (l in EchoLanguage.entries) {
            for (d in listOf(false, true)) {
                language = l
                dark = d
                readyV2 = if (urdu) "یہ فوری ٹرانسکرپٹ ہے" else "This is a quick transcript"
                view("state-backup-engine", {}, {})
            }
        }
    }

    @Test
    fun deleteDialog() = everyVariant("delete-dialog", {
        press("More")
        press("Delete")
    }, {
        press(if (urdu) "مزید" else "More")
        press(if (urdu) "ردی میں ڈالیں…" else "Move to Trash…")
    })

    @Test
    fun undoToast() = everyVariant("undo-toast", {}, {
        press(if (urdu) "مزید" else "More")
        press(if (urdu) "ردی میں ڈالیں…" else "Move to Trash…")
        val deletes = compose.onAllNodes(hasText(if (urdu) "ردی میں ڈالیں" else "Move to Trash") and hasClickAction())
        deletes[deletes.fetchSemanticsNodes().size - 1].performClick()
        compose.waitForIdle()
    })
}
