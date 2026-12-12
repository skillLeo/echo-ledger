package com.echoledger.mobile.ui.v2

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.text.TextLayoutResult
import com.echoledger.mobile.R
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.storeRecording
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.library.V2LibraryScreen
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import kotlin.math.ceil
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.RuntimeEnvironment
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * FIX-07: a failed row's red line ends in "…" and leaves its length whole, on one line, in Urdu and at the largest
 * text. Real text widths need the native graphics: with Robolectric's default ones every word measures a few pixels,
 * so nothing is ever squeezed. At the S25's size, as FailedRowShotsTest.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w411dp-h891dp-420dpi")
class FailedRowLengthTest : ScreenTest() {
    private fun library(language: EchoLanguage, row: String) {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(listOf(row))))
        runBlocking { app.graph.library.refresh() }
        show {
            EchoV2Theme(darkTheme = false, language = language) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    V2LibraryScreen(vm, initials = "AS", onOpen = {}, onTrash = {}, onAccount = {})
                }
            }
        }
    }

    private fun failedUpload(language: EchoLanguage) {
        app.storeRecording(id = "bad", state = "failed", sourceApp = "whatsapp", callerName = "Omar Khan", lastError = "timeout")
        library(language, ServerFixtures.libraryItem("01JA", title = "Bilal Traders"))
        pumpUntil("the failed upload") { compose.onAllNodesWithText("Omar Khan", substring = true).fetchSemanticsNodes().isNotEmpty() }
        assertLengthWhole("1:00")
        assertProblemShown(R.string.v2_lib_upload_failed_row)
    }

    @Test
    fun atTheLargestTextAFailedUploadKeepsItsLengthWhole() {
        RuntimeEnvironment.setFontScale(2f)
        failedUpload(EchoLanguage.English)
    }

    @Test
    @Config(qualifiers = "+ur-ldrtl")
    fun inUrduAFailedUploadKeepsItsLengthWhole() = failedUpload(EchoLanguage.Urdu)

    @Test
    @Config(qualifiers = "+ur-ldrtl")
    fun atTheLargestTextInUrduAFailedUploadKeepsItsLengthWhole() {
        RuntimeEnvironment.setFontScale(2f)
        failedUpload(EchoLanguage.Urdu)
    }

    /** A failed transcript whose mark is its screens (the icon and the count) keeps its length whole too. */
    @Test
    @Config(qualifiers = "+ur-ldrtl")
    fun atTheLargestTextInUrduAFailedTranscriptWithScreensKeepsItsLengthWhole() = failedTranscript("\"screen_count\":14")

    /** Review of FIX-07: one whose mark is an icon (Important's star) keeps its length whole too. */
    @Test
    @Config(qualifiers = "+ur-ldrtl")
    fun atTheLargestTextInUrduAnImportantFailedTranscriptKeepsItsLengthWhole() = failedTranscript("\"important\":true")

    /**
     * Review of FIX-07: a pinned one under the Pinned header shows no pin (the header says it), so its mark is the
     * screens count, and the red line leaves room for that, not for a pin.
     */
    @Test
    @Config(qualifiers = "+ur-ldrtl")
    fun atTheLargestTextInUrduAPinnedFailedTranscriptWithScreensKeepsItsLengthWhole() {
        failedTranscript("\"pinned\":true,\"screen_count\":14")
        val header = compose.onAllNodesWithText(app.getString(R.string.v2_lib_pinned), substring = true, useUnmergedTree = true)
        assertTrue("no Pinned header above the row", header.fetchSemanticsNodes().isNotEmpty())
    }

    /** A failed transcript with [marks] (the item's JSON fields), in Urdu at the largest text. */
    private fun failedTranscript(marks: String) {
        RuntimeEnvironment.setFontScale(2f)
        val failed = ServerFixtures.libraryItem("01JA", title = "Bilal Traders", finalStatus = "failed")
            .replace("\"updated_at\"", "$marks,\"updated_at\"")
        library(EchoLanguage.Urdu, failed)
        pumpUntil("the failed row") {
            compose.onAllNodesWithText("42:10", substring = true, useUnmergedTree = true).fetchSemanticsNodes().isNotEmpty()
        }
        assertLengthWhole("42:10")
        assertProblemShown(R.string.v2_lib_row_failed)
    }

    /**
     * The length [text] is drawn as wide as its digits need: none of it is cut or wrapped onto a second line. (A text's
     * layout read through semantics is laid out again at the whole width it was offered, so its own overflow flag says
     * nothing here; the node's size against the digits' natural width does.)
     */
    private fun assertLengthWhole(text: String) {
        val length = compose.onAllNodesWithText(text, substring = true, useUnmergedTree = true).fetchSemanticsNodes().single()
        val layout = mutableListOf<TextLayoutResult>()
        length.config[SemanticsActions.GetTextLayoutResult].action!!.invoke(layout)
        val needs = ceil(layout.single().multiParagraph.intrinsics.maxIntrinsicWidth).toInt()
        assertTrue("the length is cut: it needs $needs px and has ${length.size.width} px", length.size.width >= needs)
    }

    /** The red line [words] is on screen with some width: the room left for the length never squeezes it away. */
    private fun assertProblemShown(words: Int) {
        val line = compose.onAllNodesWithText(app.getString(words), useUnmergedTree = true).fetchSemanticsNodes().single()
        assertTrue("the red line has no room", line.size.width > 0)
    }
}
