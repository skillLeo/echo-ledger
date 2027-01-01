package com.echoledger.mobile.ui

import com.echoledger.mobile.ui.design.rowTime
import com.echoledger.mobile.util.AppClock
import com.echoledger.mobile.util.FixedClockRule
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneId
import java.util.Locale
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test

/** When something was, as the rows and pages of both designs say it. Read on 17 November 2026, but where a test says otherwise. */
class FormatWhenTest {
    @get:Rule
    val clock = FixedClockRule()

    private val karachi = ZoneId.of("Asia/Karachi") // UTC+5, no daylight saving
    private val us = Locale.US
    private val urdu = Locale.forLanguageTag("ur")

    private fun today(iso: String, zone: ZoneId = karachi) = AppClock.fix(Instant.parse(iso), zone)

    @Test
    fun `converts a UTC timestamp to the viewer zone in 12-hour AM-PM format`() {
        assertEquals("Oct 24 · 9:32 AM", formatWhen("2026-10-24T04:32:00+00:00", karachi, us))
        assertEquals("Oct 24 · 6:25 PM", formatWhen("2026-10-24T13:25:00+00:00", karachi, us))
    }

    @Test
    fun `rolls the date over when the viewer zone is on the next day`() {
        assertEquals("Oct 25 · 1:30 AM", formatWhen("2026-10-24T20:30:00+00:00", karachi, us))
    }

    @Test
    fun `midnight and noon render as 12 AM and 12 PM`() {
        assertEquals("Oct 24 · 12:00 AM", formatWhen("2026-10-23T19:00:00+00:00", karachi, us))
        assertEquals("Oct 24 · 12:00 PM", formatWhen("2026-10-24T07:00:00+00:00", karachi, us))
    }

    /** Read in January, a call of last October has its year: one of this October would read the same. */
    @Test
    fun `a day of another year has its year`() {
        today("2027-01-02T09:00:00Z")
        assertEquals("Oct 24 2026 · 9:32 AM", formatWhen("2026-10-24T04:32:00+00:00", karachi, us))
        assertEquals("Jan 1 · 9:32 AM", formatWhen("2027-01-01T04:32:00+00:00", karachi, us))
        assertEquals("Jan 3 2028 · 9:32 AM", formatWhen("2028-01-03T04:32:00+00:00", karachi, us))
        assertEquals("اکتوبر 24 2026 · 9:32 AM", formatWhen("2026-10-24T04:32:00+00:00", karachi, urdu))
    }

    /** In the last hours of a year the place decides where it is read: at 0:30 in Karachi it is 19:30 of the old year in London. */
    @Test
    fun `on the evening of 31 December this year is the year where the day is read`() {
        val call = "2026-12-31T17:00:00Z"
        today("2026-12-31T18:30:00Z")
        assertEquals("Dec 31 · 10:00 PM", formatWhen(call, karachi, us))
        today("2026-12-31T19:30:00Z")
        assertEquals("Dec 31 2026 · 10:00 PM", formatWhen(call, karachi, us))
        assertEquals("Dec 31 · 5:00 PM", formatWhen(call, ZoneId.of("Europe/London"), us))
    }

    /** The end of a row: the Library of both designs, Activity, the home screen, and a project's "Last call …". */
    @Test
    fun `the end of a row has the year of another year too`() {
        fun row(iso: String, today: String, locale: Locale = us) = rowTime(iso, LocalDate.parse(today), karachi, locale)
        assertEquals("Oct 22", row("2026-10-22T04:00:00Z", "2026-12-31"))
        assertEquals("Oct 22 2026", row("2026-10-22T04:00:00Z", "2027-01-01"))
        assertEquals("اکتوبر 22 2026", row("2026-10-22T04:00:00Z", "2027-01-01", urdu))
        assertEquals("of this week its weekday, in whichever year", "Wed", row("2026-12-30T04:00:00Z", "2027-01-02"))
        assertEquals("yesterday its time", "9:00 AM", row("2026-12-31T04:00:00Z", "2027-01-01"))
    }

    @Test
    fun `missing or malformed input is blank rather than a crash`() {
        assertEquals("", formatWhen(null, karachi, us))
        assertEquals("", formatWhen("not a date", karachi, us))
    }
}
