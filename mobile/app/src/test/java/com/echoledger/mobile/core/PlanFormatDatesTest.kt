package com.echoledger.mobile.core

import com.echoledger.mobile.ui.v2.plan.planChangeDay
import com.echoledger.mobile.ui.v2.plan.planChangeLongDay
import java.time.LocalDate
import java.time.ZoneOffset
import java.util.Locale
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Test

/** The plan's and Storage's dates in the screen's language: Urdu months in Urdu, English months as before. */
class PlanFormatDatesTest {
    private val utc = ZoneOffset.UTC
    private val urdu = Locale.forLanguageTag("ur-PK")

    @Test
    fun `in Urdu the month is in Urdu, with 0-9 digits`() {
        val text = PlanFormat.dateWithYear("2027-01-15T00:00:00Z", utc, locale = urdu)

        assertEquals("15 جنوری 2027", text)
        assertFalse(text!!.contains("Jan"))
        assertEquals("15 جنوری 2027", PlanFormat.longDate("2027-01-15T00:00:00Z", utc, locale = urdu))
        assertEquals("1 فروری", PlanFormat.nextReset(LocalDate.of(2027, 1, 15), locale = urdu))
        val inDecember = PlanFormat.nextReset(LocalDate.of(2026, 12, 15), locale = urdu)
        assertEquals("the next month is of another year", "1 جنوری 2027", inDecember)
    }

    @Test
    fun `an English screen (en-GB) keeps the English months it had, Sep not Sept`() {
        val iso = "2026-09-09T00:00:00Z"
        val today = LocalDate.of(2026, 12, 15)

        assertEquals("9 Sep 2026", PlanFormat.dateWithYear(iso, utc))
        assertEquals("9 Sep 2026", PlanFormat.dateWithYear(iso, utc, locale = Locale.UK))
        assertEquals("9 Sep", PlanFormat.shortDate(iso, utc, today, locale = Locale.UK))
        assertEquals("9 September 2026", PlanFormat.longDate(iso, utc, locale = Locale.UK))
    }

    @Test
    fun `the plan change page's dates follow the same rule`() {
        val iso = "2026-09-09T00:00:00+05:00"

        assertEquals("9 Sep 2026", planChangeDay(iso, Locale.UK))
        assertEquals("9 September 2026", planChangeLongDay(iso, Locale.UK))
        assertEquals("15 جنوری 2027", planChangeDay("2027-01-15T00:00:00+05:00", urdu))
        assertEquals("15 جنوری 2027", planChangeLongDay("2027-01-15T00:00:00+05:00", urdu))
    }
}
