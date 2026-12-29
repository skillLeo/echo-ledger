package com.echoledger.mobile.madad

import android.app.Application
import android.content.ClipboardManager
import androidx.activity.ComponentActivity
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.performClick
import androidx.compose.ui.text.TextLayoutResult
import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.dp
import com.github.takahirom.roborazzi.captureScreenRoboImage
import java.io.File
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.booleanOrNull
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/** "Listen again" and "Ask again" on a line that stays unclear: the cases of tokens/words/ask_again.json, and those of the computer. */
@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w390dp-h844dp-xhdpi", application = Application::class)
class AskThemTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val live = CallState("live", sides = CallState.Sides(CallState.Side("ur"), CallState.Side("en")), checks = "on")
    private val shared = CallJson.parseToJsonElement(File("../../tokens/words/ask_again.json").readText()).jsonObject
    private val cases = shared.getValue("cases").jsonArray.map { it.jsonObject }
    private fun JsonObject.text(key: String) = (this[key] as? JsonPrimitive)?.contentOrNull

    private fun reading(of: JsonElement) = of.jsonObject.run {
        Fact.Reading(get("value") ?: UNREADABLE, text("unit"), text("kind"), text("text").orEmpty(), text("ears")!!.toInt())
    }

    private fun fact(kind: String, state: String, readings: List<Fact.Reading>) = Fact(
        "f",
        kind,
        readings.firstOrNull { it.value !is JsonNull }?.value ?: JsonPrimitive("ship"),
        state = state,
        inShown = listOf(10, 13),
        readings = readings,
        question = if (state == "ask") Fact.Question("en", "15% or 50%?") else null
    )

    private fun line(
        id: String,
        state: String,
        vararg facts: Fact,
        side: String = "them",
        lang: String? = "en",
        cut: Boolean = false,
        startMs: Long = 100_000
    ) = StoredLine(
        CallLine(
            id,
            side,
            rev = 1,
            state = state,
            startMs = startMs,
            lang = lang,
            cut = cut,
            shown = CallLine.Shown("I can pay 15% or 50%? first."),
            translation = CallLine.Translation("ur", "میں پہلے کچھ دے سکتا ہوں۔", "settled"),
            facts = facts.toList()
        ),
        wasCut = cut
    )

    private fun of(case: JsonObject) = case.text("state")!!.let { state ->
        val readings = case.getValue("readings").jsonArray.map(::reading)
        line("them-1", state, fact(case.text("kind")!!, state, readings), lang = case.text("lang"))
    }

    private val pair = listOf(15, 50).map { Fact.Reading(JsonPrimitive(it), text = "$it%", ears = 1) }
    private val open = line("them-1", "ask", fact("percent", "ask", pair))
    private val unclear = line("them-1", "unsure", fact("word", "unsure", emptyList()))
    private val said = line("me-2", "clear", side = "me", startMs = 101_000)
    private val theirs = line("them-3", "clear", startMs = 102_000)

    @Test
    fun `the sentence is right in every case of the shared table`() {
        assertTrue(cases.size > 20)
        for (case in cases) {
            val newest = case.getValue("newest").jsonPrimitive.booleanOrNull!!
            assertEquals(case.text("name"), case.text("says"), askThem(of(case), live, newest, SavedCall.words("en"))?.text)
        }
    }

    @Test
    fun `it asks for what the note beside it asks, when a line has more than one thing that is unclear`() {
        val lines = shared.getValue("lines_with_more").jsonArray.map { it.jsonObject }
        assertTrue(lines.size > 5)
        for (case in lines) {
            val name = case.text("name")!!
            val newest = case.getValue("newest").jsonPrimitive.booleanOrNull!!
            val facts = case.getValue("facts").jsonArray.map { it.jsonObject }.mapIndexed { n, one ->
                fact(one.text("kind")!!, one.text("state")!!, one.getValue("readings").jsonArray.map(::reading))
                    .copy(id = "f$n", inShown = listOf(n, n + 1), question = one.text("question")?.let { Fact.Question("en", it) })
            }
            val stored = line("them-1", "ask", *facts.toTypedArray())
            assertEquals(name, case.text("says"), askThem(stored, live, newest, SavedCall.words("en"))?.text)
            val note = paintLine(stored, uiLang = "en", old = !newest, call = live).note as? LineNote.Ask
            assertEquals("$name: the note", if (newest) facts.first { it.look == FactState.ASK }.question?.text else null, note?.question)
        }
    }

    @Test
    fun `beside a word that was not heard clearly it never asks for another one`() {
        val one = fact("word", "unsure", listOf(Fact.Reading(JsonPrimitive("can"), text = "can", ears = 1)))
            .copy(id = "f1", inShown = listOf(2, 5))
        val two = fact("percent", "unsure", pair).copy(id = "f2")
        fun noteAndSentence(newest: Boolean, vararg facts: Fact): Pair<String?, String?> {
            val stored = line("them-1", "unsure", *facts)
            val note = paintLine(stored, uiLang = "en", old = !newest, call = live).note as? LineNote.NotHeard
            return note?.value to askThem(stored, live, newest, SavedCall.words("en"))?.text
        }
        val either = "Sorry, did you say 15% or 50%? One-five or five-zero?"
        assertEquals("can" to "Sorry, could you say the last part again?", noteAndSentence(true, one, two))
        assertEquals("15%" to either, noteAndSentence(true, two, one))
        assertEquals("an older line names no word", null to either, noteAndSentence(false, one, two))
    }

    @Test
    fun `it says what it means in our user's language, and nothing when that is theirs too`() {
        val urdu = askThem(open, live, true, SavedCall.words("ur"))!!
        assertEquals("Sorry, did you say 15% or 50%? One-five or five-zero?", urdu.text)
        assertEquals(AskThem.Said("ur", "معذرت، آپ نے 15% کہا یا 50%؟"), urdu.meaning)
        assertNull(askThem(open, live, true, SavedCall.words("en"))!!.meaning)
    }

    @Test
    fun `only what the other side said, while the call goes on`() {
        val words = SavedCall.words("en")
        for (side in listOf("me", "both")) assertNull(side, askThem(open.copy(line = open.line.copy(side = side)), live, true, words))
        for (state in listOf("before", "after", "ended")) assertNull(state, askThem(open, live.copy(state = state), true, words))
        assertNull(askThem(open, null, true, words))
        assertNotNull(askThem(open, live.copy(state = "paused"), true, words))
        assertNull(askThem(open.copy(gone = true), live, true, words))
        assertNull(askThem(open.copy(line = open.line.copy(state = "moving")), live, true, words))
        // A line that does not say its language: that of the side.
        val arab = live.copy(sides = CallState.Sides(CallState.Side("en"), CallState.Side("ar")))
        assertEquals("ar", askThem(unclear.copy(line = unclear.line.copy(lang = null)), arab, true, words)?.lang)
    }

    @Test
    fun `half a sentence is asked for, and a grey value only while it is grey`() {
        val words = SavedCall.words("en")
        val grey = fact("percent", "not_checked", pair.take(1))
        assertNotNull(askThem(line("them-1", "not_checked", cut = true), live.copy(checks = "off"), true, words))
        assertNull(askThem(line("them-1", "clear"), live, true, words))
        assertNotNull(askThem(line("them-1", "not_checked", grey), live, true, words))
        assertNull(askThem(line("them-1", "not_checked", grey), live.copy(checks = "off"), true, words))
    }

    @Test
    fun `an unclear line is heard again only while its sound is there, and an open question never`() {
        assertTrue(canHearUnclear(unclear, live, 100_000 + STILL_HEARD_MS))
        for (late in listOf(100_001 + STILL_HEARD_MS, null)) assertEquals(false, canHearUnclear(unclear, live, late))
        for (one in listOf(open, theirs, unclear.copy(gone = true))) assertEquals(false, canHearUnclear(one, live, 101_000))
        assertEquals(false, canHearUnclear(unclear, live.copy(state = "paused"), 101_000))
    }

    // On the screen

    private var language by mutableStateOf("en")
    private var dark by mutableStateOf(true)
    private var lines by mutableStateOf(listOf(open))
    private var call by mutableStateOf(live)
    private var letters by mutableFloatStateOf(1f)
    private var place by mutableStateOf<Modifier>(Modifier.fillMaxSize())
    private var room by mutableStateOf(500.dp)
    private var nowMs = 101_000L
    private val sent = mutableListOf<CallCommand>()
    private val says = LineSays({ sent += it }, { nowMs })

    private fun show(vararg now: StoredLine, code: String = "en") {
        lines = now.toList()
        language = code
        compose.setContent {
            key(language, dark) {
                CallTheme(language, dark) {
                    CompositionLocalProvider(LocalDensity provides Density(LocalDensity.current.density, letters)) {
                        LinesAndHelp(lines, call, says, names = null, room, place.background(CallLook.colors.app.bgCanvas)) { }
                    }
                }
            }
        }
    }

    private fun word(key: String) = SavedCall.words(language).word(key)

    /** By its name: in words, or for a screen reader when it is only a sign. */
    private fun button(key: String) = compose.onNode((hasText(word(key)) or hasContentDescription(word(key))) and hasClickAction())
    private val copied get() = compose.activity.getSystemService(ClipboardManager::class.java).primaryClip?.getItemAt(0)?.text?.toString()

    @Test
    fun `the newest line has both, and each does one thing`() {
        show(unclear)
        button("again.ask").performClick()
        assertEquals(listOf(CallCommand.hearAgain("them-1")), sent)
        button("again.askThem").performClick()
        compose.onNode(hasText("Sorry, could you say the last part again?")).assertExists()
        assertEquals("asking them sends nothing", 1, sent.size)
        button("strip.copy").performClick()
        assertEquals("Sorry, could you say the last part again?", copied)
        button("again.close").performClick()
        compose.onNode(hasText("Sorry, could you say the last part again?")).assertDoesNotExist()
    }

    @Test
    fun `a finger finds both in every language, and beside a question they move no word`() {
        show(unclear)
        val finger = 48 * compose.density.density - 1
        for (code in listOf("en", "ur", "ar")) {
            language = code
            lines = listOf(unclear)
            compose.waitForIdle()
            for (key in listOf("again.ask", "again.askThem")) {
                val size = button(key).fetchSemanticsNode().size
                assertTrue("$code $key: $size", size.width >= finger && size.height >= finger)
            }
            lines = listOf(open)
            val top = listOf("live", "ended").map { state ->
                call = live.copy(state = state)
                compose.waitForIdle()
                if (state == "live") button("again.askThem").assertExists() else button("again.askThem").assertDoesNotExist()
                compose.onNode(hasText("I can pay", substring = true)).fetchSemanticsNode().boundsInRoot.top
            }
            assertEquals(code, top[1], top[0], 1f)
            call = live
        }
    }

    @Test
    fun `two taps are one wish, and after a while without an answer it can be tapped again`() {
        show(unclear)
        repeat(2) { button("again.ask").performClick() }
        assertEquals(listOf(CallCommand.hearAgain("them-1")), sent)
        compose.mainClock.advanceTimeBy(5_100)
        button("again.ask").performClick()
        assertEquals(2, sent.size)
        // It listens, and stays unclear: that is an answer, and the next tap is a new wish.
        lines = listOf(line("them-1", "checking", fact("word", "checking", emptyList())))
        compose.waitForIdle()
        button("again.ask").assertDoesNotExist()
        lines = listOf(unclear)
        compose.waitForIdle()
        button("again.ask").performClick()
        assertEquals(3, sent.size)
    }

    @Test
    fun `under a line with a value to say yes to, two taps are one wish too`() {
        val price = Fact.Reading(JsonPrimitive(15_000), "riyal", text = "15,000", ears = 1)
        show(line("them-1", "not_checked", fact("amount", "not_checked", listOf(price)), cut = true))
        repeat(2) {
            compose.onNode(hasText("I can pay", substring = true) and hasClickAction()).performClick()
            button("again.ask").performClick()
        }
        assertEquals(listOf(CallCommand.hearAgain("them-1")), sent)
    }

    @Test
    fun `beside the word that was not heard clearly they move no word, also a long name on a small phone`() {
        show(unclear)
        for (code in listOf("en", "ur", "ar")) {
            language = code
            for ((wide, at) in listOf(390 to listOf(10, 13), 390 to listOf(23, 40), 360 to listOf(10, 13), 360 to listOf(23, 40))) {
                place = Modifier.width(wide.dp).fillMaxHeight()
                val top = listOf("checking", "unsure").map { state ->
                    val one = line("them-1", state, fact("word", state, emptyList()).copy(inShown = at))
                    lines = listOf(one.copy(line = one.line.copy(shown = CallLine.Shown("I can pay 15% first to Al Madina Trading."))))
                    compose.waitForIdle()
                    compose.onNode(hasText("میں", substring = true)).fetchSemanticsNode().boundsInRoot.top
                }
                button("again.ask").assertExists()
                button("again.askThem").assertExists()
                assertEquals("$code, $wide, $at", top[0], top[1], 1f)
            }
        }
    }

    @Test
    fun `a number that was not heard clearly is never cut`() {
        val price = line("them-1", "unsure", fact("amount", "unsure", emptyList()).copy(inShown = listOf(6, 22)))
        place = Modifier.width(360.dp).fillMaxHeight()
        show(price.copy(line = price.line.copy(shown = CallLine.Shown("It is 5,000,000 riyals in all."))))
        for (code in listOf("en", "ur", "ar")) {
            language = code
            compose.waitForIdle()
            val rows = compose.onAllNodes(hasText("5,000,000", substring = true), useUnmergedTree = true).fetchSemanticsNodes().map {
                mutableListOf<TextLayoutResult>().apply { it.config[SemanticsActions.GetTextLayoutResult].action!!(this) }.single()
            }
            assertEquals("$code: in the line and in the note", 2, rows.size)
            for (row in rows) assertEquals(code, false, row.isLineEllipsized(row.lineCount - 1))
        }
    }

    @Test
    fun `where there is no room the sentence is not offered, and an open one waits`() {
        show(open)
        val sentence = hasText("Sorry, did you say 15% or 50%? One-five or five-zero?")
        button("again.askThem").performClick()
        compose.onNode(sentence).assertIsDisplayed()
        room = 120.dp
        compose.waitForIdle()
        compose.onNode(sentence).assertDoesNotExist()
        button("again.askThem").assertDoesNotExist()
        room = 500.dp
        compose.waitForIdle()
        compose.onNode(sentence).assertIsDisplayed()
        button("again.askThem").assertExists()
    }

    @Test
    fun `on the call's screen the sentence takes its place from the help, and the lines stay where they are`() {
        val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/unclear")
        var round by mutableIntStateOf(0)
        // With every button that the head and the bar have in a real call: they decide how much room is left.
        val actions = CallActions({ sent += it }, back = { }, adjust = { }, languages = { }, mark = { }, pause = { }, stop = { })
        compose.setContent {
            key(round) {
                CallTheme(language, dark) {
                    CompositionLocalProvider(LocalDensity provides Density(LocalDensity.current.density, letters)) {
                        val around = CallAround(false, "Madad", { SavedCall.NOT_SURE })
                        // The moment of the design: 15 or 50, a card, and what to say about it.
                        CallScreen(remember { SavedCall.at(language, SavedCall.NOT_SURE) }, around, actions, place)
                    }
                }
            }
        }
        val dp = compose.density.density
        fun nodes(key: String) =
            compose.onAllNodes((hasText(word(key)) or hasContentDescription(word(key))) and hasClickAction()).fetchSemanticsNodes()
        for (code in listOf("en", "ur", "ar")) {
            for ((high, size) in listOf(740 to 1f, 740 to 1.3f, 740 to 2f, 640 to 1f)) {
                language = code
                letters = size
                place = Modifier.size(360.dp, high.dp)
                round++
                compose.waitForIdle()
                val at = "$code, $high, $size"
                val before = button("again.askThem").fetchSemanticsNode().boundsInRoot.top
                button("again.askThem").performClick()
                compose.waitForIdle()
                val asks = button("again.askThem").fetchSemanticsNode().boundsInRoot
                assertEquals("$at: the lines stay", before, asks.top, 1f)
                val sentence = compose.onAllNodes(SemanticsMatcher.keyIsDefined(SemanticsProperties.LiveRegion)).fetchSemanticsNodes()
                    .first { it.boundsInRoot.top >= asks.top }
                val seen = sentence.boundsInRoot.height
                assertTrue("$at: a row of it is seen, $seen", seen >= minOf(sentence.size.height.toFloat(), 22 * size * dp))
                for (key in listOf("strip.copy", "again.close")) {
                    val button = nodes(key).first { it.boundsInRoot.top >= sentence.boundsInRoot.top }
                    assertTrue("$at: $key is whole, ${button.boundsInRoot}", button.boundsInRoot.height >= 48 * dp - 1)
                    assertEquals("$at: $key", button.size.height.toFloat(), button.boundsInRoot.height, 1f)
                }
                val name = "screen-$code-$high-$size.png"
                if (System.getProperty("roborazzi.test.record") == "true") captureScreenRoboImage(File(out, name))
            }
            place = Modifier.size(740.dp, 360.dp)
            letters = 1f
            round++
            compose.waitForIdle()
            assertEquals("$code: the phone on its side", 0, nodes("again.askThem").size)
        }
    }

    @Test
    fun `an open question has only the sentence, and copies it without its meaning`() {
        show(open, code = "ur")
        button("again.ask").assertDoesNotExist()
        button("again.askThem").performClick()
        compose.onNode(hasText("معذرت، آپ نے", substring = true)).assertExists()
        button("strip.copy").performClick()
        assertEquals("Sorry, did you say 15% or 50%? One-five or five-zero?", copied)
        assertEquals(emptyList<CallCommand>(), sent)
    }

    @Test
    fun `an older line shows them after a tap, and our own words take nothing away`() {
        show(unclear, said)
        button("again.askThem").assertDoesNotExist()
        compose.onNode(hasText("I can pay", substring = true) and hasClickAction()).performClick()
        button("again.askThem").assertExists()
        button("again.ask").performClick()
        assertEquals(listOf(CallCommand.hearAgain("them-1")), sent)
        // The other side has gone on: "the last part" is another one now.
        lines = listOf(unclear, said, theirs)
        nowMs = 100_000L + STILL_HEARD_MS + 1
        compose.waitForIdle()
        button("again.askThem").assertDoesNotExist()
    }

    @Test
    fun `beside a note about the translation there is none, and an older line has them after a tap`() {
        val price = fact("amount", "clear", emptyList()).copy(id = "f1", inShown = listOf(2, 5))
        val mixed = line("them-1", "unsure", price, fact("word", "unsure", emptyList()))
        val doubted = mixed.line.translation!!.copy(doubt = listOf(CallLine.Doubt(listOf(0, 3), "f1")))
        val wrong = mixed.copy(line = mixed.line.copy(translation = doubted))
        show(mixed)
        button("again.askThem").assertExists()
        lines = listOf(wrong)
        compose.waitForIdle()
        button("again.askThem").assertDoesNotExist()
        button("again.ask").assertDoesNotExist()
        lines = listOf(wrong, said)
        compose.waitForIdle()
        compose.onNode(hasText("I can pay", substring = true) and hasClickAction()).performClick()
        button("again.askThem").assertExists()
    }

    @Test
    fun `a clear line has neither, and the sound that is gone is not asked for`() {
        show(theirs)
        button("again.ask").assertDoesNotExist()
        button("again.askThem").assertDoesNotExist()
        nowMs = 100_000L + STILL_HEARD_MS + 1
        lines = listOf(unclear)
        compose.waitForIdle()
        button("again.ask").assertDoesNotExist()
        button("again.askThem").assertExists()
    }

    @Test
    fun `the sentence keeps its words while the lines go on, and goes with the call`() {
        show(open)
        button("again.askThem").performClick()
        val sentence = hasText("Sorry, did you say 15% or 50%? One-five or five-zero?")
        lines = listOf(open.copy(line = open.line.copy(rev = 2, state = "clear", facts = emptyList())), said, theirs)
        compose.waitForIdle()
        compose.onNode(sentence).assertExists()
        call = live.copy(state = "after")
        compose.waitForIdle()
        compose.onNode(sentence).assertDoesNotExist()
    }

    @Test
    fun `without a way to the call there is no button that does nothing`() {
        compose.setContent {
            CallTheme("en", true) { LinesAndHelp(listOf(unclear), live, null, null, 500.dp, Modifier.fillMaxSize()) { } }
        }
        compose.onNode(hasText(SavedCall.words("en").word("again.ask")) and hasClickAction()).assertDoesNotExist()
        compose.onNode(hasText(SavedCall.words("en").word("again.askThem")) and hasClickAction()).assertExists()
    }

    @Test
    fun `in pictures`() {
        val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/unclear")
        val record = System.getProperty("roborazzi.test.record") == "true"
        show(unclear)
        for (code in listOf("en", "ur", "ar")) {
            for (isDark in listOf(true, false)) {
                language = code
                dark = isDark
                for ((name, one) in listOf("word" to unclear, "either" to open)) {
                    lines = listOf(theirs.copy(line = theirs.line.copy(id = "them-0", startMs = 90_000)), one)
                    compose.waitForIdle()
                    val look = "$name-$code-${if (isDark) "dark" else "light"}"
                    if (record) captureScreenRoboImage(File(out, "$look.png"))
                    button("again.askThem").performClick()
                    compose.waitForIdle()
                    if (record) captureScreenRoboImage(File(out, "$look-asked.png"))
                    button("again.close").performClick()
                }
            }
        }
    }
}
