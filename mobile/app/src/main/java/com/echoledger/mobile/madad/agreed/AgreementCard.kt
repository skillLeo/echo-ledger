package com.echoledger.mobile.madad.agreed

import com.echoledger.mobile.madad.Agreed
import com.echoledger.mobile.madad.CallTexts
import com.echoledger.mobile.madad.CallValue
import java.time.LocalDate
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.intOrNull

/*
 * What goes to the other side after both said yes: the points in both languages, and a short text with the address of the
 * client's page. The same rules as the computer's (desktop/src/madad/agreed/handover.ts and points.ts). Nothing here
 * sends, and nobody's name stands on the card (security D-28).
 */

/** What the screen shows as agreed. [mine] is the language our user reads, [theirs] the one the other side speaks. */
internal data class DealNow(val agreed: Agreed, val mine: String, val theirs: String, val name: String?)

internal data class CardRow(val topic: String, val value: String)

/** The card in one language. [yes] is its last line: the day, and that both said yes. */
internal data class CardSide(val language: String, val title: String, val rows: List<CardRow>, val yes: String)

/**
 * [sides] from left to right, each with the same points in the same order. [senderHeard]: nobody but our user heard the
 * other side's yes, and the card says so. [day] is the day of the yes, "2026-12-22".
 */
internal data class AgreementCard(val sides: List<CardSide>, val senderHeard: Boolean, val day: String)

/** The languages a card can be written in. Everybody else reads English. */
internal fun cardLanguage(language: String): String {
    val parts = language.lowercase().split('-')
    return when {
        parts[0] == "ar" -> "ar"
        parts[0] == "ur" && "latn" !in parts -> "ur"
        else -> "en"
    }
}

/**
 * The card of [deal]. Null when a point cannot be written in both languages: a card that leaves one out says something
 * else than what was agreed.
 */
internal fun cardOf(deal: DealNow, texts: CallTexts): AgreementCard? {
    val agreed = deal.agreed
    val at = agreed.agreedAt ?: return null
    if (agreed.state != "agreed" || agreed.items.any { it.offer != null }) return null
    val points = agreed.items.mapNotNull { item -> item.deal?.let { item.topic to it } }
    if (points.isEmpty()) return null
    // A yes by hand says whose it is. One that does not say it is read the careful way.
    val senderHeard = points.any { (_, said) -> said.proof.any { it.kind == "user" && it.saidBy != "me" } }
    val day = at.take(DAY_LETTERS)
    val sides = listOf(cardLanguage(deal.theirs), cardLanguage(deal.mine)).distinct().sortedBy { it != "en" }.map { language ->
        val rows = points.map { (topic, said) ->
            val name = plainWords(topic.names.of(language))
            val value = texts.pointValue(said.value, language)
            if (name.isBlank() || value.isNullOrBlank()) return null
            CardRow(name, value)
        }
        val date = texts.wholeDay(day, language) ?: return null
        val time = texts.values.timeOf(at, language) ?: return null
        val yes = texts.words.of(if (senderHeard) "agreed.senderHeard" else "agreed.both", language, "time" to time)
        CardSide(language, texts.words.of("after.cardAgreed", language), rows, "$date · $yes")
    }
    return AgreementCard(sides, senderHeard, day)
}

/** The message that goes with the card, in the other side's language. The [address] stands at its end. */
internal fun messageText(deal: DealNow, card: AgreementCard, address: String, texts: CallTexts): String {
    val language = cardLanguage(deal.theirs)
    val name = deal.name?.let(::plainWords)?.replace(SPACES, " ")?.trim()?.firstLetters(NAME_ROOM).orEmpty()
    val hello = if (name.isEmpty()) "" else texts.words.of("agreed.hello", language, "name" to name) + " "
    return hello + texts.words.of("agreed.message", language, "day" to texts.values.day(card.day, language).orEmpty()) + "\n" + address
}

/**
 * Without the signs that turn the text behind them round. In a name or a topic from outside, one of them would show the
 * price beside it backwards, also in the message the client gets.
 */
internal fun plainWords(text: String): String = text.filterNot { it in '\u202A'..'\u202E' || it in '\u2066'..'\u2069' }

/** A whole date has its weekday and its year here: a wrong day is seen at once by its weekday. */
private fun CallTexts.pointValue(value: CallValue, language: String): String? {
    val said = value.value as? JsonObject
    val whole = if (value.kind == "date" && said != null) {
        val (year, month, day) = listOf("year", "month", "day").map { (said[it] as? JsonPrimitive)?.takeIf { n -> !n.isString }?.intOrNull }
        if (year != null && month != null && day != null) dayIn(year, month, day) else null
    } else {
        null
    }
    return (whole?.let { wholeDay("$it", language) } ?: values.of(value, language))?.let(::plainWords)
}

private fun dayIn(year: Int, month: Int, day: Int): LocalDate? = runCatching { LocalDate.of(year, month, day) }.getOrNull()

/** Tuesday 22 December 2026. */
private fun CallTexts.wholeDay(day: String, language: String): String? =
    values.day(day, language)?.let { "$it ${day.substringBefore('-')}" }

private fun String.firstLetters(most: Int): String =
    if (codePointCount(0, length) <= most) this else substring(0, offsetByCodePoints(0, most))

private val SPACES = Regex("""\s+""")

private const val DAY_LETTERS = 10

/** The address stands at the end of the message, so a very long name must not push it out. */
private const val NAME_ROOM = 60
