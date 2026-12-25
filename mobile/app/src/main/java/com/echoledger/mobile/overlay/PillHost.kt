package com.echoledger.mobile.overlay

import android.annotation.SuppressLint
import android.content.Context
import android.content.res.Configuration
import android.view.MotionEvent
import android.view.VelocityTracker
import android.view.ViewConfiguration
import android.widget.FrameLayout
import com.echoledger.mobile.ui.DroppedTapNotice

/**
 * The root of the pill's windows (PILL-08). A touch that stays within the touch slop goes to the content as before (a
 * tap opens the pill, its buttons work); one that travels further is taken from the content and drags the whole window.
 * The drag follows the finger on the screen (its raw position), never positions inside a window that moves under the
 * finger, so it neither lags nor sticks; the release speed comes with the drop, for a fling.
 *
 * A touch outside the window (FLAG_WATCH_OUTSIDE_TOUCH) arrives as ACTION_OUTSIDE with its screen position. Android
 * zeroes that position when the touch lands in another app's window (InputDispatcher's FLAG_ZERO_COORDS for an outside
 * target of a different uid) and keeps it for our own windows, so a touch in the pill's own menu can be told apart.
 *
 * Without [drag] it only reports outside touches (the More menu's window).
 *
 * It is as wide as its content on every phone: Android offers a window that wraps its content 320 dp first, and on a phone
 * of 360 dp then 340 (ViewRootImpl.measureHierarchy, made for dialogs), so the open controls (348 dp) lost a part of their
 * last button.
 */
@SuppressLint("ViewConstructor")
internal class PillHost(
    context: Context,
    private val drag: Drag?,
    private val onOutside: (rawX: Float, rawY: Float) -> Unit,
    private val onConfiguration: () -> Unit = {}
) : FrameLayout(context) {
    /** What a drag does with the window. */
    interface Drag {
        /** The finger went past the touch slop: the drag begins where the window is now. */
        fun onDragStart()

        /** The finger has travelled ([dx], [dy]) on the screen since it went down. */
        fun onDrag(dx: Float, dy: Float)

        /** The finger lifted (or the gesture was cancelled, at no speed), moving at ([velocityX], [velocityY]) px/s. */
        fun onDrop(velocityX: Float, velocityY: Float)
    }

    private val slop = ViewConfiguration.get(context).scaledTouchSlop
    private var pointer = NONE
    private var downTime = -1L
    private var downX = 0f
    private var downY = 0f
    private var velocity: VelocityTracker? = null

    /** A drag is under way: the content got a cancel and the window follows the finger. */
    var dragging = false
        private set

    override fun onMeasure(widthMeasureSpec: Int, heightMeasureSpec: Int) {
        val screen = resources.displayMetrics.widthPixels
        val narrower = MeasureSpec.getMode(widthMeasureSpec) == MeasureSpec.AT_MOST && MeasureSpec.getSize(widthMeasureSpec) < screen
        super.onMeasure(if (narrower) MeasureSpec.makeMeasureSpec(screen, MeasureSpec.AT_MOST) else widthMeasureSpec, heightMeasureSpec)
    }

    override fun dispatchTouchEvent(ev: MotionEvent): Boolean {
        if (ev.actionMasked == MotionEvent.ACTION_OUTSIDE) {
            onOutside(ev.rawX, ev.rawY)
            return true
        }
        // Before the window's own check, which drops a tap that came through another app's window without a word.
        DroppedTapNotice.onWindowTouch(context, ev)
        return super.dispatchTouchEvent(ev)
    }

    override fun onInterceptTouchEvent(ev: MotionEvent): Boolean {
        follow(ev)
        return dragging
    }

    @SuppressLint("ClickableViewAccessibility") // The taps are the content's own buttons; this only drags.
    override fun onTouchEvent(ev: MotionEvent): Boolean {
        if (drag == null) return super.onTouchEvent(ev)
        follow(ev)
        return true
    }

    /** Nothing in the pill scrolls: a finger that travels always moves the window, whatever the content asks. */
    override fun requestDisallowInterceptTouchEvent(disallowIntercept: Boolean) {
        if (drag == null) super.requestDisallowInterceptTouchEvent(disallowIntercept)
    }

    override fun onConfigurationChanged(newConfig: Configuration?) {
        super.onConfigurationChanged(newConfig)
        onConfiguration()
    }

    override fun onDetachedFromWindow() {
        super.onDetachedFromWindow()
        reset()
    }

    private fun follow(ev: MotionEvent) {
        val drag = drag ?: return
        when (ev.actionMasked) {
            // A down no child took reaches onTouchEvent after onInterceptTouchEvent: it is the same gesture.
            MotionEvent.ACTION_DOWN -> if (pointer == NONE || ev.downTime != downTime) begin(ev)

            MotionEvent.ACTION_MOVE -> {
                val i = ev.findPointerIndex(pointer)
                if (i < 0) return
                track(ev)
                val dx = ev.getRawX(i) - downX
                val dy = ev.getRawY(i) - downY
                if (!dragging && dx * dx + dy * dy > slop.toFloat() * slop) {
                    dragging = true
                    drag.onDragStart()
                }
                if (dragging) drag.onDrag(dx, dy)
            }

            MotionEvent.ACTION_POINTER_UP -> if (ev.getPointerId(ev.actionIndex) == pointer) finish(ev, drag, cancelled = false)

            MotionEvent.ACTION_UP -> finish(ev, drag, cancelled = false)

            MotionEvent.ACTION_CANCEL -> finish(ev, drag, cancelled = true)
        }
    }

    private fun begin(ev: MotionEvent) {
        reset()
        pointer = ev.getPointerId(0)
        downTime = ev.downTime
        downX = ev.rawX
        downY = ev.rawY
        velocity = VelocityTracker.obtain()
        track(ev)
    }

    private fun finish(ev: MotionEvent, drag: Drag, cancelled: Boolean) {
        if (pointer == NONE) return
        if (dragging) {
            var vx = 0f
            var vy = 0f
            velocity?.takeUnless { cancelled }?.let {
                track(ev)
                it.computeCurrentVelocity(1_000)
                vx = it.getXVelocity(pointer)
                vy = it.getYVelocity(pointer)
            }
            dragging = false
            drag.onDrop(vx, vy)
        }
        reset()
    }

    /** The speed is measured on the screen too: positions inside the window move with it. */
    private fun track(ev: MotionEvent) {
        val tracker = velocity ?: return
        val onScreen = MotionEvent.obtain(ev)
        onScreen.offsetLocation(ev.rawX - ev.x, ev.rawY - ev.y)
        tracker.addMovement(onScreen)
        onScreen.recycle()
    }

    private fun reset() {
        dragging = false
        pointer = NONE
        velocity?.recycle()
        velocity = null
    }

    private companion object {
        const val NONE = -1
    }
}
