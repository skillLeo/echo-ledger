package com.echoledger.mobile.ui.v2

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.semantics.SemanticsNode
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.unit.dp
import com.echoledger.mobile.core.LibraryViewChoice
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.storeRecording
import com.echoledger.mobile.ui.v2.components.ROW_AVATAR_TAG
import com.echoledger.mobile.ui.v2.components.RowAvatarLook
import com.echoledger.mobile.ui.v2.components.RowAvatarLookKey
import com.echoledger.mobile.ui.v2.components.contactAvatarIndex
import com.echoledger.mobile.ui.v2.components.contactKey
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.library.TRANSCRIBING_RING_TAG
import com.echoledger.mobile.ui.v2.library.V2LibraryScreen
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * v2.1 UX-16, the phone's Library rows: 72 dp tall, a 40 dp avatar (the person's initials on their colour; a voice
 * note's mic; a meeting's camera; the person icon when there is no name of a person) with the source app's 16 dp badge
 * (none on a voice note), heard as the source's name only; line 1 the name and the time, line 2 the snippet or state and
 * at most two small things, one mark and the length.
 */
class LibraryRowsTest : ScreenTest() {
    private fun item(id: String, title: String?, app: String = "whatsapp", extra: String = "") =
        ServerFixtures.libraryItem(id, title = title, sourceApp = app)
            .let { if (extra.isEmpty()) it else it.replace("\"updated_at\"", "$extra,\"updated_at\"") }

    private fun seed(vararg rows: String, language: EchoLanguage = EchoLanguage.English, groupNone: Boolean = false) {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(rows.toList())))
        runBlocking {
            app.graph.library.refresh()
            if (groupNone) app.graph.settings.update { it.copy(libraryViews = mapOf("all" to LibraryViewChoice(group = "none"))) }
        }
        show {
            EchoV2Theme(darkTheme = false, language = language) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    V2LibraryScreen(vm, initials = "AS", onOpen = {}, onTrash = {}, onAccount = {})
                }
            }
        }
        pumpUntil("the rows") {
            compose.onAllNodes(hasTestTag(ROW_AVATAR_TAG), useUnmergedTree = true).fetchSemanticsNodes().size >= rows.size
        }
    }

    private fun row(title: String) = hasClickAction() and hasText(title, substring = true)

    /** The avatar drawn inside the row [title] (a row is one merged node, so it is found by place). */
    private fun avatarOf(title: String): SemanticsNode {
        val bounds = compose.onNode(row(title)).fetchSemanticsNode().boundsInRoot
        return compose.onAllNodes(hasTestTag(ROW_AVATAR_TAG), useUnmergedTree = true).fetchSemanticsNodes()
            .single { it.boundsInRoot.center.y in bounds.top..bounds.bottom }
    }

    private fun lookOf(title: String): RowAvatarLook = avatarOf(title).config[RowAvatarLookKey]

    @Test
    fun aRowIs72dpWithA40dpAvatarOfInitialsAndA16dpSourceBadge() {
        seed(item("01JA", "Bilal Traders"))
        val px = compose.density.density
        val height = compose.onNode(row("Bilal Traders")).fetchSemanticsNode().size.height
        assertTrue("72 dp ($height px)", height >= (72.dp.value * px).toInt())
        assertEquals(40.dp.value * px, avatarOf("Bilal Traders").size.width.toFloat(), 1f)
        assertEquals(RowAvatarLook(initials = "BT", icon = null, badge = true), lookOf("Bilal Traders"))
        assertEquals(16.dp, EchoTokens.Component.avatarBadge)
    }

    @Test
    fun aVoiceNoteShowsAMicWithoutABadgeAMeetingItsCameraAndANumberThePersonIcon() {
        seed(item("01JA", "Shopping list", app = "voice_note"), item("01JB", "+92 300 1234567"), item("01JC", "Weekly sync", app = "zoom"))
        assertEquals(RowAvatarLook(initials = null, icon = "mic", badge = false), lookOf("Shopping list"))
        assertEquals(RowAvatarLook(initials = null, icon = "person", badge = true), lookOf("+92 300 1234567"))
        assertEquals(RowAvatarLook(initials = null, icon = "meeting", badge = true), lookOf("Weekly sync"))
    }

    /** Review of UX-16: never the source's name an untitled row shows, nor a title the server wrote, in either language. */
    private fun untitledAndServerTitledShowThePersonIcon(language: EchoLanguage) {
        seed(item("01JA", null), item("01JB", "Discussed the invoice for June", extra = "\"title_auto\":true"), language = language)
        val looks = compose.onAllNodes(hasTestTag(ROW_AVATAR_TAG), useUnmergedTree = true).fetchSemanticsNodes()
            .map { it.config[RowAvatarLookKey] }
        assertEquals("$language", listOf(RowAvatarLook(null, "person", true), RowAvatarLook(null, "person", true)), looks)
    }

    @Test
    fun anUntitledRowOrAServerTitleShowsThePersonIconInEnglish() = untitledAndServerTitledShowThePersonIcon(EchoLanguage.English)

    @Test
    fun anUntitledRowOrAServerTitleShowsThePersonIconInUrdu() = untitledAndServerTitledShowThePersonIcon(EchoLanguage.Urdu)

    /** Review of UX-16: TalkBack hears the source's name for the avatar, never its initials. */
    @Test
    fun theAvatarIsHeardAsTheSourceNotItsInitials() {
        seed(item("01JA", "Bilal Traders"))
        assertTrue("no BT in the row", !hasText("BT").matches(compose.onNode(row("Bilal Traders")).fetchSemanticsNode()))
        assertTrue(hasContentDescription("WhatsApp").matches(avatarOf("Bilal Traders")))
    }

    /** BW-134: the app was closed in the middle of it; the row says so, only on that recording, by either of its ids. */
    private fun savedAfterTheAppClosed(language: EchoLanguage, line: String) {
        com.echoledger.mobile.calls.SavedAfterClose.mark(app, "01JA")
        com.echoledger.mobile.calls.SavedAfterClose.mark(app, "phone-id-of-c")
        seed(
            item("01JA", "Bilal Traders"),
            item("01JB", "Rehman Textiles"),
            item("01JC", "Karachi Cargo", extra = "\"client_ref\":\"phone-id-of-c\""),
            language = language
        )
        assertEquals("01JA", 1, compose.onAllNodes(row("Bilal Traders") and hasText(line)).fetchSemanticsNodes().size)
        assertEquals("01JB", 0, compose.onAllNodes(row("Rehman Textiles") and hasText(line)).fetchSemanticsNodes().size)
        assertEquals("01JC", 1, compose.onAllNodes(row("Karachi Cargo") and hasText(line)).fetchSemanticsNodes().size)
    }

    @Test
    fun aRecordingSavedAfterTheAppClosedSaysSo() =
        savedAfterTheAppClosed(EchoLanguage.English, "This recording was saved after the app closed.")

    @Test
    fun aRecordingSavedAfterTheAppClosedSaysSoInUrdu() =
        savedAfterTheAppClosed(EchoLanguage.Urdu, "یہ ریکارڈنگ ایپ بند ہونے کے بعد محفوظ ہوئی۔")

    /**
     * A contact's colour is the same on every screen and device: FNV-1a (32-bit) over the UTF-8 key, its low 3 bits. The
     * values below are the ones parity.csv PH-LIB-044 gives the desktop to match.
     */
    @Test
    fun aContactsAvatarColourIsAStableHashOfTheContact() {
        val ref = mapOf("bilal traders" to 0, "rehman textiles" to 6, "karachi cargo" to 2, "weekly sync" to 1, "علی رضا" to 0)
        ref.forEach { (key, index) -> assertEquals(key, index, contactAvatarIndex(key)) }
        // The key: the name only, trimmed, its spaces collapsed, in lower case.
        assertEquals("bilal traders", contactKey("  Bilal   Traders "))
        assertEquals(contactAvatarIndex(contactKey("Bilal Traders")), contactAvatarIndex(contactKey("bilal  traders")))
    }

    /** Seen in UX-16's Urdu shots: "BT" was drawn in the Urdu font's Latin letters. */
    @Test
    fun latinInitialsKeepTheLatinFaceOnTheUrduScreens() {
        var latin: androidx.compose.ui.text.font.FontFamily? = null
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.Urdu) {
                latin = com.echoledger.mobile.ui.v2.theme.EchoV2.type.latin
                com.echoledger.mobile.ui.v2.components.EchoAvatar(initials = "BT")
            }
        }
        val layouts = mutableListOf<androidx.compose.ui.text.TextLayoutResult>()
        compose.onNode(hasText("BT"), useUnmergedTree = true).fetchSemanticsNode()
            .config[androidx.compose.ui.semantics.SemanticsActions.GetTextLayoutResult].action?.invoke(layouts)
        assertEquals(latin, layouts.single().layoutInput.style.fontFamily)
    }

    @Test
    fun lineTwoHasAtMostTwoSmallThingsOneMarkAndTheLength() {
        val marks = "\"important\":true,\"pinned\":true,\"labels\":[\"Clients\",\"Home\"],\"screen_count\":3"
        seed(item("01JA", "Bilal Traders", extra = marks))
        // Important wins, named with the row's lists; no pin, no list dot, no screens count beside it; the length is there.
        val all = { words: String -> compose.onAllNodes(hasContentDescription(words), useUnmergedTree = true).fetchSemanticsNodes() }
        assertEquals(1, all("Important, Clients, Home").size)
        listOf("Clients, Home", "Pinned", "3 screens").forEach { assertTrue(it, all(it).isEmpty()) }
        assertTrue(compose.onAllNodesWithText("42:10", substring = true, useUnmergedTree = true).fetchSemanticsNodes().isNotEmpty())
    }

    /**
     * UX-16 part 2: a state on line 2 takes the snippet's place, beside it only the project; in the plan's words, as on
     * the computer: grey "Audio only", never an "Untranscribed" chip.
     */
    @Test
    fun aStateOnLineTwoTakesTheSnippetsPlaceWithOnlyTheProjectBesideIt() {
        seed(
            ServerFixtures.libraryItem("01JA", title = "Bilal Traders", finalStatus = null),
            ServerFixtures.libraryItem("01JB", title = "Rehman Textiles", preview = "Sent the samples today")
        )
        val waiting = compose.onNode(row("Bilal Traders")).fetchSemanticsNode()
        assertTrue(hasText("Audio only", substring = true).matches(waiting))
        assertTrue(!hasText("Untranscribed", substring = true).matches(waiting))
        assertTrue(hasText("Acme Holdings", substring = true).matches(waiting))
        assertTrue("no snippet beside the state", !hasText("Thanks for calling", substring = true).matches(waiting))
        // A transcribed row keeps its snippet.
        val done = compose.onNode(row("Rehman Textiles")).fetchSemanticsNode()
        assertTrue(hasText("Sent the samples today", substring = true).matches(done))
        assertTrue(!hasText("Audio only", substring = true).matches(done))
    }

    /** UX-16 part 2, as on the computer: "Transcribing…" in grey after a small ring, never the teal "Transcribing" chip. */
    @Test
    fun aTranscribingRowSaysTranscribingAfterItsRingWithNoChip() {
        seed(ServerFixtures.libraryItem("01JA", title = "Weekly sync", finalStatus = "processing"))
        val bounds = compose.onNode(row("Weekly sync")).fetchSemanticsNode().boundsInRoot
        val words = compose.onAllNodesWithText("Transcribing…", useUnmergedTree = true).fetchSemanticsNodes()
            .single { it.boundsInRoot.center.y in bounds.top..bounds.bottom }
        val ring = compose.onAllNodes(hasTestTag(TRANSCRIBING_RING_TAG), useUnmergedTree = true).fetchSemanticsNodes()
            .single { it.boundsInRoot.center.y in bounds.top..bounds.bottom }
        assertTrue("the ring comes first", ring.boundsInRoot.right <= words.boundsInRoot.left)
        assertTrue("the ring is small", ring.boundsInRoot.width < words.boundsInRoot.height * 2)
        // The chip's word had no "…": it is nowhere.
        assertTrue(compose.onAllNodes(hasText("Transcribing"), useUnmergedTree = true).fetchSemanticsNodes().isEmpty())
    }

    /** Review of UX-16: away from the Pinned header (Group by None, App…), a pinned row carries its pin. */
    @Test
    fun underGroupByNoneAPinnedRowCarriesItsPin() {
        seed(item("01JA", "Bilal Traders", extra = "\"pinned\":true"), item("01JB", "Rehman Textiles"), groupNone = true)
        assertEquals(1, compose.onAllNodes(hasContentDescription("Pinned"), useUnmergedTree = true).fetchSemanticsNodes().size)
    }

    /**
     * FIX-07: a failed upload keeps what the phone knew when it recorded: the person's initials with the app's own mark,
     * as its Library row will have once it is uploaded, and "Upload failed · Tap to retry" in red in place of a badge.
     */
    @Test
    fun aFailedUploadShowsThePersonWithItsAppsMarkAndUploadFailedTapToRetry() {
        app.storeRecording(id = "bad", state = "failed", sourceApp = "whatsapp", callerName = "Omar Khan", lastError = "timeout")
        seed(item("01JA", "Bilal Traders"))
        pumpUntil("the failed upload") { compose.onAllNodes(row("Omar Khan")).fetchSemanticsNodes().isNotEmpty() }
        assertEquals(RowAvatarLook(initials = "OK", icon = null, badge = true), lookOf("Omar Khan"))
        assertEquals(listOf("WhatsApp"), avatarOf("Omar Khan").config[androidx.compose.ui.semantics.SemanticsProperties.ContentDescription])
        val words = compose.onNode(row("Omar Khan")).fetchSemanticsNode().config[androidx.compose.ui.semantics.SemanticsProperties.Text]
            .map { it.text }
        assertTrue("$words", "Upload failed · Tap to retry" in words)
        assertTrue("one problem line, no Failed badge too: $words", "Failed" !in words)
    }

    /** Review of FIX-07: a tap on one failed upload retries that one only. */
    @Test
    fun aTapOnAFailedUploadRetriesThatOneOnly() {
        app.storeRecording(id = "bad1", state = "failed", sourceApp = "whatsapp", callerName = "Omar Khan", lastError = "timeout")
        app.storeRecording(id = "bad2", state = "failed", sourceApp = "whatsapp", callerName = "Sana Malik", lastError = "timeout")
        seed(item("01JA", "Bilal Traders"))
        pumpUntil("both failed uploads") { compose.onAllNodesWithText("Upload failed", substring = true).fetchSemanticsNodes().size >= 2 }
        compose.onNode(row("Omar Khan")).performClick()
        pumpUntil("Omar Khan's upload queued") { app.graph.recordings.get("bad1")?.state == "queued" }
        assertEquals("failed", app.graph.recordings.get("bad2")?.state)
    }

    /** FIX-07: one waiting to upload shows its app's mark too; a voice note its mic. */
    @Test
    fun anUploadWaitingShowsItsAppsMarkAndAVoiceNoteItsMic() {
        app.storeRecording(id = "q1", state = "queued", sourceApp = "whatsapp", callerName = "Sana Malik")
        app.storeRecording(id = "q2", state = "queued", sourceApp = "voice_note", title = "Shopping list")
        seed(item("01JA", "Bilal Traders"))
        pumpUntil("both uploads") { compose.onAllNodesWithText("Waiting to upload", substring = true).fetchSemanticsNodes().size >= 2 }
        assertEquals(RowAvatarLook(initials = "SM", icon = null, badge = true), lookOf("Sana Malik"))
        assertEquals(RowAvatarLook(initials = null, icon = "mic", badge = false), lookOf("Shopping list"))
    }
}
