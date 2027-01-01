package com.echoledger.mobile.core

import com.echoledger.mobile.util.AppClock
import java.time.Instant
import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.ZoneId
import java.time.format.DateTimeFormatter
import java.time.format.DecimalStyle
import java.util.Locale

/**
 * The words and numbers of Settings and Plan & usage (since v1.7, docs/DESIGN_SYSTEM.md "Settings"): one formatter for
 * sizes, minutes, money and dates, so every screen says "120 MB of 1 GB", "230 of 300 min", "Rs 2,999 a month" and
 * "9 Dec 2026" the same way. Pure; unit-tested.
 */
object PlanFormat {
    private val day = DateTimeFormatter.ofPattern("d MMM", Locale.ENGLISH)
    private val dayYear = DateTimeFormatter.ofPattern("d MMM yyyy", Locale.ENGLISH)
    private val long = DateTimeFormatter.ofPattern("d MMMM yyyy", Locale.ENGLISH)

    /** "Rs 2,999". */
    fun rupees(amount: Long): String = "Rs " + "%,d".format(Locale.ENGLISH, amount)

    /** A plan's price line: the server's text, else "Rs 2,999 a month" from the number, else its older price string. */
    fun price(text: String?, pkr: Long?, legacy: String? = null): String? = text?.takeIf { it.isNotBlank() }
        ?: pkr?.takeIf { it > 0 }?.let { "${rupees(it)} a month" }
        ?: legacy?.takeIf {
            it.isNotBlank() && !it.contains("ask", ignoreCase = true)
        }?.replace(" / month", " a month")?.replace("/month", " a month")

    /** A limit's value text: "230 of 300 min", "1 of 2", "120 MB of 1 GB", "1 year"; no limit: "No limit". */
    fun limit(key: String, used: Long?, limit: Long?): String {
        fun value(v: Long) = when (key) {
            "storage_bytes" -> StorageRules.size(v)
            "monthly_minutes" -> "%,d".format(Locale.ENGLISH, v) + " min"
            "retention_days" -> kept(v)
            "max_file_minutes" -> hours(v)
            else -> "%,d".format(Locale.ENGLISH, v)
        }
        return when {
            limit == null -> "No limit"
            used == null -> value(limit)
            key == "storage_bytes" -> "${StorageRules.size(used)} of ${StorageRules.size(limit)}"
            key == "monthly_minutes" -> "%,d".format(Locale.ENGLISH, used) + " of " + value(limit)
            else -> "${value(used)} of ${value(limit)}"
        }
    }

    /** How full a limit is, 0..1, or null when it has no limit or nothing is counted. */
    fun fraction(used: Long?, limit: Long?): Float? {
        if (used == null || limit == null || limit <= 0) return null
        return (used.toFloat() / limit).coerceIn(0f, 1f)
    }

    /** How long a plan keeps recordings: 0 is never deleted ("Forever"), else [days]. */
    fun kept(d: Long): String = if (d <= 0) "Forever" else days(d)

    /** 365 → "1 year", 730 → "2 years", 30 → "30 days". */
    fun days(d: Long): String = when {
        d >= 365 && d % 365 == 0L -> if (d == 365L) "1 year" else "${d / 365} years"
        d == 1L -> "1 day"
        else -> "$d days"
    }

    /** 180 → "3 hours", 90 → "90 minutes". */
    fun hours(minutes: Long): String = when {
        minutes >= 60 && minutes % 60 == 0L -> if (minutes == 60L) "1 hour" else "${minutes / 60} hours"
        else -> "$minutes minutes"
    }

    fun parse(iso: String?): Instant? = iso?.takeIf { it.isNotBlank() }?.let {
        runCatching { OffsetDateTime.parse(it).toInstant() }.getOrNull()
            ?: runCatching { Instant.parse(it) }.getOrNull()
            ?: runCatching { LocalDate.parse(it.take(10)).atStartOfDay(AppClock.zone()).toInstant() }.getOrNull()
    }

    /**
     * The calendar day of [iso]: a time with an offset ("2026-12-09T00:00:00+05:00", a plan's end or the minutes reset)
     * keeps the day the server meant; a UTC instant ("…Z") is shown in the phone's time zone.
     */
    fun calendarDay(iso: String?, zone: ZoneId = AppClock.zone()): LocalDate? {
        val text = iso?.takeIf { it.isNotBlank() } ?: return null
        if (!text.endsWith("Z") && text.length > 10) {
            runCatching { return OffsetDateTime.parse(text).toLocalDate() }
        }
        return parse(text)?.atZone(zone)?.toLocalDate()
    }

    /**
     * [pattern] in [locale]'s month names, with 0-9 digits ("15 Jan 2027", in Urdu "15 جنوری 2027"). Any English stays
     * the plain English months, so an English screen (en-GB) still says "Sep", not "Sept".
     */
    private fun format(d: LocalDate, pattern: DateTimeFormatter, locale: Locale): String =
        d.format(if (locale.language == "en") pattern else pattern.withLocale(locale).withDecimalStyle(DecimalStyle.STANDARD))

    private fun inRow(d: LocalDate, today: LocalDate, locale: Locale): String =
        format(d, if (d.year == today.year) day else dayYear, locale)

    /** A row's date: "9 Dec" this year, else "9 Dec 2026"; in [locale]'s month names (a v2 screen passes its own). */
    fun shortDate(
        iso: String?,
        zone: ZoneId = AppClock.zone(),
        today: LocalDate = AppClock.today(zone),
        locale: Locale = Locale.ENGLISH
    ): String? {
        val d = calendarDay(iso, zone) ?: return null
        return inRow(d, today, locale)
    }

    /** A row's date with the year always: "9 Dec 2026"; in [locale]'s month names. */
    fun dateWithYear(iso: String?, zone: ZoneId = AppClock.zone(), locale: Locale = Locale.ENGLISH): String? =
        calendarDay(iso, zone)?.let { format(it, dayYear, locale) }

    /** A sentence's date: "9 December 2026"; in [locale]'s month names. */
    fun longDate(iso: String?, zone: ZoneId = AppClock.zone(), locale: Locale = Locale.ENGLISH): String? =
        calendarDay(iso, zone)?.let { format(it, long, locale) }

    /** A time of day in the phone's clock format: "3:42 pm" or "15:42". */
    fun time(iso: String?, is24: Boolean, zone: ZoneId = AppClock.zone()): String? {
        val t = parse(iso)?.atZone(zone) ?: return null
        return if (is24) {
            t.format(
                DateTimeFormatter.ofPattern("HH:mm", Locale.ENGLISH)
            )
        } else {
            t.format(DateTimeFormatter.ofPattern("h:mm a", Locale.ENGLISH)).lowercase(Locale.ENGLISH)
        }
    }

    /** Whole days from now until [iso] (0 today, negative once past), or null. */
    fun daysUntil(iso: String?, zone: ZoneId = AppClock.zone(), today: LocalDate = AppClock.today(zone)): Long? {
        val d = calendarDay(iso, zone) ?: return null
        return java.time.temporal.ChronoUnit.DAYS.between(today, d)
    }

    /** The 1st of next month as a row says it, the day minutes reset when the server does not say (Asia/Karachi). */
    fun nextReset(today: LocalDate = LocalDate.now(ZoneId.of("Asia/Karachi")), locale: Locale = Locale.ENGLISH): String =
        inRow(today.withDayOfMonth(1).plusMonths(1), today, locale)

    /** An IBAN in groups of four: "PK36 SCBL 0000 0011 2345 6702". */
    fun groupIban(iban: String): String = iban.replace(" ", "").chunked(4).joinToString(" ")

    /** A JazzCash number as people read it: "0300 1234567" (as the website groups it); anything else as given. */
    fun groupJazzCash(number: String): String {
        val digits = number.replace(" ", "")
        return if (digits.length == 11 && digits.all(Char::isDigit)) digits.take(4) + " " + digits.drop(4) else number
    }
}
