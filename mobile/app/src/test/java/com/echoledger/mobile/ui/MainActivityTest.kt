package com.echoledger.mobile.ui

import android.Manifest
import android.content.Intent
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isDialog
import androidx.compose.ui.test.junit4.createEmptyComposeRule
import androidx.compose.ui.test.onAllNodesWithContentDescription
import androidx.compose.ui.test.onAllNodesWithTag
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performTextReplacement
import androidx.lifecycle.ViewModelProvider
import androidx.work.WorkInfo
import androidx.work.WorkManager
import com.echoledger.mobile.MainActivity
import com.echoledger.mobile.core.SharedNotes
import com.echoledger.mobile.net.SignOutWorker
import com.echoledger.mobile.recording.RecordingService
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.QuietMagnifier
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.delaySettingsEmission
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.simulateBiometrics
import com.echoledger.mobile.testsupport.storeRecording
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.robolectric.Shadows.shadowOf
import org.robolectric.android.controller.ActivityController
import org.robolectric.annotation.Config

/** The single activity: first screen, tab navigation, the system back button, messages and what happens on open. */
@Config(sdk = [34], qualifiers = "w411dp-h2400dp-mdpi")
class MainActivityTest : AppTest() {
    @get:Rule
    val compose = createEmptyComposeRule()

    private fun serve() {
        server.on(
            "GET",
            "/api/library",
            FakeServer.json(200, ServerFixtures.libraryPage(listOf(ServerFixtures.libraryItem("01JA", title = "Weekly sync"))))
        )
        server.on("GET", "/api/clients", FakeServer.json(200, ServerFixtures.clients()))
        server.on("GET", "/api/sessions/.+", FakeServer.json(200, ServerFixtures.sessionDetail(playbackUrl = null)))
        server.on("GET", "/api/transcripts/.+", FakeServer.json(200, ServerFixtures.transcript()))
    }

    private fun launch(paired: Boolean = true, preload: Boolean = false): ActivityController<MainActivity> {
        serve()
        runBlocking {
            if (paired) app.pairLocally(server) else app.graph.settings.update { it.copy(onboardingDone = true) }
            if (paired && preload) app.graph.library.refresh()
        }
        val controller = buildActivity(MainActivity::class.java).create()
        controller.get().simulateBiometrics(false)
        controller.start().postCreate(null).resume().visible()
        return controller
    }

    private fun present(text: String) = compose.onAllNodesWithText(text).fetchSemanticsNodes().isNotEmpty()

    @Test
    fun `opening the app arms auto-record again when it is on but Android never re-armed it`() {
        runBlocking { app.graph.settings.update { it.copy(autoRecordArmed = true) } }
        RecordingService.isArmed = false
        launch()
        var started: Intent? = null
        pumpUntil("the arm request") {
            started =
                started ?: generateSequence { shadowOf(app).nextStartedService }.firstOrNull { it.action == RecordingService.ACTION_ARM }
            started != null
        }
        assertEquals("app opened", started?.getStringExtra(RecordingService.EXTRA_FROM))
    }

    @Test
    fun `opening the app leaves auto-record alone when it is off or already armed`() {
        RecordingService.isArmed = false
        launch()
        repeat(20) { shadowOf(android.os.Looper.getMainLooper()).idle() }
        Thread.sleep(200)
        shadowOf(android.os.Looper.getMainLooper()).idle()
        assertTrue(generateSequence { shadowOf(app).nextStartedService }.none { it.action == RecordingService.ACTION_ARM })
    }

    private fun awaitText(text: String) = pumpUntil("the text \"$text\"") {
        compose.waitForIdle()
        present(text)
    }

    private fun workStates(id: String) =
        WorkManager.getInstance(app).getWorkInfosForUniqueWork("upload-$id").get(10, TimeUnit.SECONDS).map {
            it.state
        }

    // ---- first screen and navigation -------------------------------------------------------------------------------------------

    @Test
    fun `an unpaired phone opens on the pairing screen without any tabs`() {
        launch(paired = false)

        awaitText("Sign in or create your account")

        compose.onAllNodesWithContentDescription("Record").assertCountEquals(0)
        compose.onAllNodesWithContentDescription("Settings").assertCountEquals(0)
        // Since v1.6 the sign-in screen asks only what the server offers (Google, sign-up): nothing else is sent.
        assertTrue(server.requests.all { it.url.encodedPath == "/api/auth/options" })
    }

    @Test
    fun `a paired phone opens on the library with four tabs and the record button`() {
        launch(preload = true)

        awaitText("Weekly sync")

        listOf("Library", "Projects", "Record", "Activity", "Settings").forEach {
            compose.onNodeWithContentDescription(it).assertIsDisplayed()
        }
        compose.onNodeWithContentDescription("Library").assertIsSelected()
    }

    @Test
    fun `with the interface flags off the phone shows the classic screens exactly`() {
        // Another area's flag alone never brings the v2 shell.
        runBlocking { app.graph.settings.update { it.copy(uiFlags = mapOf("ui_v2.library" to true, "ui_v2.home" to true)) } }
        launch(preload = true)
        awaitText("Weekly sync")

        listOf("Library", "Projects", "Record", "Activity", "Settings").forEach {
            compose.onNodeWithContentDescription(it).assertIsDisplayed()
        }
        assertFalse("no v2 tab", present("Ask"))
    }

    @Test
    fun `with ui_v2 shell on the phone opens the v2 shell`() {
        runBlocking { app.graph.settings.update { it.copy(uiFlags = mapOf("ui_v2.shell" to true)) } }
        launch(preload = true)
        // The v2 bar: Library · Projects · Record · Live · Ask, with no Home tab.
        pumpUntil("the v2 shell") { listOf("Library", "Projects", "Ask", "Assistant").all { present(it) } }

        assertFalse("no Home tab in the v2 bar", present("Home"))
        // "Switch back to classic": the classic screens again, and the v2 tabs gone.
        runBlocking { app.graph.settings.update { it.copy(uiClassic = true) } }
        pumpUntil("the classic tabs") {
            compose.onAllNodesWithContentDescription("Projects").fetchSemanticsNodes().isNotEmpty() && !present("Ask")
        }
    }

    @Test
    fun `the tabs switch between library clients activity you and the record button`() {
        launch(preload = true)
        awaitText("Weekly sync")

        compose.onNodeWithContentDescription("Record").performClick()
        awaitText("Voice & files")
        compose.onNodeWithText("Calls: set up first", substring = true).assertExists()
        compose.onNodeWithText("Record now").assertExists()
        compose.onNodeWithText("Voice & files").performClick()
        awaitText("Not recording")
        pumpUntil("the library to leave") {
            compose.waitForIdle()
            !present("Weekly sync")
        }

        compose.onNodeWithContentDescription("Settings").performClick()
        awaitText("Live Translate")

        compose.onNodeWithContentDescription("Projects").performClick()
        awaitText("Folders")

        compose.onNodeWithContentDescription("Activity").performClick()
        compose.onNodeWithContentDescription("Activity").assertIsSelected()

        compose.onNodeWithContentDescription("Library").performClick()
        awaitText("Weekly sync")
    }

    @Test
    fun `a settings group closes with the system back button and the tab stays on the list`() {
        val controller = launch(preload = true)
        awaitText("Weekly sync")
        compose.onNodeWithContentDescription("Settings").performClick()
        awaitText("Live Translate")

        compose.onNodeWithText("Videos").performClick()
        awaitText("Subtitle style")
        compose.onAllNodesWithText("Search settings").assertCountEquals(0)

        controller.get().onBackPressedDispatcher.onBackPressed()
        awaitText("Live Translate")
        compose.onNodeWithContentDescription("Settings").assertIsDisplayed()
    }

    @Test
    fun `a fresh install opens the setup wizard and skipping it hands over to pairing for good`() {
        serve()
        val controller = buildActivity(MainActivity::class.java).create()
        controller.get().simulateBiometrics(false)
        controller.start().postCreate(null).resume().visible()

        awaitText("Welcome to EchoLedger")
        compose.onAllNodesWithContentDescription("Record").assertCountEquals(0)
        assertTrue(server.requests.isEmpty())

        compose.onNodeWithText("Skip setup").performClick()

        awaitText("Sign in or create your account")
        assertTrue(runBlocking { app.graph.settings.current().onboardingDone })
        assertTrue(!present("Welcome to EchoLedger"))
    }

    @Test
    fun `opening a recording shows its transcript and the system back button returns to the library`() {
        val controller = launch(preload = true)
        awaitText("Weekly sync")

        compose.onNodeWithText("Weekly sync").performClick()
        pumpUntil("the transcript") {
            compose.waitForIdle()
            compose.onAllNodesWithTag(TRANSCRIPT_TAG).fetchSemanticsNodes().isNotEmpty()
        }
        compose.onAllNodesWithContentDescription("Record").assertCountEquals(0)

        controller.get().onBackPressedDispatcher.onBackPressed()
        awaitText("Weekly sync")
        compose.onNodeWithContentDescription("Record").assertIsDisplayed()
    }

    @Test
    fun `the call setup guide opens from the library banner through the Ready check and closes with its back arrow`() {
        launch(preload = true)
        awaitText("Calls are not being recorded: call capture is not set up yet.")
        compose.onNodeWithContentDescription("Not ready — Fix").assertIsDisplayed()

        compose.onNodeWithText("Fix").performClick()
        awaitText("Ready check")
        compose.onNodeWithText("Set up").performClick()
        awaitText("1 · Permissions")
        compose.onAllNodesWithContentDescription("Record").assertCountEquals(0)

        compose.onNodeWithContentDescription("Back").performClick()
        awaitText("Weekly sync")
    }

    @Test
    fun `messages from the view model appear as a snackbar and are then cleared`() {
        val controller = launch(preload = true)
        awaitText("Weekly sync")
        val vm = ViewModelProvider(controller.get())[MainViewModel::class.java]

        vm.showMessage("Copied with timestamps")
        awaitText("Copied with timestamps")
        compose.mainClock.advanceTimeBy(6_000)

        pumpUntil("the message to be consumed") {
            compose.waitForIdle()
            vm.message.value == null
        }
    }

    @Test
    fun `tapping Scan QR code asks for the camera permission without crashing`() {
        val controller = launch(paired = false)
        awaitText("Sign in or create your account")

        compose.onNodeWithText("Other ways to sign in (QR code, one-time code)").performScrollTo().performClick()
        compose.onNodeWithText("Scan QR code").performClick()
        compose.waitForIdle()

        val request = shadowOf(controller.get()).lastRequestedPermission
        assertEquals(listOf(Manifest.permission.CAMERA), request?.requestedPermissions?.toList())
    }

    @Test
    fun `unpairing from settings returns to the pairing screen`() {
        launch(preload = true)
        awaitText("Weekly sync")
        compose.onNodeWithContentDescription("Settings").performClick()
        awaitText("Sign out")

        compose.onNodeWithText("Sign out").performScrollTo().performClick()
        compose.onNode(hasText("Sign out") and hasAnyAncestor(isDialog())).performClick()

        awaitText("Sign in or create your account")
        compose.onAllNodesWithContentDescription("Record").assertCountEquals(0)
    }

    // ---- what opening the app triggers -----------------------------------------------------------------------------------------------

    @Test
    fun `opening the app syncs the library without waiting for a second resume`() {
        launch(preload = false)

        pumpUntil("the library request", timeoutMs = 10_000) {
            compose.waitForIdle()
            server.requestsTo("GET", "/api/library").isNotEmpty()
        }
    }

    @Test
    fun `opening the app restarts an upload that is waiting out its back-off`() {
        app.storeRecording(id = "waiting", state = "queued", lastError = "Server Error")
        launch(preload = false)

        pumpUntil("the upload to be rescheduled", timeoutMs = 10_000) {
            compose.waitForIdle()
            workStates("waiting").isNotEmpty()
        }
    }

    @Test
    fun `opening the app tells of a sign-out that waits for its next try, also when nobody is signed in`() {
        runBlocking {
            app.pairLocally(server)
            app.graph.settings.clearPairing(tellServer = true)
            SignOutWorker.start(app)
        }
        fun telling() = WorkManager.getInstance(app).getWorkInfosForUniqueWork(SignOutWorker.NAME).get(10, TimeUnit.SECONDS).single().id
        val waits = telling()

        launch(paired = false)

        pumpUntil("a try of its own") {
            compose.waitForIdle()
            telling() != waits
        }
    }

    @Test
    fun `coming back to the app syncs the library and restarts waiting uploads`() {
        app.storeRecording(id = "waiting", state = "queued", lastError = "Server Error")
        val controller = launch(preload = true)
        awaitText("Weekly sync")
        server.requests.clear()

        controller.pause().resume()
        pumpUntil("the sync after resuming") {
            compose.waitForIdle()
            server.requestsTo("GET", "/api/library").isNotEmpty() && workStates("waiting").isNotEmpty()
        }

        assertEquals(listOf(WorkInfo.State.ENQUEUED), workStates("waiting"))
    }

    @Test
    fun `an unpaired phone only asks its own server what sign-in offers, once, when it is opened or resumed`() {
        val controller = launch(paired = false)
        awaitText("Sign in or create your account")

        controller.pause().resume()
        compose.waitForIdle()

        // Since v1.6 the build's server (the fake here) is asked once what its sign-in offers; nothing else is sent.
        assertTrue(server.requests.all { it.url.encodedPath == "/api/auth/options" && it.method == "GET" })
        assertTrue(server.requests.size <= 1)
    }

    // ---- a cold start: the stored settings arrive after the first frame ----------------------------------------------------------

    private fun launchBeforeSettingsLoad(appLock: Boolean = false, paired: Boolean = true): ActivityController<MainActivity> {
        serve()
        runBlocking {
            if (paired) app.pairLocally(server)
            app.graph.settings.update { it.copy(appLockEnabled = appLock, onboardingDone = true) }
        }
        app.delaySettingsEmission(1_500)
        val controller = buildActivity(MainActivity::class.java).create()
        controller.get().simulateBiometrics(true)
        controller.start().postCreate(null).resume().visible()
        return controller
    }

    @Test
    fun `a locked app is covered once its settings have loaded after the first frame`() {
        val controller = launchBeforeSettingsLoad(appLock = true)
        val vm = ViewModelProvider(controller.get())[MainViewModel::class.java]
        pumpUntil("the settings to load", timeoutMs = 10_000) {
            compose.waitForIdle()
            vm.settings.value.appLockEnabled
        }

        pumpUntil("the lock cover", timeoutMs = 5_000) {
            compose.waitForIdle()
            present("EchoLedger is locked")
        }
    }

    @Test
    fun `opening the app syncs the library once its settings have loaded after the first frame`() {
        launchBeforeSettingsLoad()

        pumpUntil("the library request", timeoutMs = 10_000) {
            compose.waitForIdle()
            server.requestsTo("GET", "/api/library").isNotEmpty()
        }
    }

    @Test
    fun `opening the app restarts a waiting upload once its settings have loaded after the first frame`() {
        app.storeRecording(id = "waiting", state = "queued", lastError = "Server Error")
        launchBeforeSettingsLoad()

        pumpUntil("the upload to be rescheduled", timeoutMs = 10_000) {
            compose.waitForIdle()
            workStates("waiting").isNotEmpty()
        }
    }

    @Test
    fun `the library appears once the settings have loaded`() {
        launchBeforeSettingsLoad()

        pumpUntil("the library", timeoutMs = 10_000) {
            compose.waitForIdle()
            present("Search recordings and transcripts")
        }
    }

    @Test
    fun `a paired phone does not flash the pairing screen while its settings are loading`() {
        launchBeforeSettingsLoad()
        compose.waitForIdle()

        assertTrue("the pairing form must not be shown to an already paired phone", !present("Sign in or create your account"))
    }

    @Test
    fun `while the settings load only a neutral splash is shown`() {
        val controller = launchBeforeSettingsLoad(appLock = true)
        compose.waitForIdle()
        val vm = ViewModelProvider(controller.get())[MainViewModel::class.java]

        assertEquals(SettingsState.Loading, vm.settingsState.value)
        compose.onNodeWithTag("startup-splash").assertExists()
        compose.onAllNodesWithContentDescription("Library").assertCountEquals(0)
        compose.onAllNodesWithContentDescription("Record").assertCountEquals(0)
        assertTrue(
            "no library, pairing form or cover yet",
            !present("Search recordings and transcripts") && !present("EchoLedger is locked")
        )
        assertTrue("nothing is synced before the settings are known", server.requestsTo("GET", "/api/library").isEmpty())
    }

    @Test
    fun `an unpaired phone shows the pairing screen once its settings have loaded`() {
        launchBeforeSettingsLoad(paired = false)

        pumpUntil("the pairing screen", timeoutMs = 10_000) {
            compose.waitForIdle()
            present("Sign in or create your account")
        }
        compose.onAllNodesWithTag("startup-splash").assertCountEquals(0)
    }

    @Test
    fun `the on-open sync runs once for one opening of the app`() {
        launch(preload = false)
        awaitText("Weekly sync")
        compose.waitForIdle()

        // One sync (the waiting calls, which it leaves out, are read beside it once too).
        val reads = server.requestsTo("GET", "/api/library")
        assertEquals(1, reads.count { it.url.queryParameter("status") == null })
        assertEquals(1, reads.count { it.url.queryParameter("status") == "recording" })
    }

    // ---- what the launching intent asks for ------------------------------------------------------------------------------------

    private fun pendingIntent() = Intent(app, MainActivity::class.java).putExtra(MainActivity.EXTRA_OPEN, MainActivity.OPEN_PENDING)

    private fun openShared(vararg localIds: String, from: String? = null): MainActivity {
        val intent = Intent(app, MainActivity::class.java).putExtra(
            MainActivity.EXTRA_OPEN,
            MainActivity.OPEN_SHARED_PREFIX + localIds.joinToString(",")
        ).putExtra(MainActivity.EXTRA_SOURCE_APP, from)
        val controller = buildActivity(MainActivity::class.java, intent).create()
        controller.get().simulateBiometrics(false)
        controller.start().postCreate(null).resume().visible()
        return controller.get()
    }

    @Test
    fun `the after-call notification's Add opens the call's pictures to pick from, and adds none by itself`() {
        serve()
        runBlocking { app.pairLocally(server) }
        app.storeRecording(id = "call-shots", state = "pending_decision", startedAt = "2026-10-24T09:00:00Z", durationMs = 60_000)
        val start = java.time.Instant.parse("2026-10-24T09:00:00Z").toEpochMilli()
        com.echoledger.mobile.calls.CallPictures.ours = com.echoledger.mobile.calls.CallShots { id ->
            if (id == "call-shots") {
                listOf(com.echoledger.mobile.calls.CallShot(android.net.Uri.parse("file:///shots/1.png"), start + 3_000, 3_000))
            } else {
                emptyList()
            }
        }
        try {
            val intent = Intent(app, MainActivity::class.java)
                .putExtra(MainActivity.EXTRA_OPEN, MainActivity.OPEN_CALL_SHOTS_PREFIX + "call-shots")
            val controller = buildActivity(MainActivity::class.java, intent).create()
            controller.get().simulateBiometrics(false)
            controller.start().postCreate(null).resume().visible()
            // The review sheet, each picture ticked; nothing goes until its Add.
            awaitText("Screenshots from this call")
            awaitText("Add 1 screenshot")
            org.junit.Assert.assertNull(com.echoledger.mobile.calls.CallShotsStore.wanted(app, "call-shots"))
        } finally {
            com.echoledger.mobile.calls.CallPictures.ours = com.echoledger.mobile.calls.CallShots { emptyList() }
        }
    }

    @Test
    fun `the notice of a Phone app recording that waits for the person opens its Settings page`() {
        // Only a phone whose maker has a known call folder brings in the Phone app's recordings (a Galaxy here).
        org.robolectric.shadows.ShadowBuild.setManufacturer("samsung")
        serve()
        runBlocking {
            app.pairLocally(server)
            app.graph.settings.update { it.copy(phoneCalls = "always") }
        }
        val intent = Intent(app, MainActivity::class.java)
            .putExtra(MainActivity.EXTRA_OPEN, MainActivity.OPEN_SETTINGS_PREFIX + "calls")
        val controller = buildActivity(MainActivity::class.java, intent).create()
        controller.get().simulateBiometrics(false)
        controller.start().postCreate(null).resume().visible()

        awaitText("Record phone calls")
        awaitText("The Phone app's own recordings")
    }

    @Test
    fun `a shared voice note opens straight on its page once transcribed, with Copy for AI and no tabs`() {
        serve()
        runBlocking {
            app.pairLocally(server)
            app.graph.library.refresh()
        }
        SharedNotes.remember(app, listOf("L1"))
        SharedNotes.linkSession(app, "L1", "01JA")

        openShared("L1")

        awaitText("Copy for AI (marks unsure words)")
        assertTrue("the tabs are hidden on a shared note", !present("Settings"))
    }

    @Test
    fun `a shared voice note still on its way shows its status instead of the library`() {
        serve()
        runBlocking { app.pairLocally(server) }
        SharedNotes.remember(app, listOf("L2"))

        openShared("L2")

        awaitText("Shared voice note")
        awaitText("Preparing…")
        assertTrue(!present("Weekly sync"))
    }

    @Test
    fun `Back from a shared note lands on the Library, and Back to the app names where it came from`() {
        serve()
        runBlocking {
            app.pairLocally(server)
            app.graph.library.refresh()
        }
        SharedNotes.remember(app, listOf("L2"))

        val activity = openShared("L2", from = app.packageName)

        awaitText("Shared voice note")
        // Still being made: Continue in background (back to the app it came from, with a notification following it).
        compose.onNodeWithText("Continue in background").assertExists()
        activity.onBackPressedDispatcher.onBackPressed()
        awaitText("Weekly sync")
        assertTrue("the app stays open", !activity.isFinishing)
    }

    @Test
    fun `a link to a recording that is not in this phone's library opens Shared with me instead`() {
        serve()
        server.on("GET", "/api/links/resolve", FakeServer.json(200, """{"kind":"session","session_id":"01JNOTINMYLIBRARY000000000"}"""))
        server.on("GET", "/api/shared-with-me", FakeServer.json(200, """{"data":[]}"""))
        runBlocking {
            app.pairLocally(server)
            app.graph.library.refresh()
        }
        val saved = MainActivity.linkFallbackMs
        MainActivity.linkFallbackMs = 200
        try {
            val link = "https://ledger.example.com/s/" + "a".repeat(43)
            val intent = Intent(app, MainActivity::class.java).putExtra(MainActivity.EXTRA_OPEN, MainActivity.OPEN_LINK_PREFIX + link)
            val controller = buildActivity(MainActivity::class.java, intent).create()
            controller.get().simulateBiometrics(false)
            controller.start().postCreate(null).resume().visible()

            // The Shared with me folder itself (its empty state), not just its name in a list.
            awaitText("Nothing shared with you")
            assertEquals(1, server.requestsTo("GET", "/api/links/resolve").size)
        } finally {
            MainActivity.linkFallbackMs = saved
        }
    }

    @Test
    fun `a link the server takes a moment to answer still opens in the app`() {
        serve()
        val answer = server.hold()
        server.on("GET", "/api/links/resolve") {
            answer.await()
            FakeServer.json(200, """{"kind":"shared","shared_id":"01JSHARED00000000000000000"}""")
        }
        server.on("GET", "/api/shared-with-me", FakeServer.json(200, """{"data":[]}"""))
        runBlocking {
            app.pairLocally(server)
            app.graph.library.refresh()
        }
        val link = "https://ledger.example.com/s/" + "b".repeat(43)
        val intent = Intent(app, MainActivity::class.java).putExtra(MainActivity.EXTRA_OPEN, MainActivity.OPEN_LINK_PREFIX + link)
        val controller = buildActivity(MainActivity::class.java, intent).create()
        controller.get().simulateBiometrics(false)
        controller.start().postCreate(null).resume().visible()

        // The screen redraws while the server is still answering, as it does on a phone; the answer must still count.
        pumpUntil("the link's question to the server") { server.requestsTo("GET", "/api/links/resolve").isNotEmpty() }
        compose.waitForIdle()
        answer.open()
        awaitText("Nothing shared with you")
    }

    @Test
    fun `opening with open=pending shows the calls waiting`() {
        serve()
        runBlocking {
            app.pairLocally(server)
            app.graph.library.refresh()
        }
        val controller = buildActivity(MainActivity::class.java, pendingIntent()).create()
        controller.get().simulateBiometrics(false)
        controller.start().postCreate(null).resume().visible()

        awaitText("Waiting for you")
        assertTrue(!present("Weekly sync"))
    }

    @Test
    fun `in the v2 shell a floating window's Change (open=settings privacy share) opens Privacy and data at the switch`() {
        serve()
        server.on("GET", "/api/activity.*", FakeServer.json(200, """{"data":[],"unread_count":0}"""))
        runBlocking {
            app.pairLocally(server)
            app.graph.settings.update {
                it.copy(
                    uiFlags = mapOf("ui_v2.shell" to true, "ui_v2.library" to true, "ui_v2.settings" to true),
                    accountPrivateCalls = true,
                    privateCallsMigrated = true
                )
            }
            app.graph.library.refresh()
        }
        val change = Intent(app, MainActivity::class.java)
            .putExtra(MainActivity.EXTRA_OPEN, MainActivity.OPEN_SETTINGS_PREFIX + com.echoledger.mobile.ui.v2.components.SHARE_SETTING)
        val lit = androidx.compose.ui.test.SemanticsMatcher.expectValue(com.echoledger.mobile.ui.v2.settings.Highlighted, true)
        val atSwitch =
            lit and androidx.compose.ui.test.hasAnyDescendant(hasText(app.getString(com.echoledger.mobile.R.string.share_settings_title)))
        val controller = buildActivity(MainActivity::class.java, change).create()
        controller.get().simulateBiometrics(false)
        controller.start().postCreate(null).resume().visible()
        // Opened cold: Privacy & data, its share section lit and in view.
        pumpUntil("Privacy & data at the switch") {
            compose.waitForIdle()
            compose.onAllNodes(atSwitch).fetchSemanticsNodes().isNotEmpty()
        }
        compose.onNode(atSwitch).assertIsDisplayed()
        // Opened again while the app is open (the usual case: a call is on): the same page again.
        controller.get().onBackPressedDispatcher.onBackPressed()
        pumpUntil("Privacy & data closed") {
            compose.waitForIdle()
            compose.onAllNodes(atSwitch).fetchSemanticsNodes().isEmpty()
        }
        controller.newIntent(change)
        pumpUntil("Privacy & data at the switch again") {
            compose.waitForIdle()
            compose.onAllNodes(atSwitch).fetchSemanticsNodes().isNotEmpty()
        }
        compose.onNode(atSwitch).assertIsDisplayed()
    }

    @Test
    fun `in the v2 shell See plans (open=upgrade pro) opens Plan with the upgrade at that plan`() {
        serve()
        server.on("GET", "/api/activity.*", FakeServer.json(200, """{"data":[],"unread_count":0}"""))
        runBlocking {
            app.pairLocally(server)
            app.graph.settings.update {
                it.copy(
                    uiFlags = mapOf("ui_v2.shell" to true, "ui_v2.library" to true, "ui_v2.settings" to true),
                    plan = com.echoledger.mobile.core.PlanState(
                        name = "Free",
                        key = "free",
                        offers = listOf(
                            com.echoledger.mobile.data.PlanOfferDto("free", "Free"),
                            com.echoledger.mobile.data.PlanOfferDto("pro", "Pro", priceText = "Rs 2,999 a month")
                        )
                    )
                )
            }
            app.graph.library.refresh()
        }
        val seePlans = Intent(app, MainActivity::class.java).putExtra(MainActivity.EXTRA_OPEN, MainActivity.OPEN_UPGRADE_PREFIX + "pro")
        val controller = buildActivity(MainActivity::class.java, seePlans).create()
        controller.get().simulateBiometrics(false)
        controller.start().postCreate(null).resume().visible()
        // The upgrade (with prices or without, as this build sells), over Plan: it says the plan the person is on.
        awaitText(app.getString(com.echoledger.mobile.R.string.v2_up_you_are_on, "Free"))
    }

    @Test
    fun `in the v2 shell open=pending (the after-call card's title) opens Activity with the call waiting, not the classic list`() {
        serve()
        server.on("GET", "/api/activity.*", FakeServer.json(200, """{"data":[],"unread_count":0}"""))
        runBlocking {
            app.pairLocally(server)
            app.graph.settings.update { it.copy(uiFlags = mapOf("ui_v2.shell" to true, "ui_v2.library" to true)) }
            app.graph.library.refresh()
        }
        app.storeRecording(id = "call-1", state = "pending_decision", sourceApp = "whatsapp")
        val controller = buildActivity(MainActivity::class.java, pendingIntent()).create()
        controller.get().simulateBiometrics(false)
        controller.start().postCreate(null).resume().visible()
        // v2 Activity: the waiting call with its Transcribe, Delete and Rename; the classic "Waiting for you" never shows.
        awaitText("Transcribe")
        awaitText("Delete")
        val renamable = androidx.compose.ui.test.SemanticsMatcher("can be renamed") { node ->
            node.config.getOrElseNullable(androidx.compose.ui.semantics.SemanticsActions.OnClick) { null }?.label == "Rename"
        }
        assertTrue(compose.onAllNodes(renamable).fetchSemanticsNodes().isNotEmpty())
        assertFalse(present("Waiting for you"))
        // Opened again while the app is open: Activity again.
        controller.get().onBackPressedDispatcher.onBackPressed()
        pumpUntil("back in Library") {
            compose.waitForIdle()
            !present("Transcribe")
        }
        controller.newIntent(pendingIntent())
        awaitText("Transcribe")
        assertFalse(present("Waiting for you"))
    }

    /** Turned, or light and dark changed: Android makes the screen anew, and nothing that was typed goes with the old one. */
    @Test
    @Config(shadows = [QuietMagnifier::class])
    fun `words typed in a line are there again after the phone was turned`() {
        runBlocking { app.graph.settings.update { it.copy(uiFlags = mapOf("ui_v2.shell" to true, "ui_v2.library" to true)) } }
        server.on("GET", "/api/activity.*", FakeServer.json(200, """{"data":[],"unread_count":0}"""))
        val controller = launch(preload = true)
        fun openRecording() {
            awaitText("Weekly sync")
            compose.onNodeWithText("Weekly sync").performClick()
        }
        openRecording()
        awaitText("Hi, thanks for calling.")
        compose.onAllNodes(hasContentDescription("Line actions") and hasClickAction())[1].performClick()
        awaitText("Edit line")
        compose.onNodeWithText("Edit line").performClick()
        pumpUntil("the sheet") { compose.onAllNodes(hasSetTextAction()).fetchSemanticsNodes().isNotEmpty() }
        compose.onNode(hasSetTextAction()).performTextReplacement("Hi, thanks for calling Farooq.")

        controller.recreate()
        openRecording()
        pumpUntil("the sheet with the words") {
            compose.waitForIdle()
            compose.onAllNodes(hasSetTextAction() and hasText("Hi, thanks for calling Farooq.")).fetchSemanticsNodes().isNotEmpty()
        }
    }

    @Test
    fun `system Back on Waiting for you goes back to the tab, not out of the app`() {
        val controller = launch(preload = true)
        awaitText("Weekly sync")
        controller.newIntent(pendingIntent())
        awaitText("Waiting for you")

        controller.get().onBackPressedDispatcher.onBackPressed()
        awaitText("Weekly sync")
        assertTrue("the app stays open", !controller.get().isFinishing)
        assertTrue(!present("Waiting for you"))
    }

    @Test
    fun `system Back on a Record page opened from the New sheet returns to the tab it came from`() {
        val controller = launch(preload = true)
        awaitText("Weekly sync")
        compose.onNodeWithContentDescription("Record").performClick()
        awaitText("Calls & meetings")
        compose.onNodeWithText("Calls & meetings").performClick()
        awaitText("Auto-record calls")

        controller.get().onBackPressedDispatcher.onBackPressed()
        awaitText("Weekly sync")
        assertTrue("the app stays open", !controller.get().isFinishing)
        assertTrue(!present("Auto-record calls"))
    }

    @Test
    fun `Settings › Calls & meetings has the Auto-record calls switch, and search finds it`() {
        val controller = launch(preload = true)
        awaitText("Weekly sync")
        controller.newIntent(
            Intent(app, MainActivity::class.java).putExtra(MainActivity.EXTRA_OPEN, MainActivity.OPEN_SETTINGS_PREFIX + "calls")
        )
        awaitText("Auto-record apps")
        compose.onNodeWithContentDescription("Auto-record calls").assertExists()
        assertTrue(
            com.echoledger.mobile.core.SettingsIndex.items.any { it.title == "Auto-record calls" && it.page == "calls" }
        )
    }

    @Test
    fun `a new intent with open=pending switches a running app to the calls waiting`() {
        val controller = launch(preload = true)
        awaitText("Weekly sync")

        controller.newIntent(pendingIntent())

        awaitText("Waiting for you")
    }
}
