package com.echoledger.mobile.madad

import java.io.File
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.jsonObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** How a line looks: the same cases as the computer's window (desktop/src/madad/store/paintLine.test.tsx). */
class CallPaintTest {
    private fun at(text: String, part: String) = text.indexOf(part).let { listOf(it, it + part.length) }

    private fun fact(state: String, id: String = "them-1/f1", question: Fact.Question? = null, missing: List<String> = emptyList()) = Fact(
        id = id,
        kind = "number",
        value = JsonPrimitive(9000),
        state = state,
        inShown = at(EN, "9,000"),
        inTranslation = at(AR, "9,000"),
        missing = missing,
        question = question
    )

    private fun translation(text: String = AR, state: String = "settled", stable: Int? = null, doubt: List<CallLine.Doubt> = emptyList()) =
        CallLine.Translation("ar", text, state, stable, doubt)

    /** Their line in English with an Arabic translation. */
    private fun theirs(vararg facts: Fact, translation: CallLine.Translation? = translation()) =
        CallLine("them-1", "them", 1, 1, "clear", 0, 1, "en", shown = CallLine.Shown(EN), translation = translation, facts = facts.toList())

    private fun paint(
        line: CallLine,
        moments: List<Moment> = emptyList(),
        marks: Map<String, CallMark> = emptyMap(),
        old: Boolean = false,
        uiLang: String = "ar",
        call: CallState? = null
    ) = paintLine(StoredLine(line, marks = marks, moments = moments), uiLang, call, old)

    /** The pieces of a row that wear something. */
    private fun PaintedRow?.worn() = this!!.pieces.filter { it != Piece(it.text) }
    private fun call(checks: String) =
        CallState("live", checks = checks, sides = CallState.Sides(me = CallState.Side("ar"), them = CallState.Side("ur")))

    @Test
    fun `a line from before a change of language stays in the one its side spoke then`() {
        val line = theirs(translation = null).copy(lang = null, sideLang = "en")
        assertEquals("en", paint(line, call = call("on")).big.lang)
        assertEquals(
            "without it the line is in the language of its side now",
            "ur",
            paint(line.copy(sideLang = null), call = call("on")).big.lang
        )
        assertEquals("what the engine named counts more", "ar", paint(line.copy(lang = "ar"), call = call("on")).big.lang)
    }

    @Test
    fun `while the person speaks, what may still change is grey in both rows`() {
        val moving = theirs(translation = CallLine.Translation("en", "So it's seven", "moving", 7))
            .copy(state = "moving", lang = "ar", shown = CallLine.Shown("إذن سبعة آلاف", stable = 4))
        val painted = paint(moving, uiLang = "en")
        assertEquals(listOf(Piece("إذن "), Piece("سبعة آلاف", Look.MOVING)), painted.small!!.pieces)
        assertEquals(listOf(Piece("So it's"), Piece(" seven", Look.MOVING)), painted.big.pieces)
        val all = paint(moving.copy(shown = CallLine.Shown(EN))).small
        assertEquals("without a settled part all of it is grey", listOf(Piece(EN, Look.MOVING)), all!!.pieces)
        val held = moving.copy(shown = CallLine.Shown(EN, stable = 17), facts = listOf(fact("held")))
        assertEquals(
            listOf(Piece("The rent is "), Piece("9,000", Look.HELD), Piece(" dirhams.", Look.MOVING)),
            paint(held).small!!.pieces
        )
    }

    @Test
    fun `of a finished line only the facts wear their state, in both rows, and an unknown state looks held`() {
        for (state in FactState.entries) {
            val painted = paint(theirs(fact(state.wire)))
            val look = Look.valueOf(state.name)
            assertEquals(listOf(Piece("The rent is "), Piece("9,000", look), Piece(" dirhams.")), painted.small!!.pieces)
            assertEquals(listOf(Piece("9,000", look)), painted.big.worn())
        }
        assertEquals(listOf(Piece("9,000", Look.HELD)), paint(theirs(fact("thinking"))).big.worn())
        assertEquals(listOf("the same words", true, false), listOf("the same words", Look.UNSURE.red, Look.CLEAR.red))
    }

    @Test
    fun `theirs reads the translation big, yours your own words, and one microphone for all is painted like theirs`() {
        for (side in listOf("them", "both")) {
            val painted = paint(theirs().copy(side = side))
            assertEquals(listOf(false, EN, AR), listOf(painted.mine, painted.small?.text, painted.big.text))
        }
        val mine = paint(theirs().copy(side = "me"))
        assertEquals(listOf(true, AR, EN), listOf(mine.mine, mine.small?.text, mine.big.text))
        val one = paint(theirs(translation = null))
        assertEquals(listOf(null, EN), listOf(one.small, one.big.text))
    }

    @Test
    fun `the row of a translation without words is there, and an own language is read as it was said`() {
        val waiting = paint(theirs(translation = translation("", "moving", 0)))
        assertEquals(listOf(EN, PaintedRow("ar", emptyList())), listOf(waiting.small?.text, waiting.big))
        val own = theirs(translation = translation("")).copy(lang = "ar", shown = CallLine.Shown(AR))
        assertEquals(listOf(AR, PaintedRow("ar", emptyList())), paint(own).run { listOf(big.text, small) })
        assertNull("no place for a row that never comes", paint(own, old = true).small)
    }

    @Test
    fun `a line that does not say its language is in the language of its side`() {
        fun langOf(side: String) = paint(theirs(translation = null).copy(side = side, lang = null), call = call("on")).big.lang
        assertEquals(listOf("ar", "ur"), listOf(langOf("me"), langOf("both")))
    }

    @Test
    fun `places are counted in UTF-16, and no letter is lost where places meet or go past the end`() {
        val text = "👍🏽 السعر سبعة آلاف ريال"
        val red = theirs(fact("checking").copy(inShown = listOf(11, 20)), translation = null).copy(shown = CallLine.Shown(text))
        assertEquals(listOf(Piece("👍🏽 السعر "), Piece("سبعة آلاف", Look.CHECKING), Piece(" ريال")), paint(red).big.pieces)
        val meeting = theirs(
            fact("clear").copy(inShown = listOf(12, 17)),
            fact("checking", "b").copy(inShown = listOf(4, 14)),
            fact("held", "c").copy(inShown = listOf(18, 900)),
            fact("clear", "d").copy(inShown = listOf(900, 901)),
            fact("clear", "e").copy(inShown = listOf(3, 1))
        )
        assertEquals(
            listOf(Piece("The "), Piece("rent is 9,", Look.CHECKING), Piece("000", Look.CLEAR), Piece(" "), Piece("dirhams.", Look.HELD)),
            paint(meeting).small!!.pieces
        )
    }

    @Test
    fun `a value that was never said leaves nothing behind`() {
        val moments = listOf(Moment.Corrected("them-1/f1"), Moment.Cleared("them-1/f1", true))
        val painted = paint(theirs(fact("clear").copy(value = JsonNull)), moments)
        assertEquals(listOf(Piece(EN)), painted.small!!.pieces)
        assertNull(painted.note)
    }

    @Test
    fun `a mark and the soft background stand in both rows, and never on a red word`() {
        val moments = listOf(Moment.Corrected("them-1/f1"))
        val marks = mapOf("them-1/f1" to CallMark.DIFF)
        val painted = paint(theirs(fact("clear")), moments, marks)
        for (row in listOf(painted.small, painted.big)) {
            assertEquals(listOf(Piece("9,000", Look.CLEAR, CallMark.DIFF, corrected = true)), row.worn())
        }
        assertEquals(listOf(Piece("9,000", Look.CHECKING)), paint(theirs(fact("checking")), moments, marks).big.worn())
        // The translation is made again: its old value is grey, without the marks of the new one.
        val again = paint(theirs(fact("clear"), translation = translation(state = "moving", stable = 8)), moments, marks)
        assertEquals(listOf(Piece("الإيجار "), Piece("9,000 درهم.", Look.MOVING)), again.big.pieces)
        assertEquals(CallMark.DIFF, again.small.worn().single().mark)
    }

    @Test
    fun `better words are soft in the row that was spoken, a fact among them as one piece`() {
        val painted = paint(theirs(fact("clear")), listOf(Moment.Soft(listOf(4..7, 12..24))))
        assertEquals(
            listOf(
                Piece("The "),
                Piece("rent", soft = true),
                Piece(" is "),
                Piece("9,000", Look.CLEAR, soft = true),
                Piece(" dirhams", soft = true),
                Piece(".")
            ),
            painted.small!!.pieces
        )
        assertEquals(listOf(Piece("9,000", Look.CLEAR)), painted.big.worn())
    }

    @Test
    fun `a wrong translation is red at its place, and the original stands beside it`() {
        fun doubted(vararg doubt: CallLine.Doubt, said: String = EN) =
            paint(theirs(fact("clear"), translation = translation(doubt = doubt.toList())).copy(shown = CallLine.Shown(said)))
        val one = doubted(CallLine.Doubt(at(AR, "9,000"), "them-1/f1"))
        assertEquals(listOf(Piece("9,000", Look.UNSURE)), one.big.worn())
        assertEquals(LineNote.Translation("9,000"), one.note)
        val whole = doubted(CallLine.Doubt(listOf(0, AR.length)))
        assertEquals(listOf(Piece(AR, Look.UNSURE)), whole.big.pieces)
        assertEquals(LineNote.Translation(EN), whole.note)
        val long = doubted(CallLine.Doubt(listOf(0, 4)), said = "$EN $EN")
        assertEquals("a long line is not said again", LineNote.Translation(null), long.note)
    }

    @Test
    fun `a guess that has no place in the translation is said under it, or the big row would look certain`() {
        val guess = fact("unsure").copy(inTranslation = null)
        val line = paint(theirs(guess))
        assertEquals(LineNote.NotHeard("9,000"), line.note)
        assertEquals(listOf(Piece("9,000", Look.UNSURE)), line.small!!.worn())
        assertNull("its place there is red already", paint(theirs(fact("unsure"))).note)
        assertNull("its place may still come", paint(theirs(guess, translation = translation(state = "moving", stable = 8))).note)
        assertNull("the big row is what was said", paint(theirs(guess, translation = null)).note)
    }

    @Test
    fun `not checked is grey with a note, but plain while checks are paused or off`() {
        val line = theirs(fact("not_checked"))
        assertEquals(LineNote.NotChecked, paint(line, call = call("on")).note)
        for (checks in listOf("paused", "off")) {
            val painted = paint(line, call = call(checks))
            assertEquals(listOf(Piece("9,000", Look.CLEAR)), painted.big.worn())
            assertNull(checks, painted.note)
        }
    }

    @Test
    fun `half a sentence says that it is not checked also while nobody checks`() {
        val half = theirs(fact("not_checked")).copy(cut = true)
        for (checks in listOf("on", "paused", "off")) {
            val painted = paint(half, call = call(checks))
            assertEquals(checks, listOf(Piece("9,000", Look.NOT_CHECKED)), painted.big.worn())
            assertEquals(checks, LineNote.NotChecked, painted.note)
            // "The price works for us" has no value to be grey, and may have gone on all the same.
            assertEquals(checks, LineNote.NotChecked, paint(half.copy(facts = emptyList()), call = call(checks)).note)
        }
    }

    @Test
    fun `the note is what the user can do first, then what runs, then what to be careful with`() {
        val question = Fact.Question("en", "Seven or nine?", Words("ar", "سبعة أو تسعة؟"))
        val all = listOf(fact("ask", "a", question), fact("checking", "b"), fact("not_checked", "c"), fact("clear"))
        val cleared = listOf(Moment.Cleared("them-1/f1", false))
        val doubt = translation(doubt = listOf(CallLine.Doubt(listOf(8, 13), "them-1/f1")))
        fun noteFrom(first: Int, translation: CallLine.Translation = doubt, uiLang: String = "ar", old: Boolean = false) =
            paint(theirs(*all.drop(first).toTypedArray(), translation = translation), cleared, uiLang = uiLang, old = old).note
        assertEquals(LineNote.Ask("سبعة أو تسعة؟"), noteFrom(0))
        assertEquals("as it is said, for another reader", LineNote.Ask("Seven or nine?"), noteFrom(0, uiLang = "ur"))
        assertEquals(LineNote.Listening, noteFrom(1))
        assertEquals(LineNote.Translation("9,000"), noteFrom(2))
        assertEquals(LineNote.NotChecked, noteFrom(2, translation()))
        assertEquals(LineNote.Clear(null), noteFrom(3, translation()))
        for (first in 0..3) assertNull("only under the newest line", noteFrom(first, old = true))
    }

    @Test
    fun `'Clear, now 9,000' says the new words of the big row, and only once they stand there`() {
        val moments = listOf(Moment.Cleared("them-1/f1", true))
        assertEquals(LineNote.Clear("9,000"), paint(theirs(fact("clear")), moments).note)
        assertEquals(LineNote.Clear("9,000"), paint(theirs(fact("clear").copy(inTranslation = null), translation = null), moments).note)
        assertNull(paint(theirs(fact("clear"), translation = translation(state = "moving", stable = 8)), moments).note)
        assertNull(paint(theirs(fact("clear", missing = listOf("translation"))), moments).note)
        assertNull(paint(theirs(fact("clear").copy(inTranslation = null)), moments).note)
    }

    @Test
    fun `every sample of the contract is painted with exactly the words of its record`() {
        val files = listOf(File(SAMPLES), File(SAMPLES, "kinds")).flatMap { it.listFiles { f -> f.extension == "json" }!!.toList() }
        var lines = 0
        for (file in files) {
            val data = CallJson.parseToJsonElement(file.readText()).jsonObject.getValue("data").jsonObject
            val line = data["line"]?.let { CallJson.decodeFromJsonElement(CallLine.serializer(), it) } ?: continue
            lines++
            for (uiLang in listOf("en", "ar", "ur")) {
                val painted = paint(line, uiLang = uiLang)
                val hasNoOther = line.translation?.run { state == "settled" && text.isEmpty() } ?: true
                val bigIsSpoken = painted.mine || hasNoOther
                val (spoken, translated) = if (bigIsSpoken) painted.big to painted.small else painted.small to painted.big
                assertEquals(file.name, line.shown.text, spoken!!.text)
                assertEquals(file.name, line.translation?.text, translated?.text)
                for (red in line.facts.filter { it.look.red && it.inShown != null }) {
                    assertTrue("${file.name}: ${red.id} is not red", spoken.pieces.any { it.look?.red == true })
                }
                if (line.facts.any { it.look == FactState.ASK }) assertNotNull(file.name, painted.note)
            }
        }
        assertTrue("only $lines lines", lines >= 25)
    }

    private companion object {
        const val SAMPLES = "../../docs/madad-samples"
        const val EN = "The rent is 9,000 dirhams."
        const val AR = "الإيجار 9,000 درهم."
    }
}
