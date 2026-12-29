package com.echoledger.mobile.madad

import android.app.Application
import androidx.activity.ComponentActivity
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.performClick
import androidx.compose.ui.unit.dp
import com.echoledger.mobile.data.SegmentDto
import com.echoledger.mobile.data.WordDto
import com.echoledger.mobile.ui.LocalListenAgain
import com.echoledger.mobile.ui.v2.library.LineUi
import com.echoledger.mobile.ui.v2.library.TranscriptRow
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.github.takahirom.roborazzi.captureScreenRoboImage
import java.io.File
import kotlinx.serialization.json.JsonPrimitive
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/** Pictures of what stays unclear, in a call and in a saved recording, in three languages, light and dark. All words are invented. */
@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w390dp-h600dp-xhdpi", application = Application::class)
class UnclearShotsTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/unclear")

    /** What the other side said, what it means for our user, and the word in both that nobody heard for sure. */
    private class Said(val lang: String, val text: String, val word: String, val to: String, val means: String, val there: String)

    private val said = mapOf(
        "en" to Said("ur", "نمونے جمعرات کو روانہ ہوں گے۔", "جمعرات", "en", "The samples leave on Thursday.", "Thursday"),
        "ur" to Said("en", "The samples leave on Thursday.", "Thursday", "ur", "نمونے جمعرات کو روانہ ہوں گے۔", "جمعرات"),
        "ar" to Said("en", "The samples leave on Thursday.", "Thursday", "ar", "ستُشحن العينات يوم الخميس.", "الخميس")
    )

    private fun place(text: String, word: String) = text.indexOf(word).let { listOf(it, it + word.length) }

    private fun call(language: String) = said.getValue(language).run {
        val fact = Fact(
            "f",
            "word",
            JsonPrimitive(word),
            state = "unsure",
            inShown = place(text, word),
            inTranslation = place(means, there)
        )
        val line = CallLine(
            "them-1",
            "them",
            rev = 1,
            state = "unsure",
            startMs = 100_000,
            lang = lang,
            shown = CallLine.Shown(text),
            translation = CallLine.Translation(to, means, "settled"),
            facts = listOf(fact)
        )
        val sides = CallState.Sides(CallState.Side(language), CallState.Side(lang))
        CallState("live", sides = sides, checks = "on") to listOf(StoredLine(line))
    }

    /** One word that nobody heard for sure, and a line that is unclear as a whole. */
    private fun saved(language: String): List<LineUi> {
        val text = said.values.firstOrNull { it.to == language }!!
        val words = text.means.split(' ').mapIndexed { i, word ->
            WordDto(word, 1_000L + i * 400, 1_400L + i * 400, if (text.there in word) 0.3 else 0.95)
        }
        return listOf(
            SegmentDto(2, "Sana", 1_000, 4_000, text.means, words),
            SegmentDto(1, "Me", 5_000, 8_000, text.means, uncertain = true)
        ).mapIndexed { i, line ->
            LineUi(i, line, line.speaker, newTurn = true, words = null, keptOriginal = false, active = false, found = false, spoken = -1)
        }
    }

    @Test
    fun `in a call and saved`() {
        var look by mutableStateOf("en" to true)
        var isSaved by mutableStateOf(false)
        compose.setContent {
            val (language, dark) = look
            key(look, isSaved) {
                if (isSaved) {
                    EchoV2Theme(darkTheme = dark, language = if (language == "ur") EchoLanguage.Urdu else EchoLanguage.English) {
                        CompositionLocalProvider(LocalListenAgain provides { }) {
                            Column(Modifier.fillMaxSize().background(EchoV2.colors.bgCanvas)) {
                                for (line in saved(language)) TranscriptRow(line, canPlay = true, onPlay = { }, onActions = { })
                            }
                        }
                    }
                } else {
                    val (state, lines) = call(language)
                    CallTheme(language, dark) {
                        val ground = Modifier.fillMaxSize().background(CallLook.colors.app.bgCanvas)
                        LinesAndHelp(lines, state, LineSays({ }, { 101_000L }), names = null, room = 500.dp, ground) { }
                    }
                }
            }
        }
        for (language in listOf("en", "ur", "ar")) {
            for (dark in listOf(true, false)) {
                for (savedNow in listOf(false, true)) {
                    look = language to dark
                    isSaved = savedNow
                    compose.waitForIdle()
                    val name = "${if (savedNow) "saved" else "call"}-$language-${if (dark) "dark" else "light"}"
                    val record = System.getProperty("roborazzi.test.record") == "true"
                    if (record) captureScreenRoboImage(File(out, "$name.png"))
                    if (savedNow) continue
                    compose.onNode(hasText(SavedCall.words(language).word("again.askThem")) and hasClickAction()).performClick()
                    compose.waitForIdle()
                    if (record) captureScreenRoboImage(File(out, "$name-asked.png"))
                }
            }
        }
    }
}
