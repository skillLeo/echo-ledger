package com.echoledger.mobile.screenshot

import android.content.ContentValues
import android.content.Context
import android.content.Intent
import android.graphics.Bitmap
import android.net.Uri
import android.os.Environment
import android.provider.MediaStore
import com.echoledger.mobile.recording.RecordingService
import com.echoledger.mobile.recording.RecordingShots
import java.nio.ByteBuffer
import java.time.Instant
import java.time.ZoneId
import java.time.format.DateTimeFormatter

/**
 * Take a screenshot on the pill during a call (PILL-08): Android asks each time with its own screen-capture dialog
 * ([ScreenshotActivity]), one picture is taken without EchoLedger's floating windows ([ScreenshotService]) and saved in
 * Pictures/Screenshots like the phone's own screenshots. The recording service hides the windows before and brings them
 * back after, whatever happens; a failure here never touches the recording.
 */
object Screenshots {
    /** What came of one Take a screenshot, as told to the recording service. */
    enum class Outcome(val wire: String) {
        SAVED("saved"),

        /** Something went wrong (the pill says the screenshot was not taken). */
        FAILED("failed"),

        /** Cancel in Android's dialog: nothing is said, the windows just come back. */
        CANCELLED("cancelled"),

        /** Screen help's look (V23-28): the picture went to the card's screen help, never to the gallery. */
        LOOKED("looked");

        companion object {
            fun of(wire: String?): Outcome? = entries.firstOrNull { it.wire == wire }
        }
    }

    private val stamp = DateTimeFormatter.ofPattern("yyyyMMdd-HHmmss")

    /** "Screenshot_20261211-143005_EchoLedger.png" for a picture taken at [takenAtMs] in [zone]. */
    fun fileName(takenAtMs: Long, zone: ZoneId = ZoneId.systemDefault()): String =
        "Screenshot_${stamp.format(Instant.ofEpochMilli(takenAtMs).atZone(zone))}_EchoLedger.png"

    /**
     * The pixels of one RGBA row-padded image plane without the padding: [width] × [height] pixels of [pixelStride]
     * bytes, each row starting [rowStride] bytes after the last (Android pads rows to its own alignment, so a plain copy
     * draws a slanted picture). The last row may stop at its last pixel. Null for a plane that is not 4 bytes a pixel or is
     * shorter than it says.
     */
    fun packRows(plane: ByteBuffer, width: Int, height: Int, pixelStride: Int, rowStride: Int): ByteArray? {
        if (width <= 0 || height <= 0 || pixelStride != 4 || rowStride < width * pixelStride) return null
        val rowBytes = width * pixelStride
        val src = plane.duplicate()
        val start = src.position()
        if (src.limit() - start < rowStride.toLong() * (height - 1) + rowBytes) return null
        val out = ByteArray(rowBytes * height)
        for (y in 0 until height) {
            src.position(start + y * rowStride)
            src.get(out, y * rowBytes, rowBytes)
        }
        return out
    }

    /**
     * Saves [bitmap] as a PNG in Pictures/Screenshots through MediaStore (no storage permission on Android 10+), hidden
     * from the gallery until it is whole; its content URI, or null (nothing is left behind).
     */
    fun save(context: Context, bitmap: Bitmap, takenAtMs: Long): Uri? {
        val resolver = context.contentResolver
        val values = ContentValues().apply {
            put(MediaStore.Images.Media.DISPLAY_NAME, fileName(takenAtMs))
            put(MediaStore.Images.Media.MIME_TYPE, "image/png")
            // Where the phone's own screenshots go.
            put(MediaStore.Images.Media.RELATIVE_PATH, Environment.DIRECTORY_PICTURES + "/Screenshots")
            put(MediaStore.Images.Media.DATE_TAKEN, takenAtMs)
            put(MediaStore.Images.Media.IS_PENDING, 1)
        }
        val uri = runCatching {
            resolver.insert(MediaStore.Images.Media.getContentUri(MediaStore.VOLUME_EXTERNAL_PRIMARY), values)
        }.getOrNull() ?: return null
        val written = runCatching {
            resolver.openOutputStream(uri)?.use { out -> bitmap.compress(Bitmap.CompressFormat.PNG, 100, out) } == true
        }.getOrDefault(false)
        if (!written) {
            runCatching { resolver.delete(uri, null, null) }
            return null
        }
        runCatching { resolver.update(uri, ContentValues().apply { put(MediaStore.Images.Media.IS_PENDING, 0) }, null, null) }
        return uri
    }

    /**
     * Keep on screen help's last look (V23-28): its JPEG saved in Pictures/Screenshots as the phone's screenshots are and
     * noted with [recordingId] at its place, unless that recording is being deleted (or went meanwhile: the picture goes
     * too). False when it couldn't be.
     */
    fun keepLook(context: Context, look: com.echoledger.mobile.assist.ScreenLooks.Kept, recordingId: String): Boolean {
        if (beingDeleted(context, recordingId)) return false
        val uri = saveJpeg(context, look.jpeg, look.takenAtMs) ?: return false
        if (RecordingShots.add(context, recordingId, com.echoledger.mobile.recording.Shot(uri, look.takenAtMs, look.offsetMs))) return true
        // The recording was deleted for good meanwhile: nothing of the look stays in the gallery either.
        runCatching { context.contentResolver.delete(uri, null, null) }
        return false
    }

    /** [jpeg] in Pictures/Screenshots through MediaStore, as [save] does a PNG; its URI, or null (nothing left behind). */
    private fun saveJpeg(context: Context, jpeg: ByteArray, takenAtMs: Long): Uri? {
        val resolver = context.contentResolver
        val values = ContentValues().apply {
            put(MediaStore.Images.Media.DISPLAY_NAME, fileName(takenAtMs).removeSuffix(".png") + ".jpg")
            put(MediaStore.Images.Media.MIME_TYPE, "image/jpeg")
            put(MediaStore.Images.Media.RELATIVE_PATH, Environment.DIRECTORY_PICTURES + "/Screenshots")
            put(MediaStore.Images.Media.DATE_TAKEN, takenAtMs)
            put(MediaStore.Images.Media.IS_PENDING, 1)
        }
        val uri = runCatching {
            resolver.insert(MediaStore.Images.Media.getContentUri(MediaStore.VOLUME_EXTERNAL_PRIMARY), values)
        }.getOrNull() ?: return null
        val written = runCatching { resolver.openOutputStream(uri)?.use { it.write(jpeg) } != null }.getOrDefault(false)
        if (!written) {
            runCatching { resolver.delete(uri, null, null) }
            return null
        }
        runCatching { resolver.update(uri, ContentValues().apply { put(MediaStore.Images.Media.IS_PENDING, 0) }, null, null) }
        return uri
    }

    /**
     * [recordingId] is being deleted, as the phone has it now: the recording under way with its Stop and delete counting
     * down, or a stored one waiting out its Undo to be deleted. A picture taken meanwhile is not kept with it.
     */
    fun beingDeleted(context: Context, recordingId: String): Boolean {
        if (RecordingService.liveId == recordingId && RecordingService.pillState.value.discarding) return true
        val graph = (context.applicationContext as? com.echoledger.mobile.EchoLedgerApp)?.graph ?: return false
        return graph.recordings.get(recordingId)?.state == com.echoledger.mobile.calls.Decisions.DISCARDING
    }

    /**
     * The recording service hears what came of [request] (only while it runs: otherwise nothing waits for it); screen
     * help's look hears it first ([Request.look]: its press waits for the picture).
     */
    fun tell(context: Context, request: Request?, outcome: Outcome) {
        if (request?.look == true) {
            com.echoledger.mobile.assist.ScreenLooks.current()
                ?.shotEnded(
                    taken = outcome == Outcome.LOOKED || outcome == Outcome.SAVED,
                    cancelled = outcome == Outcome.CANCELLED,
                    press = request.pressNumber
                )
        }
        if (!RecordingService.running) return
        runCatching {
            context.startService(
                RecordingService.intent(context, RecordingService.ACTION_SCREENSHOT)
                    .putExtra(RecordingService.EXTRA_SHOT_OUTCOME, outcome.wire)
                    .putExtra(RecordingService.EXTRA_SHOT_LOOK, request?.look == true)
                    .putExtra(RecordingService.EXTRA_SHOT_PRESS, request?.press ?: 0)
                    .apply { request?.let { putExtra(RecordingService.EXTRA_SHOT_RECORDING, it.recordingId) } }
            )
        }
    }

    /**
     * One Take a screenshot, from the pill to the saved picture: the recording [recordingId], how far into its audio it
     * was asked ([offsetMs], recorded time) and when ([askedAtMs]). [look]: screen help's Look at screen (V23-28), whose
     * picture goes to the card's screen help in memory, never to the gallery, for its press number [press] alone (0: none).
     */
    data class Request(val recordingId: String, val offsetMs: Long, val askedAtMs: Long, val look: Boolean = false, val press: Int = 0) {
        /** Where a picture taken at [takenAtMs] sits in the recording's audio. */
        fun offsetAt(takenAtMs: Long): Long = offsetMs + (takenAtMs - askedAtMs).coerceAtLeast(0)

        fun into(intent: Intent): Intent = intent
            .putExtra(EXTRA_RECORDING, recordingId)
            .putExtra(EXTRA_OFFSET, offsetMs)
            .putExtra(EXTRA_ASKED_AT, askedAtMs)
            .putExtra(EXTRA_LOOK, look)
            .putExtra(EXTRA_PRESS, press)

        /** The press number as screen help takes it (null: none). */
        val pressNumber: Int? get() = press.takeIf { it > 0 }

        companion object {
            private const val EXTRA_RECORDING = "shot_recording"
            private const val EXTRA_OFFSET = "shot_offset_ms"
            private const val EXTRA_ASKED_AT = "shot_asked_at_ms"
            private const val EXTRA_LOOK = "shot_look"
            private const val EXTRA_PRESS = "shot_look_press"

            fun from(intent: Intent?): Request? {
                val id = intent?.getStringExtra(EXTRA_RECORDING) ?: return null
                return Request(
                    id,
                    intent.getLongExtra(EXTRA_OFFSET, 0L),
                    intent.getLongExtra(EXTRA_ASKED_AT, System.currentTimeMillis()),
                    intent.getBooleanExtra(EXTRA_LOOK, false),
                    intent.getIntExtra(EXTRA_PRESS, 0)
                )
            }
        }
    }
}
