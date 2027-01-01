package com.echoledger.mobile.ui

import android.app.Activity
import android.content.Intent
import android.provider.Settings
import android.view.Window
import android.view.WindowManager
import androidx.activity.ComponentActivity
import androidx.activity.compose.setContent
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertIsNotSelected
import androidx.compose.ui.test.assertIsOff
import androidx.compose.ui.test.assertIsOn
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isDialog
import androidx.compose.ui.test.isSelectable
import androidx.compose.ui.test.isToggleable
import androidx.compose.ui.test.junit4.createEmptyComposeRule
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onLast
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.unit.dp
import androidx.fragment.app.FragmentActivity
import androidx.lifecycle.ViewModelProvider
import com.echoledger.mobile.MainActivity
import com.echoledger.mobile.share.ShareImportActivity
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.savedSettings
import com.echoledger.mobile.testsupport.simulateBiometrics
import com.echoledger.mobile.testsupport.simulateScreenLock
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
import org.robolectric.annotation.Config

/** The Settings tab, hosted in a real FragmentActivity so the app lock row can prompt, plus the secure-window setting. */
@Config(sdk = [34], qualifiers = "w411dp-h2400dp-mdpi")
class SettingsScreenTest : AppTest() {
    @get:Rule
    val compose = createEmptyComposeRule()

    private lateinit var vm: MainViewModel
    private var setupTaps = 0
    private val privacyGroup = "App lock"

    @Before
    fun createViewModel() {
        vm = MainViewModel(app).clearedAfterTest()
    }

    private fun launch(
        biometricsAvailable: Boolean = true,
        host: Class<out ComponentActivity> = FragmentActivity::class.java,
        screenLock: Boolean = false,
        prompter: UnlockPrompter? = null,
        open: String? = null
    ): ComponentActivity {
        val controller = buildActivity(host).create()
        val activity = controller.get()
        activity.simulateBiometrics(biometricsAvailable)
        activity.simulateScreenLock(screenLock)
        controller.start().postCreate(null).resume().visible()
        activity.setContent {
            EchoLedgerTheme {
                if (prompter == null) {
                    SettingsScreen(vm, onSetup = { setupTaps++ })
                } else {
                    CompositionLocalProvider(LocalUnlockPrompter provides prompter) { SettingsScreen(vm, onSetup = { setupTaps++ }) }
                }
            }
        }
        // A path of rows to tap: "App lock" opens General, then its App lock page.
        open?.split("/")?.forEach { compose.onNodeWithText(it).performClick() }
        return activity
    }

    /** Answers every unlock prompt with [result]; [toTurnOff] holds for each whether it said that it turns the lock off. */
    private class FakePrompter(var result: Boolean) : UnlockPrompter {
        val toTurnOff = mutableListOf<Boolean>()
        val prompts get() = toTurnOff.size

        override fun prompt(turnsOff: Boolean, onResult: (Boolean) -> Unit) {
            toTurnOff += turnsOff
            onResult(result)
        }
    }

    private fun appLockSwitch() = compose.onAllNodes(isToggleable())[0]

    private fun pairAndSettle() {
        runBlocking {
            app.pairLocally(server, pins = listOf(ServerFixtures.PIN_A, ServerFixtures.PIN_B))
            app.graph.settings.update { it.copy(deviceName = "Sam's Pixel") }
        }
        pumpUntil("settings to load") { vm.settings.value.paired }
    }

    private fun settings() = runBlocking { app.graph.settings.current() }

    // ---- app lock -----------------------------------------------------------------------------------------------------------

    @Test
    fun `the app lock row is offered when the phone can authenticate`() {
        launch(open = privacyGroup, biometricsAvailable = true)

        compose.onAllNodesWithText("App lock").onLast().assertIsDisplayed()
        compose.onNodeWithText("Ask for your fingerprint, face or screen lock when EchoLedger opens.").assertIsDisplayed()
        appLockSwitch().assertIsEnabled()
        compose.onAllNodesWithText("Open security settings").assertCountEquals(0)
    }

    @Test
    fun `without a screen lock the app lock row stays visible, disabled, with the reason and a way to fix it`() {
        val activity = launch(open = privacyGroup, biometricsAvailable = false, screenLock = false)

        compose.onAllNodesWithText("App lock").onLast().assertIsDisplayed()
        compose.onNodeWithText("Set a screen lock on this phone to use App lock.").assertIsDisplayed()
        appLockSwitch().assertIsNotEnabled().assertIsOff()

        compose.onNodeWithText("Open security settings").performClick()

        assertEquals(Settings.ACTION_SECURITY_SETTINGS, shadowOf(activity).nextStartedActivity?.action)
    }

    @Test
    fun `a stored lock is shown as off while the phone has no screen lock`() {
        runBlocking { app.graph.settings.update { it.copy(appLockEnabled = true) } }
        pumpUntil("settings") { vm.settings.value.appLockEnabled }
        launch(open = privacyGroup, biometricsAvailable = false, screenLock = false)

        appLockSwitch().assertIsOff().assertIsNotEnabled()
        compose.onAllNodesWithText("Lock after").assertCountEquals(0)
    }

    @Test
    fun `a phone with only a screen lock can switch the lock on`() {
        launch(open = privacyGroup, biometricsAvailable = false, screenLock = true)

        compose.onAllNodesWithText("Set a screen lock on this phone to use App lock.").assertCountEquals(0)
        appLockSwitch().assertIsEnabled()
    }

    @Test
    fun `outside a fragment activity the row is shown but cannot be switched on`() {
        launch(open = privacyGroup, biometricsAvailable = true, host = ComponentActivity::class.java)

        compose.onAllNodesWithText("App lock").onLast().assertIsDisplayed()
        appLockSwitch().assertIsNotEnabled()
    }

    @Test
    fun `switching app lock on or off takes one successful unlock each`() {
        val prompter = FakePrompter(result = true)
        launch(open = privacyGroup, prompter = prompter)
        appLockSwitch().assertIsOff()

        appLockSwitch().performClick()
        pumpUntil("app lock saved on") { settings().appLockEnabled }
        appLockSwitch().assertIsOn()
        assertEquals(1, prompter.prompts)

        prompter.result = false
        appLockSwitch().performClick()
        compose.waitForIdle()
        assertEquals(2, prompter.prompts)
        assertTrue("refused: it stays on", vm.savedSettings().appLockEnabled)
        appLockSwitch().assertIsOn()

        prompter.result = true
        appLockSwitch().performClick()
        pumpUntil("app lock saved off") { !settings().appLockEnabled }
        appLockSwitch().assertIsOff()
        assertEquals("each says what it is for", listOf(false, true, true), prompter.toTurnOff)
    }

    @Test
    fun `with the real prompt a lock that is on waits for the user before it goes off`() {
        lockIsOn()
        launch(open = privacyGroup, biometricsAvailable = true)

        appLockSwitch().performClick()
        compose.waitForIdle()

        assertTrue("nothing is saved before the user authenticates", vm.savedSettings().appLockEnabled)
        appLockSwitch().assertIsOn()
    }

    @Test
    fun `a second tap while the phone still asks opens no second question`() {
        val asked = mutableListOf<(Boolean) -> Unit>()
        launch(open = privacyGroup, prompter = { _, done -> asked += done })

        repeat(2) { appLockSwitch().performClick() }
        compose.waitForIdle()
        assertEquals(1, asked.size)

        compose.runOnIdle { asked.single()(false) }
        appLockSwitch().performClick()
        compose.waitForIdle()
        assertEquals("the first one is answered", 2, asked.size)
    }

    @Test
    fun `resetting the App lock page takes the unlock while the lock is on, and none while it is off`() {
        val prompter = FakePrompter(result = false)
        lockIsOn()
        launch(open = privacyGroup, prompter = prompter)

        compose.onNodeWithText("Reset to defaults").performClick()
        compose.onNodeWithText("Reset").performClick()
        compose.waitForIdle()
        assertEquals(1, prompter.prompts)
        assertTrue("refused: nothing is reset", vm.savedSettings().appLockEnabled)
        assertNull("and nothing says so", vm.message.value)

        prompter.result = true
        compose.onNodeWithText("Reset to defaults").performClick()
        compose.onNodeWithText("Reset").performClick()
        pumpUntil("the lock to be off") { !settings().appLockEnabled }
        assertEquals(2, prompter.prompts)
        assertEquals("App lock reset", vm.message.value)

        compose.onNodeWithText("Reset to defaults").performClick()
        compose.onNodeWithText("Reset").performClick()
        compose.waitForIdle()
        assertEquals("the lock is off: nothing to ask for", listOf(true, true), prompter.toTurnOff)
    }

    @Test
    fun `a phone that has no screen lock any more has nothing to ask for, and its lock is put back to off`() {
        lockIsOn()
        launch(open = privacyGroup, biometricsAvailable = false, screenLock = false)

        compose.onNodeWithText("Reset to defaults").performClick()
        compose.onNodeWithText("Reset").performClick()

        pumpUntil("the lock to be off") { !settings().appLockEnabled }
    }

    private fun lockIsOn() {
        runBlocking { app.graph.settings.update { it.copy(appLockEnabled = true) } }
        pumpUntil("settings") { vm.settings.value.appLockEnabled }
    }

    @Test
    fun `a cancelled unlock leaves the app lock off without a message`() {
        val prompter = FakePrompter(result = false)
        launch(open = privacyGroup, prompter = prompter)

        appLockSwitch().performClick()
        compose.waitForIdle()

        assertEquals(1, prompter.prompts)
        assertFalse(vm.savedSettings().appLockEnabled)
        appLockSwitch().assertIsOff()
        assertNull(vm.message.value)
    }

    @Test
    fun `with the real prompt the switch waits for the user before saving`() {
        launch(open = privacyGroup, biometricsAvailable = true)

        appLockSwitch().performClick()
        compose.waitForIdle()

        assertFalse("nothing is saved before the user authenticates", vm.savedSettings().appLockEnabled)
        appLockSwitch().assertIsOff()
    }

    @Test
    fun `on a phone the biometric prompt cannot serve the screen lock is confirmed before the lock is saved`() {
        val activity = launch(open = privacyGroup, biometricsAvailable = false, screenLock = true)

        appLockSwitch().performClick()
        compose.waitForIdle()
        val started = shadowOf(activity).nextStartedActivityForResult
        assertNotNull("the confirm-credential screen is opened", started)
        assertFalse(vm.savedSettings().appLockEnabled)

        shadowOf(activity).receiveResult(started.intent, Activity.RESULT_OK, null)

        pumpUntil("app lock saved on") { settings().appLockEnabled }

        appLockSwitch().performClick()
        compose.waitForIdle()
        val off = shadowOf(activity).nextStartedActivityForResult
        assertEquals("Turn off App lock", off.intent.getStringExtra("android.app.extra.TITLE"))
    }

    @Test
    fun `a stored app lock setting is shown as on when the screen opens`() {
        runBlocking { app.graph.settings.update { it.copy(appLockEnabled = true) } }
        pumpUntil("settings") { vm.settings.value.appLockEnabled }
        launch(open = privacyGroup)

        appLockSwitch().assertIsOn()
    }

    @Test
    fun `with the lock on the grace period is offered and saved, and hiding content has moved to Privacy and data`() {
        runBlocking { app.graph.settings.update { it.copy(appLockEnabled = true) } }
        pumpUntil("settings") { vm.settings.value.appLockEnabled }
        launch(open = privacyGroup)

        compose.onNodeWithText("Lock after").assertIsDisplayed()
        compose.onNode(hasText("Immediately") and isSelectable()).assertIsSelected()
        compose.onNodeWithText("After 1 minute").performClick()
        pumpUntil("one minute saved") { settings().lockAfterMs == 60_000L }
        compose.onNodeWithText("After 5 minutes").performClick()
        pumpUntil("five minutes saved") { settings().lockAfterMs == 300_000L }
        compose.onNode(hasText("After 5 minutes") and isSelectable()).assertIsSelected()

        // Since 2.0.5 the lock no longer has its own "hide content": that is Block screenshots of EchoLedger.
        compose.onAllNodesWithText("Hide content in Recents and screenshots").assertCountEquals(0)
        compose.onAllNodes(isToggleable()).assertCountEquals(1)
    }

    @Test
    fun `with the lock off the grace period is not shown`() {
        launch(open = privacyGroup)

        compose.onAllNodesWithText("Lock after").assertCountEquals(0)
        compose.onAllNodesWithText("Hide content in Recents and screenshots").assertCountEquals(0)
    }

    @Test
    fun `with the lock off the widget can hide recording titles (v1_6, Phase 1C I4)`() {
        launch(open = privacyGroup)

        compose.onNodeWithContentDescription("Hide recording titles on the widget").assertIsOff().performClick()
        pumpUntil("hide titles saved") { settings().widgetHideTitles }
    }

    @Test
    fun `with the lock on the widget shows no recordings, so the titles switch is not offered`() {
        runBlocking { app.graph.settings.update { it.copy(appLockEnabled = true) } }
        pumpUntil("settings") { vm.settings.value.appLockEnabled }
        launch(open = privacyGroup)

        compose.onAllNodesWithText("Hide recording titles on the widget").assertCountEquals(0)
    }

    // ---- Block screenshots of EchoLedger: content hidden in Recents and screenshots (FLAG_SECURE) ------------------------------

    private fun Window.secure() = attributes.flags and WindowManager.LayoutParams.FLAG_SECURE != 0

    @Test
    fun `the main window is secure while Block screenshots is on and not otherwise, with or without the lock`() {
        runBlocking { app.graph.settings.update { it.copy(appLockEnabled = true, blockScreens = true) } }
        val controller = buildActivity(MainActivity::class.java).create()
        controller.get().simulateBiometrics(true)
        controller.start().postCreate(null).resume().visible()
        val window = controller.get().window

        pumpUntil("FLAG_SECURE set") { window.secure() }

        runBlocking { app.graph.settings.update { it.copy(blockScreens = false) } }
        pumpUntil("FLAG_SECURE cleared when Block screenshots is off, though the lock is on") { !window.secure() }

        // The old lock-only switch, still in the settings file, blocks nothing on its own any more.
        val shown = ViewModelProvider(controller.get())[MainViewModel::class.java]
        runBlocking { app.graph.settings.update { it.copy(secureScreen = true) } }
        pumpUntil("the old switch to reach the screen") {
            (shown.settingsState.value as? SettingsState.Loaded)?.settings?.secureScreen ==
                true
        }
        shadowOf(android.os.Looper.getMainLooper()).idle()
        assertFalse("the lock's old hide content does not block screenshots", window.secure())

        runBlocking { app.graph.settings.update { it.copy(appLockEnabled = false, blockScreens = true) } }
        pumpUntil("FLAG_SECURE set again with the lock off") { window.secure() }
    }

    @Test
    fun `the main window is not secure by default`() {
        val controller = buildActivity(MainActivity::class.java).create()
        controller.get().simulateBiometrics(true)
        controller.start().postCreate(null).resume().visible()
        val vm = ViewModelProvider(controller.get())[MainViewModel::class.java]
        pumpUntil("settings to load") { vm.settingsState.value is SettingsState.Loaded }

        assertFalse(controller.get().window.secure())
    }

    @Test
    fun `the share entry is kept out of Recents and screenshots while Block screenshots is on`() {
        runBlocking { app.graph.settings.update { it.copy(blockScreens = true) } }

        val share = buildActivity(ShareImportActivity::class.java, Intent(Intent.ACTION_SEND)).create().get()

        pumpUntil("FLAG_SECURE on the share entry") { share.window.secure() }
        runBlocking { app.graph.settings.update { it.copy(blockScreens = false) } }
        pumpUntil("FLAG_SECURE cleared on the share entry") { !share.window.secure() }
    }

    @Test
    fun `the share entry allows screenshots by default, also with the lock on`() {
        runBlocking { app.graph.settings.update { it.copy(appLockEnabled = true) } }
        pumpUntil("settings") { vm.settings.value.appLockEnabled }

        val share = buildActivity(ShareImportActivity::class.java, Intent(Intent.ACTION_SEND)).create().get()
        // A flag set by hand is cleared by the next settings the entry hears: the lock alone blocks nothing.
        share.window.addFlags(WindowManager.LayoutParams.FLAG_SECURE)
        runBlocking { app.graph.settings.update { it.copy(widgetHideTitles = true) } }

        pumpUntil("the settings to clear FLAG_SECURE on the share entry") { !share.window.secure() }
    }

    // ---- other preferences ---------------------------------------------------------------------------------------------------

    @Test
    fun `live captions can be turned off and on again`() {
        launch(open = "Captions")
        val captions = { compose.onNodeWithContentDescription("Live captions while recording").performScrollTo() }
        captions().assertIsOn()

        captions().performClick()
        pumpUntil("captions off") { !settings().captionsEnabled }
        captions().assertIsOff()

        captions().performClick()
        pumpUntil("captions on") { settings().captionsEnabled }
    }

    @Test
    fun `Microphone and audio says its choices in plain words and each opens its few choices (P-022)`() {
        launch(open = "Microphone & audio")
        compose.onNodeWithText("Reduce echo").performScrollTo().assertIsDisplayed()
        compose.onNodeWithText("Standard").performScrollTo().assertIsDisplayed()
        listOf("Near-end", "echo-cancelled", "One UI", "kbps", "Opus", "kHz").forEach {
            compose.onAllNodesWithText(it, substring = true).assertCountEquals(0)
        }

        compose.onNodeWithText("Your microphone").performScrollTo().performClick()
        compose.onNodeWithText("Unprocessed").performClick()
        pumpUntil("unprocessed") { settings().micSource == "mic" }
        compose.onNodeWithText("Unprocessed").performScrollTo().assertIsDisplayed()

        compose.onNodeWithText("Recording quality").performScrollTo().performClick()
        compose.onNodeWithText("Highest (larger files)").performClick()
        pumpUntil("highest quality") { settings().recordingKbps == 64 }
    }

    @Test
    fun `choosing a client for keyterms is saved and No project clears it`() {
        pairAndSettle()
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(emptyList())))
        server.on("GET", "/api/clients", FakeServer.json(200, ServerFixtures.clients()))
        val refresh = vm.refresh()
        pumpUntil("clients") { refresh.isCompleted && vm.clients.value.size == 2 }
        launch(open = "Custom words")

        compose.onNodeWithText("Acme Holdings").performClick()
        pumpUntil("client saved") { settings().clientId == "01JCLIENT0000000000000000A" }
        compose.onNodeWithText("Zed Logistics").performClick()
        pumpUntil("second client saved") { settings().clientId == "01JCLIENT0000000000000000B" }
        compose.onNodeWithText("No project").performClick()
        pumpUntil("client cleared") { settings().clientId == null }
    }

    /** P-052: the project picker was "●"/"○" drawn as text in 30 dp rows; TalkBack heard no radio and no chosen state. */
    @Test
    fun `the keyterms project picker is radios that say which one is chosen, each a full row`() {
        pairAndSettle()
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(emptyList())))
        server.on("GET", "/api/clients", FakeServer.json(200, ServerFixtures.clients()))
        val refresh = vm.refresh()
        pumpUntil("clients") { refresh.isCompleted && vm.clients.value.size == 2 }
        launch(open = "Custom words")

        val radio = SemanticsMatcher.expectValue(SemanticsProperties.Role, Role.RadioButton)
        compose.onNode(hasText("No project") and radio).assertIsSelected()
        compose.onNode(hasText("Acme Holdings") and radio).assertIsNotSelected()
        val row = compose.onNode(hasText("Acme Holdings") and radio).fetchSemanticsNode()
        assertTrue("a 48 dp row: ${row.size}", row.size.height >= with(compose.density) { 48.dp.toPx() } - 1)
        compose.onNode(hasText("Acme Holdings") and radio).performClick()
        pumpUntil("chosen") { settings().clientId == "01JCLIENT0000000000000000A" }
        compose.onNode(hasText("Acme Holdings") and radio).assertIsSelected()
        compose.onNode(hasText("No project") and radio).assertIsNotSelected()
    }

    // ---- device card -----------------------------------------------------------------------------------------------------------

    @Test
    fun `This phone shows the phone's name and the Setup guide, no server or pins and no second Sign out (P-021)`() {
        pairAndSettle()
        launch(open = "About")

        compose.onNodeWithText("Sam's Pixel").assertIsDisplayed()
        compose.onNodeWithText("Setup guide").assertIsDisplayed()
        compose.onAllNodesWithText(server.baseUrl, substring = true).assertCountEquals(0)
        compose.onAllNodesWithText("pinn", substring = true).assertCountEquals(0)
        compose.onAllNodesWithText("Sign out").assertCountEquals(0)
    }

    @Test
    fun `Setup guide opens the setup screen`() {
        launch(open = "About")

        compose.onNodeWithText("Setup guide").performClick()

        assertEquals(1, setupTaps)
    }

    @Test
    fun `Unpair forgets the pairing but keeps the preferences`() {
        pairAndSettle()
        runBlocking { app.graph.settings.update { it.copy(captionsEnabled = false) } }
        launch()

        compose.onNodeWithText("Sign out").performScrollTo().performClick()
        assertTrue("nothing changes before the user confirms", settings().paired)
        compose.onNodeWithText("Sign out of this phone?").assertExists()
        compose.onNode(hasText("Sign out") and hasAnyAncestor(isDialog())).performClick()
        pumpUntil("unpaired") { !settings().paired }

        assertNull(runBlocking { app.graph.settings.token() })
        assertFalse(settings().captionsEnabled)
        assertTrue(vm.library.value.isEmpty())
    }
}
