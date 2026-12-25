package com.echoledger.mobile.overlay

import android.annotation.SuppressLint
import android.view.KeyEvent
import android.view.MotionEvent
import android.widget.FrameLayout
import androidx.compose.ui.platform.ComposeView
import androidx.lifecycle.setViewTreeLifecycleOwner
import androidx.savedstate.setViewTreeSavedStateRegistryOwner
import com.echoledger.mobile.ui.DroppedTapNotice

/**
 * The root of a floating window drawn by [compose]. It hears every touch before the window's own check, so a tap that came
 * through another app's window (a screen filter), which [PrivateWindows] drops, says why ([DroppedTapNotice]); a touch
 * outside the window (FLAG_WATCH_OUTSIDE_TOUCH) goes to [onOutside]. The pill ([PillHost]), the Live Assist card
 * ([ReportKeys]) and Live Translate's box ([TranslateTextView]) are roots of their own and do the same.
 *
 * Compose looks for its owner from the window's root, so the root carries it too, and it is as silent as [compose] is.
 */
@SuppressLint("ViewConstructor")
internal class WindowHost(compose: ComposeView, owner: OverlayOwner, private val onOutside: () -> Unit = {}) :
    FrameLayout(compose.context) {
    init {
        setViewTreeLifecycleOwner(owner)
        setViewTreeSavedStateRegistryOwner(owner)
        isSoundEffectsEnabled = compose.isSoundEffectsEnabled
        isHapticFeedbackEnabled = compose.isHapticFeedbackEnabled
        addView(compose)
    }

    /** Back, while the window has the keyboard. */
    var onBack: (() -> Unit)? = null

    override fun dispatchKeyEvent(event: KeyEvent): Boolean {
        val back = onBack?.takeIf { event.keyCode == KeyEvent.KEYCODE_BACK } ?: return super.dispatchKeyEvent(event)
        if (event.action == KeyEvent.ACTION_UP && !event.isCanceled) back()
        return true
    }

    override fun dispatchTouchEvent(ev: MotionEvent): Boolean {
        if (ev.actionMasked == MotionEvent.ACTION_OUTSIDE) {
            onOutside()
            return true
        }
        DroppedTapNotice.onWindowTouch(context, ev)
        return super.dispatchTouchEvent(ev)
    }
}
