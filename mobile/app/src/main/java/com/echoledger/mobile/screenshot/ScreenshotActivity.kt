package com.echoledger.mobile.screenshot

import android.app.Activity
import android.content.Context
import android.content.Intent
import android.media.projection.MediaProjectionConfig
import android.media.projection.MediaProjectionManager
import android.os.Build
import android.os.Bundle
import com.echoledger.mobile.recording.CaptureLog

/**
 * Asks Android for one screen capture (its own dialog, every time) and hands the answer to [ScreenshotService]. It draws
 * nothing (a translucent theme, no animation), is never in Recents and finishes as soon as the dialog has answered. The
 * recording service starts it from the pill; Android lets it start from the background because the app may draw over
 * other apps and the pill is on screen.
 *
 * On Android 14 and later the dialog offers the whole screen only (the default display), so the picture is never of
 * EchoLedger's own window.
 */
class ScreenshotActivity : Activity() {
    private var request: Screenshots.Request? = null

    /** The dialog answered (or could not be asked): nothing more is said when the activity goes. */
    private var answered = false

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        request = Screenshots.Request.from(intent)
        answered = savedInstanceState?.getBoolean(KEY_ANSWERED) ?: false
        // Made again (the phone turned) while the dialog is up: its answer comes to this one; it is not asked twice.
        if (savedInstanceState != null) return
        val asked = runCatching {
            @Suppress("DEPRECATION")
            startActivityForResult(consentIntent(), REQUEST_CAPTURE)
        }
        if (asked.isFailure) {
            val why = asked.exceptionOrNull()?.javaClass?.simpleName
            CaptureLog.add(this, "screenshot", "Android's screen capture could not be asked: $why")
            answer(Screenshots.Outcome.FAILED)
            finish()
        }
    }

    private fun consentIntent(): Intent {
        val manager = getSystemService(MediaProjectionManager::class.java)
        return if (Build.VERSION.SDK_INT >= 34) {
            manager.createScreenCaptureIntent(MediaProjectionConfig.createConfigForDefaultDisplay())
        } else {
            manager.createScreenCaptureIntent()
        }
    }

    @Deprecated("Activity result API is not used in this one-shot trampoline")
    override fun onActivityResult(requestCode: Int, resultCode: Int, data: Intent?) {
        @Suppress("DEPRECATION")
        super.onActivityResult(requestCode, resultCode, data)
        if (requestCode != REQUEST_CAPTURE) return
        if (resultCode == RESULT_OK && data != null) {
            answered = true
            val started = runCatching { startForegroundService(ScreenshotService.intent(this, resultCode, data, request)) }
            if (started.isFailure) {
                CaptureLog.add(this, "screenshot", "could not start taking it: ${started.exceptionOrNull()?.javaClass?.simpleName}")
                Screenshots.tell(this, request, Screenshots.Outcome.FAILED)
            }
        } else {
            answer(Screenshots.Outcome.CANCELLED)
        }
        finish()
    }

    override fun onSaveInstanceState(outState: Bundle) {
        super.onSaveInstanceState(outState)
        outState.putBoolean(KEY_ANSWERED, answered)
    }

    override fun onDestroy() {
        // Closed by Android before the dialog answered: the windows come back, nothing was taken.
        if (isFinishing && !answered) answer(Screenshots.Outcome.CANCELLED)
        super.onDestroy()
    }

    private fun answer(outcome: Screenshots.Outcome) {
        if (answered) return
        answered = true
        Screenshots.tell(this, request, outcome)
    }

    companion object {
        private const val REQUEST_CAPTURE = 31
        private const val KEY_ANSWERED = "answered"

        fun intent(context: Context, request: Screenshots.Request): Intent = request.into(
            Intent(context, ScreenshotActivity::class.java).addFlags(
                Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_NO_ANIMATION or Intent.FLAG_ACTIVITY_EXCLUDE_FROM_RECENTS
            )
        )
    }
}
