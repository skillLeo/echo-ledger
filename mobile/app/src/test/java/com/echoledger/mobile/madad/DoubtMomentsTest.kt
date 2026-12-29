package com.echoledger.mobile.madad

import android.app.Application
import androidx.activity.ComponentActivity
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.junit4.createAndroidComposeRule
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
 * Every doubt of a call on the phone, moment by moment: just before it, while it is listened to again, its end and two
 * seconds later. Each moment says what it is, and nothing jumps: a line moves only by the rows another one has got more.
 * The calls are the saved stories and one that went through the app's core and the relay (the companies were pretended).
 */
@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w360dp-h740dp-xhdpi", application = Application::class)
class DoubtMomentsTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    /** What one message changed: the call right before it and right after it. [end] is null in between. */
    private class Step(val doubt: Int, val end: FactState?, val name: String, val line: String, val was: CallNow, val call: CallNow) {
        /** Where the call has been since the step before: a screen that never saw that would show another page. */
        var since = emptyList<CallNow>()

        /** The red facts that are clear since a moment ago: the line still says so. */
        var cleared = emptySet<String>()
    }

    private fun CallNow.states(): Map<String, Pair<String, FactState>> =
        lines.filter { !it.gone }.flatMap { it.line.facts.map { fact -> fact.id to (it.line.id to fact.look) } }.toMap()

    private fun moments(messages: List<String>): List<Step> {
        var clock = 0L
        val reader = CallReader({ clock }, { _, _ -> }, needs = { error("Nothing is missing in a saved call") })
        val doubts = LinkedHashMap<String, Int>()
        val out = mutableListOf<Step>()
        var later: Pair<Long, Step>? = null
        val since = mutableListOf<CallNow>()
        val clearAt = HashMap<String, Long>()
        fun add(step: Step) {
            step.since = since.toList()
            step.cleared = clearAt.filterValues { clock - it < SAYS_CLEAR_MS }.keys.toSet()
            since.clear()
            out += step
        }
        for (message in messages) {
            val at = CallJson.decodeFromString<CallMessage>(message).atMs
            later?.takeIf { at > it.first }?.let { (ms, of) ->
                clock = ms
                val now = reader.now()
                add(Step(of.doubt, null, "${of.name}-later", of.line, now, now))
                later = null
            }
            clock = at
            val was = reader.now()
            since += was
            reader.take(message)
            val now = reader.now()
            now.states().filter { (fact, place) -> place.second == FactState.CLEAR && was.states()[fact]?.second in OPEN }
                .keys.forEach { clearAt[it] = at }
            for ((fact, place) in now.states()) {
                val (line, state) = place
                val before = was.states()[fact]?.second
                if (before == state || (state !in OPEN && before !in OPEN && state != FactState.NOT_CHECKED)) continue
                val doubt = doubts.getOrPut(line) { doubts.size + 1 }
                val name = if (state == FactState.CHECKING) "listening" else state.wire.replace('_', '-')
                val moment = Step(doubt, state, name, line, was, now)
                if (state == FactState.CHECKING) add(Step(doubt, null, "before", line, was, was)) else later = at + 2_000 to moment
                add(moment)
            }
        }
        return out
    }

    private var shot by mutableStateOf<PhoneLook?>(null)

    /** What the pictures of this call begin with. */
    private var named = "doubt"

    private fun draw(moment: Step, call: CallNow, language: String, scale: Float): PhoneLook {
        val around = CallAround(hidden = true, "Madad", { 60_000L }, myVoice = true, theirVoice = true)
        return PhoneLook("$named-${moment.doubt}-${moment.name}", language, call, around, scale = scale).also {
            shot = it
            compose.waitForIdle()
        }
    }

    private fun play(messages: List<String>, language: String): List<Step> {
        compose.setContent { shot?.let { key(it.language) { Drawn(it) } } }
        val measure = LookMeasure(compose)
        val all = moments(messages)
        val wrong = all.flatMap { moment ->
            moment.since.forEach { draw(moment, it, language, 1f) }
            listOf(1f, 2f).flatMap { scale ->
                draw(moment, moment.was, language, scale)
                val before = measure.places(moment.was)
                val drawn = draw(moment, moment.call, language, scale)
                drawn.keep()
                val sameHelp = moment.was.copy(lines = emptyList()) == moment.call.copy(lines = emptyList())
                val moved = if (sameHelp) measure.moved(before, measure.places(moment.call), moment.line) else emptyList()
                (measure.findings() + moved + saysWhatItIs(moment, measure, language)).map { "$drawn: $it" }
            }
        }
        assertEquals("", wrong.joinToString("\n"))
        return all
    }

    /** The small words under the newest line: that it listens again, the question, that it is clear, and then nothing. */
    private fun saysWhatItIs(moment: Step, measure: LookMeasure, language: String): List<String> {
        val line = moment.call.lines.last()
        if (line.line.id != moment.line || moment.name == "before") return emptyList()
        fun word(key: String) = SavedCall.words(language).word(key, "value" to "\u0000").substringBefore('\u0000').trim()
        // Two facts of one line can end together: "nine" is clear now, and a moment later the word "partner" is not.
        val cleared = line.line.facts.filter { it.look == FactState.CLEAR && it.id in moment.cleared }
        // New words are named only where the reader finds them: not while their translation is still being written.
        val reads = line.line.translation?.takeIf { line.line.side != "me" && it.lang == language }
        val named = cleared.isNotEmpty() && cleared.all { it.missing.isEmpty() } &&
            !(line.line.shown.corrected && reads?.state == "moving")
        val expected = when {
            line.line.facts.any { it.look == FactState.ASK } -> setOf("line.ask")
            line.line.facts.any { it.look == FactState.CHECKING } -> setOf("line.listening")
            named -> setOf("line.clear", "line.clearNow")
            else -> emptySet()
        }
        // The word before the question stands alone. The button "Ask again" has the same word in it, and is no question.
        val asks = listOf("line.ask").filter { measure.readsAlone(word(it)) }
        val there = asks + listOf("line.listening", "line.clear", "line.clearNow").filter { measure.reads(word(it)) }
        val right = if (expected.isEmpty()) there.isEmpty() else there.isNotEmpty() && there.all { it in expected }
        return if (right) emptyList() else listOf("SAYS $there, expected one of $expected")
    }

    private fun ends(all: List<Step>) = all.mapNotNull { it.end }.toSet()

    private fun story(language: String) {
        val all = play(SavedCall.messages(language), language)
        assertEquals(OPEN + FactState.CLEAR, ends(all))
    }

    @Test
    fun `the doubts of the story in Urdu`() = story("ur")

    @Test
    fun `the doubts of the story in Arabic`() = story("ar")

    @Test
    fun `the doubts of the story in English`() = story("en")

    @Test
    fun `the doubts of a call that went through the core and the relay`() {
        val messages = File("src/test/resources/madad/relay-ten-lines.jsonl").readLines().filter { it.contains("\"seq\"") }
        assertTrue("a whole call", messages.size > 100)
        named = "relay-doubt"
        assertTrue(ends(play(messages, "ar")).containsAll(setOf(FactState.CHECKING, FactState.ASK)))
    }

    /** An invented call with one doubt for each end, taken through the rules every device has (services/madad-record). */
    private fun everyEnd(language: String) {
        named = "end"
        val all = play(File("src/test/resources/madad/doubts-$language.jsonl").readLines(), language)
        val found = all.filter { it.end != null }.groupBy({ it.doubt }, { it.end }).values.toList()
        assertEquals(
            listOf(
                listOf(FactState.CHECKING, FactState.CLEAR),
                listOf(FactState.CHECKING, FactState.CLEAR),
                listOf(FactState.CHECKING, FactState.ASK, FactState.CLEAR),
                listOf(FactState.CHECKING, FactState.UNSURE),
                listOf(FactState.NOT_CHECKED)
            ),
            found
        )
    }

    @Test
    fun `every way a doubt can end in Urdu`() = everyEnd("ur")

    @Test
    fun `every way a doubt can end in Arabic`() = everyEnd("ar")

    @Test
    fun `every way a doubt can end in English`() = everyEnd("en")

    private companion object {
        val OPEN = setOf(FactState.CHECKING, FactState.ASK, FactState.UNSURE)

        /** So long a line says that a red fact is clear now (design, moments of a doubt). */
        const val SAYS_CLEAR_MS = 1_500L
    }
}
