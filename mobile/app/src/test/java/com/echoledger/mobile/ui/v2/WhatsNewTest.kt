package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.material3.Text
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.test.performClick
import com.echoledger.mobile.R
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.notify.AppWords
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.EchoSheetContent
import com.echoledger.mobile.ui.v2.shell.ClassicScreens
import com.echoledger.mobile.ui.v2.shell.EchoV2Shell
import com.echoledger.mobile.ui.v2.shell.UiFlags
import com.echoledger.mobile.ui.v2.shell.WhatsNew
import com.echoledger.mobile.ui.v2.shell.WhatsNewBody
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.github.takahirom.roborazzi.captureRoboImage
import java.io.File
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * What's New for v2.1 on the phone (PLAN_V2_1_POLISH §9): once after the update, for a phone set up before it; never for
 * someone new to the app; in the app's language. Light and dark English and Urdu shots in
 * docs/design/screens/phone/whats-new when recording.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w393dp-h852dp-xhdpi")
class WhatsNewTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/whats-new")
    private val record = System.getProperty("roborazzi.test.record") == "true"

    private val classic = ClassicScreens(
        home = { Text("Classic activity") },
        library = { Text("Classic library") },
        live = { Text("Classic live") },
        ask = { Text("Classic projects") },
        settings = { Text("Classic settings") },
        upgrade = {}
    )
    private val v2 = UiFlags(mapOf("ui_v2.shell" to true, "ui_v2.library" to true, "ui_v2.live" to true, "ui_v2.ask" to true))

    /** A phone that was set up before the update: signed in, first steps done, What's New not shown yet. */
    private fun updatedPhone() {
        runBlocking {
            app.pairLocally(server)
            app.graph.settings.update { it.copy(whatsNewSeen = null) }
        }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(listOf(ServerFixtures.libraryItem("01K001")))))
        server.on("GET", "/api/activity", FakeServer.json(200, """{"data": [], "unread_count": 0}"""))
    }

    private fun shell(language: EchoLanguage = EchoLanguage.English) = show {
        EchoV2Shell(vm, v2, darkTheme = false, classic = classic, onSwitchToClassic = {}, language = language)
    }

    private fun awaitText(words: String) = pumpUntil("\"$words\"") {
        compose.onAllNodesWithText(words, substring = true, useUnmergedTree = true).fetchSemanticsNodes().isNotEmpty()
    }

    @Test
    fun itIsDueOnceForAPhoneSetUpBeforeTheUpdateOnly() {
        val updated = AppSettings(serverUrl = "https://echo.example", deviceId = "01JDEVICE", onboardingDone = true)
        assertTrue(WhatsNew.due(updated))
        assertFalse("shown or closed", WhatsNew.due(updated.copy(whatsNewSeen = WhatsNew.RELEASE)))
        assertFalse("not signed in", WhatsNew.due(updated.copy(deviceId = null)))
        assertFalse("first steps not done", WhatsNew.due(updated.copy(onboardingDone = false)))
        // An older release's list shown does not count for this one.
        assertTrue(WhatsNew.due(updated.copy(whatsNewSeen = "2.0")))
    }

    @Test
    fun someoneNewFinishingTheFirstStepsIsNotToldWhatIsNew() {
        vm.finishOnboarding()
        pumpUntil("set up") { vm.settings.value.onboardingDone }
        assertEquals(WhatsNew.RELEASE, vm.settings.value.whatsNewSeen)
    }

    @Test
    fun theUpdatedPhoneSeesItOnceAndGotItCloses() {
        updatedPhone()
        shell()
        awaitText("What's new in EchoLedger 2.1")
        awaitText("Long-press the EchoLedger icon for Record, Voice note, Assist and Search.")
        compose.onNodeWithText("Got it").performClick()
        pumpUntil("seen") { vm.settings.value.whatsNewSeen == WhatsNew.RELEASE }
        pumpUntil("closed") { compose.onAllNodesWithText("What's new in EchoLedger 2.1").fetchSemanticsNodes().isEmpty() }
    }

    @Test
    fun theRecordTileOfferWaitsWhileWhatsNewShows() {
        updatedPhone()
        runBlocking { app.graph.settings.update { it.copy(recordedOnce = true) } }
        shell()
        awaitText("What's new in EchoLedger 2.1")
        compose.waitForIdle()
        assertTrue(compose.onAllNodesWithText("Add the Record tile?").fetchSemanticsNodes().isEmpty())
        compose.onNodeWithText("Got it").performClick()
        // One sheet at a time: the offer follows.
        awaitText("Add the Record tile?")
    }

    @Test
    fun notAgainOnceShown() {
        updatedPhone()
        runBlocking { app.graph.settings.update { it.copy(whatsNewSeen = WhatsNew.RELEASE) } }
        shell()
        awaitText("All recordings")
        compose.waitForIdle()
        assertTrue(compose.onAllNodesWithText("What's new in EchoLedger 2.1").fetchSemanticsNodes().isEmpty())
    }

    @Test
    fun inUrduWhenTheAppSpeaksUrdu() {
        val ur = AppWords.resources(app, "ur")
        assertEquals("EchoLedger 2.1 میں نیا کیا ہے", ur.getString(R.string.v2_wn_title))
        // Every line is written in Urdu too (none falls back to English).
        val en = AppWords.resources(app, "en")
        WhatsNew.items.forEach { item -> assertTrue(ur.getString(item.words) != en.getString(item.words)) }
    }

    private var dark by mutableStateOf(false)
    private var language by mutableStateOf(EchoLanguage.English)
    private var round by mutableIntStateOf(0)

    @Test
    fun screenshots() {
        show {
            key(round) {
                EchoV2Theme(darkTheme = dark, language = language) {
                    Box(Modifier.fillMaxSize().background(EchoV2.colors.bgCanvas)) {
                        Box(Modifier.fillMaxSize().background(androidx.compose.ui.graphics.Color.Black.copy(alpha = 0.32f)))
                        Box(Modifier.align(Alignment.BottomCenter)) {
                            EchoSheetContent(stringResource(R.string.v2_wn_title), onClose = {}) { WhatsNewBody(onDone = {}) }
                        }
                    }
                }
            }
        }
        listOf(false to EchoLanguage.English, true to EchoLanguage.English, false to EchoLanguage.Urdu, true to EchoLanguage.Urdu)
            .forEach { (d, l) ->
                dark = d
                language = l
                round++
                val title = if (l == EchoLanguage.Urdu) "EchoLedger 2.1 میں نیا کیا ہے" else "What's new in EchoLedger 2.1"
                pumpUntil("\"$title\"") { compose.onAllNodesWithText(title, substring = true).fetchSemanticsNodes().isNotEmpty() }
                val name = "${if (d) "dark" else "light"}-${if (l == EchoLanguage.Urdu) "ur" else "en"}"
                if (record) compose.onRoot().captureRoboImage(File(out, "whats-new-$name.png").path)
            }
    }
}
