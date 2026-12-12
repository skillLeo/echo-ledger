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
 * FIX-09: a Library row's status ("Transcribing", "Untranscribed") ends in "…" when it must and leaves the row's length
 * whole, with the mark before it, in Urdu and at the largest text. Native graphics, as FailedRowLengthTest: with
 * Robolectric's default ones every word measures a few pixels, so nothing is ever squeezed.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w411dp-h891dp-420dpi")
class StatusRowLengthTest : ScreenTest() {
    @Test
    fun atTheLargestTextATranscribingRowWithScreensKeepsItsLengthWhole() =
        row(EchoLanguage.English, 2f, "processing", "\"screen_count\":14", R.string.v2_transcribing)

    @Test
    @Config(qualifiers = "+ur-ldrtl")
    fun inUrduALargerTextTranscribingRowWithScreensKeepsItsLengthWhole() =
        row(EchoLanguage.Urdu, 1.3f, "processing", "\"screen_count\":14", R.string.v2_transcribing)

    @Test
    @Config(qualifiers = "+ur-ldrtl")
    fun atTheLargestTextInUrduATranscribingRowWithScreensKeepsItsLengthWhole() =
        row(EchoLanguage.Urdu, 2f, "processing", "\"screen_count\":14", R.string.v2_transcribing)

    @Test
    @Config(qualifiers = "+ur-ldrtl")
    fun atTheLargestTextInUrduAnImportantTranscribingRowKeepsItsLengthWhole() =
        row(EchoLanguage.Urdu, 2f, "processing", "\"important\":true", R.string.v2_transcribing)

    @Test
    fun atTheLargestTextAnUntranscribedRowWithScreensKeepsItsLengthWhole() =
        row(EchoLanguage.English, 2f, null, "\"screen_count\":14", R.string.v2_untranscribed)

    @Test
    @Config(qualifiers = "+ur-ldrtl")
    fun atTheLargestTextInUrduAnUntranscribedRowWithScreensKeepsItsLengthWhole() =
        row(EchoLanguage.Urdu, 2f, null, "\"screen_count\":14", R.string.v2_untranscribed)

    /** One row whose transcript is [finalStatus] (null: none yet) with [marks] (the item's JSON fields), at [scale]. */
    private fun row(language: EchoLanguage, scale: Float, finalStatus: String?, marks: String, status: Int) {
        RuntimeEnvironment.setFontScale(scale)
        val meeting = ServerFixtures.libraryItem(
            "01JA",
            title = "Al-Noor Logistics weekly",
            sourceApp = "google_meet",
            finalStatus = finalStatus
        )
        val item = meeting.replace("\"updated_at\"", "$marks,\"updated_at\"")
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(listOf(item))))
        runBlocking { app.graph.library.refresh() }
        show {
            EchoV2Theme(darkTheme = false, language = language) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    V2LibraryScreen(vm, initials = "AS", onOpen = {}, onTrash = {}, onAccount = {})
                }
            }
        }
        pumpUntil("the row") {
            compose.onAllNodesWithText("42:10", substring = true, useUnmergedTree = true).fetchSemanticsNodes().isNotEmpty()
        }
        assertLengthWhole("42:10")
        val chip = compose.onAllNodesWithText(app.getString(status), substring = true, useUnmergedTree = true).fetchSemanticsNodes()
        assertTrue("the status has no room", chip.isNotEmpty() && chip.all { it.size.width > 0 })
    }

    /** The length [text] is drawn as wide as its digits need (see FailedRowLengthTest.assertLengthWhole). */
    private fun assertLengthWhole(text: String) {
        val length = compose.onAllNodesWithText(text, substring = true, useUnmergedTree = true).fetchSemanticsNodes().single()
        val layout = mutableListOf<TextLayoutResult>()
        length.config[SemanticsActions.GetTextLayoutResult].action!!.invoke(layout)
        val needs = ceil(layout.single().multiParagraph.intrinsics.maxIntrinsicWidth).toInt()
        assertTrue("the length is cut: it needs $needs px and has ${length.size.width} px", length.size.width >= needs)
    }
}
