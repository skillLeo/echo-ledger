package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import com.echoledger.mobile.recording.PillState
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.ui.v2.live.V2PillMenu
import com.echoledger.mobile.ui.v2.live.V2RecordingPill
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.github.takahirom.roborazzi.captureRoboImage
import java.io.File
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * PILL-08's pictures on the narrowest phone (360 dp): the pill over a light and a dark app, English and Urdu. "states"
 * lists every look (small, open for a call, a recording and a voice note, the More menu, paused, Stop's second tap,
 * Stop and delete with Undo, the notices, the screenshot count, the dot); "call" shows it where its windows put it during
 * a call, on the right edge in the top part of a call screen, open with its menu, clear of the call's own buttons. Written to
 * docs/design/screens/phone/pill-08 when recording, otherwise only drawn.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w360dp-h780dp-xhdpi")
class PillShotsTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/pill-08")
    private val record = System.getProperty("roborazzi.test.record") == "true"

    private var dark by mutableStateOf(false)
    private var language by mutableStateOf(EchoLanguage.English)
    private var round by mutableIntStateOf(0)

    private fun shoot(name: String, content: @Composable (urdu: Boolean) -> Unit) {
        show {
            key(round) {
                EchoV2Theme(darkTheme = dark, language = language) {
                    content(language == EchoLanguage.Urdu)
                }
            }
        }
        for (d in listOf(false, true)) {
            for (l in EchoLanguage.entries) {
                dark = d
                language = l
                round++
                compose.waitForIdle()
                val variant = "${if (d) "dark" else "light"}-${if (l == EchoLanguage.Urdu) "ur" else "en"}"
                if (record) compose.onRoot().captureRoboImage(File(out, "$name-$variant.png").path)
            }
        }
    }

    /** Another app behind the pill: a plain page in the phone's light or dark look. */
    @Composable
    private fun App(content: @Composable () -> Unit) {
        val back = if (dark) Color(0xFF101114) else Color(0xFFF4F5F7)
        val line = if (dark) Color(0xFF2A2C31) else Color(0xFFDDE0E5)
        Box(Modifier.fillMaxSize().background(back)) {
            Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(10.dp)) {
                repeat(14) {
                    Box(Modifier.fillMaxWidth(if (it % 3 == 2) 0.6f else 1f).height(14.dp).background(line, RoundedCornerShape(4.dp)))
                }
            }
            content()
        }
    }

    @Test
    fun states() = shoot("states") { urdu ->
        val who = if (urdu) "منیب" else "Muneeb"
        val call = PillState(elapsedMs = 100_000, source = "whatsapp", inCall = true, call = true, who = who, language = "Auto")
        App {
            Column(
                Modifier.fillMaxWidth().padding(12.dp),
                verticalArrangement = Arrangement.spacedBy(8.dp),
                horizontalAlignment = Alignment.CenterHorizontally
            ) {
                V2RecordingPill(call, 0, null, {})
                V2RecordingPill(PillState(elapsedMs = 2_000, source = "voice_note"), 0, null, {})
                V2RecordingPill(call.copy(mode = PillState.Mode.MENU), 0, null, {})
                V2RecordingPill(PillState(mode = PillState.Mode.MENU, elapsedMs = 734_000, source = "other", paused = true), 0, null, {})
                V2RecordingPill(
                    PillState(mode = PillState.Mode.MENU, elapsedMs = 40_000, source = "voice_note", stopArmedTicks = 0),
                    0,
                    null,
                    {}
                )
                Row(horizontalArrangement = Arrangement.spacedBy(8.dp), verticalAlignment = Alignment.CenterVertically) {
                    V2RecordingPill(call.copy(discardAtMs = 5_000), 1_000, null, {})
                    V2RecordingPill(call.copy(mode = PillState.Mode.DOT), 0, null, {})
                }
                V2RecordingPill(call.copy(shots = 3), 0, null, {})
                V2RecordingPill(call.copy(notice = PillState.Notice.VOICE_NOTE_SAVED), 0, null, {})
            }
        }
    }

    @Test
    fun more() = shoot("more") { urdu ->
        val who = if (urdu) "منیب" else "Muneeb"
        val call = PillState(
            mode = PillState.Mode.MENU,
            more = true,
            elapsedMs = 100_000,
            source = "whatsapp",
            inCall = true,
            call = true,
            who = who,
            choice = "transcribe"
        )
        App {
            Row(Modifier.padding(12.dp), horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                V2PillMenu(call, {}, Modifier.weight(1f))
                V2PillMenu(PillState(mode = PillState.Mode.MENU, more = true, source = "voice_note"), {}, Modifier.weight(1f))
            }
        }
    }

    /**
     * The pill at rest during a call, as its windows place it ([PlacedPill]): the right edge (in Urdu too), its usual
     * height, open with its menu, all inside the frame the status bar, the cutout and the navigation bar leave, and above
     * the 80 % line, so the call's own buttons (the red hang-up too) stay clear.
     */
    @Test
    fun call() = shoot("call") { urdu ->
        val who = if (urdu) "منیب" else "Muneeb"
        val state = PillState(
            mode = PillState.Mode.MENU,
            more = true,
            elapsedMs = 100_000,
            source = "whatsapp",
            inCall = true,
            call = true,
            who = who
        )
        val frame = phoneFrame(LocalDensity.current.density)
        Box(Modifier.fillMaxSize().background(if (dark) Color(0xFF15181C) else Color(0xFF2B3138))) {
            // The phone's bars and its camera cutout, which the pill's windows keep clear of.
            Box(Modifier.fillMaxWidth().height(24.dp).background(Color(0xFF0B0D10)))
            Box(Modifier.align(Alignment.TopCenter).padding(top = 6.dp).size(18.dp).background(Color.Black, CircleShape))
            Box(Modifier.align(Alignment.BottomCenter).fillMaxWidth().height(48.dp).background(Color(0xFF0B0D10)))
            // A call screen: the person, the time, and its buttons at the bottom, above the navigation bar.
            Column(Modifier.fillMaxWidth().padding(top = 72.dp), horizontalAlignment = Alignment.CenterHorizontally) {
                Box(Modifier.size(96.dp).background(Color(0xFF55606A), CircleShape))
                Spacer(Modifier.height(12.dp))
                Text(who, color = Color.White, fontSize = 22.sp)
                Text("01:40", color = Color(0xFFB8C2CA), fontSize = 14.sp)
            }
            Row(
                Modifier.align(Alignment.BottomCenter).padding(bottom = 72.dp),
                horizontalArrangement = Arrangement.spacedBy(28.dp)
            ) {
                repeat(3) { Box(Modifier.size(56.dp).background(Color(0xFF33414B), CircleShape)) }
                Box(Modifier.size(56.dp).background(Color(0xFFE53935), CircleShape))
            }
            PlacedPill(frame, state)
        }
    }
}
