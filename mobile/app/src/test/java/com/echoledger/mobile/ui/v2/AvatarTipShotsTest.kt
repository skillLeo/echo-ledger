package com.echoledger.mobile.ui.v2

import androidx.compose.material3.Text
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasText
import com.echoledger.mobile.R
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.shell.ClassicScreens
import com.echoledger.mobile.ui.v2.shell.EchoV2Shell
import com.echoledger.mobile.ui.v2.shell.UiFlags
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.github.takahirom.roborazzi.captureScreenRoboImage
import java.io.File
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Before
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * v2.1 UX-19 on the phone, drawn: the avatar's first-run tip under the header avatar of the app's first screen (All
 * recordings), light and dark, English and Urdu (right to left: at the avatar's side, the left). Written to
 * docs/design/screens/phone/ux-19 when recording, otherwise only drawn.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w360dp-h780dp-xhdpi")
class AvatarTipShotsTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/ux-19")
    private val record = System.getProperty("roborazzi.test.record") == "true"

    private var dark by mutableStateOf(false)
    private var language by mutableStateOf(EchoLanguage.English)
    private var round by mutableIntStateOf(0)

    private val classic = ClassicScreens(
        home = { Text("") },
        library = { Text("") },
        live = { Text("") },
        ask = { Text("") },
        settings = { Text("") },
        upgrade = {}
    )

    private val v2 = UiFlags(
        mapOf("ui_v2.shell" to true, "ui_v2.library" to true, "ui_v2.live" to true, "ui_v2.ask" to true, "ui_v2.settings" to true)
    )

    @Before
    fun seed() {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        server.on(
            "GET",
            "/api/library",
            FakeServer.json(200, ServerFixtures.libraryPage(listOf(ServerFixtures.libraryItem("01JA", title = "Bilal Traders"))))
        )
        server.on("GET", "/api/activity", FakeServer.json(200, """{"data": [], "unread_count": 0}"""))
        val account = """{"name": "Saif Hassam", "email": "saif@example.com", "avatar_color": 2}"""
        server.on("GET", "/api/account", FakeServer.json(200, account))
        runBlocking {
            app.graph.library.refresh()
            app.graph.settings.update { it.copy(setupCardHidden = true, appOpens = 1, recordHintDone = true) }
        }
    }

    private val variants = listOf(
        false to EchoLanguage.English,
        true to EchoLanguage.English,
        false to EchoLanguage.Urdu,
        true to EchoLanguage.Urdu
    )

    @Test
    fun theAvatarTip() {
        show { key(round) { EchoV2Shell(vm, v2, darkTheme = dark, classic = classic, onSwitchToClassic = {}, language = language) } }
        val drawn = mutableListOf<String>()
        for ((d, l) in variants) {
            dark = d
            language = l
            speak(l)
            // Each variant is the app opened again with the tip not yet seen (through the view model, the main thread
            // pumped: a blocking write there could wait for the shell's own and never end).
            vm.updateSettings { it.copy(avatarTipShows = 0, avatarTipDone = false) }
            pumpUntil("the tip not seen") { vm.settings.value.avatarTipShows == 0 && !vm.settings.value.avatarTipDone }
            round++
            compose.waitForIdle()
            val words = V2Testing.resources(l)
            val avatar = hasContentDescription(words.getString(R.string.v2_account_named, "Saif Hassam")) and hasClickAction()
            pumpUntil("the account's name") { compose.onAllNodes(avatar).fetchSemanticsNodes().isNotEmpty() }
            val tip = hasText(words.getString(R.string.v2_tip_avatar))
            pumpUntil("the tip") { compose.onAllNodes(tip).fetchSemanticsNodes().isNotEmpty() }
            pumpUntil("counted") { vm.settings.value.avatarTipShows == 1 }
            compose.waitForIdle()
            val variant = "${if (d) "dark" else "light"}-${if (l == EchoLanguage.Urdu) "ur" else "en"}"
            if (record) captureScreenRoboImage(File(out, "avatar-tip-$variant.png").path)
            drawn += variant
        }
        assertEquals(listOf("light-en", "dark-en", "light-ur", "dark-ur"), drawn)
    }
}
