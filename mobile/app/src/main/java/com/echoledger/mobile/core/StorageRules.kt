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

    /** Old audio's choices in the free-up sheet, in days. */
    val OLD_AUDIO_DAYS = listOf(30, 60, 90, 180, 365)

    /** The free-up sheet's "large imported files": at least this many MB (the server's default). */
    const val LARGE_MIN_MB = 20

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

    /** "1.8 GB", "2 GB", "512 MB", "31.5 MB": GB from 1 GB (1024³ bytes), one decimal without a trailing .0. */
    fun size(bytes: Long): String {
        val b = bytes.coerceAtLeast(0)
        val mb = BigDecimal(b).divide(BigDecimal(MB), 1, RoundingMode.HALF_UP)
        if (b < GB && mb < BigDecimal(1024)) return plain(mb) + " MB"
        return plain(BigDecimal(b).divide(BigDecimal(GB), 1, RoundingMode.HALF_UP)) + " GB"
    }

    private fun plain(n: BigDecimal): String = n.stripTrailingZeros().let { if (it.scale() < 0) it.setScale(0) else it }.toPlainString()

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
}
