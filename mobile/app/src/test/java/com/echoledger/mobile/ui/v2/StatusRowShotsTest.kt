package com.echoledger.mobile.ui.v2

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onRoot
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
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
 * FIX-09's pictures (docs/design/screens/phone/fix-09), at the S25's size: Library rows with a status ("Untranscribed",
 * "Transcribing") and a mark before the length (the screens count, Important's star), at the largest text in English,
 * and in Urdu at 130 % and at the largest text; light, and dark at the largest text.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w411dp-h891dp-420dpi")
class StatusRowShotsTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/fix-09")

    private fun library(file: String, scale: Float, language: EchoLanguage, dark: Boolean = false) {
        RuntimeEnvironment.setFontScale(scale)
        val screens = "\"screen_count\":14,\"updated_at\""
        val rows = listOf(
            ServerFixtures.libraryItem("01JA", title = "Rehman & Sons Textiles", finalStatus = null).replace("\"updated_at\"", screens),
            ServerFixtures.libraryItem("01JB", title = "Al-Noor Logistics weekly", sourceApp = "google_meet", finalStatus = "processing")
                .replace("\"updated_at\"", screens),
            ServerFixtures.libraryItem("01JC", title = "Shaheen Pharma Distributors", finalStatus = "processing")
                .replace("\"updated_at\"", "\"important\":true,\"updated_at\""),
            ServerFixtures.libraryItem("01JD", title = "Bilal Traders")
        )
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(rows)))
        runBlocking { app.graph.library.refresh() }
        show {
            EchoV2Theme(darkTheme = dark, language = language) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    V2LibraryScreen(vm, initials = "AS", onOpen = {}, onTrash = {}, onAccount = {})
                }
            }
        }
        pumpUntil("the rows") {
            compose.onAllNodesWithText("42:10", substring = true, useUnmergedTree = true).fetchSemanticsNodes().size >= 3
        }
        compose.waitForIdle()
        compose.onRoot().captureRoboImage(File(out, file))
    }

    /** Android's largest text (200 %). */
    @Test
    fun largestTextEnglish() = library("library-status-largest-en.png", 2f, EchoLanguage.English)

    @Test
    @Config(qualifiers = "+ur-ldrtl")
    fun largerTextUrdu() = library("library-status-130-ur.png", 1.3f, EchoLanguage.Urdu)

    @Test
    @Config(qualifiers = "+ur-ldrtl")
    fun largestTextUrdu() = library("library-status-largest-ur.png", 2f, EchoLanguage.Urdu)

    @Test
    fun largestTextEnglishDark() = library("library-status-largest-en-dark.png", 2f, EchoLanguage.English, dark = true)

    @Test
    @Config(qualifiers = "+ur-ldrtl")
    fun largestTextUrduDark() = library("library-status-largest-ur-dark.png", 2f, EchoLanguage.Urdu, dark = true)
}
