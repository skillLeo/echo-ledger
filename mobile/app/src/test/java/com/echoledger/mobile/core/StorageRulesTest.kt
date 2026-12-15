package com.echoledger.mobile.core

import com.echoledger.mobile.core.StorageRules.Banner
import com.echoledger.mobile.core.StorageRules.Closed
import com.echoledger.mobile.core.StorageRules.Held
import com.echoledger.mobile.core.StorageRules.Level
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** The storage rules of STO-C: levels to banners, sizes in words, the 24-hour close, the safety net. */
class StorageRulesTest {
    private val gb = StorageRules.GB
    private val mb = StorageRules.MB
    private val day = StorageRules.DAY_MS

    @Test
    fun `levels are read from the server's words, anything else is ok`() {
        assertEquals(Level.FULL, Level.of("full"))
        assertEquals(Level.URGENT, Level.of("urgent"))
        assertEquals(Level.WARNING, Level.of("warning"))
        assertEquals(Level.NOTICE, Level.of("notice"))
        assertEquals(Level.OK, Level.of("ok"))
        assertEquals(Level.OK, Level.of("refused"))
        assertEquals(Level.OK, Level.of(null))
    }

    @Test
    fun `each level has its banner, none below warning and none when unlimited`() {
        assertEquals(Banner.NONE, StorageRules.banner(Level.OK, unlimited = false, closed = null, nowMs = 0))
        assertEquals(Banner.NONE, StorageRules.banner(Level.NOTICE, unlimited = false, closed = null, nowMs = 0))
        assertEquals(Banner.WARNING, StorageRules.banner(Level.WARNING, unlimited = false, closed = null, nowMs = 0))
        assertEquals(Banner.URGENT, StorageRules.banner(Level.URGENT, unlimited = false, closed = null, nowMs = 0))
        assertEquals(Banner.FULL, StorageRules.banner(Level.FULL, unlimited = false, closed = null, nowMs = 0))
        assertEquals(Banner.NONE, StorageRules.banner(Level.FULL, unlimited = true, closed = null, nowMs = 0))
    }

    @Test
    fun `a closed warning stays away for 24 hours, then comes back`() {
        val closed = Closed(Level.WARNING, atMs = 1_000)
        assertEquals(Banner.NONE, StorageRules.banner(Level.WARNING, false, closed, 1_000 + day - 1))
        assertEquals(Banner.WARNING, StorageRules.banner(Level.WARNING, false, closed, 1_000 + day))
        // A clock set back never hides it for longer.
        assertEquals(Banner.WARNING, StorageRules.banner(Level.WARNING, false, closed, 500))
    }

    @Test
    fun `a closed warning comes back at once when the level rises, and urgent or full can't be closed`() {
        val closed = Closed(Level.WARNING, atMs = 1_000)
        assertEquals(Banner.URGENT, StorageRules.banner(Level.URGENT, false, closed, 2_000))
        assertEquals(Banner.FULL, StorageRules.banner(Level.FULL, false, closed, 2_000))
        assertTrue(StorageRules.closable(Banner.WARNING))
        assertFalse(StorageRules.closable(Banner.URGENT))
        assertFalse(StorageRules.closable(Banner.FULL))
    }

    @Test
    fun `the full sheet shows once a day, only when full`() {
        assertTrue(StorageRules.fullSheetDue(Level.FULL, unlimited = false, lastShownMs = null, nowMs = 5))
        assertFalse(StorageRules.fullSheetDue(Level.FULL, false, lastShownMs = 5, nowMs = 5 + day - 1))
        assertTrue(StorageRules.fullSheetDue(Level.FULL, false, lastShownMs = 5, nowMs = 5 + day))
        assertFalse(StorageRules.fullSheetDue(Level.URGENT, false, null, 5))
        assertFalse(StorageRules.fullSheetDue(Level.FULL, true, null, 5))
    }

    @Test
    fun `sizes are GB with one decimal and no trailing zero, MB below a GB`() {
        assertEquals("2 GB", StorageRules.size(2 * gb))
        assertEquals("1.8 GB", StorageRules.size(1_932_735_283))
        assertEquals("1.9 GB", StorageRules.size((1.9 * gb).toLong()))
        assertEquals("10 GB", StorageRules.size(10 * gb))
        assertEquals("512 MB", StorageRules.size(512 * mb))
        assertEquals("31.5 MB", StorageRules.size((31.5 * mb).toLong()))
        assertEquals("0 MB", StorageRules.size(0))
        // Just under a GB rounds to "1 GB", never "1024 MB".
        assertEquals("1 GB", StorageRules.size(gb - 1))
    }

    @Test
    fun `get more storage when add-ons are allowed, else upgrade`() {
        assertEquals(StorageRules.GetMore.ADD_STORAGE, StorageRules.getMore(addonsAllowed = true))
        assertEquals(StorageRules.GetMore.UPGRADE, StorageRules.getMore(addonsAllowed = false))
    }

    @Test
    fun `hours left are whole hours, null when unknown`() {
        assertEquals(14, StorageRules.hoursLeft(14.6))
        assertEquals(0, StorageRules.hoursLeft(0.4))
        assertNull(StorageRules.hoursLeft(null))
        assertEquals(0, StorageRules.hoursLeft(-3.0))
    }

    @Test
    fun `days a recording is held count whole days, and too long only past the plan's days`() {
        assertEquals(0, StorageRules.daysHeld(heldAtMs = 0, nowMs = day - 1))
        assertEquals(3, StorageRules.daysHeld(0, 3 * day + 5))
        assertEquals(0, StorageRules.daysHeld(10 * day, 0))
        assertFalse(StorageRules.heldTooLong(heldAtMs = 0, fullDeviceDays = 7, nowMs = 7 * day))
        assertTrue(StorageRules.heldTooLong(0, 7, 7 * day + 1))
        // 0 days: they wait on this phone until there's space, never asked about.
        assertFalse(StorageRules.heldTooLong(0, 0, 100 * day))
    }

    @Test
    fun `only storage answers hold a recording`() {
        assertTrue(StorageRules.isStorageFull(507, "storage_full", null))
        assertTrue(StorageRules.isStorageFull(507, null, null))
        assertTrue(StorageRules.isStorageFull(403, "storage_limit_reached", null))
        assertTrue(StorageRules.isStorageFull(403, "limit_reached", "storage_bytes"))
        assertFalse(StorageRules.isStorageFull(403, "limit_reached", "recordings_per_day"))
        assertFalse(StorageRules.isStorageFull(403, "budget_exceeded", null))
        assertFalse(StorageRules.isStorageFull(500, null, null))
    }

    @Test
    fun `held recordings go again only when there's room for them`() {
        val held = listOf(Held("a", 40 * mb), Held("b", 30 * mb), Held("c", 5 * mb))
        // Unlimited: all of them.
        assertEquals(listOf("a", "b", "c"), StorageRules.toResume(held, totalBytes = null, level = Level.OK, freeBytes = null))
        // Still full: none, whatever the free bytes say.
        assertEquals(emptyList<String>(), StorageRules.toResume(held, 2 * gb, Level.FULL, freeBytes = 100 * mb))
        // Room for some: oldest first, each that fits in what is left.
        assertEquals(listOf("b", "c"), StorageRules.toResume(held, 2 * gb, Level.URGENT, freeBytes = 36 * mb))
        assertEquals(listOf("a", "c"), StorageRules.toResume(held, 2 * gb, Level.WARNING, freeBytes = 46 * mb))
        // No free bytes said: none.
        assertEquals(emptyList<String>(), StorageRules.toResume(held, 2 * gb, Level.OK, freeBytes = null))
    }

    @Test
    fun `the free-up total adds the chosen items only`() {
        val items = StorageRules.FreeUpSizes(oldAudio = 3 * mb, largeImports = 2 * mb, emptyTrash = 1 * mb)
        assertEquals(6 * mb, StorageRules.chosenBytes(items, oldAudio = true, largeImports = true, emptyTrash = true))
        assertEquals(4 * mb, StorageRules.chosenBytes(items, oldAudio = true, largeImports = false, emptyTrash = true))
        assertEquals(0L, StorageRules.chosenBytes(items, oldAudio = false, largeImports = false, emptyTrash = false))
    }

    @Test
    fun `the days to choose for old audio`() {
        assertEquals(listOf(30, 60, 90, 180, 365), StorageRules.OLD_AUDIO_DAYS)
    }

    // ---- second round ------------------------------------------------------------------------------------------

    @Test
    fun `the percent shown is rounded to a tenth then down to a whole one, never past 100`() {
        assertEquals(80, StorageRules.percentShown(79.96))
        assertEquals(79, StorageRules.percentShown(79.94))
        assertEquals(80, StorageRules.percentShown(80.0))
        assertEquals(100, StorageRules.percentShown(100.04))
        assertEquals(100, StorageRules.percentShown(130.0))
        assertEquals(0, StorageRules.percentShown(-3.0))
    }

    @Test
    fun `old audio starts at 30 days`() {
        assertEquals(30, StorageRules.OLD_AUDIO_DEFAULT)
        assertEquals(StorageRules.OLD_AUDIO_DAYS.first(), StorageRules.OLD_AUDIO_DEFAULT)
    }

    @Test
    fun `at full the hours left are not shown`() {
        assertNull(StorageRules.hoursShown(Level.FULL, 0.4))
        assertNull(StorageRules.hoursShown(Level.FULL, 3.0))
        assertEquals(0, StorageRules.hoursShown(Level.URGENT, 0.4))
        assertEquals(14, StorageRules.hoursShown(Level.WARNING, 14.6))
        assertNull(StorageRules.hoursShown(Level.OK, null))
    }

    @Test
    fun `calls are not recorded only when storage is known full and the safety net is off`() {
        assertFalse(StorageRules.recordsCalls(known = true, unlimited = false, level = Level.FULL, fullDeviceDays = 0))
        assertTrue(StorageRules.recordsCalls(known = true, unlimited = false, level = Level.FULL, fullDeviceDays = 7))
        assertTrue(StorageRules.recordsCalls(known = true, unlimited = false, level = Level.URGENT, fullDeviceDays = 0))
        assertTrue(StorageRules.recordsCalls(known = true, unlimited = true, level = Level.FULL, fullDeviceDays = 0))
        assertTrue(StorageRules.recordsCalls(known = false, unlimited = false, level = Level.FULL, fullDeviceDays = 0))
    }

    @Test
    fun `record and the pill say almost full at urgent, full while calls are still recorded`() {
        assertEquals(StorageRules.RecordNote.ALMOST_FULL, StorageRules.recordNote(Level.URGENT, unlimited = false))
        assertEquals(StorageRules.RecordNote.FULL, StorageRules.recordNote(Level.FULL, unlimited = false))
        assertEquals(StorageRules.RecordNote.NONE, StorageRules.recordNote(Level.WARNING, unlimited = false))
        assertEquals(StorageRules.RecordNote.NONE, StorageRules.recordNote(Level.FULL, unlimited = true))
    }

    @Test
    fun `the backoff after refusals doubles from 2 minutes to a 6 hour cap`() {
        val min = 60_000L
        assertEquals(2 * min, StorageRules.backoffMs(1))
        assertEquals(4 * min, StorageRules.backoffMs(2))
        assertEquals(8 * min, StorageRules.backoffMs(3))
        assertEquals(6 * 60 * min, StorageRules.backoffMs(12))
        assertEquals(6 * 60 * min, StorageRules.backoffMs(60))
    }

    @Test
    fun `held recordings are released only when the room grew since the refusal and the backoff passed`() {
        val min = 60_000L
        val refused = StorageRules.refused(null, usedBytes = 2 * gb, totalBytes = 2 * gb, nowMs = 0)
        assertEquals(1, refused.count)
        // The GET leaves out uploads under way: it says there is room, but the used bytes did not go down.
        assertFalse(StorageRules.mayRelease(refused, 2 * gb, 2 * gb, unlimited = false, nowMs = 10 * min))
        // Space freed, but the backoff has not passed yet.
        assertFalse(StorageRules.mayRelease(refused, gb, 2 * gb, unlimited = false, nowMs = min))
        assertTrue(StorageRules.mayRelease(refused, gb, 2 * gb, unlimited = false, nowMs = 2 * min))
        // More storage, or Unlimited.
        assertTrue(StorageRules.mayRelease(refused, 2 * gb, 3 * gb, unlimited = false, nowMs = 2 * min))
        assertTrue(StorageRules.mayRelease(refused, 2 * gb, null, unlimited = true, nowMs = 2 * min))
        // Nothing refused yet: nothing to wait for.
        assertTrue(StorageRules.mayRelease(null, 2 * gb, 2 * gb, unlimited = false, nowMs = 0))
        // A refusal whose storage isn't known yet waits for the next read.
        val unknown = StorageRules.refused(null, usedBytes = null, totalBytes = null, nowMs = 0)
        assertFalse(StorageRules.mayRelease(unknown, gb, 2 * gb, unlimited = false, nowMs = 60 * min))
        assertEquals(gb, StorageRules.snapshot(unknown, gb, 2 * gb).usedBytes)
    }

    @Test
    fun `refused again without more room waits longer, and more room starts the wait over`() {
        val min = 60_000L
        val first = StorageRules.refused(null, 2 * gb, 2 * gb, nowMs = 0)
        val second = StorageRules.refused(first, 2 * gb, 2 * gb, nowMs = 3 * min)
        assertEquals(2, second.count)
        assertFalse(StorageRules.mayRelease(second, gb, 2 * gb, unlimited = false, nowMs = 6 * min))
        assertTrue(StorageRules.mayRelease(second, gb, 2 * gb, unlimited = false, nowMs = 7 * min))
        // Refused with more room than at the last refusal: the wait goes back to 2 minutes.
        val third = StorageRules.refused(second, gb, 2 * gb, nowMs = 10 * min)
        assertEquals(1, third.count)
    }

    @Test
    fun `the safety net reminds on the last three days, then once past them`() {
        val held = 0L
        assertEquals(listOf(5, 6, 7), StorageRules.reminderDays(7))
        assertEquals(listOf(1, 2), StorageRules.reminderDays(2))
        assertEquals(listOf(1), StorageRules.reminderDays(1))
        assertEquals(emptyList<Int>(), StorageRules.reminderDays(0))
        assertNull(StorageRules.reminderDue(held, 7, nowMs = 4 * day + 1, shown = emptySet()))
        assertEquals(StorageRules.Reminder.Day(5), StorageRules.reminderDue(held, 7, nowMs = 5 * day, shown = emptySet()))
        assertNull(StorageRules.reminderDue(held, 7, nowMs = 5 * day + 1, shown = setOf("5")))
        assertEquals(StorageRules.Reminder.Day(6), StorageRules.reminderDue(held, 7, nowMs = 6 * day, shown = setOf("5")))
        assertEquals(StorageRules.Reminder.Day(7), StorageRules.reminderDue(held, 7, nowMs = 7 * day, shown = setOf("5", "6")))
        assertEquals(StorageRules.Reminder.Over, StorageRules.reminderDue(held, 7, nowMs = 7 * day + 1, shown = setOf("5", "6", "7")))
        assertNull(StorageRules.reminderDue(held, 7, nowMs = 9 * day, shown = setOf("5", "6", "7", "over")))
        // Past the limit before any reminder (the phone was off): only the last one.
        assertEquals(StorageRules.Reminder.Over, StorageRules.reminderDue(held, 7, nowMs = 8 * day, shown = emptySet()))
        // A missed earlier day is not sent late once a later one is due.
        assertEquals(StorageRules.Reminder.Day(6), StorageRules.reminderDue(held, 7, nowMs = 6 * day, shown = emptySet()))
        // Safety net off: no reminders.
        assertNull(StorageRules.reminderDue(held, 0, nowMs = 30 * day, shown = emptySet()))
    }

    @Test
    fun `get more storage follows the website's page only on the signed-in server`() {
        val server = "https://echo.example/"
        val page = "https://echo.example/app/settings/storage/more"
        assertEquals(page, StorageRules.getMoreLink(page, server))
        assertEquals("the host in any case", page, StorageRules.getMoreLink(page, "https://ECHO.example"))
        assertEquals(
            "a server on plain http",
            "http://10.0.2.2:8000/app/x",
            StorageRules.getMoreLink("http://10.0.2.2:8000/app/x", "http://10.0.2.2:8000")
        )
        assertNull("another host", StorageRules.getMoreLink("https://elsewhere.example/app/settings/storage/more", server))
        assertNull("a look-alike host", StorageRules.getMoreLink("https://echo.example.evil.example/more", server))
        assertNull("another port", StorageRules.getMoreLink("https://echo.example:8443/more", server))
        assertNull("down to http from https", StorageRules.getMoreLink("http://echo.example/more", server))
        assertNull("not a web link", StorageRules.getMoreLink("intent://echo.example/more", server))
        assertNull("none given", StorageRules.getMoreLink(null, server))
        assertNull("not signed in", StorageRules.getMoreLink(page, null))
        assertNull("not a link", StorageRules.getMoreLink("not a url", server))
    }
}
