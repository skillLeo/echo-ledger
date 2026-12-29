package com.echoledger.mobile.madad.after

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.test.performClick
import androidx.compose.ui.unit.Density
import com.echoledger.mobile.madad.people.PeopleTheme
import com.echoledger.mobile.madad.people.says
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.util.AppClock
import com.github.takahirom.roborazzi.captureRoboImage
import java.io.File
import org.junit.After
import org.junit.Before
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * The page after a call in pictures (65 and 66): "What now?" in each of its states, "Check", "Send" and the answer, in English,
 * Urdu and Arabic, light and dark, on the narrowest phone and with letters twice as large. Written when recording.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w360dp-h780dp-xhdpi")
class AfterShotsTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/after")
    private val record = System.getProperty("roborazzi.test.record") == "true"

    private class Look(val language: String, val dark: Boolean = false, val scale: Float = 1f) {
        override fun toString() = "$language-${if (dark) "dark" else "light"}${if (scale > 1f) "-${(scale * 100).toInt()}" else ""}"
    }

    private var look by mutableStateOf(Look("en"))
    private val all = listOf("en", "ur", "ar").flatMap { listOf(Look(it), Look(it, dark = true)) }
    private val large = listOf(Look("en", scale = 2f), Look("ur", scale = 2f))

    @Before
    fun at() = AppClock.fix(AfterSample.NOW, AfterSample.ZONE)

    @After
    fun away() = AppClock.reset()

    /** [taps] are pressed in each look before its picture; [until] is a sentence of the picture. All of them in its language. */
    private fun take(
        name: String,
        looks: List<Look> = all,
        taps: (String) -> List<String> = { emptyList() },
        until: (String) -> String,
        page: @Composable (language: String) -> Unit
    ) {
        show {
            val now = look
            key(now) {
                CompositionLocalProvider(LocalDensity provides Density(LocalDensity.current.density, now.scale)) {
                    EchoV2Theme(darkTheme = now.dark, language = if (now.language == "ur") EchoLanguage.Urdu else EchoLanguage.English) {
                        CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                            PeopleTheme(now.language) {
                                Box(Modifier.fillMaxSize().background(EchoV2.colors.bgCanvas)) { page(now.language) }
                            }
                        }
                    }
                }
            }
        }
        for (one in looks) {
            look = one
            compose.waitForIdle()
            for (text in taps(one.language)) {
                val button = says(text, whole = true) and hasClickAction()
                pumpUntil("$text in $one") { compose.onAllNodes(button).fetchSemanticsNodes().isNotEmpty() }
                compose.onAllNodes(button)[0].performClick()
                compose.waitForIdle()
            }
            pumpUntil("$name in $one") { compose.onAllNodes(says(until(one.language))).fetchSemanticsNodes().isNotEmpty() }
            if (record) compose.onRoot().captureRoboImage(File(out, "$name-$one.png").path)
        }
    }

    private fun words(sample: String, language: String) = AfterSample.call(sample, language).words

    @Composable
    private fun Call(sample: String, language: String) {
        val server = FakeAfter(AfterSample.call(sample, language))
        CallAfter("s1", AfterAround({ server }, FakeDoor(), onBack = {}, onHear = { _, _ -> }, asks = FakeAsks())) {}
    }

    private fun now(sample: String, looks: List<Look> = all) =
        take(sample, looks, until = { words(sample, it).say("now") }) { Call(sample, it) }

    private fun checked(name: String, sample: String, looks: List<Look> = all) = take(
        name,
        looks,
        taps = { listOf(words(sample, it).say("check_and_send")) },
        until = { words(sample, it).say("check") }
    ) { Call(sample, it) }

    private fun answer(
        name: String,
        looks: List<Look> = all,
        taps: (String) -> List<String> = { emptyList() },
        of: (language: String) -> AnswerPage
    ) = take(name, looks, taps, until = { if (taps(it).isEmpty()) of(it).title else of(it).words.say("only") }) { language ->
        val server = FakeAfter(answer = of(language)).apply { fair = AfterSample.fair(language) }
        AnswerAfter("p1", AfterAround({ server }, FakeDoor(), onBack = {}, onProject = {}, asks = FakeAsks())) {}
    }

    @Test
    fun ready() = now("ready", all + large)

    @Test
    fun oneSide() = now("one-side")

    @Test
    fun keep() = now("keep")

    @Test
    fun who() = now("who")

    @Test
    fun making() = now("making")

    @Test
    fun sent() = now("sent")

    @Test
    @Config(qualifiers = "w360dp-h1700dp-xhdpi")
    fun check() = checked("check", "ready", all + large)

    @Test
    @Config(qualifiers = "w360dp-h1700dp-xhdpi")
    fun question() = checked("check-question", "question")

    @Test
    @Config(qualifiers = "w360dp-h1700dp-xhdpi")
    fun checkOneSide() = checked("check-one-side", "one-side")

    @Test
    @Config(qualifiers = "w360dp-h1400dp-xhdpi")
    fun gift() = checked("check-gift", "gift")

    @Test
    @Config(qualifiers = "w360dp-h1400dp-xhdpi")
    fun giftInPrice() = checked("check-gift-in-price", "gift-in-price")

    private fun sending(name: String, sample: String) = take(name, until = { AfterSample.send(sample, it).title }) { language ->
        val server = FakeAfter(send = AfterSample.send(sample, language))
        val scope = rememberCoroutineScope()
        val desk = remember(language) { SendDesk("p1", server, FakeDoor(), scope) }
        SendAfter(desk, Head("Ahmed · Falcon Trading", ""), AfterAround({ server }, FakeDoor(), onBack = {})) {}
    }

    @Test
    @Config(qualifiers = "w360dp-h1100dp-xhdpi")
    fun send() = sending("send", "next")

    @Test
    @Config(qualifiers = "w360dp-h1100dp-xhdpi")
    fun didYouPressSend() = sending("send-press", "press")

    @Test
    fun change() = answer("change", all + large) { AfterSample.answer("change", it) }

    @Test
    fun oneOfTwo() = answer("change-one-of-two") { AfterSample.two(it) }

    @Test
    @Config(qualifiers = "w360dp-h1100dp-xhdpi")
    fun somethingElse() = answer("change-offer", taps = { listOf(AfterSample.answer("change", it).words.say("something_else")) }) {
        AfterSample.answer("change", it)
    }

    @Test
    fun yourAnswer() = answer("change-your-answer", taps = { language ->
        val keep = AfterSample.two(language).changes.first().ways.first { it.`do` == "keep" }.text
        listOf(keep, keep)
    }) { AfterSample.two(it) }

    @Test
    fun agreed() = answer("agreed") { AfterSample.answer("agreed", it) }

    @Test
    fun no() = answer("no") { AfterSample.answer("no", it) }

    @Test
    fun waiting() = answer("waiting") { AfterSample.answer("offered", it) }
}
