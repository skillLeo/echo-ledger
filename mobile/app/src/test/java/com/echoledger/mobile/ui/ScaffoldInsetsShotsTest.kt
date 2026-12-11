package com.echoledger.mobile.ui

import android.app.Activity
import android.content.ContextWrapper
import android.view.View
import android.view.ViewGroup
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.ime
import androidx.compose.foundation.layout.navigationBars
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.statusBars
import androidx.compose.foundation.layout.statusBarsPadding
import androidx.compose.foundation.layout.union
import androidx.compose.foundation.layout.windowInsetsBottomHeight
import androidx.compose.foundation.layout.windowInsetsTopHeight
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.SideEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalView
import androidx.compose.ui.unit.dp
import androidx.core.graphics.Insets
import androidx.core.view.ViewCompat
import androidx.core.view.WindowCompat
import androidx.core.view.WindowInsetsCompat
import com.echoledger.mobile.core.PlanState
import com.echoledger.mobile.data.FeatureDto
import com.echoledger.mobile.data.PlanOfferDto
import com.echoledger.mobile.privilege.Capabilities
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.account.V2SignInScreen
import com.echoledger.mobile.ui.v2.components.EchoBottomBar
import com.echoledger.mobile.ui.v2.components.EchoDestination
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.plan.V2UpgradeFlow
import com.echoledger.mobile.ui.v2.setup.V2WizardTest
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.github.takahirom.roborazzi.captureScreenRoboImage
import java.io.File
import kotlinx.coroutines.runBlocking
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * The screens that pad for the bars themselves, under the app's Scaffold before and after its padding was marked as
 * used (ScaffoldBody, S7): the new design's bottom bar, classic's recording player and Record sheet, and the sign-in,
 * setup and upgrade pages with the keyboard open. With gesture navigation, three-button navigation and the keyboard;
 * the strips drawn over the picture stand for the status bar, the navigation bar and the keyboard. Before, the
 * navigation bar's height came twice (an empty band under the bottom bar and the player) and the keyboard's came with
 * the navigation bar's on top (a gap above the keyboard). The Record sheet is a window of its own, which the Scaffold
 * does not reach: it is the same in both. Written to docs/design/screens/phone/scaffold-insets when recording.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w393dp-h852dp-xhdpi")
class ScaffoldInsetsShotsTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/scaffold-insets")
    private val record = System.getProperty("roborazzi.test.record") == "true"

    private enum class Bars(val label: String, val navigationDp: Int, val keyboardDp: Int = 0) {
        Gesture("gesture-nav", 24),
        Buttons("3-button-nav", 48),
        Keyboard("keyboard", 24, 300)
    }

    private var before by mutableStateOf(false)
    private var bars by mutableStateOf(Bars.Gesture)
    private var host: View? = null

    /** The app's Scaffold as MainActivity draws it: before, its padding alone; after, ScaffoldBody. */
    @Composable
    private fun App(content: @Composable () -> Unit) {
        val view = LocalView.current
        SideEffect {
            if (host == null) {
                host = view
                WindowCompat.setDecorFitsSystemWindows(view.context.activity().window, false)
            }
        }
        Box(Modifier.fillMaxSize()) {
            Scaffold(containerColor = Color.White) { padding ->
                if (before) Box(Modifier.fillMaxSize().padding(padding)) { content() } else ScaffoldBody(padding) { content() }
            }
            Box(Modifier.align(Alignment.TopCenter).fillMaxWidth().windowInsetsTopHeight(WindowInsets.statusBars).background(BAR))
            Box(
                Modifier.align(Alignment.BottomCenter).fillMaxWidth()
                    .windowInsetsBottomHeight(WindowInsets.navigationBars.union(WindowInsets.ime))
                    .background(if (bars == Bars.Keyboard) KEYBOARD else BAR),
                contentAlignment = Alignment.Center
            ) {
                when (bars) {
                    Bars.Gesture -> Box(Modifier.size(108.dp, 4.dp).background(Color.White, RoundedCornerShape(2.dp)))

                    Bars.Buttons -> Row(horizontalArrangement = Arrangement.spacedBy(72.dp)) {
                        repeat(3) { Box(Modifier.size(16.dp).background(Color.White, CircleShape)) }
                    }

                    Bars.Keyboard -> Text("Keyboard", color = Color.DarkGray)
                }
            }
        }
    }

    private fun android.content.Context.activity(): Activity {
        var c = this
        while (c !is Activity) c = (c as ContextWrapper).baseContext
        return c
    }

    /** Pictures [name] before and after with each of [kinds], giving the window its bars each time. */
    private fun shots(name: String, kinds: List<Bars> = listOf(Bars.Gesture, Bars.Buttons), ready: () -> Unit = {}) {
        compose.waitForIdle()
        ready()
        kinds.forEach { kind ->
            listOf(true, false).forEach { b ->
                before = b
                bars = kind
                compose.waitForIdle()
                val px = (host ?: error("not drawn")).resources.displayMetrics.density
                val insets = WindowInsetsCompat.Builder()
                    .setInsets(WindowInsetsCompat.Type.statusBars(), Insets.of(0, (24 * px).toInt(), 0, 0))
                    .setInsets(WindowInsetsCompat.Type.navigationBars(), Insets.of(0, 0, 0, (kind.navigationDp * px).toInt()))
                    .setInsets(WindowInsetsCompat.Type.ime(), Insets.of(0, 0, 0, (kind.keyboardDp * px).toInt()))
                    .setVisible(WindowInsetsCompat.Type.ime(), kind.keyboardDp > 0)
                    .build()
                compose.runOnUiThread {
                    val content = host!!.rootView.findViewById<ViewGroup>(android.R.id.content)
                    ViewCompat.dispatchApplyWindowInsets(content, insets)
                }
                compose.waitForIdle()
                if (record) captureScreenRoboImage(File(out, "$name-${kind.label}-${if (b) "before" else "after"}.png"))
            }
        }
    }

    @Test
    fun theNewDesignsBottomBar() {
        show {
            App {
                EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                    Column(Modifier.fillMaxSize().background(EchoV2.colors.bgCanvas).statusBarsPadding()) {
                        Box(Modifier.weight(1f).fillMaxWidth().padding(16.dp)) { Text("Library", color = EchoV2.colors.textPrimary) }
                        EchoBottomBar(
                            listOf(
                                EchoDestination("home", "Home", EchoIcons.Home),
                                EchoDestination("library", "Library", EchoIcons.Library),
                                EchoDestination("live", "Live", EchoIcons.Live),
                                EchoDestination("ask", "Ask", EchoIcons.Ask)
                            ),
                            "library",
                            {}
                        )
                    }
                }
            }
        }
        shots("bottom-bar")
    }

    @Test
    fun classicsRecordingPlayer() {
        val state = RecordingPlayerState(app)
        state.knownMs = 125_000
        show {
            App {
                Column(Modifier.fillMaxSize()) {
                    Box(Modifier.weight(1f).fillMaxWidth().padding(16.dp)) { Text("Recording") }
                    RecordingPlayer(state)
                }
            }
        }
        shots("classic-player")
        compose.runOnIdle { state.release() }
    }

    @Test
    fun classicsRecordSheet() {
        val caps = Capabilities(34, true, micPermission = true, notificationPermission = true, overlayPermission = true)
        show { App { RecordSheet(caps, autoRecordOn = false, onPick = {}, onDismiss = {}) } }
        shots("record-sheet")
    }

    @Test
    fun signInWithTheKeyboard() {
        show {
            App {
                EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                    CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) { V2SignInScreen(vm) }
                }
            }
        }
        shots("sign-in", Bars.entries)
    }

    @Test
    fun setupsMicrophoneTestWithTheKeyboard() {
        show {
            App {
                EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                    V2WizardTest(onNext = {}, onSkip = {}, record = { null })
                }
            }
        }
        shots("setup-step", Bars.entries)
    }

    @Test
    fun upgradeWithTheKeyboard() {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        val free = PlanState(
            name = "Free",
            key = "free",
            features = mapOf("views" to FeatureDto(false, "Roman Urdu and English views", cost = "paid", lowestPlan = "pro")),
            offers = listOf(
                PlanOfferDto("free", "Free"),
                PlanOfferDto("pro", "Pro", features = listOf("views"), pricePkr = 2999, priceText = "Rs 2,999 a month")
            )
        )
        vm.updateSettings { it.copy(plan = free) }
        pumpUntil("the plan") { runBlocking { app.graph.settings.current().plan.key == "free" } }
        show {
            App {
                EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                    CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                        V2UpgradeFlow(vm, "pro", "Roman Urdu and English views", null, given = free, canPay = true) {}
                    }
                }
            }
        }
        shots("upgrade", Bars.entries)
    }

    private companion object {
        val BAR = Color(0x99000000)
        val KEYBOARD = Color(0xFFD5D8DE)
    }
}
