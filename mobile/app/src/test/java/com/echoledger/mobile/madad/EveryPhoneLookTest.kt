package com.echoledger.mobile.madad

import android.app.Application
import android.content.res.Configuration
import androidx.activity.ComponentActivity
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.offset
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.text.BasicText
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.LayoutDirection
import androidx.compose.ui.unit.dp
import com.github.takahirom.roborazzi.captureScreenRoboImage
import java.io.File
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * Every look of a call on the phone, in Arabic, Urdu and English, on a narrow phone (360 dp) with letters of 100 and 200 %:
 * each one is measured (LookMeasure), and drawn when recording, by the names the page of all looks sorts them by.
 */
@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w360dp-h740dp-xhdpi", application = Application::class)
class EveryPhoneLookTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/every-look")
    private val record = System.getProperty("roborazzi.test.record") == "true"

    private class Look(
        val name: String,
        val ms: Long,
        val hidden: Boolean = true,
        val myVoice: Boolean = true,
        val theirVoice: Boolean = true,
        val change: (CallNow) -> CallNow = { it }
    )

    private class Shot(val look: Look, val language: String, val dark: Boolean, val scale: Float)

    private fun CallNow.where(change: CallState.() -> CallState) = copy(state = state?.change())

    /** Without what else is open, so that the look itself is seen. */
    private fun CallNow.alone() = copy(card = null, say = null)

    private val looks = SavedCall.run {
        listOf(
            Look("first", BEFORE) { CallNow() },
            Look("before", BEFORE),
            Look("before-no-voice", BEFORE, myVoice = false, theirVoice = false),
            Look("talk", TALK),
            Look("captions-only", TALK) { it.alone().where { copy(level = "captions") } },
            Look("long-app-name", TALK) { it.where { copy(app = "Microsoft Teams (work or school)") } },
            Look("paused", TALK) { it.where { copy(state = "paused") } },
            Look("captions-away", TALK) { it.where { copy(captions = "reconnecting") } },
            Look("captions-off", TALK) { it.where { copy(captions = "off") } },
            Look("price", PRICE),
            Look("not-sure", NOT_SURE),
            Look("day-off", DAY_OFF),
            Look("day-off-screen-seen", DAY_OFF, hidden = false),
            Look("clocks", CLOCKS),
            Look("missed", CLOCKS) { now -> now.alone().copy(say = missed(now)) },
            Look("read-back", READ_BACK),
            Look("waits-for-them", READ_BACK) { it.alone().copy(agreed = it.agreed.copy(state = "waiting_them")) },
            Look("their-yes-by-hand", READ_BACK) {
                it.alone().copy(agreed = it.agreed.copy(state = "waiting_them")).where { copy(checks = "off") }
            },
            Look("your-yes", READ_BACK) { it.alone().copy(agreed = it.agreed.copy(state = "waiting_me")) },
            Look("agreed", AGREED),
            Look("ended", AGREED) { it.alone().where { copy(state = "ended") } }
        )
    }

    private fun missed(now: CallNow): Say {
        val theirs = now.lines.map { it.line }.filter { it.side == "them" && it.translation != null }.takeLast(3)
        val points = theirs.map { Say.Point(it.id, it.translation!!.text) }
        return Say("missed-1", "missed", now.state?.sides?.me?.lang, points = points)
    }

    private val nothing = {}
    private val everything = CallActions({}, nothing, nothing, nothing, nothing, nothing, nothing, nothing, nothing, hear = {})

    private var shot by mutableStateOf<Shot?>(null)

    @Composable
    private fun Drawn(one: Shot) {
        val config = Configuration(LocalConfiguration.current).apply { fontScale = one.scale }
        val density = Density(LocalContext.current.createConfigurationContext(config))
        CompositionLocalProvider(LocalDensity provides density, LocalConfiguration provides config) {
            CallTheme(one.language, one.dark) {
                val look = one.look
                val around = CallAround(look.hidden, "Madad", { look.ms }, look.myVoice, look.theirVoice)
                CallScreen(look.change(SavedCall.at(one.language, look.ms)), around, everything)
            }
        }
    }

    private fun draw(one: Shot) {
        shot = one
        compose.waitForIdle()
        if (!record) return
        val size = if (one.scale > 1f) "360-${(one.scale * 100).toInt()}" else "360"
        val name = "phoneCall_${one.look.name}_${size}_${if (one.dark) "dark" else "light"}_${one.language}.png"
        captureScreenRoboImage(File(out, name))
    }

    private fun every(language: String) {
        compose.setContent { shot?.let { key(it) { Drawn(it) } } }
        val measure = LookMeasure(compose)
        val wrong = looks.flatMap { look ->
            listOf(1f, 2f).flatMap { scale ->
                draw(Shot(look, language, dark = true, scale))
                measure.findings().map { "${look.name}, $language, ${(scale * 100).toInt()} %: $it" }
            }
        }
        if (record) looks.forEach { draw(Shot(it, language, dark = false, scale = 1f)) }
        assertEquals("", wrong.joinToString("\n"))
    }

    @Test
    fun `every look in Urdu`() = every("ur")

    @Test
    fun `every look in Arabic`() = every("ar")

    @Test
    fun `every look in English`() = every("en")

    private var built by mutableStateOf<@Composable () -> Unit>({})

    private fun found(vararg kinds: String, what: @Composable () -> Unit) {
        built = what
        compose.waitForIdle()
        val all = LookMeasure(compose).findings()
        assertEquals("$all", kinds.toSet(), all.map { it.substringBefore(':').substringBefore(" 4") }.toSet())
    }

    /** A measure that finds nothing would be green too: each kind of mistake is built once and must be found. */
    @Test
    fun `each kind of mistake is found, and a screen without one is clean`() {
        compose.setContent { Box(Modifier.fillMaxSize()) { built() } }
        val arabic = "\u0627\u0644\u0633\u0639\u0631"
        fun named(name: String) = Modifier.semantics { contentDescription = name }
        val button = Modifier.size(48.dp).clickable {}
        found {
            Column {
                CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Rtl) { BasicText("$arabic 4,000 $arabic 09:30") }
                Box(button.then(named("one")))
                Box(button.then(named("two")))
            }
        }
        found("CUT") { BasicText("words that do not fit", Modifier.width(40.dp), maxLines = 1, overflow = TextOverflow.Ellipsis) }
        found("NUMBER") { BasicText("4,000,000,000", Modifier.width(30.dp)) }
        found("NUMBER") { BasicText("\u202E4,000\u202C") }
        found("BESIDE THE SCREEN") { BasicText("words", Modifier.offset(x = (-20).dp)) }
        found("UNDER THE EDGE") { BasicText("words", Modifier.offset(y = 730.dp).height(40.dp)) }
        found("SMALL") { Box(Modifier.size(40.dp).clickable {}.then(named("one"))) }
        found("NO NAME") { Box(button) }
        found("ON TOP OF EACH OTHER") {
            Box(button.then(named("one")))
            Box(Modifier.offset(x = 20.dp).then(button).then(named("two")))
        }
    }

    @Test
    fun `the newest line stays whole in sight in every look of a running call`() {
        compose.setContent { shot?.let { key(it) { Drawn(it) } } }
        val measure = LookMeasure(compose)
        val wrong = listOf("ur", "ar", "en").flatMap { language ->
            looks.filter { it.name !in listOf("first", "before", "before-no-voice", "agreed", "ended") }.flatMap { look ->
                draw(Shot(look, language, dark = true, scale = 1f))
                val newest = look.change(SavedCall.at(language, look.ms)).lines.last { !it.gone }.line
                val reads = newest.translation?.text ?: newest.shown.text
                measure.findings(reads).filter { it.startsWith("NOT") }.map { "${look.name}, $language: $it" }
            }
        }
        assertEquals("", wrong.joinToString("\n"))
        assertTrue(looks.size > 15)
    }
}
