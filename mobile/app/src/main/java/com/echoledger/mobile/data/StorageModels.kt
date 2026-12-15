package com.echoledger.mobile.data

import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable

/**
 * `GET /api/v1/storage` (contract 2.0.0-al): the person's storage. [totalBytes], [freeBytes], [percent] and [hoursLeft]
 * are null when it is Unlimited. Every size, level and day comes from here; the app hard-codes none of them.
 */
@Serializable
data class StorageInfoDto(
    @SerialName("used_bytes") val usedBytes: Long = 0,
    @SerialName("total_bytes") val totalBytes: Long? = null,
    @SerialName("free_bytes") val freeBytes: Long? = null,
    val percent: Double? = null,
    val level: String = "ok",
    @SerialName("hours_left") val hoursLeft: Double? = null,
    @SerialName("bytes_per_hour") val bytesPerHour: Long = 0,
    val breakdown: StorageBreakdownDto = StorageBreakdownDto(),
    val plan: StoragePlanDto? = null,
    @SerialName("bonus_bytes") val bonusBytes: Long = 0,
    @SerialName("addon_bytes") val addonBytes: Long = 0,
    @SerialName("addons_allowed") val addonsAllowed: Boolean = false,
    @SerialName("full_device_days") val fullDeviceDays: Int = 0,
    val levels: StorageLevelsDto? = null,
    val text: String? = null,
    /** Since 2.0.0-an: the storage add-ons counting now. */
    val addons: List<StorageAddonDto> = emptyList(),
    /** Since 2.0.0-an: where Get more storage opens on the website (kept only on the signed-in server). */
    @SerialName("get_more_url") val getMoreUrl: String? = null,
    /**
     * Since 2.0.0-ao: how long this person's recordings are kept, their effective Keep recordings for: days, or null when
     * nothing is deleted; absent from an older server. Read it as [retentionDays].
     */
    @SerialName("retention_days") val retentionDaysSaid: kotlinx.serialization.json.JsonElement =
        kotlinx.serialization.json.JsonPrimitive(RETENTION_UNSAID)
) {
    val unlimited: Boolean get() = totalBytes == null

    /**
     * [retentionDaysSaid] read: the days, null when nothing is deleted (`null`, or 0 as an older server says it), or
     * [RETENTION_UNSAID]. Kept as the JSON it came as: the app's JSON reads an explicit null as "not said".
     */
    val retentionDays: Int?
        get() = when (val said = retentionDaysSaid) {
            is kotlinx.serialization.json.JsonNull -> null
            is kotlinx.serialization.json.JsonPrimitive -> said.content.toIntOrNull()?.let { if (it == 0) null else it } ?: RETENTION_UNSAID
            else -> RETENTION_UNSAID
        }

    companion object {
        /** `retention_days` absent: an older server, which says it in `GET /api/storage` instead. */
        const val RETENTION_UNSAID = -1
    }
}

/** A running storage add-on (2.0.0-an): its name ("+5 GB"), size, period and when it ends. */
@Serializable
data class StorageAddonDto(
    val id: Long? = null,
    val name: String? = null,
    val bytes: Long = 0,
    val period: String? = null,
    @SerialName("starts_at") val startsAt: String? = null,
    @SerialName("ends_at") val endsAt: String? = null
)

/**
 * `GET /api/v1/storage/addons` (2.0.0-an): whether the plan takes add-ons, the ones counting now ([active]) and the
 * renewals that start when those end ([upcoming]). The packs and the request are the website's Get more storage's.
 */
@Serializable
data class StorageAddonsDto(
    val allowed: Boolean = false,
    val active: List<StorageAddonDto> = emptyList(),
    val upcoming: List<StorageAddonDto> = emptyList()
)

@Serializable
data class StorageAddonsAnswer(val data: StorageAddonsDto)

@Serializable
data class StorageBreakdownDto(val audio: Long = 0, val screens: Long = 0, val files: Long = 0, val trash: Long = 0)

@Serializable
data class StoragePlanDto(val key: String? = null, val name: String? = null, @SerialName("storage_bytes") val storageBytes: Long? = null)

@Serializable
data class StorageLevelsDto(val notice: Int? = null, val warning: Int? = null, val urgent: Int? = null, val full: Int? = null)

@Serializable
data class StorageAnswer(val data: StorageInfoDto)

/** One choice of `POST /api/v1/storage/free-up`: how many, how big, whether it frees at once and whether it can be undone. */
@Serializable
data class FreeUpItemDto(
    val count: Int = 0,
    val bytes: Long = 0,
    @SerialName("frees_now") val freesNow: Boolean = true,
    val permanent: Boolean = false
)

@Serializable
data class FreeUpItemsDto(
    @SerialName("old_audio") val oldAudio: FreeUpItemDto = FreeUpItemDto(),
    @SerialName("large_imports") val largeImports: FreeUpItemDto = FreeUpItemDto(),
    @SerialName("empty_trash") val emptyTrash: FreeUpItemDto = FreeUpItemDto()
)

@Serializable
data class FreeUpTotalDto(val count: Int = 0, val bytes: Long = 0)

/** The preview, or what was done (with the new [storage]). */
@Serializable
data class FreeUpDto(
    val preview: Boolean = true,
    val items: FreeUpItemsDto = FreeUpItemsDto(),
    val total: FreeUpTotalDto = FreeUpTotalDto(),
    val storage: StorageInfoDto? = null
)

@Serializable
data class FreeUpAnswer(val data: FreeUpDto)

/** `POST /api/sessions/{id}/audio/restore`: the recording as the library has it, and the new storage. */
@Serializable
data class AudioRestoreAnswer(val data: LibraryItem, val storage: StorageInfoDto? = null)
