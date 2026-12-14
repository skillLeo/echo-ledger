package com.echoledger.mobile.ui.v2

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onRoot
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.awaitAppIcons
import com.echoledger.mobile.testsupport.installWhatsAppStandIn
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.storeRecording
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.library.V2LibraryScreen
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.github.takahirom.roborazzi.captureRoboImage
import java.io.File
import kotlinx.coroutines.runBlocking
import org.junit.Test
import org.robolectric.RuntimeEnvironment
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * FIX-07's pictures (docs/design/screens/phone/fix-07), at the S25's size: the Library with a failed WhatsApp upload
 * (the person's initials with WhatsApp's mark, "Upload failed · Tap to retry" in red), one waiting to upload and a voice
 * note waiting, above an uploaded row; light and dark in English, in Urdu, and at the largest text.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w411dp-h891dp-420dpi")
class FailedRowShotsTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/fix-07")

    private fun library(file: String, language: EchoLanguage = EchoLanguage.English, dark: Boolean = false) {
        app.installWhatsAppStandIn()
        app.storeRecording(id = "bad", state = "failed", sourceApp = "whatsapp", callerName = "Omar Khan", lastError = "timeout")
        app.storeRecording(id = "q1", state = "queued", sourceApp = "whatsapp", callerName = "Sana Malik", durationMs = 312_000)
        app.storeRecording(id = "q2", state = "queued", sourceApp = "voice_note", title = "Shopping list", durationMs = 41_000)
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        val page = ServerFixtures.libraryPage(listOf(ServerFixtures.libraryItem("01JA", title = "Bilal Traders")))
        server.on("GET", "/api/library", FakeServer.json(200, page))
        runBlocking { app.graph.library.refresh() }
        show {
            EchoV2Theme(darkTheme = dark, language = language) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    V2LibraryScreen(vm, initials = "AS", onOpen = {}, onTrash = {}, onAccount = {})
                }
            }
        }
        pumpUntil("the failed upload") { compose.onAllNodesWithText("Omar Khan", substring = true).fetchSemanticsNodes().isNotEmpty() }
        // WhatsApp's icon on the rows is read off the main thread: the picture shows it, not the mark drawn until then.
        awaitAppIcons()
        compose.waitForIdle()
        compose.onRoot().captureRoboImage(File(out, file))
    }

    @Test
    fun lightEnglish() = library("library-failed-light-en.png")

    @Test
    fun darkEnglish() = library("library-failed-dark-en.png", dark = true)

    @Test
    @Config(qualifiers = "+ur-ldrtl")
    fun lightUrdu() = library("library-failed-light-ur.png", language = EchoLanguage.Urdu)

    /** Android's largest text (200 %). */
    @Test
    fun largestText() {
        RuntimeEnvironment.setFontScale(2f)
        library("library-failed-largest-en.png")
    }
}
