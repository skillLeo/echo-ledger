package com.echoledger.mobile.madad

import android.content.Context
import com.echoledger.mobile.util.AppClock
import java.math.BigDecimal
import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.format.DateTimeParseException
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.intOrNull
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive

/*
 * The words of the call screens in English, Arabic and Urdu. They come from the two files the computer, the phone and the
 * web share (tokens/words), packed into the app as they are; app strings have no Arabic, and a call screen can be Arabic.
 */

/** Reads tokens/words/call.json. A key or a place that is not there gives nothing: a call never stops because of a word. */
class CallWords(file: String) {
    private val words: JsonObject = CallJson.parseToJsonElement(file).jsonObject.getValue("words").jsonObject

    operator fun contains(key: String): Boolean = words[key]?.jsonObject?.get("not_this_round") == null && key in words

    /** The word in [lang], with {name}, {value} and the like filled in. */
    fun of(key: String, lang: String, vararg fill: Pair<String, String>): String =
        if (key in this) words.getValue(key).jsonObject.string(known(lang)).orEmpty().fill(*fill) else ""

    /** A language's own name in [lang]; one that has none here goes by its tag. */
    fun language(tag: String, lang: String): String = of("phone.language.${tag.substringBefore('-')}", lang).ifEmpty { tag }
}

/**
 * How a value of a call is written (tokens/words/values.json, whose cases are this class's test). Nothing is guessed,
 * converted or rounded; what cannot be written gives null, and then nothing stands there.
 */
class ValueText(file: String) {
    private val all: JsonObject = CallJson.parseToJsonElement(file).jsonObject

    fun of(value: CallValue, lang: String): String? {
        val said = value.value
        return when {
            value.kind == "text" -> value.names?.of(lang)

            said === UNREADABLE || said is JsonNull -> null

            value.kind == "date" -> date(said as? JsonObject ?: return null, lang)

            value.kind == "time" -> (said as? JsonObject)?.let { time(it.int("min") ?: return null, it.string("half"), lang) }

            said !is JsonPrimitive -> null

            // "5000" as a text is no number, and 12 is no word.
            said.isString -> written(value, said.content.trim(), lang)

            else -> said.content.toBigDecimalOrNull()?.let { counted(value, it, lang) }
        }
    }

    private fun written(value: CallValue, said: String, lang: String): String? = when (value.kind) {
        "weekday", "day", "per", "not", "yesno" -> word(lang, value.kind, said)
        "prayer", "event" -> word(lang, value.kind, said, value.unit ?: "plain")
        "code", "name", "word" -> said.ifEmpty { null }
        else -> null
    }

    private fun counted(value: CallValue, n: BigDecimal, lang: String): String? = when (value.kind) {
        "amount" -> {
            val amount = counted("money", n, value.unit, lang, money = true)
            val each = value.per?.let { word(lang, "each", it) }
            if (each == null) amount else word(lang, "amount_each")?.fill("value" to amount, "each" to each)
        }

        "duration" -> counted("duration", n, value.unit, lang)

        "number" -> listOfNotNull(n.digits(), value.unit).joinToString(" ")

        "percent" -> word(lang, "percent")?.fill("n" to n.digits())

        "month" -> word(lang, "month", n.toPlainString())

        else -> null
    }

    /** A day of the calendar in a card ("2027-01-15"): Friday 15 January. */
    fun day(date: String, lang: String): String? = orNull { LocalDate.parse(date) }?.let { stamped(it, "date", "weekday_day_month", lang) }

    /** The same as it is said now: a promise or a day off of another year has its year, "Friday 15 January 2027". */
    fun dayNow(date: String, lang: String): String? {
        val year = date.substringBefore('-')
        return day(date, lang)?.let { if (year == "${AppClock.today().year}") it else "$it $year" }
    }

    /** The line under a proof: where it was said or written, when, and the place in it. Null when there is nothing to say. */
    fun proof(proof: Proof, lang: String): String? {
        val parts = when (proof.kind) {
            "document" -> listOf(proof.name, proof.page?.let { word(lang, "proof", "page")?.fill("n" to "$it") })

            "this_call", "call", "voice_note" -> listOf(
                word(lang, "proof", proof.kind),
                proof.at?.let { stampOf(it, lang) },
                proof.startMs?.let { word(lang, "proof", "minute")?.fill("at" to minute(it)) }
            )

            "web" -> listOf(proof.title, proof.place)

            // A rule is private, and the calendar's day stands in the card itself.
            else -> emptyList()
        }
        return parts.filterNotNull().joinToString(" · ").ifEmpty { null }
    }

    /** The time of day in the text of a date, never moved to another time zone. */
    fun timeOf(at: String, lang: String): String? = orNull { OffsetDateTime.parse(at) }?.let { clock(it.hour, it.minute, lang) }

    /** The day and the time in the text of a date ("1 Dec, 3:12 PM"), as under a proof. */
    fun stampOf(at: String, lang: String): String? = orNull { OffsetDateTime.parse(at) }?.let { stamp(it, lang) }

    /** The day alone in the text of a date ("1 Dec"). */
    fun dayOf(at: String, lang: String): String? =
        orNull { OffsetDateTime.parse(at) }?.let { stamped(it.toLocalDate(), "stamp", "day", lang) }

    /** "17:20", as a clock beside a prayer's name comes. */
    fun clock(time: String, lang: String): String? {
        val (hour, minute) = CLOCK.matchEntire(time)?.destructured ?: return null
        return clock(hour.toInt(), minute.toInt(), lang)
    }

    private fun clock(hour: Int, minute: Int, lang: String): String? = time(hour % 12 * 60 + minute, if (hour < 12) "am" else "pm", lang)

    private fun stamp(at: OffsetDateTime, lang: String): String? =
        stamped(at.toLocalDate(), "stamp", "day_time", lang, "time" to clock(at.hour, at.minute, lang).orEmpty())

    private fun stamped(day: LocalDate, group: String, form: String, lang: String, vararg more: Pair<String, String>): String? {
        val weekday = word(lang, "weekday", day.dayOfWeek.name.lowercase()).orEmpty()
        val month = word(lang, "month", "${day.monthValue}").orEmpty()
        return word(lang, group, form)?.fill(
            "weekday" to weekday,
            "weekday_short" to weekday.take(3),
            "day" to "${day.dayOfMonth}",
            "month" to month,
            "month_short" to month.take(3),
            "year" to "${day.year}",
            *more
        )
    }

    /** Minutes after 12 o'clock. Morning and evening only when it was said. */
    private fun time(minutes: Int, half: String?, lang: String): String? {
        if (minutes !in 0 until 12 * 60) return null
        val hour = (minutes / 60).let { if (it == 0) 12 else it }
        return word(lang, "clock", half ?: "plain")?.fill("time" to "$hour:${two(minutes % 60)}")
    }

    private fun date(said: JsonObject, lang: String): String? {
        val day = said.int("day")?.takeIf { it in 1..31 } ?: return null
        val month = (said["month"] as? JsonPrimitive)?.contentOrNull?.let { word(lang, "month", it) ?: return null }
        val year = said.int("year")
        val form = when {
            month == null -> "the_day"
            year == null -> "day_month"
            else -> "day_month_year"
        }
        val text = find("date", form)?.get(known(lang)) ?: return null
        val pattern = (text as? JsonObject)?.string(ordinal(day)) ?: (text as? JsonPrimitive)?.contentOrNull ?: return null
        return pattern.fill("day" to "$day", "month" to month.orEmpty(), "year" to "$year")
    }

    /** A number with what it counts, in the form its number asks for. An unknown currency or unit stays as it came. */
    private fun counted(group: String, n: BigDecimal, unit: String?, lang: String, money: Boolean = false): String {
        val digits = n.digits(money)
        if (unit == null) return digits
        val text = find(group, unit)?.get(known(lang)) ?: return "$digits $unit"
        val pattern = if (text is JsonObject) text.string(form(n, lang)) ?: text.string("other") else text.jsonPrimitive.content
        return pattern.orEmpty().fill("n" to digits)
    }

    private fun find(vararg path: String): JsonObject? = path.fold(all as JsonObject?) { at, key -> at?.get(key) as? JsonObject }

    private fun word(lang: String, vararg path: String): String? = find(*path)?.string(known(lang))
}

/** The files, read once for each process. */
class CallTexts(val words: CallWords, val values: ValueText, val asks: AskAgainTexts) {
    companion object {
        @Volatile
        private var read: CallTexts? = null

        fun of(context: Context): CallTexts = read ?: synchronized(this) {
            read ?: CallTexts(
                CallWords(context.packed("call.json")),
                ValueText(context.packed("values.json")),
                AskAgainTexts(context.packed("ask_again.json"))
            ).also { read = it }
        }

        private fun Context.packed(name: String): String = assets.open(name).bufferedReader().use { it.readText() }
    }
}

/** A place in a recording: 14:32, and 61:01 past the hour. */
internal fun minute(ms: Long): String = "${ms / 60_000}:${two((ms / 1_000 % 60).toInt())}"

private fun two(n: Int): String = "$n".padStart(2, '0')

/** The three languages of the call screens; English for any other. */
private fun known(lang: String): String = lang.substringBefore('-').takeIf { it == "ar" || it == "ur" } ?: "en"

private fun JsonObject.string(key: String): String? = (this[key] as? JsonPrimitive)?.contentOrNull

private fun JsonObject.int(key: String): Int? = (this[key] as? JsonPrimitive)?.intOrNull

/** Thousands with a comma and the decimals as they came; money with one decimal gets its second. */
private fun BigDecimal.digits(money: Boolean = false): String {
    val plain = stripTrailingZeros().toPlainString()
    val whole = plain.substringBefore('.').replace(THOUSANDS, ",")
    val part = plain.substringAfter('.', "")
    return if (part.isEmpty()) whole else "$whole.${if (money) part.padEnd(2, '0') else part}"
}

private val THOUSANDS = Regex("""(?<=\d)(?=(?:\d{3})+$)""")

private fun String.fill(vararg places: Pair<String, String>): String =
    PLACE.replace(this) { place -> places.firstOrNull { it.first == place.groupValues[1] }?.second.orEmpty() }

private val PLACE = Regex("""\{(\w+)\}""")

private val CLOCK = Regex("""([01]\d|2[0-3]):([0-5]\d)""")

private fun form(n: BigDecimal, lang: String): String {
    val whole = n.stripTrailingZeros().takeIf { it.scale() <= 0 }?.toBigInteger() ?: return "other"
    if (whole == 1.toBigInteger()) return "one"
    if (known(lang) != "ar") return "other"
    return when {
        whole == 2.toBigInteger() -> "two"
        whole.mod(100.toBigInteger()).toInt() in 3..10 -> "few"
        whole.mod(100.toBigInteger()).toInt() in 11..99 -> "many"
        else -> "other"
    }
}

private fun ordinal(day: Int): String = when {
    day in 11..13 -> "th"
    day % 10 == 1 -> "st"
    day % 10 == 2 -> "nd"
    day % 10 == 3 -> "rd"
    else -> "th"
}

private fun <T> orNull(parse: () -> T): T? = try {
    parse()
} catch (_: DateTimeParseException) {
    null
}
