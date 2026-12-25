package com.echoledger.mobile.madad.call

import android.app.Application
import androidx.activity.ComponentActivity
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.performSemanticsAction
import androidx.compose.ui.unit.dp
import com.echoledger.mobile.madad.CallActions
import com.echoledger.mobile.madad.CallNow
import com.echoledger.mobile.madad.CallState
import com.echoledger.mobile.madad.CallTheme
import com.echoledger.mobile.madad.SavedCall
import com.echoledger.mobile.ui.v2.components.ShareCapture
import com.github.takahirom.roborazzi.captureScreenRoboImage
import java.io.File
import kotlinx.coroutines.flow.MutableStateFlow
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/** The call in the bubble over another app: small, and as a whole screen. Its pictures are written when recording. */
@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w360dp-h740dp-xhdpi", application = Application::class)
class CallBubbleTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/call")
    private val record = System.getProperty("roborazzi.test.record") == "true"
    private val did = ArrayList<String>()

    private class Look(
        val name: String,
        val ms: Long,
        val language: String,
        val full: Boolean = false,
        val stopAgain: Boolean = false,
        val hidden: Boolean = true,
        val state: (CallState) -> CallState = { it }
    ) {
        val now: CallNow get() = SavedCall.at(language, ms).let { it.copy(state = it.state?.let(state)) }
    }

    private var look by mutableStateOf(Look("first", SavedCall.TALK, "ur"))

    private fun show(first: Look) {
        look = first
        compose.setContent {
            // The call's own app behind it.
            Box(Modifier.fillMaxSize().background(Color(0xFF35506B)), Alignment.BottomCenter) {
                key(look.language) { CallTheme(look.language, dark = true) { Bubble(look) } }
            }
        }
        compose.waitForIdle()
    }

    @androidx.compose.runtime.Composable
    private fun Bubble(look: Look) {
        val around = if (look.full) Modifier.fillMaxSize() else Modifier.padding(8.dp).width(344.dp)
        Box(around.testTag("bubble")) {
            CallBubbleBody(
                look.now,
                CallBubble(MutableStateFlow(null), { look.language }, { did += it.toString() }, { did += "mark" }),
                CallActions({ did += "send" }, back = { did += "back" }, stop = { did += "stop" }, pause = { did += "pause" }),
                BubbleWindow(
                    look.full,
                    captions = 190.dp,
                    look.hidden,
                    ShareCapture(look.hidden) { did += "share" },
                    { look.ms },
                    look.stopAgain,
                    dragBy = { _, _ -> did += "drag" },
                    size = { did += "full $it" },
                    close = { did += "close" }
                )
            )
        }
    }

    private fun turns(to: Look) {
        look = to
        compose.waitForIdle()
    }

    private fun word(key: String) = SavedCall.words(look.language).word(key)

    private fun has(text: String) = compose.onAllNodes(
        SemanticsMatcher("reads $text") { node ->
            node.config.getOrNull(SemanticsProperties.Text).orEmpty().any { text in it.text }
        }
    ).fetchSemanticsNodes().isNotEmpty()

    @Test
    fun `the small window never moves by itself, whatever is said in it`() {
        show(Look("talk", SavedCall.BEFORE + 1_000, "ur"))
        val height = compose.onNodeWithTag("bubble").fetchSemanticsNode().size.height
        for (ms in SavedCall.BEFORE + 1_000..SavedCall.TALK step 2_500) {
            turns(Look("talk", ms, "ur"))
            if (look.now.card == null) assertEquals("at $ms", height, compose.onNodeWithTag("bubble").fetchSemanticsNode().size.height)
        }
    }

    @Test
    fun `it says why nothing comes, and one thing at a time`() {
        val notes = listOf("window.pausedStrip", "window.crashed", "strip.noChecks", "strip.checksUsedUp")
        fun says() = notes.filter { has(word(it)) }
        for (language in listOf("ur", "ar", "en")) {
            val good = Look("talk", SavedCall.TALK, language)
            if (language == "ur") show(good) else turns(good)
            assertEquals(language, emptyList<String>(), says())
            turns(Look("paused", SavedCall.TALK, language) { it.copy(state = "paused", checks = "paused") })
            assertEquals(language, listOf(notes[0]), says())
            turns(Look("lost", SavedCall.TALK, language) { it.copy(captions = "reconnecting", checks = "paused") })
            assertEquals(language, listOf(notes[1]), says())
            turns(Look("no-checks", SavedCall.TALK, language) { it.copy(checks = "paused") })
            assertEquals(language, listOf(notes[2]), says())
            turns(Look("no-checks-left", SavedCall.TALK, language) { it.copy(checks = "paused", checksWhy = "used_up") })
            assertEquals(language, listOf(notes[3]), says())
        }
    }

    @Test
    fun `its two buttons are large enough and do what they say`() {
        show(Look("price", SavedCall.PRICE, "ur"))
        for (node in compose.onAllNodes(hasClickAction()).fetchSemanticsNodes()) {
            assertTrue("${node.config} is ${node.size}", node.size.width >= 96 && node.size.height >= 96)
        }
        for (name in listOf("L.max", "window.close")) {
            compose.onNode(hasContentDescription(word(name)) and hasClickAction()).performSemanticsAction(SemanticsActions.OnClick)
        }
        assertEquals(listOf("full true", "close"), did)
    }

    @Test
    fun `its pictures`() {
        val looks = SavedCall.run {
            listOf("ur", "ar", "en").flatMap { language ->
                listOf(
                    Look("bubble-talk", TALK, language),
                    Look("bubble-price", PRICE, language),
                    Look("bubble-seen", NOT_SURE, language, hidden = false),
                    Look("bubble-paused", TALK, language) { it.copy(state = "paused", checks = "paused") },
                    Look("bubble-no-checks", TALK, language) { it.copy(checks = "paused") },
                    Look("bubble-full", PRICE, language, full = true, stopAgain = true)
                )
            }
        }
        show(looks.first())
        for (one in looks) {
            turns(one)
            if (record) captureScreenRoboImage(File(out, "${one.name}-${one.language}.png"))
        }
    }
}
