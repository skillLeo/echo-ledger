package com.echoledger.mobile.calls

import android.content.Context
import android.graphics.Bitmap
import android.graphics.BitmapFactory
import com.echoledger.mobile.data.ScreenDto
import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.net.ApiException
import java.io.ByteArrayOutputStream
import java.security.MessageDigest

/**
 * A call's pictures sent to its recording as screen moments (MOM-03, `POST /api/sessions/{id}/screens`), so they show in
 * Moments at their times. A PNG, JPEG or WebP within the server's limits goes as it is; a bigger one goes as a JPEG
 * small enough. The same picture sent twice is the same screen (the server knows it by its SHA-256).
 */
object ScreenUpload {
    /** The server's limits: 3 MB a picture, 16 384 pixels a side, 25 million pixels. */
    const val MAX_BYTES = 3 * 1024 * 1024
    const val MAX_SIDE = 16_384
    const val MAX_PIXELS = 25_000_000L

    /** A re-encoded picture is at most this many pixels a side: a phone screenshot's text stays sharp. */
    private const val SHRUNK_SIDE = 4_096

    class Ready(val bytes: ByteArray, val mime: String, val name: String, val width: Int, val height: Int) {
        val sha256: String get() = MessageDigest.getInstance("SHA-256").digest(bytes).joinToString("") { "%02x".format(it) }
    }

    /** The picture's type from its first bytes: PNG, JPEG or WebP; null for anything else. */
    internal fun typeOf(bytes: ByteArray): String? = when {
        bytes.size >= 8 && bytes[0] == 0x89.toByte() && bytes[1] == 'P'.code.toByte() && bytes[2] == 'N'.code.toByte() &&
            bytes[3] == 'G'.code.toByte() -> "image/png"

        bytes.size >= 3 && bytes[0] == 0xFF.toByte() && bytes[1] == 0xD8.toByte() && bytes[2] == 0xFF.toByte() -> "image/jpeg"

        bytes.size >= 12 && String(bytes, 0, 4, Charsets.US_ASCII) == "RIFF" && String(bytes, 8, 4, Charsets.US_ASCII) == "WEBP" ->
            "image/webp"

        else -> null
    }

    /**
     * How much smaller a picture [w] × [h] is read before it is made small enough: halved until no side is over
     * [SHRUNK_SIDE], so a 50 or 200 megapixel photo never sits in memory at full or half size.
     */
    fun sampleFor(w: Int, h: Int): Int {
        var sample = 1
        while (maxOf(w, h) / sample > SHRUNK_SIDE) sample *= 2
        return sample
    }

    /** Reads [bytes] at 1/[sample] of its size (tests put a fake here). */
    @Volatile
    internal var decode: (ByteArray, Int) -> Bitmap? = { bytes, sample ->
        BitmapFactory.decodeByteArray(bytes, 0, bytes.size, BitmapFactory.Options().apply { inSampleSize = sample })
    }

    /**
     * [bytes] ready to send, re-encoded only when it must be; null for something that is not a picture, or one the
     * phone has no memory to make smaller (that picture fails on its own, never the app).
     */
    fun prepare(bytes: ByteArray): Ready? {
        val bounds = BitmapFactory.Options().apply { inJustDecodeBounds = true }
        BitmapFactory.decodeByteArray(bytes, 0, bytes.size, bounds)
        val (w, h) = bounds.outWidth to bounds.outHeight
        if (w <= 0 || h <= 0) return null
        val type = typeOf(bytes)
        if (type != null && bytes.size <= MAX_BYTES && maxOf(w, h) <= MAX_SIDE && w.toLong() * h <= MAX_PIXELS) {
            return Ready(bytes, type, "screenshot.${type.substringAfter('/').replace("jpeg", "jpg")}", w, h)
        }
        return try {
            shrunk(bytes, w, h)
        } catch (e: OutOfMemoryError) {
            null
        }
    }

    private fun shrunk(bytes: ByteArray, w: Int, h: Int): Ready? {
        var picture = decode(bytes, sampleFor(w, h)) ?: return null
        val longest = maxOf(picture.width, picture.height)
        if (longest > SHRUNK_SIDE) picture = scaled(picture, SHRUNK_SIDE.toFloat() / longest)
        var quality = 90
        while (true) {
            val out = ByteArrayOutputStream()
            picture.compress(Bitmap.CompressFormat.JPEG, quality, out)
            val jpeg = out.toByteArray()
            if (jpeg.size <= MAX_BYTES) return Ready(jpeg, "image/jpeg", "screenshot.jpg", picture.width, picture.height)
            if (quality > 60) {
                quality -= 10
            } else {
                picture = scaled(picture, SMALLER)
            }
        }
    }

    /** [picture] at [k] of its size; the bigger one is let go at once, so two big ones are never held together long. */
    private fun scaled(picture: Bitmap, k: Float): Bitmap {
        val smaller = Bitmap.createScaledBitmap(
            picture,
            (picture.width * k).toInt().coerceAtLeast(1),
            (picture.height * k).toInt().coerceAtLeast(1),
            true
        )
        if (smaller !== picture) picture.recycle()
        return smaller
    }

    /** Each further try at a JPEG small enough: three quarters the size. */
    private const val SMALLER = 0.75f

    /**
     * How adding went: the screens the server now has, the pictures that could not go this time, those no longer on the
     * phone ([gone]: deleted since, never tried again), and whether the plan has no screen moments.
     */
    data class Result(val added: List<ScreenDto>, val failed: Int, val notInPlan: Boolean = false, val gone: Int = 0)

    /**
     * Sends [shots] to the recording [sessionId] at their places in it, as pictures added by hand; each one sent is
     * remembered so it is not offered again ([onSent]). A plan without screen moments stops at the first.
     */
    suspend fun add(context: Context, api: ApiClient, sessionId: String, shots: List<CallShot>, onSent: (CallShot) -> Unit = {}): Result {
        val added = mutableListOf<ScreenDto>()
        var failed = 0
        var gone = 0
        for (shot in shots) {
            val bytes = try {
                context.contentResolver.openInputStream(shot.uri)?.use { it.readBytes() }
            } catch (e: java.io.FileNotFoundException) {
                null
            } catch (e: SecurityException) {
                null
            } catch (e: java.io.IOException) {
                failed++
                continue
            } catch (e: OutOfMemoryError) {
                failed++
                continue
            }
            if (bytes == null) {
                gone++
                continue
            }
            val ready = prepare(bytes)
            if (ready == null) {
                failed++
                continue
            }
            try {
                val at = shot.offsetMs.coerceAtLeast(0)
                added += api.uploadScreen(sessionId, ready.name, ready.mime, ready.bytes, at, ready.width, ready.height, ready.sha256)
                CallShotsStore.markAdded(context, sessionId, listOf(shot.uri.toString()))
                onSent(shot)
            } catch (e: ApiException) {
                if (e.status == 403) return Result(added, failed + 1, notInPlan = true, gone = gone)
                failed++
            } catch (e: java.io.IOException) {
                failed++
            }
        }
        return Result(added, failed, gone = gone)
    }
}
