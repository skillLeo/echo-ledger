package com.echoledger.mobile.ui.v2

import androidx.compose.material3.Text
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import com.echoledger.mobile.shortcuts.AppShortcuts
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.live.LiveEntry
import com.echoledger.mobile.ui.v2.shell.ClassicScreens
import com.echoledger.mobile.ui.v2.shell.EchoV2Shell
import com.echoledger.mobile.ui.v2.shell.ShellOpen
import com.echoledger.mobile.ui.v2.shell.UiFlags
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import kotlinx.coroutines.runBlocking
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.robolectric.annotation.Config

/**
 * v2.1 UX-24 in the shell: an app shortcut opens its page (Voice note, Live Assist's start, the Library's search); the
 * same actions done in the app are reported to the launcher; "Add the Record tile?" once after the first recording.
 */
class AppShortcutsShellTest : ScreenTest() {
    private val opened = mutableListOf<LiveEntry>()
    private val reported = mutableListOf<String>()
    private var shortcut by mutableStateOf(ShellOpen())

    private val classic = ClassicScreens(
        home = { Text("Classic activity") },
        library = { Text("Classic library") },
        live = { Text("Classic live") },
        ask = { Text("Classic projects") },
        settings = { Text("Classic settings") },
        upgrade = {},
        liveEntry = { entry, _ ->
            opened += entry
            Text("Classic ${entry.name}")
        }
    )

    private val v2 = UiFlags(mapOf("ui_v2.shell" to true, "ui_v2.library" to true, "ui_v2.live" to true, "ui_v2.ask" to true))
    private val withAssist = UiFlags(v2.flags + (UiFlags.LIVE_ASSIST to true))
    private var flags = withAssist
    private var back: androidx.activity.OnBackPressedDispatcher? = null

    private val reporter = AppShortcuts.reporter

    @Before
    fun listen() {
        AppShortcuts.reporter = { _, id -> reported += id }
    }

    @After
    fun restore() {
        AppShortcuts.reporter = reporter
        com.echoledger.mobile.recording.RecordingService.live.value = com.echoledger.mobile.recording.LiveRecording()
    }

    private fun seed() {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(listOf(ServerFixtures.libraryItem("01K001")))))
        server.on("GET", "/api/activity", FakeServer.json(200, """{"data": [], "unread_count": 0}"""))
        runBlocking { app.graph.library.refresh() }
    }

    private fun shell() = show {
        back = androidx.activity.compose.LocalOnBackPressedDispatcherOwner.current!!.onBackPressedDispatcher
        EchoV2Shell(
            vm,
            flags,
            darkTheme = false,
            classic = classic,
            onSwitchToClassic = {},
            language = EchoLanguage.English,
            onRecordNow = { true },
            openShortcut = shortcut
        )
    }

    private fun ask(target: String) {
        shortcut = ShellOpen(target, shortcut.serial + 1)
        compose.waitForIdle()
    }

    private fun awaitText(words: String) = pumpUntil("\"$words\"") {
        compose.onAllNodesWithText(words, substring = true, useUnmergedTree = true).fetchSemanticsNodes().isNotEmpty()
    }

    @Test
    fun eachShortcutOpensItsPageWithoutCountingItAsUsedInTheApp() {
        seed()
        shell()
        awaitText("All recordings")
        ask(AppShortcuts.OPEN_VOICE_NOTE)
        awaitText("Classic VoiceNote")
        ask(AppShortcuts.OPEN_ASSIST)
        awaitText("Classic LiveAssist")
        assertEquals(listOf(LiveEntry.VoiceNote, LiveEntry.LiveAssist), opened.distinct())
        // Search: back on the Library, its search open.
        ask(AppShortcuts.OPEN_SEARCH)
        awaitText("Search in All recordings")
        // Android counts a shortcut's own launches.
        assertTrue(reported.isEmpty())
    }

    @Test
    fun theSameActionsDoneInTheAppAreReported() {
        seed()
        shell()
        awaitText("All recordings")
        compose.onNode(hasContentDescription("Search recordings")).performClick()
        awaitText("Search in All recordings")
        assertEquals(listOf(AppShortcuts.SEARCH), reported)
    }

    @Test
    fun theRecordTileIsOfferedOnceAfterTheFirstRecordingAndNotNowAnswersIt() {
        seed()
        shell()
        awaitText("All recordings")
        assertTrue(compose.onAllNodesWithText("Add the Record tile?").fetchSemanticsNodes().isEmpty())
        vm.updateSettings { it.copy(recordedOnce = true) }
        awaitText("Add the Record tile?")
        compose.onNodeWithText("Start and stop recording from Quick Settings, without opening EchoLedger.").assertExists()
        compose.onNodeWithText("Not now").performClick()
        pumpUntil("answered") { vm.settings.value.recordTileAnswered }
        pumpUntil("closed") { compose.onAllNodesWithText("Add the Record tile?").fetchSemanticsNodes().isEmpty() }
    }

    @Test
    @Config(sdk = [32])
    fun belowAndroid13TheTileIsNeverOffered() {
        seed()
        runBlocking { app.graph.settings.update { it.copy(recordedOnce = true) } }
        shell()
        awaitText("All recordings")
        compose.waitForIdle()
        assertTrue(compose.onAllNodesWithText("Add the Record tile?").fetchSemanticsNodes().isEmpty())
    }

    @Test
    fun aPinnedAssistWithLiveAssistOffOpensTheLiveTab() {
        flags = v2
        seed()
        shell()
        awaitText("All recordings")
        ask(AppShortcuts.OPEN_ASSIST)
        awaitText("Record calls and meetings")
        assertTrue(opened.isEmpty())
    }

    @Test
    fun pagesPickedInTheAppAreReportedButNotTheStripNorAStop() {
        seed()
        shell()
        awaitText("All recordings")
        compose.onNodeWithText("Assistant").performClick()
        compose.onNodeWithText("Voice note").performClick()
        awaitText("Classic VoiceNote")
        assertEquals(listOf(AppShortcuts.VOICE_NOTE), reported)
        reported.clear()
        compose.runOnIdle { back!!.onBackPressed() }
        // A recording under way: its strip opens the voice page, which is not the person picking Voice note.
        com.echoledger.mobile.recording.RecordingService.live.value = com.echoledger.mobile.recording.LiveRecording(active = true)
        val strip = androidx.compose.ui.test.SemanticsMatcher("opens the recording") {
            it.config.getOrElseNullable(androidx.compose.ui.semantics.SemanticsActions.OnClick) { null }?.label == "Open recording"
        }
        pumpUntil("the strip") { compose.onAllNodes(strip).fetchSemanticsNodes().isNotEmpty() }
        compose.onNode(strip).performClick()
        awaitText("Classic VoiceNote")
        assertTrue(reported.isEmpty())
    }

    @Test
    fun theShortcutsSearchOpensOnceAndNotEachTimeTheLibraryComesBack() {
        seed()
        shell()
        awaitText("All recordings")
        ask(AppShortcuts.OPEN_SEARCH)
        awaitText("Search in All recordings")
        compose.runOnIdle { back!!.onBackPressed() }
        pumpUntil("search closed") {
            compose.onAllNodesWithText("Search in All recordings", useUnmergedTree = true).fetchSemanticsNodes().isEmpty()
        }
        compose.onNodeWithText("Assistant").performClick()
        awaitText("Record calls and meetings")
        compose.onNodeWithText("Library").performClick()
        awaitText("All recordings")
        compose.waitForIdle()
        assertTrue(compose.onAllNodesWithText("Search in All recordings", useUnmergedTree = true).fetchSemanticsNodes().isEmpty())
    }

    @Test
    fun aRecordingThatStartsClosesTheTileOfferWithoutAnsweringIt() {
        seed()
        shell()
        awaitText("All recordings")
        vm.updateSettings { it.copy(recordedOnce = true) }
        awaitText("Add the Record tile?")
        com.echoledger.mobile.recording.RecordingService.live.value = com.echoledger.mobile.recording.LiveRecording(active = true)
        pumpUntil("closed") { compose.onAllNodesWithText("Add the Record tile?").fetchSemanticsNodes().isEmpty() }
        assertEquals(false, vm.settings.value.recordTileAnswered)
        com.echoledger.mobile.recording.RecordingService.live.value = com.echoledger.mobile.recording.LiveRecording()
        awaitText("Add the Record tile?")
    }
}
