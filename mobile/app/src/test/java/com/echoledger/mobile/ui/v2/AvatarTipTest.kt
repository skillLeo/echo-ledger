package com.echoledger.mobile.ui.v2

import androidx.compose.material3.Text
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.StateRestorationTester
import androidx.compose.ui.test.performClick
import androidx.compose.ui.unit.IntOffset
import androidx.compose.ui.unit.IntRect
import androidx.compose.ui.unit.IntSize
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.recording.LiveRecording
import com.echoledger.mobile.recording.RecordingService
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.shell.AvatarTip
import com.echoledger.mobile.ui.v2.shell.ClassicScreens
import com.echoledger.mobile.ui.v2.shell.EchoV2Shell
import com.echoledger.mobile.ui.v2.shell.RecordHintText
import com.echoledger.mobile.ui.v2.shell.UiFlags
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import kotlinx.coroutines.runBlocking
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.annotation.Config

/**
 * v2.1 UX-19 on the phone: the avatar's first-run tip, "Your account, theme and settings are here", the app's second
 * after the Record hint. From the second opening, in a session the Record hint is over and did not show in, one session
 * at a time, in at most three; its × or the account sheet opened ends it for good; it waits while something is recorded.
 */
@Config(sdk = [34], qualifiers = "w412dp-h891dp-xxhdpi")
class AvatarTipTest : ScreenTest() {
    private val classic = ClassicScreens(
        home = { Text("Classic activity") },
        library = { Text("Classic library") },
        live = { Text("Classic live") },
        ask = { Text("Classic projects") },
        settings = { Text("Classic settings") },
        upgrade = {}
    )

    private val v2 = UiFlags(
        mapOf("ui_v2.shell" to true, "ui_v2.library" to true, "ui_v2.live" to true, "ui_v2.ask" to true, "ui_v2.settings" to true)
    )

    private val words = "Your account, theme and settings are here"

    @After
    fun nothingRecorded() {
        RecordingService.live.value = LiveRecording()
    }

    /** Signed in, the Library with one row, and this phone's opening and tips as [settings] says. */
    private fun seed(settings: (AppSettings) -> AppSettings) {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        server.on(
            "GET",
            "/api/library",
            FakeServer.json(200, ServerFixtures.libraryPage(listOf(ServerFixtures.libraryItem("01K001", title = "Caller 001"))))
        )
        server.on("GET", "/api/activity", FakeServer.json(200, """{"data": [], "unread_count": 0}"""))
        server.on("GET", "/api/account", FakeServer.json(200, """{"name": "Saif Hassam", "email": "saif@example.com"}"""))
        runBlocking { app.graph.library.refresh() }
        vm.updateSettings { settings(it).copy(setupCardHidden = true) }
        pumpUntil("stored") { vm.settings.value.setupCardHidden }
    }

    /** The Record hint over (its long press was used), the app opened once before. */
    private fun afterTheRecordHint(s: AppSettings) = s.copy(appOpens = 1, recordHintDone = true)

    @androidx.compose.runtime.Composable
    private fun shellContent(language: EchoLanguage = EchoLanguage.English) {
        EchoV2Shell(vm, v2, darkTheme = false, classic = classic, onSwitchToClassic = {}, language = language)
    }

    private fun shell(language: EchoLanguage = EchoLanguage.English) {
        show { shellContent(language) }
        pumpUntil("the list") { compose.onAllNodes(hasText("Caller 001")).fetchSemanticsNodes().isNotEmpty() }
    }

    private fun tips(text: String = words) = compose.onAllNodes(hasText(text)).fetchSemanticsNodes()

    private fun opened() = pumpUntil("this opening counted") { vm.settings.value.appOpens == 2 }

    // The order, as a rule.

    @Test
    fun theAvatarTipComesAfterTheRecordHintOneASessionInAtMostThree() {
        fun due(s: AppSettings, hintThisSession: Boolean = false) = AvatarTip.due(s, hintThisSession)
        assertFalse("never on the first opening", due(AppSettings(appOpens = 1, recordHintDone = true)))
        assertFalse("the Record hint comes first", due(AppSettings(appOpens = 2)))
        assertFalse("the Record hint still has a session", due(AppSettings(appOpens = 4, recordHintShows = 2)))
        assertTrue("the Record hint used", due(AppSettings(appOpens = 2, recordHintDone = true)))
        assertTrue("the Record hint shown in its three sessions", due(AppSettings(appOpens = 4, recordHintShows = 3)))
        assertFalse(
            "the Record hint shown this session (its third): no avatar tip in it",
            due(AppSettings(appOpens = 4, recordHintShows = 3), hintThisSession = true)
        )
        assertTrue("shown in two sessions", due(AppSettings(appOpens = 6, recordHintDone = true, avatarTipShows = 2)))
        assertFalse("shown in three sessions", due(AppSettings(appOpens = 7, recordHintDone = true, avatarTipShows = 3)))
        assertFalse("closed or used", due(AppSettings(appOpens = 5, recordHintDone = true, avatarTipDone = true)))
    }

    @Test
    fun itSitsUnderTheAvatarAtItsEndEdgeAndNeverCoversIt() {
        val window = IntSize(1236, 2673)
        val avatar = IntRect(1148, 40, 1236 - 24, 184)
        val size = IntSize(700, 160)
        val ltr = AvatarTip.place(avatar, window, rtl = false, size, gap = 12, margin = 24)
        assertEquals("under the avatar, its right edge with the avatar's", IntOffset(avatar.right - 700, avatar.bottom + 12), ltr)
        val mirrored = IntRect(24, 40, 88, 184)
        val rtl = AvatarTip.place(mirrored, window, rtl = true, size, gap = 12, margin = 24)
        assertEquals("right to left: its left edge with the avatar's", IntOffset(24, mirrored.bottom + 12), rtl)
        // Wider than the room on the avatar's side: kept inside the window, still under the avatar.
        val wide = AvatarTip.place(avatar, IntSize(800, 2673), rtl = false, IntSize(780, 160), gap = 12, margin = 24)
        assertEquals(24, wide.x)
        assertTrue("never over the avatar", wide.y >= avatar.bottom)
    }

    // In the shell.

    @Test
    fun itShowsOnceASessionOnEveryMainScreenAndARotationCountsNoMore() {
        seed(::afterTheRecordHint)
        val restoration = StateRestorationTester(compose)
        restoration.setContent { shellContent() }
        opened()
        pumpUntil("the tip") { tips().isNotEmpty() }
        pumpUntil("counted") { vm.settings.value.avatarTipShows == 1 }
        // No Record hint in the same session.
        assertTrue(compose.onAllNodes(SemanticsMatcher.keyIsDefined(RecordHintText)).fetchSemanticsNodes().isEmpty())
        // Live's avatar carries it too.
        compose.onNode(hasText("Assistant") and SemanticsMatcher.expectValue(SemanticsProperties.Role, Role.Tab)).performClick()
        pumpUntil("the tip on Live") { tips().isNotEmpty() }
        restoration.emulateSavedInstanceStateRestore()
        pumpUntil("still there after the rotation") { tips().isNotEmpty() }
        compose.waitForIdle()
        assertEquals("the same opening", 2, vm.settings.value.appOpens)
        assertEquals("the same session, counted once", 1, vm.settings.value.avatarTipShows)
        assertFalse(vm.settings.value.avatarTipDone)
    }

    @Test
    fun itsCrossEndsItForGood() {
        seed(::afterTheRecordHint)
        shell()
        opened()
        pumpUntil("the tip") { tips().isNotEmpty() }
        compose.onNode(hasContentDescription("Close tip") and hasClickAction()).performClick()
        compose.waitForIdle()
        assertTrue(tips().isEmpty())
        pumpUntil("never again") { vm.settings.value.avatarTipDone }
        assertFalse(AvatarTip.due(vm.settings.value.copy(appOpens = 3), recordHintThisSession = false))
    }

    @Test
    fun aTapOnItsWordsHidesItForThisSessionOnly() {
        seed(::afterTheRecordHint)
        shell()
        opened()
        pumpUntil("the tip") { tips().isNotEmpty() }
        compose.onNode(hasText(words) and hasClickAction()).performClick()
        compose.waitForIdle()
        assertTrue(tips().isEmpty())
        assertFalse("it comes back in a later session", vm.settings.value.avatarTipDone)
    }

    @Test
    fun openingTheAccountSheetFromTheAvatarEndsIt() {
        seed(::afterTheRecordHint)
        shell()
        opened()
        pumpUntil("the tip") { tips().isNotEmpty() }
        pumpUntil("the name") { compose.onAllNodes(hasContentDescription("Account, Saif Hassam")).fetchSemanticsNodes().isNotEmpty() }
        compose.onNode(hasContentDescription("Account, Saif Hassam") and hasClickAction()).performClick()
        pumpUntil("the sheet") { compose.onAllNodes(hasText("Plan & usage")).fetchSemanticsNodes().isNotEmpty() }
        assertTrue(tips().isEmpty())
        pumpUntil("never again") { vm.settings.value.avatarTipDone }
    }

    @Test
    fun noneWhileSomethingIsRecordedItWaits() {
        seed(::afterTheRecordHint)
        RecordingService.live.value = LiveRecording(active = true, elapsedMs = 5_000)
        shell()
        opened()
        compose.waitForIdle()
        assertTrue("not while recording", tips().isEmpty())
        assertEquals("not counted while it waits", 0, vm.settings.value.avatarTipShows)
        RecordingService.live.value = LiveRecording()
        pumpUntil("the tip once the recording ends") { tips().isNotEmpty() }
        pumpUntil("counted") { vm.settings.value.avatarTipShows == 1 }
    }

    @Test
    fun inASessionTheRecordHintShowsInThereIsNoAvatarTip() {
        // The Record hint's third session: after it, it is over, but this session is its.
        seed { it.copy(appOpens = 3, recordHintShows = 2) }
        shell()
        pumpUntil("the hint counted") { vm.settings.value.recordHintShows == 3 }
        compose.waitForIdle()
        assertTrue(tips().isEmpty())
        assertEquals(0, vm.settings.value.avatarTipShows)
    }

    @Test
    fun inUrduItsWordsAndCrossAreUrdu() {
        seed(::afterTheRecordHint)
        speak(EchoLanguage.Urdu)
        shell(EchoLanguage.Urdu)
        opened()
        pumpUntil("the Urdu tip") { tips("آپ کا اکاؤنٹ، تھیم اور ترتیبات یہاں ہیں").isNotEmpty() }
        compose.onNode(hasContentDescription("ٹپ بند کریں") and hasClickAction()).assertExists()
        assertTrue(tips().isEmpty())
    }

    @Test
    fun itsWordsAndItsCrossAreEach48dpToTouch() {
        seed(::afterTheRecordHint)
        shell()
        opened()
        pumpUntil("the tip") { tips().isNotEmpty() }
        val least = 48 * app.resources.displayMetrics.density - 0.5f
        val text = compose.onNode(hasText(words) and hasClickAction()).fetchSemanticsNode().boundsInRoot
        assertTrue("the words: ${text.height}", text.height >= least)
        val close = compose.onNode(hasContentDescription("Close tip") and hasClickAction()).fetchSemanticsNode().boundsInRoot
        assertTrue("the ×: ${close.width} × ${close.height}", close.width >= least && close.height >= least)
    }
}
