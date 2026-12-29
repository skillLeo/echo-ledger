package com.echoledger.mobile.madad.people

import android.content.res.Resources
import androidx.annotation.PluralsRes
import androidx.annotation.StringRes
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.remember
import androidx.compose.runtime.staticCompositionLocalOf
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.platform.LocalResources
import androidx.compose.ui.text.AnnotatedString
import androidx.compose.ui.text.SpanStyle
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.buildAnnotatedString
import androidx.compose.ui.text.intl.LocaleList
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.LayoutDirection
import com.echoledger.mobile.R
import com.echoledger.mobile.madad.CallTexts
import com.echoledger.mobile.madad.ValueText
import com.echoledger.mobile.madad.after.AfterArabic
import com.echoledger.mobile.madad.drawnRow
import com.echoledger.mobile.madad.own
import com.echoledger.mobile.madad.saidRow
import com.echoledger.mobile.madad.shortPartsWhole
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.Script
import com.echoledger.mobile.ui.v2.theme.scriptOf
import java.time.OffsetDateTime
import java.time.format.DateTimeParseException
import java.time.temporal.ChronoUnit
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.intOrNull

/**
 * Everything People & projects says, in English, Urdu or Arabic. The lines come from strings_madad_people.xml and
 * [PeopleArabic], the values, days and proofs from the table that the computer and the call screens share.
 */
internal class PeopleWords(val language: String, private val res: Resources, private val values: ValueText) {
    val arabic: Boolean = language == "ar"

    val rtl: Boolean = arabic || language == "ur"

    fun of(@StringRes line: Int, vararg fill: String): String =
        if (arabic) (PeopleArabic.LINES[line] ?: AfterArabic.LINES.getValue(line)).format(*fill) else res.getString(line, *fill)

    /** [written]: how the number itself is written, "1,200". */
    fun count(@PluralsRes line: Int, n: Int, written: String = "$n"): String {
        if (!arabic) return res.getQuantityString(line, n, written)
        val forms = PeopleArabic.NUMBERS.getValue(line)
        return (forms[form(n)] ?: forms.getValue("other")).format(written)
    }

    fun topic(fact: Fact): String? = fact.topic?.names?.of(language)

    /** "5,000 SAR plus tax"; null where nobody said a value, or one that this version cannot write. */
    fun value(fact: Fact): String? = value(fact.value, fact.tax)

    /** The question over two readings. */
    fun asks(two: TwoWays): String = of(
        when (two.asks) {
            "prices" -> R.string.md_pe_two_prices
            "dates" -> R.string.md_pe_two_dates
            else -> R.string.md_pe_two_answers
        }
    )

    /** What each reading says, "By Monday 21 December"; null for both where one says nothing or the two say the same. */
    fun values(two: TwoWays): List<String?> {
        val said = two.readings.map { one -> one.due?.let(::date)?.let { of(R.string.md_pe_by_day, it) } ?: value(one.value, one.tax) }
        return if (null in said || said.toSet().size < said.size) said.map { null } else said
    }

    fun before(fact: Fact): String? = fact.before?.let { old ->
        of(R.string.md_pe_before, value(old.value, old.tax) ?: return null, old.at?.let { values.dayOf(it, language) } ?: return null)
    }

    private fun value(said: com.echoledger.mobile.madad.CallValue?, tax: String?): String? {
        // "3,200 SAR" and "11:00 AM" stay on one line, also where the letters are at their largest.
        val text = said?.let { if (it.kind == "count") counted(it) else values.of(it, language) }?.shortPartsWhole() ?: return null
        return when (tax) {
            "plus" -> of(R.string.md_pe_tax_plus, text)
            "included" -> of(R.string.md_pe_tax_included, text)
            else -> text
        }
    }

    /** The server's page calls a number of things a count; the shared table knows it as a number, and none of its things. */
    private fun counted(said: com.echoledger.mobile.madad.CallValue): String? {
        val things = COUNTED[said.unit] ?: return values.of(said.copy(kind = "number"), language)
        val number = values.of(said.copy(kind = "number", unit = null), language) ?: return null
        // Half a page has no form of its own: it is written as more than one.
        return count(things, (said.value as? JsonPrimitive)?.intOrNull ?: SEVERAL, number)
    }

    /** The line under a proof: "Call · Tue 1 Dec 2026, 3:12 PM · minute 14:32". */
    fun proof(proof: com.echoledger.mobile.madad.Proof): String? = when (proof.kind) {
        "user" -> listOfNotNull(of(R.string.md_pe_noted), proof.at?.let(::day)).joinToString(" · ")
        else -> values.proof(proof, language)?.shortPartsWhole()
    }

    /** A day of the calendar: "Sunday 27 December". */
    fun date(date: String): String? = values.day(date, language)

    fun day(at: String): String? = values.dayOf(at, language)

    /** The day a call was or will be, as people say it: today, yesterday, tomorrow with its time, else the date. */
    fun around(at: String, now: OffsetDateTime): String? {
        val then = try {
            OffsetDateTime.parse(at)
        } catch (_: DateTimeParseException) {
            return null
        }
        val time = values.timeOf(at, language).orEmpty().shortPartsWhole()
        val days = ChronoUnit.DAYS.between(now.withOffsetSameInstant(then.offset).toLocalDate(), then.toLocalDate())
        return when {
            days == 0L -> of(R.string.md_pe_today_at, time)
            days == 1L -> of(R.string.md_pe_tomorrow_at, time)
            days == -1L -> of(R.string.md_pe_yesterday)
            else -> day(at)
        }
    }

    /** "James" of "James · Harbor Foods", kept in its own direction inside a sentence. */
    fun short(name: String): String = own(name.substringBefore(" · ").trim().ifEmpty { name })

    /** [text] for a part of the app that draws it as it comes, such as a button: prices and Latin names keep their places. */
    fun drawn(text: String): String = drawnRow(text, rtl).text

    /** The forms Arabic's numbers ask for. */
    private fun form(n: Int): String = when {
        n == 0 -> "zero"
        n == 1 -> "one"
        n == 2 -> "two"
        n % 100 in 3..10 -> "few"
        n % 100 in 11..99 -> "many"
        else -> "other"
    }

    private companion object {
        /** The things the server counts, by its own names for them. Another one stays as it came: "3 floor". */
        val COUNTED = mapOf("page" to R.plurals.md_pe_pages)

        /** A number whose form is "other" in all three languages. */
        const val SEVERAL = 100
    }
}

internal val LocalPeopleWords = staticCompositionLocalOf<PeopleWords> { error("PeopleTheme is missing") }

/**
 * The language of these pages: the app's own, and Arabic on a phone in Arabic whose user chose no other language for the
 * app. [phone] is the phone's language, [app] the one the app is drawn in.
 */
internal fun peopleLanguage(app: String, phone: String, chosen: Boolean): String = when {
    app == "ur" -> "ur"
    phone == "ar" && !chosen -> "ar"
    else -> "en"
}

/** [content] with the words and the direction of [language], inside the app's own theme. */
@Composable
internal fun PeopleTheme(language: String, content: @Composable () -> Unit) {
    val context = LocalContext.current
    val res = LocalResources.current
    val config = LocalConfiguration.current
    val words = remember(language, res, config) { PeopleWords(language, res, CallTexts.of(context.applicationContext).values) }
    CompositionLocalProvider(
        LocalPeopleWords provides words,
        LocalLayoutDirection provides if (words.rtl) LayoutDirection.Rtl else LayoutDirection.Ltr,
        content = content
    )
}

private fun AnnotatedString.spokenIn(language: String): AnnotatedString = buildAnnotatedString {
    append(this@spokenIn)
    addStyle(SpanStyle(localeList = LocaleList(language)), 0, length)
}

/** The language the letters of [text] show, for a paper whose language nobody named. */
internal fun shownLanguage(text: String): String = when (scriptOf(text)) {
    Script.Latin -> "en"
    Script.Urdu -> "ur"
    Script.Arabic -> "ar"
}

/**
 * A line of these pages: in the letters of its own script, with prices and Latin names in their places. What a person said
 * or wrote has its language in [saidIn]: it keeps its own direction, and a screen reader takes that language's voice.
 */
@Composable
internal fun Line(
    text: String,
    style: TextStyle,
    modifier: Modifier = Modifier,
    color: Color = EchoV2.colors.textPrimary,
    maxLines: Int = Int.MAX_VALUE,
    saidIn: String? = null
) {
    val words = LocalPeopleWords.current
    val type = EchoV2.type
    // What a person said keeps its own direction and side; the page's own lines keep the page's.
    val drawn = type.latinRuns(if (saidIn != null) saidRow(text) else drawnRow(text, words.rtl).text)
    val letters = type.content(text, style)
    Text(
        if (saidIn == null) drawn else drawn.spokenIn(saidIn),
        style = if (saidIn != null) letters else letters.copy(textDirection = TextStyle.Default.textDirection),
        color = color,
        maxLines = maxLines,
        overflow = TextOverflow.Ellipsis,
        modifier = modifier
    )
}
