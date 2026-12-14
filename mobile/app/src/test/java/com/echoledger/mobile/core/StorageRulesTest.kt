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
}
