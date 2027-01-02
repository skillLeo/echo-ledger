package com.echoledger.mobile.util

import java.time.Clock
import java.time.Instant
import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.ZoneId
import java.time.ZonedDateTime

/**
 * The time and time zone the screens show dates and times against: the system's by default. Screenshot tests pin it
 * (FixedClockRule) so a picture doesn't change with the day it is taken (F2).
 */
object AppClock {
    /** Set by tests only. Otherwise the system's clock in the system's zone, read on every call (a trip or a new
     * time zone shows at once, without a restart). */
    @Volatile
    private var fixed: Clock? = null

    private val clock: Clock get() = fixed ?: Clock.system(ZoneId.systemDefault())

    fun now(): Instant = clock.instant()

    fun millis(): Long = clock.millis()

    fun zone(): ZoneId = clock.zone

    /** Now in [zone]: what a screen's dates ("Today", a weekday, a time of day) are measured against. */
    fun zonedNow(): ZonedDateTime = ZonedDateTime.now(clock)

    fun today(zone: ZoneId = zone()): LocalDate = LocalDate.now(clock.withZone(zone))

    /** Whether [at] is in another year than today is in its zone. */
    fun ofAnotherYear(at: ZonedDateTime): Boolean = at.year != today(at.zone).year

    /** The same of a server's time as this phone reads it. */
    fun ofAnotherYear(iso: String?): Boolean =
        runCatching { ofAnotherYear(OffsetDateTime.parse(iso).atZoneSameInstant(zone())) }.getOrDefault(false)

    /** [pattern] of a day and its month ("d MMM"), with the year behind it in another year: two calls a year apart never read the same. */
    fun withYear(pattern: String, at: ZonedDateTime): String = if (ofAnotherYear(at)) "$pattern yyyy" else pattern

    /** Tests only: a fixed instant in a fixed zone, until [reset]. */
    fun fix(instant: Instant, zone: ZoneId) {
        fixed = Clock.fixed(instant, zone)
    }

    fun reset() {
        fixed = null
    }
}
