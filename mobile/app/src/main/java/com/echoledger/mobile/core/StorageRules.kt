package com.echoledger.mobile.core

import java.math.BigDecimal
import java.math.RoundingMode

/**
 * The person's storage on the phone (contract 2.0.0-al, "Storage"): which banner a level gets, sizes in words, the 24-hour
 * close of the warning, the full sheet once a day, and the safety net that keeps a recording on the phone while the
 * storage is full. Plain rules: the server's answer decides the level, the sizes and the days; nothing here knows a
 * plan's size or a level's percent.
 */
object StorageRules {
    const val MB = 1024L * 1024L
    const val GB = 1024L * MB
    const val DAY_MS = 24L * 60 * 60 * 1000

    /** The state of a recording kept on this phone because the account's storage is full (never sent in a loop). */
    const val HELD = "storage_full"

    /** Old audio's choices in the free-up sheet, in days, and the one chosen first. */
    val OLD_AUDIO_DAYS = listOf(30, 60, 90, 180, 365)
    const val OLD_AUDIO_DEFAULT = 30

    /** The server's levels, lowest first. */
    enum class Level(val wire: String) {
        OK("ok"),
        NOTICE("notice"),
        WARNING("warning"),
        URGENT("urgent"),
        FULL("full");

        companion object {
            /** A level the app doesn't know ("refused" is an Activity item's, not the storage's) reads as ok. */
            fun of(wire: String?): Level = entries.firstOrNull { it.wire == wire } ?: OK
        }
    }

    /** The banner under the header of every main screen. */
    enum class Banner { NONE, WARNING, URGENT, FULL }

    /** What Get more storage says: add storage to the plan, or move to another plan. */
    enum class GetMore { ADD_STORAGE, UPGRADE }

    /** The warning the person closed: at which level, and when. */
    data class Closed(val level: Level, val atMs: Long)

    /** A recording held on the phone: its id and its size. */
    data class Held(val id: String, val bytes: Long)

    /** What each free-up choice would free. */
    data class FreeUpSizes(val oldAudio: Long, val largeImports: Long, val emptyTrash: Long)

    /**
     * The banner for [level]: none below warning or with unlimited storage; warning (closable, gone for 24 hours once
     * closed, back at once when the level rises above the one closed); urgent and full can't be closed. A clock set back
     * shows it again.
     */
    fun banner(level: Level, unlimited: Boolean, closed: Closed?, nowMs: Long): Banner = when {
        unlimited -> Banner.NONE

        level == Level.FULL -> Banner.FULL

        level == Level.URGENT -> Banner.URGENT

        level == Level.WARNING -> if (closed != null && closed.level >= level && nowMs - closed.atMs in 0 until DAY_MS) {
            Banner.NONE
        } else {
            Banner.WARNING
        }

        else -> Banner.NONE
    }

    fun closable(banner: Banner): Boolean = banner == Banner.WARNING

    /** The "Storage full" sheet: at full, once a day (or again when the clock went back). */
    fun fullSheetDue(level: Level, unlimited: Boolean, lastShownMs: Long?, nowMs: Long): Boolean =
        !unlimited && level == Level.FULL && (lastShownMs == null || nowMs - lastShownMs !in 0 until DAY_MS)

    /**
     * Every size the phone shows, as the desktop, the console and the server write it (web/tests/Fixtures/sizes.json):
     * "0.6 MB", "31.5 MB", "1.8 GB", "2 GB". GB from 1 GB (1024³ bytes), else MB, one decimal without a trailing .0;
     * anything above 0 bytes is at least 0.1 MB.
     */
    fun size(bytes: Long): String {
        val b = bytes.coerceAtLeast(0)
        val mb = BigDecimal(b).divide(BigDecimal(MB), 1, RoundingMode.HALF_UP)
        if (b > 0 && mb.signum() == 0) return "0.1 MB"
        if (b < GB && mb < BigDecimal(1024)) return plain(mb) + " MB"
        return plain(BigDecimal(b).divide(BigDecimal(GB), 1, RoundingMode.HALF_UP)) + " GB"
    }

    /** [size] for a line on screen: the number and its unit stay together when the line wraps ("1.4 GB", never "1.4" then "GB"). */
    fun sizeOnScreen(bytes: Long): String = size(bytes).replace(' ', '\u00A0')

    private fun plain(n: BigDecimal): String = n.stripTrailingZeros().let { if (it.scale() < 0) it.setScale(0) else it }.toPlainString()

    /**
     * Where Get more storage opens in the browser (STO-D): the storage answer's [url] only on the signed-in [server]'s
     * own host and port, as a web link no weaker than the server's (https stays https). Else null: the app's own upgrade.
     */
    fun getMoreLink(url: String?, server: String?): String? {
        if (url == null || server == null) return null
        val page = runCatching { java.net.URI(url) }.getOrNull() ?: return null
        val home = runCatching { java.net.URI(server) }.getOrNull() ?: return null
        val scheme = page.scheme?.lowercase() ?: return null
        val homeScheme = home.scheme?.lowercase() ?: return null
        if (scheme != "https" && scheme != homeScheme) return null
        if (scheme != "https" && scheme != "http") return null
        val host = page.host ?: return null
        if (!host.equals(home.host ?: return null, ignoreCase = true)) return null
        fun port(u: java.net.URI, s: String) = if (u.port != -1) {
            u.port
        } else if (s == "https") {
            443
        } else {
            80
        }
        return url.takeIf { port(page, scheme) == port(home, homeScheme) }
    }

    fun getMore(addonsAllowed: Boolean): GetMore = if (addonsAllowed) GetMore.ADD_STORAGE else GetMore.UPGRADE

    /** About how many whole hours of calls are left (null when the server can't say). */
    fun hoursLeft(hours: Double?): Int? = hours?.let { kotlin.math.floor(it).toInt().coerceAtLeast(0) }

    /** Whole days a recording has waited on the phone. */
    fun daysHeld(heldAtMs: Long, nowMs: Long): Int = ((nowMs - heldAtMs).coerceAtLeast(0) / DAY_MS).toInt()

    /**
     * Held longer than the plan's [fullDeviceDays]: the row asks the person to free up space (it is never deleted by
     * itself). 0 days: it waits until there's space and is never asked about.
     */
    fun heldTooLong(heldAtMs: Long, fullDeviceDays: Int, nowMs: Long): Boolean =
        fullDeviceDays > 0 && nowMs - heldAtMs > fullDeviceDays * DAY_MS

    /**
     * Whether an upload's refusal means "storage full": `507` (from apps 2.2.0), or what older apps get for it,
     * `403 storage_limit_reached` and `403 limit_reached` with `limit: storage_bytes`.
     */
    fun isStorageFull(status: Int, code: String?, limit: String?): Boolean = status == 507 ||
        (status == 403 && code == "storage_limit_reached") ||
        (status == 403 && code == "limit_reached" && limit == "storage_bytes")

    /**
     * The held recordings that may be sent again: all with unlimited storage; none while full; otherwise, in the order
     * given (oldest first), each that fits in the free space still left.
     */
    fun toResume(held: List<Held>, totalBytes: Long?, level: Level, freeBytes: Long?): List<String> {
        if (totalBytes == null) return held.map { it.id }
        if (level == Level.FULL) return emptyList()
        var room = freeBytes ?: return emptyList()
        val out = mutableListOf<String>()
        for (h in held) {
            if (h.bytes <= room) {
                out += h.id
                room -= h.bytes
            }
        }
        return out
    }

    /** "Free 1.4 GB": the sum of the chosen items. */
    fun chosenBytes(items: FreeUpSizes, oldAudio: Boolean, largeImports: Boolean, emptyTrash: Boolean): Long =
        (if (oldAudio) items.oldAudio else 0) + (if (largeImports) items.largeImports else 0) + (if (emptyTrash) items.emptyTrash else 0)

    /** "You've used 80% of your storage": the server's percent to a tenth, then down to a whole one, 0 to 100. */
    fun percentShown(percent: Double): Int {
        val tenths = kotlin.math.round(percent * 10) / 10
        return kotlin.math.floor(tenths).toInt().coerceIn(0, 100)
    }

    /** The hours left as shown: none at full (there are none), else [hoursLeft]. */
    fun hoursShown(level: Level, hours: Double?): Int? = if (level == Level.FULL) null else hoursLeft(hours)

    /**
     * Whether a call is recorded by itself: not while the storage is known to be full and the plan keeps nothing on the
     * phone (`full_device_days` 0, the safety net off). Unknown storage or Unlimited records as always.
     */
    fun recordsCalls(known: Boolean, unlimited: Boolean, level: Level, fullDeviceDays: Int): Boolean =
        !(known && !unlimited && level == Level.FULL && fullDeviceDays <= 0)

    /** What Record and the recording pill say about the storage. */
    enum class RecordNote { NONE, ALMOST_FULL, FULL }

    fun recordNote(level: Level, unlimited: Boolean): RecordNote = when {
        unlimited -> RecordNote.NONE
        level == Level.FULL -> RecordNote.FULL
        level == Level.URGENT -> RecordNote.ALMOST_FULL
        else -> RecordNote.NONE
    }

    // ---- sending held recordings again ---------------------------------------------------------------------------

    private const val BACKOFF_FIRST_MS = 2 * 60_000L
    private const val BACKOFF_CAP_MS = 6 * 60 * 60_000L

    /**
     * The last refusal for storage: the storage then ([usedBytes] and [totalBytes], null while not read yet; a null
     * total with a known used is Unlimited), when, and how many refusals in a row came without more room.
     */
    data class Refusal(val usedBytes: Long?, val totalBytes: Long?, val atMs: Long, val count: Int)

    /** How long held recordings wait after the [count]th refusal in a row: 2 minutes, doubling, at most 6 hours. */
    fun backoffMs(count: Int): Long {
        val doublings = (count - 1).coerceIn(0, 20)
        return (BACKOFF_FIRST_MS shl doublings).coerceAtMost(BACKOFF_CAP_MS)
    }

    private fun moreRoom(beforeUsed: Long, beforeTotal: Long?, used: Long, total: Long?, unlimited: Boolean): Boolean =
        unlimited || used < beforeUsed || (total != null && beforeTotal != null && total > beforeTotal)

    /**
     * An upload refused for storage. The storage then comes from the refusal ([usedBytes], [totalBytes]) or, when it
     * didn't say, from the next read ([snapshot]). Refused again with more room than at the last refusal, the wait starts
     * over; else it doubles.
     */
    fun refused(previous: Refusal?, usedBytes: Long?, totalBytes: Long?, nowMs: Long): Refusal {
        val prevUsed = previous?.usedBytes
        val grew = previous != null && prevUsed != null && usedBytes != null &&
            moreRoom(prevUsed, previous.totalBytes, usedBytes, totalBytes, unlimited = false)
        val count = if (previous == null || grew) 1 else previous.count + 1
        return Refusal(usedBytes, totalBytes, nowMs, count)
    }

    /** A refusal that didn't say the storage takes the first read after it. */
    fun snapshot(refusal: Refusal, usedBytes: Long, totalBytes: Long?): Refusal =
        if (refusal.usedBytes != null) refusal else refusal.copy(usedBytes = usedBytes, totalBytes = totalBytes)

    /**
     * Whether held recordings may go again after [refusal] (none: always): only when the storage now has more room than
     * at the refusal (less used, a larger total, or Unlimited) and the wait has passed. The server's free bytes leave
     * out uploads still under way, so "there's room" alone would send them again and again.
     */
    fun mayRelease(refusal: Refusal?, usedBytes: Long, totalBytes: Long?, unlimited: Boolean, nowMs: Long): Boolean {
        if (refusal == null) return true
        val before = refusal.usedBytes ?: return false
        if (!moreRoom(before, refusal.totalBytes, usedBytes, totalBytes, unlimited)) return false
        val waited = nowMs - refusal.atMs
        return waited < 0 || waited >= backoffMs(refusal.count)
    }

    // ---- the safety net's reminders ----------------------------------------------------------------------------

    /** The days a held recording is reminded about: the plan's last three days (each at least 1), none with 0. */
    fun reminderDays(fullDeviceDays: Int): List<Int> = if (fullDeviceDays <=
        0
    ) {
        emptyList()
    } else {
        listOf(fullDeviceDays - 2, fullDeviceDays - 1, fullDeviceDays).map { it.coerceAtLeast(1) }.distinct()
    }

    /** A reminder: the recording has waited [days] days, or longer than the plan keeps it. */
    sealed interface Reminder {
        val key: String

        data class Day(val days: Int) : Reminder {
            override val key: String get() = days.toString()
        }

        data object Over : Reminder {
            override val key: String get() = "over"
        }
    }

    /**
     * The reminder due now for the oldest recording held since [heldAtMs], or null: the latest stage reached that was not
     * [shown] yet (an earlier one missed is not sent late); past the plan's days, the last one, once.
     */
    fun reminderDue(heldAtMs: Long, fullDeviceDays: Int, nowMs: Long, shown: Set<String>): Reminder? {
        if (fullDeviceDays <= 0) return null
        if (heldTooLong(heldAtMs, fullDeviceDays, nowMs)) return Reminder.Over.takeIf { it.key !in shown }
        val waited = daysHeld(heldAtMs, nowMs)
        val stage = reminderDays(fullDeviceDays).lastOrNull { waited >= it } ?: return null
        return Reminder.Day(stage).takeIf { it.key !in shown }
    }
}
