package com.echoledger.mobile.ui.v2

import com.echoledger.mobile.ui.v2.help.dayAndTime
import com.echoledger.mobile.ui.v2.library.eraseDay
import com.echoledger.mobile.ui.v2.library.versionDay
import com.echoledger.mobile.util.AppClock
import java.time.Instant
import java.time.ZoneId
import java.util.Locale
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Test

/** The days of Trash, of Help and of a transcript's versions, in the last hour of a year and in the first one: what is read where decides. */
class DayOfAnotherYearTest {
    private val karachi = ZoneId.of("Asia/Karachi")
    private val en = Locale.ENGLISH
    private val ur = Locale.forLanguageTag("ur")

    private fun elevenThirtyOnThe31st() = AppClock.fix(Instant.parse("2026-12-31T18:30:00Z"), karachi)
    private fun halfPastMidnight() = AppClock.fix(Instant.parse("2026-12-31T19:30:00Z"), karachi)

    @After
    fun clock() = AppClock.reset()

    @Test
    fun `a day has its year only when that is not this one`() {
        elevenThirtyOnThe31st()
        assertEquals("31 Dec, 23:45", eraseDay("2026-12-31T18:45:00Z", en))
        assertEquals("2 Jan 2027, 14:05", eraseDay("2027-01-02T09:05:00Z", en))
        assertEquals("2 جنوری 2027, 14:05", eraseDay("2027-01-02T09:05:00Z", ur))
        assertEquals("17 Nov, 10:42", dayAndTime("2026-11-17T05:42:00Z", en))

        halfPastMidnight()
        assertEquals("2 Jan, 14:05", eraseDay("2027-01-02T09:05:00Z", en))
        assertEquals("17 Nov 2026, 10:42", dayAndTime("2026-11-17T05:42:00Z", en))
        assertEquals("17 نومبر 2026, 10:42", dayAndTime("2026-11-17T05:42:00Z", ur))
        val london = ZoneId.of("Europe/London")
        assertEquals("there it is still the old year", "17 Nov, 05:42", dayAndTime("2026-11-17T05:42:00Z", en, london))
    }

    /** The server writes its days in UTC; one that was made in the evening there is of the next day here. */
    @Test
    fun `a version has the day of the phone, and its year when that is not this one`() {
        elevenThirtyOnThe31st()
        assertEquals("11 Dec", versionDay("2026-12-11T10:05:00+00:00", en))
        assertEquals("12 Dec", versionDay("2026-12-11T19:30:00+00:00", en))
        assertEquals("kept until", "1 Jan 2027", versionDay("2026-12-31T19:30:00+00:00", en))

        halfPastMidnight()
        assertEquals("1 Jan", versionDay("2026-12-31T19:30:00+00:00", en))
        assertEquals("11 Dec 2026", versionDay("2026-12-11T10:05:00+00:00", en))
        assertEquals("11 دسمبر 2026", versionDay("2026-12-11T10:05:00+00:00", ur))
        assertEquals("", versionDay(null, en))
        assertEquals("", versionDay("soon", en))
    }
}
