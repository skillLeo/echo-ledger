package com.echoledger.mobile.madad

import kotlinx.serialization.SerializationException
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.booleanOrNull
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.decodeFromJsonElement

/*
 * What a card says (docs/MADAD_CONTRACT.md section 6.1): its title and its values side by side, in the language of the
 * screen. The card brings keys and values, the words are the screen's own. A value that cannot be read takes its pair
 * with it: half of a comparison says something else.
 */

/** One value of a card with the small words over and under it. */
internal data class CardBox(
    val label: String,
    val text: String,
    val under: String? = null,
    /** What is new or wrong: it wears the card's colour. */
    val marked: Boolean = false,
    /** The language of [text] when it is not the screen's. */
    val language: String? = null
)

/** One of the values that were heard; a tap says which one was right. */
internal data class CardChoice(val place: Int, val text: String)

internal data class CardText(val title: String, val boxes: List<CardBox> = emptyList(), val choices: List<CardChoice> = emptyList())

/**
 * The words of [card], or null for one this version does not know. [name] is the other side's, [about] the line the card
 * is about, and [hidden] says that the system leaves this screen out of screen shares: only then a private rule is
 * written (security demand D-25).
 */
internal fun cardText(card: CallCard, words: CallLanguage, name: String?, about: CallLine?, hidden: Boolean): CardText? {
    if (!card.known) return null
    val vars = card.vars
    fun value(key: String): String? = vars.read<CallValue>(key)?.let(words::value)
    fun day(key: String): String? = vars.text(key)?.let(words::day)

    fun pair(label: String, was: String?, now: String?, under: String? = null, underNow: String? = null): List<CardBox> =
        if (was == null || now == null) {
            emptyList()
        } else {
            listOf(CardBox(label, was, under), CardBox(words.word("W.now"), now, underNow, marked = true))
        }

    // "This is against your rule" tells whoever reads it that there is a rule, and that this breaks it. A card of another
    // check that stands on a rule (extra work, with our own price) gives it away as well.
    if (card.ofRule && !hidden) return CardText(words.word("card.checkRule"))

    return when (card.check) {
        CHECK_DEAL -> {
            val kind = vars.read<CallValue>("now")?.kind
            val title = when {
                card.titleKey == "check.price_changed" -> "card.priceChanged"
                kind in DAYS -> "card.dayChanged"
                else -> "card.dealChanged"
            }
            val topic = card.topic?.names?.of(words.code)
            val before = vars.topics("agreed_for", words) ?: topic
            val after = vars.topics("now_for", words) ?: topic
            CardText(words.word(title), pair(words.word("phone.wasAgreed"), value("agreed"), value("now"), before, after))
        }

        CHECK_SAME_CALL -> {
            val both = pair(words.word("card.before"), value("before"), value("now"), card.topic?.names?.of(words.code))
            CardText(words.word("card.changedInCall"), both)
        }

        CHECK_EXTRA -> {
            val part = vars.read<Topic>("part")?.names?.of(words.code)
            val price = value("own_price")
            val box = part?.let { if (price == null) CardBox("", it) else CardBox(it, price) }
            CardText(words.word("card.extraWork"), listOfNotNull(box))
        }

        CHECK_DAY_OFF -> {
            val holiday = vars.read<Names>("holiday")?.of(words.code)
            // Eid follows the moon: until the evening before it is only expected, and never written as a fact.
            val expected = (vars["expected"] as? JsonPrimitive)?.booleanOrNull == true
            val off = day("date")?.let {
                if (expected) {
                    CardBox(
                        holiday.orEmpty(),
                        it,
                        marked = true
                    )
                } else {
                    CardBox(words.word("card.isOff"), it, holiday, marked = true)
                }
            }
            val better = day("better")?.let { CardBox(words.word("card.isGood"), it) }
            CardText(words.word(if (expected) "card.dayOffExpected" else "card.dayOff"), listOfNotNull(off, better.takeIf { off != null }))
        }

        CHECK_PROMISE -> {
            val what = vars.read<Names>("what")?.of(words.code)
            val due = day("due")?.let { CardBox(what.orEmpty(), it, marked = true) }
            CardText(words.word("card.promise"), listOfNotNull(due, day("new_due")?.let { CardBox(words.word("W.now"), it) }))
        }

        CHECK_RULE -> {
            val limit = when (vars.text("op")) {
                "at_least" -> value("limit")?.let { words.word("phone.atLeast", "value" to own(it)) }
                "at_most" -> value("limit")?.let { words.word("phone.atMost", "value" to own(it)) }
                "never" -> words.word("phone.never")
                else -> null
            }
            // Contract 1.8.0: the same number is also another one than before, and there is no second card for it.
            val agreed = value("agreed")?.let { words.word("phone.wasAgreed") + " " + own(it) }
            val was = agreed ?: value("before")?.let { words.word("card.before") + " " + own(it) }
            val both = pair(words.word("proof.rule"), limit, value("now"), card.topic?.names?.of(words.code), was)
            CardText(words.word("card.yourRule"), both)
        }

        CHECK_NOT_SURE -> {
            val fact = about?.facts?.firstOrNull { it.id == card.why?.factId }
            val heard = fact?.run {
                // An ear that heard nothing is no answer. The others keep their place in the fact: a tap sends that.
                readings.mapIndexedNotNull { place, one ->
                    val value = CallValue(one.kind ?: kind, one.value, one.unit ?: unit)
                    if (one.value == JsonNull) null else CardChoice(place, words.value(value) ?: one.text)
                }
            }
            CardText(words.word("card.notSure"), choices = heard.orEmpty().distinctBy { it.text }.takeIf { it.size > 1 }.orEmpty())
        }

        CHECK_OTHER_WORDS -> CardText(
            name?.let { words.word("card.madeClear", "name" to own(it)) } ?: words.word("card.madeClearThem"),
            vars.meaning(card.why?.lineId.orEmpty(), about?.lang, name, words)
        )

        else -> CardText(words.word("card.agreed"))
    }
}

/** Check 8: what was said, and then the same moment on both clocks, or the number it means. */
private fun JsonObject.meaning(line: String, language: String?, name: String?, words: CallLanguage): List<CardBox> {
    val said = text("said") ?: return emptyList()
    val who = when {
        line.startsWith("me-") -> words.word("W.youS")
        line.startsWith("them-") && name != null -> words.word("W.he", "name" to own(name))
        else -> words.word("card.said")
    }
    val clocks = (this["clock"] as? JsonObject)?.let { both ->
        val sides = listOf("me", "them").mapNotNull { both[it] as? JsonObject }
        // The same moment can be another day over there: then each clock says its own.
        val days = sides.mapNotNull { it.text("date") }.distinct().size > 1
        sides.mapNotNull { clock ->
            val time = clock.text("time")?.let { words.texts.values.clock(it, words.code) } ?: return@mapNotNull null
            // An older message has the English name only.
            val city = clock.read<Names>("names")?.of(words.code) ?: clock.text("city").orEmpty()
            CardBox(city, time, clock.text("date")?.takeIf { days }?.let(words::day), marked = true)
        }
    }.orEmpty()
    val number = this["number"]?.let { words.value(CallValue("number", it)) }
    val means = clocks.ifEmpty { listOfNotNull(number?.let { CardBox("", it, marked = true) }) }
    return if (means.isEmpty()) emptyList() else listOf(CardBox(who, said, language = language ?: guess(said))) + means
}

/** Only where a message does not say the language: by its letters. */
internal fun guess(text: String): String =
    if (text.any { Character.UnicodeScript.of(it.code) == Character.UnicodeScript.ARABIC }) "ar" else ""

private fun JsonObject.topics(key: String, words: CallLanguage): String? =
    read<List<Topic>>(key)?.map { it.names.of(words.code) }?.takeIf { it.isNotEmpty() }?.let { listed(it, words.code) }

/** "A, B, and C" as each language writes it, the same as on the computer (Intl.ListFormat). */
internal fun listed(names: List<String>, language: String): String {
    val (between, two, last) = when (language) {
        "ar" -> Triple(" و", " و", " و")
        "ur" -> Triple("، ", " اور ", "، اور ")
        else -> Triple(", ", " and ", ", and ")
    }
    if (names.size < 2) return names.joinToString()
    return names.dropLast(1).joinToString(between) + (if (names.size == 2) two else last) + names.last()
}

private fun JsonObject.text(key: String): String? = (this[key] as? JsonPrimitive)?.contentOrNull?.takeIf { it.isNotBlank() }

/** Null when it is not there or is something else: then the card says less, and never something wrong. */
private inline fun <reified T> JsonObject.read(key: String): T? = this[key]?.let {
    try {
        CallJson.decodeFromJsonElement<T>(it)
    } catch (_: SerializationException) {
        null
    } catch (_: IllegalArgumentException) {
        null
    }
}

private const val CHECK_DEAL = 1
private const val CHECK_SAME_CALL = 2
private const val CHECK_EXTRA = 3
private const val CHECK_DAY_OFF = 4
private const val CHECK_PROMISE = 5

/** Against a rule of our user; the rule is private. */
internal const val CHECK_RULE = 6

private const val CHECK_NOT_SURE = 7
private const val CHECK_OTHER_WORDS = 8

/** Both said yes. */
internal const val CHECK_BOTH_YES = 9

private val DAYS = setOf("date", "weekday", "day", "month")
