package com.echoledger.mobile.screenshot

import android.app.Service
import android.content.Context
import android.content.Intent
import android.content.pm.ServiceInfo
import android.graphics.Bitmap
import android.graphics.PixelFormat
import android.hardware.display.DisplayManager
import android.hardware.display.VirtualDisplay
import android.media.ImageReader
import android.media.projection.MediaProjection
import android.media.projection.MediaProjectionManager
import android.os.Build
import android.os.Handler
import android.os.IBinder
import android.os.Looper
import android.os.SystemClock
import android.util.DisplayMetrics
import android.view.Display
import androidx.core.app.NotificationCompat
import androidx.core.app.ServiceCompat
import com.echoledger.mobile.R
import com.echoledger.mobile.notify.Notifications
import com.echoledger.mobile.recording.CaptureLog
import com.echoledger.mobile.recording.RecordingShots
import com.echoledger.mobile.recording.Shot
import java.nio.ByteBuffer
import java.util.concurrent.atomic.AtomicBoolean
import kotlin.concurrent.thread

/**
 * Takes the one picture Android's dialog allowed ([ScreenshotActivity]): a short foreground service of type
 * mediaProjection, as Android requires, that saves it in Pictures/Screenshots, keeps a note of it for the recording
 * ([RecordingShots]), tells the recording service, and stops. Nothing it does can stop or change the recording. For
 * screen help's Look at screen (V23-28) the picture goes to [com.echoledger.mobile.assist.ScreenLooks] in memory instead,
 * and nothing is saved.
 */
class ScreenshotService : Service() {
    private val main = Handler(Looper.getMainLooper())
    private var busy = false

    override fun onBind(intent: Intent?): IBinder? = null

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        val request = Screenshots.Request.from(intent)
        val data = intent?.let { projectionData(it) }
        val code = intent?.getIntExtra(EXTRA_CODE, 0) ?: 0
        // Every start came through startForegroundService: it goes foreground first, whatever follows.
        if (!goForeground(request?.look == true) || data == null || busy) {
            if (!busy) {
                CaptureLog.add(this, "screenshot", if (data == null) "no answer from Android to use" else "could not go foreground")
                Screenshots.tell(this, request, Screenshots.Outcome.FAILED)
                done()
            }
            return START_NOT_STICKY
        }
        busy = true
        val app = applicationContext
        thread(name = "el-screenshot") {
            val outcome = runCatching { take(app, code, data, request) }.getOrElse {
                CaptureLog.add(app, "screenshot", "failed: ${it.javaClass.simpleName}")
                Screenshots.Outcome.FAILED
            }
            main.post {
                Screenshots.tell(app, request, outcome)
                done()
            }
        }
        return START_NOT_STICKY
    }

    /** One picture, saved and noted for its recording; FAILED (with why in the capture log) otherwise. */
    private fun take(context: Context, code: Int, data: Intent, request: Screenshots.Request?): Screenshots.Outcome {
        val bitmap = grab.take(context, code, data) ?: run {
            CaptureLog.add(context, "screenshot", "no picture from the screen")
            return Screenshots.Outcome.FAILED
        }
        try {
            val takenAtMs = System.currentTimeMillis()
            // Screen help's look: the picture goes to the card in memory only, never to the gallery or the recording.
            if (request?.look == true) {
                val looks = com.echoledger.mobile.assist.ScreenLooks.current() ?: return Screenshots.Outcome.FAILED
                looks.captured(bitmap, request.recordingId, request.offsetAt(takenAtMs), request.pressNumber)
                CaptureLog.add(context, "screen help", "looked (${bitmap.width}×${bitmap.height})")
                return Screenshots.Outcome.LOOKED
            }
            val uri = Screenshots.save(context, bitmap, takenAtMs) ?: run {
                CaptureLog.add(context, "screenshot", "the picture could not be saved")
                return Screenshots.Outcome.FAILED
            }
            request?.let { keep(context, it, Shot(uri, takenAtMs, it.offsetAt(takenAtMs))) }
            CaptureLog.add(context, "screenshot", "saved (${bitmap.width}×${bitmap.height})")
            return Screenshots.Outcome.SAVED
        } finally {
            bitmap.recycle()
        }
    }

    /**
     * Notes [shot] for its recording, unless that recording is being deleted (its Stop and delete counting down, or
     * deleted for good while the picture was taken): the picture stays in the gallery, the recording's list stays empty.
     */
    private fun keep(context: Context, request: Screenshots.Request, shot: Shot) {
        val kept = !Screenshots.beingDeleted(context, request.recordingId) && RecordingShots.add(context, request.recordingId, shot)
        if (!kept) CaptureLog.add(context, "screenshot", "not kept with its recording: it is being deleted")
    }

    /** Foreground with a notification that says what happens: screen help looking ([look]) or a screenshot. */
    private fun goForeground(look: Boolean): Boolean = runCatching {
        val notification = NotificationCompat.Builder(this, Notifications.CHANNEL_RECORDING)
            .setSmallIcon(R.drawable.ic_stat_rec)
            .setContentTitle(
                com.echoledger.mobile.notify.NoticeWords.say(this, if (look) "Looking at your screen" else "Taking a screenshot")
            )
            .setPriority(NotificationCompat.PRIORITY_LOW)
            .setSilent(true)
            .setOngoing(true)
            .build()
        ServiceCompat.startForeground(this, NOTIFICATION_ID, notification, ServiceInfo.FOREGROUND_SERVICE_TYPE_MEDIA_PROJECTION)
    }.isSuccess

    private fun done() {
        busy = false
        runCatching { ServiceCompat.stopForeground(this, ServiceCompat.STOP_FOREGROUND_REMOVE) }
        stopSelf()
    }

    private fun projectionData(intent: Intent): Intent? = if (Build.VERSION.SDK_INT >= 33) {
        intent.getParcelableExtra(EXTRA_DATA, Intent::class.java)
    } else {
        @Suppress("DEPRECATION")
        intent.getParcelableExtra(EXTRA_DATA)
    }

    companion object {
        private const val EXTRA_CODE = "projection_code"
        private const val EXTRA_DATA = "projection_data"
        private const val NOTIFICATION_ID = 4_207

        /** Takes the picture; Android's own screen capture on a phone, a stand-in in tests (it cannot run there). */
        @Volatile internal var grab: ScreenGrab = ProjectionGrab

        fun intent(context: Context, code: Int, data: Intent, request: Screenshots.Request?): Intent =
            Intent(context, ScreenshotService::class.java)
                .putExtra(EXTRA_CODE, code)
                .putExtra(EXTRA_DATA, data)
                .apply { request?.into(this) }
    }
}

/** One picture of the whole screen from Android's answer ([resultCode], [data]); null when none could be taken. */
fun interface ScreenGrab {
    fun take(context: Context, resultCode: Int, data: Intent): Bitmap?
}

/**
 * Android's screen capture for one picture: a virtual display mirroring the screen at its real pixel size and density
 * into an [ImageReader]; the picture is a frame from after the dialog has gone ([SETTLE_MS]), then the projection stops.
 * Its callback is registered before the display is made, as Android 14 requires.
 */
internal object ProjectionGrab : ScreenGrab {
    /** The dialog's closing animation is over by then. */
    const val SETTLE_MS = 400L

    /** A screen that gives no frame by then gives no picture. */
    const val WAIT_MS = 2_500L

    override fun take(context: Context, resultCode: Int, data: Intent): Bitmap? {
        val manager = context.getSystemService(MediaProjectionManager::class.java) ?: return null
        val projection = manager.getMediaProjection(resultCode, data) ?: return null
        val stopped = AtomicBoolean(false)
        val callback = object : MediaProjection.Callback() {
            override fun onStop() = stopped.set(true)
        }
        projection.registerCallback(callback, Handler(Looper.getMainLooper()))
        var reader: ImageReader? = null
        var display: VirtualDisplay? = null
        try {
            val (width, height, dpi) = screen(context)
            reader = ImageReader.newInstance(width, height, PixelFormat.RGBA_8888, 2)
            display = projection.createVirtualDisplay(
                "EchoLedger screenshot",
                width,
                height,
                dpi,
                DisplayManager.VIRTUAL_DISPLAY_FLAG_AUTO_MIRROR,
                reader.surface,
                null,
                null
            ) ?: return null
            Thread.sleep(SETTLE_MS)
            val deadline = SystemClock.elapsedRealtime() + WAIT_MS
            var image = reader.acquireLatestImage()
            while (image == null && !stopped.get() && SystemClock.elapsedRealtime() < deadline) {
                Thread.sleep(50)
                image = reader.acquireLatestImage()
            }
            return image?.use { frame ->
                val plane = frame.planes[0]
                val pixels = Screenshots.packRows(plane.buffer, frame.width, frame.height, plane.pixelStride, plane.rowStride)
                    ?: return null
                Bitmap.createBitmap(frame.width, frame.height, Bitmap.Config.ARGB_8888).apply {
                    copyPixelsFromBuffer(ByteBuffer.wrap(pixels))
                }
            }
        } finally {
            runCatching { display?.release() }
            runCatching { reader?.close() }
            runCatching { projection.unregisterCallback(callback) }
            runCatching { projection.stop() }
        }
    }

    /** The default display's real size in pixels (system bars included) and its density. */
    private fun screen(context: Context): Triple<Int, Int, Int> {
        val display = context.getSystemService(DisplayManager::class.java).getDisplay(Display.DEFAULT_DISPLAY)
        val metrics = DisplayMetrics()
        @Suppress("DEPRECATION")
        display.getRealMetrics(metrics)
        return Triple(metrics.widthPixels, metrics.heightPixels, metrics.densityDpi)
    }
}
