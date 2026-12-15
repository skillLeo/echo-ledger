package com.echoledger.mobile.calls

import android.Manifest
import android.content.ContentUris
import android.content.Context
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Build
import android.provider.MediaStore
import androidx.core.content.ContextCompat

/**
 * The phone's own screenshots (power + volume), read from the photo library with the person's photo access. The access
 * is asked for on the recording page of a call, the first time it matters, never at start (MOM-03).
 */
object SystemScreenshots {
    /** All photos; the ones the person picked for us (Android 14's "Allow limited access"); none. */
    enum class Access { FULL, PARTIAL, NONE }

    /** What to ask for: Android 13 and later the photos (14: the person may pick some), before that the storage. */
    fun permissions(sdk: Int = Build.VERSION.SDK_INT): Array<String> = when {
        sdk >= Build.VERSION_CODES.UPSIDE_DOWN_CAKE ->
            arrayOf(Manifest.permission.READ_MEDIA_IMAGES, Manifest.permission.READ_MEDIA_VISUAL_USER_SELECTED)

        sdk >= Build.VERSION_CODES.TIRAMISU -> arrayOf(Manifest.permission.READ_MEDIA_IMAGES)

        else -> arrayOf(Manifest.permission.READ_EXTERNAL_STORAGE)
    }

    /** Whether this build may ask for photo access at all (the Google Play build may not: the photo picker only). */
    fun canAsk(context: Context, sdk: Int = Build.VERSION.SDK_INT): Boolean = runCatching {
        val info = context.packageManager.getPackageInfo(context.packageName, PackageManager.GET_PERMISSIONS)
        val declared = info.requestedPermissions.orEmpty()
        permissions(sdk).first() in declared
    }.getOrDefault(false)

    fun access(context: Context, sdk: Int = Build.VERSION.SDK_INT): Access {
        fun has(permission: String) = ContextCompat.checkSelfPermission(context, permission) == PackageManager.PERMISSION_GRANTED
        return when {
            sdk >= Build.VERSION_CODES.TIRAMISU && has(Manifest.permission.READ_MEDIA_IMAGES) -> Access.FULL
            sdk >= Build.VERSION_CODES.UPSIDE_DOWN_CAKE && has(Manifest.permission.READ_MEDIA_VISUAL_USER_SELECTED) -> Access.PARTIAL
            sdk < Build.VERSION_CODES.TIRAMISU && has(Manifest.permission.READ_EXTERNAL_STORAGE) -> Access.FULL
            else -> Access.NONE
        }
    }

    /**
     * The screenshots taken within [window] (milliseconds of the wall clock), each with when it was taken: pictures in a
     * Screenshots folder (Pixel: Pictures/Screenshots, Samsung: DCIM/Screenshots). Empty without photo access.
     */
    fun taken(context: Context, window: LongRange): List<Pair<Uri, Long>> {
        val collection = MediaStore.Images.Media.EXTERNAL_CONTENT_URI
        val projection = arrayOf(MediaStore.Images.Media._ID, MediaStore.Images.Media.DATE_TAKEN, MediaStore.Images.Media.DATE_ADDED)
        // DATE_TAKEN is in milliseconds; a picture without it has DATE_ADDED, in seconds.
        val selection = "(${MediaStore.Images.Media.RELATIVE_PATH} LIKE ? OR ${MediaStore.Images.Media.BUCKET_DISPLAY_NAME} = ?) AND " +
            "((${MediaStore.Images.Media.DATE_TAKEN} BETWEEN ? AND ?) OR " +
            "(${MediaStore.Images.Media.DATE_TAKEN} IS NULL AND ${MediaStore.Images.Media.DATE_ADDED} BETWEEN ? AND ?))"
        val args = arrayOf(
            "%Screenshots%",
            "Screenshots",
            window.first.toString(),
            window.last.toString(),
            (window.first / 1000).toString(),
            (window.last / 1000).toString()
        )
        val found = mutableListOf<Pair<Uri, Long>>()
        runCatching {
            context.contentResolver.query(collection, projection, selection, args, "${MediaStore.Images.Media.DATE_TAKEN} ASC")?.use { c ->
                val id = c.getColumnIndexOrThrow(MediaStore.Images.Media._ID)
                val takenAt = c.getColumnIndexOrThrow(MediaStore.Images.Media.DATE_TAKEN)
                val addedAt = c.getColumnIndexOrThrow(MediaStore.Images.Media.DATE_ADDED)
                while (c.moveToNext()) {
                    val at = if (c.isNull(takenAt)) c.getLong(addedAt) * 1000 else c.getLong(takenAt)
                    found += ContentUris.withAppendedId(collection, c.getLong(id)) to at
                }
            }
        }
        return found
    }

    /**
     * When a picture picked by hand was taken (milliseconds), from the photo library or else the picture's own record of
     * it (EXIF); null when neither says.
     */
    fun takenAt(context: Context, uri: Uri): Long? {
        val listed = runCatching {
            context.contentResolver.query(uri, arrayOf(MediaStore.Images.Media.DATE_TAKEN), null, null, null)?.use { c ->
                if (c.moveToFirst() && !c.isNull(0)) c.getLong(0).takeIf { it > 0 } else null
            }
        }.getOrNull()
        if (listed != null) return listed
        return runCatching {
            context.contentResolver.openInputStream(uri)?.use { input ->
                val exif = android.media.ExifInterface(input)
                exifTime(
                    exif.getAttribute(android.media.ExifInterface.TAG_DATETIME_ORIGINAL)
                        ?: exif.getAttribute(android.media.ExifInterface.TAG_DATETIME),
                    exif.getAttribute(android.media.ExifInterface.TAG_OFFSET_TIME_ORIGINAL)
                        ?: exif.getAttribute(android.media.ExifInterface.TAG_OFFSET_TIME)
                )
            }
        }.getOrNull()
    }

    /** EXIF's "2026:12:11 14:32:05" (with its "+05:00" when it has one, else the phone's time zone) in milliseconds. */
    internal fun exifTime(time: String?, offset: String?, zone: java.time.ZoneId = java.time.ZoneId.systemDefault()): Long? {
        val local = runCatching {
            java.time.LocalDateTime.parse(time?.trim().orEmpty(), java.time.format.DateTimeFormatter.ofPattern("yyyy:MM:dd HH:mm:ss"))
        }.getOrNull() ?: return null
        val at = offset?.let { runCatching { java.time.ZoneOffset.of(it.trim()) }.getOrNull() }
        return (if (at != null) local.atOffset(at).toInstant() else local.atZone(zone).toInstant()).toEpochMilli()
    }
}
