package com.echoledger.mobile.madad

import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.JsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/** Which grey values of a line our user can say are right: the same cases as desktop/src/madad/again/rule.test.ts. */
class CallRightsTest {
    private val live = CallState("live", sides = CallState.Sides(CallState.Side("en"), CallState.Side("ar")))
    private val words = SavedCall.words("en")

    private fun fact(id: String, value: Int = 15, state: String = "not_checked", kind: String = "percent", unit: String? = null) = Fact(
        id,
        kind,
        JsonPrimitive(value),
        unit,
        state = state,
        inShown = listOf(0, 3),
        readings = listOf(Fact.Reading(JsonPrimitive(value), unit, text = "$value"))
    )

    private fun stored(vararg facts: Fact, cut: Boolean = true, wasCut: Boolean = true, state: String = "not_checked") = StoredLine(
        CallLine(
            "them-1",
            "them",
            rev = 1,
            state = state,
            startMs = 10_000,
            cut = cut,
            shown = CallLine.Shown("15%"),
            facts = facts.toList()
        ),
        wasCut = wasCut
    )

    private fun texts(stored: StoredLine, call: CallState? = live) = rightsOf(stored, call, words).map { it.text }

    @Test
    fun `the grey ones of a line that was cut, also after the first tap took the cut away`() {
        val facts = listOf("clear", "unsure", "ask", "held", "checking").mapIndexed { n, state -> fact("f$n", state = state) }
        val line = stored(*facts.toTypedArray(), fact("a"), fact("b", 50))
        assertEquals(listOf("a", "b"), rightsOf(line, live, words).map { it.factId })
        assertEquals(listOf("50%"), texts(stored(fact("a", state = "clear"), fact("b", 50), cut = false)))
    }

    @Test
    fun `none in a line that was not cut, was taken back or still moves, and none without a call or after it`() {
        assertEquals(emptyList<String>(), texts(stored(fact("a"), cut = false, wasCut = false)))
        assertEquals(emptyList<String>(), texts(stored(fact("a")).copy(gone = true)))
        assertEquals(emptyList<String>(), texts(stored(fact("a"), state = "moving")))
        assertEquals(emptyList<String>(), texts(stored(fact("a")), null))
        assertEquals(emptyList<String>(), texts(stored(fact("a")), live.copy(state = "ended")))
    }

    @Test
    fun `while nobody checks only as long as the number is grey`() {
        for (checks in listOf("off", "paused")) {
            assertEquals(checks, listOf("15%"), texts(stored(fact("a")), live.copy(checks = checks)))
            assertEquals(checks, emptyList<String>(), texts(stored(fact("a"), cut = false), live.copy(checks = checks)))
        }
    }

    @Test
    fun `only a value that can be read and that nobody heard another way`() {
        val never = fact("a").copy(readings = listOf(Fact.Reading(JsonNull, text = "")))
        val strange = fact("b").copy(readings = listOf(Fact.Reading(text = "8-1000")))
        val two = fact("c").run { copy(readings = readings + Fact.Reading(JsonPrimitive(50), text = "50%")) }
        assertEquals(emptyList<String>(), texts(stored(never, strange, two, fact("d").copy(readings = emptyList()))))
    }

    @Test
    fun `one tap names all that it makes clear`() {
        val low = fact("a", 4000, kind = "amount", unit = "SAR").copy(range = Fact.Range("b", "low"))
        val high = fact("b", 5000, kind = "amount", unit = "SAR").copy(range = Fact.Range("a", "high"), per = "month")
        assertEquals(listOf("4,000 – 5,000 SAR per month", "15%"), texts(stored(low, high, fact("c"))))
        assertEquals(listOf("5,000 SAR per month"), texts(stored(low.copy(state = "clear"), high)))
        val days = fact("a", 3, kind = "duration", unit = "day").copy(range = Fact.Range("b", "low"))
        val weeks = fact("b", 2, kind = "duration", unit = "week").copy(range = Fact.Range("a", "high"))
        assertEquals(listOf("3 days – 2 weeks"), texts(stored(days, weeks)))
    }

    @Test
    fun `a line is heard again only while its sound is there and the relay checks`() {
        val line = stored(fact("a"))
        assertTrue(canHearAgain(line, live, 10_000 + STILL_HEARD_MS))
        assertFalse(canHearAgain(line, live, 10_001 + STILL_HEARD_MS))
        assertFalse(canHearAgain(line, live, null))
        assertFalse(canHearAgain(line, live.copy(checks = "off"), 20_000))
        assertFalse(canHearAgain(line, live.copy(state = "paused"), 20_000))
        assertFalse(canHearAgain(stored(fact("a"), fact("b", state = "checking")), live, 20_000))
        assertFalse(canHearAgain(line.copy(gone = true), live, 20_000))
    }
}
