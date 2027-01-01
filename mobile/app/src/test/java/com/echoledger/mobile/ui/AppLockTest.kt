package com.echoledger.mobile.ui

import android.app.Activity
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.isToggleable
import androidx.compose.ui.test.junit4.createEmptyComposeRule
import androidx.compose.ui.test.onAllNodesWithContentDescription
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.fragment.app.FragmentActivity
import androidx.lifecycle.ViewModelProvider
import com.echoledger.mobile.MainActivity
import com.echoledger.mobile.calls.CallPictures
import com.echoledger.mobile.calls.CallShot
import com.echoledger.mobile.calls.CallShots
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.savedSettings
import com.echoledger.mobile.testsupport.simulateBiometrics
import com.echoledger.mobile.testsupport.simulateScreenLock
import com.echoledger.mobile.testsupport.storeRecording
import java.time.Duration
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.CoroutineStart
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.launch
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.robolectric.Shadows.shadowOf
import org.robolectric.android.controller.ActivityController
import org.robolectric.annotation.Config
import org.robolectric.shadows.ShadowSystemClock

/**
 * The biometric app lock around the real MainActivity: when the cover appears, when it must not trap the user,
 * and what stays reachable behind it.
 */
@Config(sdk = [34], qualifiers = "w411dp-h2400dp-mdpi")
class AppLockTest : AppTest() {
    @get:Rule
    val compose = createEmptyComposeRule()

    @Before
    fun serveLibrary() {
        server.on(
            "GET",
            "/api/library",
            FakeServer.json(200, ServerFixtures.libraryPage(listOf(ServerFixtures.libraryItem("01JA", title = "Confidential merger call"))))
        )
        server.on("GET", "/api/clients", FakeServer.json(200, ServerFixtures.clients()))
        server.on("GET", "/api/sessions/.+", FakeServer.json(200, ServerFixtures.sessionDetail(playbackUrl = null)))
        server.on("GET", "/api/transcripts/.+", FakeServer.json(200, ServerFixtures.transcript()))
    }

    private fun prepare(appLock: Boolean, paired: Boolean = true) {
        runBlocking {
            if (paired) {
                app.pairLocally(server)
                app.graph.library.refresh()
            }
            app.graph.settings.update { it.copy(appLockEnabled = appLock) }
        }
    }

    private fun launchMain(biometricsAvailable: Boolean = true): FragmentActivity = launchController(biometricsAvailable).get()

    private fun launchController(biometricsAvailable: Boolean = true): ActivityController<MainActivity> {
        val controller = buildActivity(MainActivity::class.java).create()
        controller.get().simulateBiometrics(biometricsAvailable)
        controller.start().postCreate(null).resume().visible()
        return controller
    }

    private fun lockScreenShown() = compose.onAllNodesWithText("EchoLedger is locked").fetchSemanticsNodes().isNotEmpty()

    private fun libraryShown() = compose.onAllNodesWithText("Confidential merger call").fetchSemanticsNodes().isNotEmpty()

    /**
     * An open app with the lock switched on: it starts with the lock off and the lock is then turned on, which never
     * locks by itself (switching it on in Settings already took one successful unlock).
     */
    private fun unlockedWithLockOn(lockAfterMs: Long): ActivityController<MainActivity> {
        prepare(appLock = false)
        val controller = launchController()
        pumpUntil("the library") {
            compose.waitForIdle()
            libraryShown()
        }
        runBlocking { app.graph.settings.update { it.copy(appLockEnabled = true, lockAfterMs = lockAfterMs) } }
        pumpUntil("the setting to reach the screen") {
            compose.waitForIdle()
            ViewModelProvider(controller.get())[MainViewModel::class.java].settings.value.appLockEnabled
        }
        assertFalse("turning the lock on does not cover the open app", lockScreenShown())
        return controller
    }

    private fun leaveAndComeBack(controller: ActivityController<MainActivity>, away: Duration) {
        controller.pause().stop()
        ShadowSystemClock.advanceBy(away)
        controller.restart().start().resume()
        compose.waitForIdle()
    }

    // ---- when the cover appears ----------------------------------------------------------------------------------------------

    @Test
    fun `an enabled app lock covers the app until the user unlocks`() {
        prepare(appLock = true)
        launchMain()

        pumpUntil("the lock screen") {
            compose.waitForIdle()
            lockScreenShown()
        }

        compose.onNodeWithText("EchoLedger is locked").assertIsDisplayed()
        compose.onNodeWithText("Unlock with your fingerprint, face or device PIN.").assertIsDisplayed()
        compose.onNodeWithContentDescription("Unlock").assertIsDisplayed()
        compose.onAllNodesWithContentDescription("Record").assertCountEquals(0)
        compose.onAllNodesWithContentDescription("Settings").assertCountEquals(0)
    }

    @Test
    fun `without the setting the app opens straight to the library with its tabs`() {
        prepare(appLock = false)
        launchMain()

        pumpUntil("the library") {
            compose.waitForIdle()
            compose.onAllNodesWithText("Confidential merger call").fetchSemanticsNodes().isNotEmpty()
        }

        assertFalse(lockScreenShown())
        compose.onAllNodesWithContentDescription("Record").assertCountEquals(1)
        compose.onAllNodesWithContentDescription("Settings").assertCountEquals(1)
    }

    @Test
    fun `an enabled lock never traps the user when the phone has nothing to unlock with`() {
        prepare(appLock = true)
        launchMain(biometricsAvailable = false)

        pumpUntil("the library") {
            compose.waitForIdle()
            compose.onAllNodesWithText("Confidential merger call").fetchSemanticsNodes().isNotEmpty()
        }

        assertFalse(lockScreenShown())
        compose.onAllNodesWithContentDescription("Record").assertCountEquals(1)
    }

    @Test
    fun `turning the setting off while locked removes the cover`() {
        prepare(appLock = true)
        launchMain()
        pumpUntil("the lock screen") {
            compose.waitForIdle()
            lockScreenShown()
        }

        runBlocking { app.graph.settings.update { it.copy(appLockEnabled = false) } }

        pumpUntil("the cover to go away") {
            compose.waitForIdle()
            !lockScreenShown()
        }
    }

    @Test
    fun `an enabled lock on a phone without a screen lock says why the app opened`() {
        prepare(appLock = true)
        launchMain(biometricsAvailable = false)

        pumpUntil("the message") {
            compose.waitForIdle()
            compose.onAllNodesWithText("App lock is off because this phone has no screen lock.").fetchSemanticsNodes().isNotEmpty()
        }
    }

    // ---- leaving the app ---------------------------------------------------------------------------------------------------------

    @Test
    fun `with Immediately the lock engages again when the app comes back from the background`() {
        val controller = unlockedWithLockOn(LockAfter.IMMEDIATELY)

        leaveAndComeBack(controller, Duration.ofSeconds(1))

        pumpUntil("the lock screen") {
            compose.waitForIdle()
            lockScreenShown()
        }
        assertFalse(libraryShown())
    }

    @Test
    fun `with After 1 minute a short trip keeps the app open and a longer one locks it`() {
        val controller = unlockedWithLockOn(LockAfter.ONE_MINUTE)

        leaveAndComeBack(controller, Duration.ofSeconds(30))
        assertFalse(lockScreenShown())
        assertTrue(libraryShown())

        leaveAndComeBack(controller, Duration.ofSeconds(61))
        pumpUntil("the lock screen") {
            compose.waitForIdle()
            lockScreenShown()
        }
    }

    @Test
    fun `Lock now covers the open app at once`() {
        unlockedWithLockOn(LockAfter.ONE_HOUR)

        LockNow.ask()

        pumpUntil("the lock screen") {
            compose.waitForIdle()
            lockScreenShown()
        }
        assertFalse(libraryShown())
    }

    /**
     * App lock's switch on the open app is tapped off on a phone that asks for the PIN on a screen of its own (Android 10), over
     * the app, which locks at once behind it ([meanwhile]); then the person is back with [result].
     */
    private fun switchedOffWithAPinScreen(result: Int, meanwhile: () -> Unit = {}): MainViewModel {
        val controller = unlockedWithLockOn(LockAfter.IMMEDIATELY)
        val activity = controller.get()
        val vm = ViewModelProvider(activity)[MainViewModel::class.java]
        activity.simulateBiometrics(false)
        activity.simulateScreenLock(true)
        compose.onNodeWithContentDescription("Settings").performClick()
        compose.onNodeWithText("App lock").performScrollTo().performClick()
        compose.onAllNodes(isToggleable())[0].performClick()
        compose.waitForIdle()
        val asked = shadowOf(activity).nextStartedActivityForResult
        assertNotNull("the phone asks for its PIN", asked)
        assertEquals("and says for what", "Turn off App lock", asked.intent.getStringExtra("android.app.extra.TITLE"))
        assertTrue("nothing changes before the PIN", vm.savedSettings().appLockEnabled)
        controller.pause().stop()
        meanwhile()
        controller.restart().start()
        shadowOf(activity).receiveResult(asked.intent, result, null)
        controller.resume()
        compose.waitForIdle()
        assertNull("asked once", shadowOf(activity).nextStartedActivityForResult)
        return vm
    }

    @Test
    fun `switching the lock off asks for the PIN once and leaves the app open`() {
        switchedOffWithAPinScreen(Activity.RESULT_OK)

        pumpUntil("the lock to be off") {
            compose.waitForIdle()
            runBlocking { !app.graph.settings.current().appLockEnabled } && !lockScreenShown()
        }
    }

    /** Who has just entered the PIN never reads "EchoLedger is locked" until the phone has saved that the lock is off. */
    @Test
    fun `the PIN opens the app at once, while the lock being off is still saved`() {
        val saving = CountDownLatch(1)
        try {
            switchedOffWithAPinScreen(Activity.RESULT_OK) {
                // Changes are saved one after the other: this one, on a thread of its own, keeps the lock's waiting.
                CoroutineScope(Dispatchers.IO).launch(start = CoroutineStart.UNDISPATCHED) {
                    app.graph.settings.update { now -> now.also { saving.await(20, TimeUnit.SECONDS) } }
                }
            }

            assertFalse(lockScreenShown())
        } finally {
            saving.countDown()
        }
    }

    @Test
    fun `without the PIN the lock stays on, and the app left for it is covered`() {
        val vm = switchedOffWithAPinScreen(Activity.RESULT_CANCELED)

        assertTrue(vm.savedSettings().appLockEnabled)
        assertTrue(lockScreenShown())
        compose.onNodeWithContentDescription("Unlock").performClick()
        compose.waitForIdle()
        val asked = shadowOf(app).nextStartedActivity
        assertEquals("the app's own question", "Unlock EchoLedger", asked?.getStringExtra("android.app.extra.TITLE"))
    }

    @Test
    fun `with the lock off leaving the app never locks it`() {
        prepare(appLock = false)
        val controller = launchController()
        pumpUntil("the library") {
            compose.waitForIdle()
            libraryShown()
        }

        leaveAndComeBack(controller, Duration.ofMinutes(10))

        assertFalse(lockScreenShown())
        assertTrue(libraryShown())
    }

    @Test
    fun `rotating the phone keeps an unlocked app open`() {
        val controller = unlockedWithLockOn(LockAfter.IMMEDIATELY)

        controller.recreate()
        compose.waitForIdle()

        pumpUntil("the library after the rotation") {
            compose.waitForIdle()
            libraryShown()
        }
        assertFalse(lockScreenShown())
    }

    @Test
    fun `the lock also covers the pairing screen of an unpaired phone`() {
        prepare(appLock = true, paired = false)
        launchMain()

        pumpUntil("the lock screen") {
            compose.waitForIdle()
            lockScreenShown()
        }
    }

    // ---- the after-call notification's pictures (MOM-03) -------------------------------------------------------------------------

    private fun withCallPictures() {
        app.storeRecording(id = "call-shots", state = "pending_decision", startedAt = "2026-10-24T09:00:00Z", durationMs = 60_000)
        val start = java.time.Instant.parse("2026-10-24T09:00:00Z").toEpochMilli()
        CallPictures.ours = CallShots { id ->
            if (id == "call-shots") listOf(CallShot(android.net.Uri.parse("file:///shots/1.png"), start + 3_000, 3_000)) else emptyList()
        }
    }

    private fun launchForCallPictures(): ActivityController<MainActivity> {
        val intent = android.content.Intent(app, MainActivity::class.java)
            .putExtra(MainActivity.EXTRA_OPEN, MainActivity.OPEN_CALL_SHOTS_PREFIX + "call-shots")
        val controller = buildActivity(MainActivity::class.java, intent).create()
        controller.get().simulateBiometrics(true)
        controller.start().postCreate(null).resume().visible()
        return controller
    }

    private fun callPicturesShown() = compose.onAllNodesWithText("Screenshots from this call").fetchSemanticsNodes().isNotEmpty()

    @Test
    fun `the after-call notification's pictures never show over the lock`() {
        withCallPictures()
        try {
            prepare(appLock = true)
            launchForCallPictures()
            pumpUntil("the lock screen") {
                compose.waitForIdle()
                lockScreenShown()
            }
            repeat(5) {
                org.robolectric.Shadows.shadowOf(android.os.Looper.getMainLooper()).idle()
                compose.waitForIdle()
            }
            assertFalse("the pictures wait behind the lock", callPicturesShown())
        } finally {
            CallPictures.ours = CallShots { emptyList() }
        }
    }

    @Test
    fun `the after-call notification's pictures wait for the phone to be paired, then show`() {
        withCallPictures()
        try {
            prepare(appLock = false, paired = false)
            launchForCallPictures()
            repeat(5) {
                org.robolectric.Shadows.shadowOf(android.os.Looper.getMainLooper()).idle()
                compose.waitForIdle()
            }
            assertFalse("not over pairing", callPicturesShown())
            runBlocking { app.pairLocally(server) }
            pumpUntil("the pictures, once paired") {
                compose.waitForIdle()
                callPicturesShown()
            }
        } finally {
            CallPictures.ours = CallShots { emptyList() }
        }
    }

    // ---- what remains reachable behind the cover -------------------------------------------------------------------------------

    @Test
    fun `recording titles are not exposed to accessibility services while the app is locked`() {
        prepare(appLock = true)
        launchMain()
        pumpUntil("the lock screen") {
            compose.waitForIdle()
            lockScreenShown()
        }
        compose.waitForIdle()

        compose.onAllNodesWithText("Confidential merger call").assertCountEquals(0)
    }

    @Test
    fun `touching a recording behind the cover does not open it`() {
        prepare(appLock = true)
        launchMain()
        pumpUntil("the lock screen") {
            compose.waitForIdle()
            lockScreenShown()
        }
        compose.waitForIdle()

        runCatching { compose.onNodeWithText("Confidential merger call").performClick() }
        compose.waitForIdle()

        assertTrue("no transcript or session may be fetched for a locked app", server.requestsTo("GET", "/api/sessions/.+").isEmpty())
        assertEquals(0, server.requestsTo("GET", "/api/transcripts/.+").size)
    }
}
