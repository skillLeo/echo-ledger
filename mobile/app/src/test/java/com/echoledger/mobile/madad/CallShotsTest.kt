package com.echoledger.mobile.madad

import android.app.Application
import android.content.res.Configuration
import androidx.activity.ComponentActivity
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.unit.Density
import com.github.takahirom.roborazzi.captureScreenRoboImage
import java.io.File
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * The call on the phone in pictures, at the moments of the design's own (26 to 29) and at every other card of the saved
 * story: in Urdu, Arabic and English, dark and light, on a narrow phone and with large letters. Written when recording.
 */
@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w390dp-h844dp-xhdpi", application = Application::class)
class CallShotsTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/call")
    private val record = System.getProperty("roborazzi.test.record") == "true"

    private class Shot(
        val name: String,
        val ms: Long,
        val language: String,
        val dark: Boolean = true,
        val scale: Float = 1f,
        val used: Boolean = false,
        val checksUsed: Boolean = false,
        val rests: Boolean = false
    ) {
        /** [used]: with suggested answers that are used up, [checksUsed]: with checks that are, [rests]: no model answers for now. */
        fun call(): CallNow {
            var call = SavedCall.at(language, ms)
            if (used) call = call.copy(state = call.state?.copy(sentences = "off", sentencesWhy = "used_up"))
            if (rests) call = call.copy(state = call.state?.copy(sentences = "off", sentencesWhy = "resting", looks = "off"))
            if (checksUsed) call = call.copy(state = call.state?.copy(checks = "paused", checksWhy = "used_up"))
            return call
        }
    }

    private var shot by mutableStateOf(Shot("first", SavedCall.BEFORE, "ur"))

    private fun take(shots: List<Shot>) {
        compose.setContent {
            val one = shot
            val config = Configuration(LocalConfiguration.current).apply { fontScale = one.scale }
            val density = Density(LocalContext.current.createConfigurationContext(config))
            CompositionLocalProvider(LocalDensity provides density, LocalConfiguration provides config) {
                key(one) {
                    CallTheme(one.language, one.dark) {
                        val call = one.call()
                        CallScreen(call, CallAround(hidden = true, "Madad", { one.ms }, myVoice = true, theirVoice = true), everything)
                    }
                }
            }
        }
        for (one in shots) {
            shot = one
            compose.waitForIdle()
            val look = "${one.language}-${if (one.dark) "dark" else "light"}${if (one.scale > 1f) "-${(one.scale * 100).toInt()}" else ""}"
            if (record) captureScreenRoboImage(File(out, "${one.name}-$look.png"))
        }
    }

    private val nothing = {}
    private val everything =
        CallActions({}, nothing, nothing, nothing, nothing, nothing, nothing, nothing, nothing, sendCard = {}, hear = {})

    private val four = SavedCall.run { listOf("before" to BEFORE, "talk" to TALK, "price" to PRICE, "agreed" to AGREED) }

    @Test
    fun `the four screens in three languages`() = take(
        listOf("ur", "ar", "en").flatMap { language -> four.map { (name, ms) -> Shot(name, ms, language) } } +
            four.map { (name, ms) -> Shot(name, ms, "ur", dark = false) } + Shot("price", SavedCall.PRICE, "ar", dark = false)
    )

    @Test
    fun `the other cards`() = take(
        SavedCall.run { listOf("not-sure" to NOT_SURE, "day-off" to DAY_OFF, "clocks" to CLOCKS, "read-back" to READ_BACK) }
            .flatMap { (name, ms) -> listOf(Shot(name, ms, "ur"), Shot(name, ms, "en", dark = false)) }
    )

    @Test
    @Config(qualifiers = "w360dp-h740dp-xhdpi")
    fun `a narrow phone, with large letters too`() = take(
        four.flatMap { (name, ms) ->
            val on = "narrow-$name"
            listOf(Shot(on, ms, "ur"), Shot(on, ms, "ur", scale = 1.5f), Shot(on, ms, "en", scale = 2f))
        }
    )

    private val used = SavedCall.run { listOf("used-up" to TALK, "used-up-sentence" to PRICE) }

    @Test
    fun `suggested answers that are used up`() = take(
        used.flatMap { (name, ms) ->
            listOf("ur", "ar", "en").map { Shot(name, ms, it, used = true) } + Shot(name, ms, "ur", dark = false, used = true)
        }
    )

    @Test
    @Config(qualifiers = "w360dp-h740dp-xhdpi")
    fun `suggested answers that are used up, on a narrow phone, with large letters too`() = take(
        used.flatMap { (name, ms) ->
            val on = "narrow-$name"
            listOf(1f, 1.5f, 2f).map { Shot(on, ms, "ur", scale = it, used = true) } + Shot(on, ms, "en", used = true)
        }
    )

    @Test
    @Config(qualifiers = "w360dp-h740dp-xhdpi")
    fun `suggested answers that are paused for now`() = take(
        listOf("ur", "ar", "en").map { Shot("narrow-resting", SavedCall.TALK, it, rests = true) } +
            Shot("narrow-resting", SavedCall.TALK, "ur", dark = false, scale = 2f, rests = true) +
            Shot("narrow-resting-sentence", SavedCall.PRICE, "ur", rests = true)
    )

    @Test
    @Config(qualifiers = "w360dp-h740dp-xhdpi")
    fun `checks that are used up, and with them the suggested answers`() = take(
        listOf("ur", "ar", "en").map { Shot("narrow-checks-used-up", SavedCall.TALK, it, checksUsed = true) } +
            Shot("narrow-checks-used-up", SavedCall.TALK, "ur", dark = false, scale = 2f, checksUsed = true) +
            Shot("narrow-both-used-up", SavedCall.TALK, "ur", used = true, checksUsed = true)
    )
}
