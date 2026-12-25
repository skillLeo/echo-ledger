package com.echoledger.mobile.overlay

import android.annotation.SuppressLint
import android.content.Context
import android.graphics.PixelFormat
import android.graphics.Rect
import android.os.Build
import android.os.Handler
import android.os.Looper
import android.provider.Settings
import android.view.Gravity
import android.view.MotionEvent
import android.view.View
import android.view.WindowInsets
import android.view.WindowManager
import androidx.annotation.VisibleForTesting
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.combinedClickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.selection.toggleable
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.Close
import androidx.compose.material.icons.rounded.Contrast
import androidx.compose.material.icons.rounded.Pause
import androidx.compose.material.icons.rounded.PlayArrow
import androidx.compose.material.icons.rounded.Subtitles
import androidx.compose.material.icons.rounded.TextDecrease
import androidx.compose.material.icons.rounded.TextIncrease
import androidx.compose.material.icons.rounded.Translate
import androidx.compose.material.icons.rounded.VisibilityOff
import androidx.compose.material3.Icon
import androidx.compose.runtime.mutableStateOf
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.alpha
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.platform.ComposeView
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.unit.dp
import androidx.lifecycle.setViewTreeLifecycleOwner
import androidx.savedstate.setViewTreeSavedStateRegistryOwner
import com.echoledger.mobile.core.LiveWindow
import com.echoledger.mobile.core.ShareGuard
import com.echoledger.mobile.translate.BoxBackground
import com.echoledger.mobile.translate.BoxGeometry
import com.echoledger.mobile.translate.BoxPlacement
import com.echoledger.mobile.translate.BoxRect
import com.echoledger.mobile.translate.BoxState
import com.echoledger.mobile.translate.TranslateFeed
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.ShareCaptureColors

/** What the person did with the box's controls (the Live Translate service acts on them). */
interface TranslateBoxActions {
    fun onGripTap()
    fun onDone()
    fun onTouched()
    fun onPause()
    fun onResume()
    fun onHide()
    fun onStop()
    fun onTextSize(step: Int)
    fun onOpacity(step: Float)
    fun onToggleOriginal()
    fun onLanguage()
    fun onPlaced(placement: BoxPlacement)
}

/**
 * The Live Translate windows (plan B2/B4): the box (or the subtitles), the 24 dp grip dot just outside its top-right
 * corner, and the toolbar the grip opens on a long-press. Main thread only.
 *
 * While locked the box window has FLAG_NOT_TOUCHABLE and an alpha of at most 0.8, so Android passes every touch to
 * the game under it. Nothing here takes focus, makes a sound, vibrates or shows a toast.
 */
class TranslateOverlay(private val context: Context, private val subtitles: Boolean, private val actions: TranslateBoxActions) {
    private val wm = context.getSystemService(WindowManager::class.java)
    private val main = Handler(Looper.getMainLooper())
    private val density = context.resources.displayMetrics.density
    private var text: TranslateTextView? = null
    private var boxParams: WindowManager.LayoutParams? = null
    private var grip: WindowHost? = null
    private var gripParams: WindowManager.LayoutParams? = null
    private var toolbar: WindowHost? = null
    private val owner = OverlayOwner()
    private val gripFaded = mutableStateOf(false)
    private val paused = mutableStateOf(false)
    private var state = BoxState.LOCKED
    private var opacity = 0.8f
    private var showGrip = true
    private var visible = true
    private val fadeGrip = Runnable { gripFaded.value = true }
    private val closeToolbar = Runnable { hideToolbar() }

    /**
     * The person hid the floating windows (Hide EchoLedger windows; since v1.8.1): the box is not drawn and never
     * touchable, the grip and toolbar go, and a grey dot ("Show EchoLedger windows") takes the grip's place, in Watch mode
     * too, so there is always a way back. Private is not this: the box keeps its words on the person's screen
     * ([shareHidden]).
     */
    private var private = false
    private var stopWatching: (() -> Unit)? = null

    /**
     * Live Translate's Private or Visible state (CA-A4; it opens Private): the toolbar's switch, the box's line and border
     * (tinted only while Visible).
     */
    private val shareHidden = mutableStateOf(ShareGuard.hides(LiveWindow.TRANSLATE))
    private var stopShare: (() -> Unit)? = null

    private fun applyShare() {
        val hidden = ShareGuard.hides(LiveWindow.TRANSLATE)
        shareHidden.value = hidden
        text?.share(hidden)
    }

    /** The grey dot while [private]. */
    private var hiddenDot: WindowHost? = null
    private var hiddenDotParams: WindowManager.LayoutParams? = null

    private fun applyPrivate(on: Boolean) {
        if (on == private && text != null) return
        private = on
        if (on) hideToolbar()
        applyBox()
    }

    /**
     * The box's window for [state] and [private]: touchable only while editing and never while hidden, and the grip or
     * the grey dot beside it.
     */
    private fun applyBox() {
        val view = text ?: return
        val params = boxParams ?: return
        val editing = state == BoxState.EDIT && !private
        params.flags = if (editing) EDIT_FLAGS else LOCKED_FLAGS
        params.alpha = if (editing) 1f else opacity.coerceAtMost(MAX_PASS_THROUGH_ALPHA)
        view.visibility = when {
            state == BoxState.HIDDEN -> View.GONE
            private -> View.INVISIBLE
            else -> View.VISIBLE
        }
        view.setEditing(editing)
        PrivateWindows.update(wm, view, params)
        grip?.visibility = if (state == BoxState.HIDDEN || private) View.GONE else View.VISIBLE
        if (private && state != BoxState.HIDDEN) addHiddenDot() else removeHiddenDot()
    }

    /** "Show EchoLedger windows": the grey dot's tap. */
    internal fun showWindows() = ShareGuard.setHidden(false)

    val showing: Boolean get() = text != null

    /** Opens the windows at [placement] (or the default spot). False when "Display over other apps" is off. */
    fun show(placement: BoxPlacement?, opacity: Float, showGrip: Boolean): Boolean {
        if (text != null) return true
        if (!Settings.canDrawOverlays(context)) return false
        owner.start()
        this.opacity = opacity
        this.showGrip = showGrip && !subtitles
        val view = TranslateTextView(context, subtitles)
        // Hidden already (the tile): the very first frame is drawn without text.
        private = !ShareGuard.textVisible.value
        view.visibility = if (private) View.INVISIBLE else View.VISIBLE
        shareHidden.value = ShareGuard.hides(LiveWindow.TRANSLATE)
        view.share(shareHidden.value)
        val (sw, sh) = screen()
        val safe = safeArea()
        val rect = placement?.let { BoxGeometry.place(BoxGeometry.fromPlacement(it, sw, sh), safe, snapPx()) }
            ?: if (subtitles) {
                val w = (safe.width * 0.88f).toInt()
                BoxRect(safe.x + (safe.width - w) / 2, safe.bottom - (140 * density).toInt(), w, (110 * density).toInt())
            } else {
                BoxGeometry.defaultBox(safe, (84 * density).toInt(), (520 * density).toInt())
            }
        // Every window here opens and changes through PrivateWindows: FLAG_SECURE as ShareGuard.liveSecure says.
        val params = WindowManager.LayoutParams(
            rect.width,
            rect.height,
            WindowManager.LayoutParams.TYPE_APPLICATION_OVERLAY,
            FloatingWindow.LIVE_TRANSLATE.flags,
            PixelFormat.TRANSLUCENT
        ).apply {
            gravity = Gravity.TOP or Gravity.START
            x = rect.x
            y = rect.y
            alpha = opacity.coerceAtMost(MAX_PASS_THROUGH_ALPHA)
            if (Build.VERSION.SDK_INT >=
                28
            ) {
                layoutInDisplayCutoutMode = WindowManager.LayoutParams.LAYOUT_IN_DISPLAY_CUTOUT_MODE_SHORT_EDGES
            }
            title = FloatingWindow.LIVE_TRANSLATE.title
        }
        if (!PrivateWindows.add(wm, view, params)) {
            owner.stop()
            return false
        }
        text = view
        boxParams = params
        private = !ShareGuard.textVisible.value
        attachDrag(view)
        if (this.showGrip) addGrip()
        applyBox()
        // The latest state when the post runs, so changes from other threads can never arrive out of order.
        stopWatching = ShareGuard.observe { main.post { applyPrivate(!ShareGuard.textVisible.value) } }
        stopShare = ShareGuard.observeCaptureHidden { main.post(::applyShare) }
        return true
    }

    fun hideAll() {
        main.removeCallbacksAndMessages(null)
        hideToolbar()
        grip?.let { PrivateWindows.remove(wm, it) }
        grip = null
        removeHiddenDot()
        text?.let { PrivateWindows.remove(wm, it) }
        text = null
        stopWatching?.invoke()
        stopWatching = null
        stopShare?.invoke()
        stopShare = null
        private = false
        owner.stop()
    }

    fun style(
        textSp: Int,
        lines: Int,
        background: BoxBackground,
        showOriginal: Boolean,
        language: String?,
        opacity: Float,
        subtitleBox: Boolean = false
    ) {
        val view = text ?: return
        this.opacity = opacity
        view.style(textSp, lines, background, showOriginal, language, subtitleBox)
        val params = boxParams ?: return
        val wanted = view.preferredHeight()
        if (params.height != wanted) {
            params.height = wanted
            if (subtitles) params.y = safeArea().bottom - wanted - offsetPx
        }
        if (state != BoxState.EDIT || private) params.alpha = opacity.coerceAtMost(MAX_PASS_THROUGH_ALPHA)
        PrivateWindows.update(wm, view, params)
        moveGrip()
    }

    /** How far above the bottom the subtitles sit (Watch). */
    var offsetPx: Int = 0
        set(value) {
            field = value
            val view = text ?: return
            val params = boxParams ?: return
            if (subtitles) {
                params.y = safeArea().bottom - params.height - value
                PrivateWindows.update(wm, view, params)
                moveGrip()
            }
        }

    /** New text; [visibleText] false fades the box out (quiet), true fades it in. */
    fun show(feed: TranslateFeed, visibleText: Boolean, waiting: Boolean, notice: String?) {
        val view = text ?: return
        view.content(feed.text.takeLast(TAIL), feed.partial, feed.shownOriginal, feed.language, waiting, notice)
        if (visibleText != visible) {
            visible = visibleText
            view.animate().cancel()
            view.animate().alpha(if (visibleText) 1f else 0f).setDuration(if (visibleText) FADE_IN_MS else FADE_OUT_MS).start()
        }
    }

    /**
     * Applies a state from the box machine: touchable only while editing (never while the floating windows are hidden);
     * Hidden means nothing on screen, the dot included (since 1.3.0.1): the notification's Show brings it back.
     */
    fun state(next: BoxState) {
        if (next == state) return
        state = next
        if (text == null) return
        paused.value = next == BoxState.PAUSED
        if (next == BoxState.HIDDEN) hideToolbar()
        applyBox()
        wakeGrip()
    }

    /** The grip dot on or off at once (Settings → Game translate → Show the grip dot), without restarting. */
    fun showGrip(on: Boolean) {
        if (subtitles || on == (grip != null)) return
        showGrip = on
        if (on) {
            if (text != null) addGrip()
        } else {
            hideToolbar()
            grip?.let { PrivateWindows.remove(wm, it) }
            grip = null
        }
    }

    // ---- moving and resizing (Edit) -------------------------------------------------------------------------------

    @SuppressLint("ClickableViewAccessibility")
    private fun attachDrag(view: View) {
        var downX = 0f
        var downY = 0f
        var startX = 0
        var startY = 0
        var startW = 0
        var startH = 0
        var resizing = false
        view.setOnTouchListener { _, e ->
            val params = boxParams ?: return@setOnTouchListener false
            if (state != BoxState.EDIT) return@setOnTouchListener false
            actions.onTouched()
            when (e.actionMasked) {
                MotionEvent.ACTION_DOWN -> {
                    downX = e.rawX
                    downY = e.rawY
                    startX = params.x
                    startY = params.y
                    startW = params.width
                    startH = params.height
                    val corner = 40 * density
                    resizing = e.x > params.width - corner && e.y > params.height - corner
                }

                MotionEvent.ACTION_MOVE -> {
                    val dx = (e.rawX - downX).toInt()
                    val dy = (e.rawY - downY).toInt()
                    if (resizing) {
                        params.width = (startW + dx).coerceAtLeast((160 * density).toInt())
                    } else {
                        params.x = startX + dx
                        params.y = startY + dy
                    }
                    PrivateWindows.update(wm, view, params)
                    moveGrip()
                }

                MotionEvent.ACTION_UP, MotionEvent.ACTION_CANCEL -> {
                    val placed = BoxGeometry.place(BoxRect(params.x, params.y, params.width, params.height), safeArea(), snapPx())
                    params.x = placed.x
                    params.y = placed.y
                    params.width = placed.width
                    PrivateWindows.update(wm, view, params)
                    moveGrip()
                    val (sw, sh) = screen()
                    actions.onPlaced(BoxGeometry.toPlacement(placed, sw, sh))
                    if (e.actionMasked == MotionEvent.ACTION_UP && kotlin.math.abs(e.rawX - downX) < 8 * density &&
                        kotlin.math.abs(e.rawY - downY) < 8 * density && startH == params.height
                    ) {
                        // A tap on the box while editing: Done; on "Private · Change", Privacy & data, and Done too,
                        // so the box locks again and never waits unlocked over the game, taking its touches.
                        val change = (view as? TranslateTextView)?.changeAt(e.x, e.y) == true
                        actions.onDone()
                        if (change) com.echoledger.mobile.ui.v2.components.openShareSettings(context)
                    }
                }
            }
            true
        }
    }

    // ---- grip dot and toolbar -------------------------------------------------------------------------------------

    private fun addGrip() {
        val size = (GRIP_DP * density).toInt()
        val compose = ComposeView(context).apply {
            setViewTreeLifecycleOwner(owner)
            setViewTreeSavedStateRegistryOwner(owner)
            setContent {
                Box(
                    Modifier.size(GRIP_DP.dp).alpha(if (gripFaded.value) 0.25f else 1f).clip(CircleShape)
                        .background(Color(0xE6111113)).border(1.dp, Color(0x33FFFFFF), CircleShape)
                        .semantics { contentDescription = "Live Translate box: tap to move it, hold for controls" }
                        .combinedClickable(
                            role = Role.Button,
                            onClick = {
                                wakeGrip()
                                actions.onGripTap()
                            },
                            onLongClick = {
                                wakeGrip()
                                showToolbar()
                            }
                        ),
                    contentAlignment = Alignment.Center
                ) {
                    Box(Modifier.size(8.dp).clip(CircleShape).background(Color(0xFF9EB1FF)))
                }
            }
        }
        val view = WindowHost(compose, owner)
        val params = WindowManager.LayoutParams(
            size,
            size,
            WindowManager.LayoutParams.TYPE_APPLICATION_OVERLAY,
            FloatingWindow.LIVE_TRANSLATE_GRIP.flags,
            PixelFormat.TRANSLUCENT
        ).apply {
            gravity = Gravity.TOP or Gravity.START
            title = FloatingWindow.LIVE_TRANSLATE_GRIP.title
        }
        // While hidden or private the grip stays out of sight: the grey dot stands where it is.
        view.visibility = if (state == BoxState.HIDDEN || private) View.GONE else View.VISIBLE
        if (!PrivateWindows.add(wm, view, params)) return
        grip = view
        gripParams = params
        moveGrip()
        wakeGrip()
    }

    private fun moveGrip() {
        moveHiddenDot()
        val g = grip ?: return
        val gp = gripParams ?: return
        val bp = boxParams ?: return
        val size = (GRIP_DP * density).toInt()
        gp.x = (bp.x + bp.width - size / 2).coerceAtMost(screen().first - size)
        gp.y = (bp.y - size / 2).coerceAtLeast(0)
        PrivateWindows.update(wm, g, gp)
    }

    /** The grey dot at the box's top-right corner, where the grip sits (Watch mode has no grip). */
    private fun addHiddenDot() {
        if (hiddenDot != null || text == null) return
        val compose = ComposeView(context).apply {
            setViewTreeLifecycleOwner(owner)
            setViewTreeSavedStateRegistryOwner(owner)
            setContent { PrivateDot(onShow = ::showWindows) }
        }
        val view = WindowHost(compose, owner)
        val params = WindowManager.LayoutParams(
            WindowManager.LayoutParams.WRAP_CONTENT,
            WindowManager.LayoutParams.WRAP_CONTENT,
            WindowManager.LayoutParams.TYPE_APPLICATION_OVERLAY,
            FloatingWindow.LIVE_TRANSLATE_DOT.flags,
            PixelFormat.TRANSLUCENT
        ).apply {
            gravity = Gravity.TOP or Gravity.START
            title = FloatingWindow.LIVE_TRANSLATE_DOT.title
        }
        if (!PrivateWindows.add(wm, view, params)) return
        hiddenDot = view
        hiddenDotParams = params
        moveHiddenDot()
    }

    private fun removeHiddenDot() {
        hiddenDot?.let { PrivateWindows.remove(wm, it) }
        hiddenDot = null
        hiddenDotParams = null
    }

    private fun moveHiddenDot() {
        val dot = hiddenDot ?: return
        val dp = hiddenDotParams ?: return
        val bp = boxParams ?: return
        val size = (HIDDEN_DOT_DP * density).toInt()
        dp.x = (bp.x + bp.width - size / 2).coerceIn(0, (screen().first - size).coerceAtLeast(0))
        dp.y = (bp.y - size / 2).coerceAtLeast(0)
        PrivateWindows.update(wm, dot, dp)
    }

    private fun wakeGrip() {
        gripFaded.value = false
        main.removeCallbacks(fadeGrip)
        main.postDelayed(fadeGrip, GRIP_FADE_MS)
    }

    /** The grip's long-press: the toolbar under the box (closes after [TOOLBAR_IDLE_MS] without a tap). */
    @VisibleForTesting(otherwise = VisibleForTesting.PRIVATE)
    internal fun showToolbar() {
        if (toolbar != null || private) return
        val compose = ComposeView(context).apply {
            setViewTreeLifecycleOwner(owner)
            setViewTreeSavedStateRegistryOwner(owner)
            setContent {
                // Stop comes first and the buttons wrap onto a second row on narrow screens (since 1.3.0.1: on a
                // 360 dp screen the last button, Stop, was cut off).
                FlowRow(
                    Modifier.clip(
                        RoundedCornerShape(22.dp)
                    ).background(Color(0xEB111113)).border(1.dp, Color(0x33FFFFFF), RoundedCornerShape(22.dp))
                        .padding(4.dp),
                    horizontalArrangement = Arrangement.spacedBy(0.dp),
                    verticalArrangement = Arrangement.spacedBy(2.dp)
                ) {
                    ToolButton(Icons.Rounded.Close, "Stop Live Translate", danger = true) { actions.onStop() }
                    ToolButton(
                        if (paused.value) Icons.Rounded.PlayArrow else Icons.Rounded.Pause,
                        if (paused.value) "Resume" else "Pause"
                    ) {
                        if (paused.value) actions.onResume() else actions.onPause()
                    }
                    ToolButton(Icons.Rounded.VisibilityOff, "Hide the box and the dot") { actions.onHide() }
                    ShareToolButton()
                    ToolButton(Icons.Rounded.TextDecrease, "Smaller text") { actions.onTextSize(-2) }
                    ToolButton(Icons.Rounded.TextIncrease, "Larger text") { actions.onTextSize(2) }
                    ToolButton(Icons.Rounded.Contrast, "Less opaque") { actions.onOpacity(-0.1f) }
                    ToolButton(Icons.Rounded.Contrast, "More opaque", bright = true) { actions.onOpacity(0.1f) }
                    ToolButton(Icons.Rounded.Subtitles, "Show or hide what was said") { actions.onToggleOriginal() }
                    ToolButton(Icons.Rounded.Translate, "Next language") { actions.onLanguage() }
                }
            }
        }
        val view = WindowHost(compose, owner, onOutside = ::hideToolbar)
        val (screenW, _) = screen()
        val margin = (8 * density).toInt()
        val width = minOf((TOOLBAR_DP * density).toInt(), screenW - 2 * margin)
        val params = WindowManager.LayoutParams(
            width,
            WindowManager.LayoutParams.WRAP_CONTENT,
            WindowManager.LayoutParams.TYPE_APPLICATION_OVERLAY,
            FloatingWindow.LIVE_TRANSLATE_TOOLBAR.flags,
            PixelFormat.TRANSLUCENT
        ).apply {
            gravity = Gravity.TOP or Gravity.START
            val bp = boxParams
            x = ((bp?.x ?: 0) + (bp?.width ?: 0) - width).coerceIn(margin, (screenW - width - margin).coerceAtLeast(margin))
            y = (bp?.y ?: 0) + (bp?.height ?: 0) + margin
            title = FloatingWindow.LIVE_TRANSLATE_TOOLBAR.title
        }
        if (!PrivateWindows.add(wm, view, params)) return
        toolbar = view
        main.removeCallbacks(closeToolbar)
        main.postDelayed(closeToolbar, TOOLBAR_IDLE_MS)
    }

    private fun hideToolbar() {
        main.removeCallbacks(closeToolbar)
        toolbar?.let { PrivateWindows.remove(wm, it) }
        toolbar = null
    }

    /** The Private or Visible switch (🔒 or 👁, in the state's colour), "Hide this window from screen shares". */
    @androidx.compose.runtime.Composable
    private fun ShareToolButton() {
        val hidden = shareHidden.value
        val name = androidx.compose.ui.res.stringResource(com.echoledger.mobile.R.string.share_switch)
        val state = androidx.compose.ui.res.stringResource(
            if (hidden) com.echoledger.mobile.R.string.share_private else com.echoledger.mobile.R.string.share_visible
        )
        Box(
            Modifier.size(TOOL_DP.dp).clip(CircleShape)
                .toggleable(value = hidden, role = Role.Switch, onValueChange = {
                    main.removeCallbacks(closeToolbar)
                    main.postDelayed(closeToolbar, TOOLBAR_IDLE_MS)
                    ShareGuard.toggleCapture(LiveWindow.TRANSLATE)
                })
                .semantics {
                    contentDescription = name
                    stateDescription = state
                },
            contentAlignment = Alignment.Center
        ) {
            Icon(
                if (hidden) EchoIcons.PrivateWindow else EchoIcons.VisibleWindow,
                contentDescription = null,
                tint = if (hidden) ShareCaptureColors.private else ShareCaptureColors.visible,
                modifier = Modifier.size(20.dp)
            )
        }
    }

    @androidx.compose.runtime.Composable
    private fun ToolButton(icon: ImageVector, label: String, bright: Boolean = false, danger: Boolean = false, onClick: () -> Unit) {
        Box(
            Modifier.size(TOOL_DP.dp).clip(CircleShape)
                .combinedClickable(
                    role = Role.Button,
                    onClick = {
                        main.removeCallbacks(closeToolbar)
                        main.postDelayed(closeToolbar, TOOLBAR_IDLE_MS)
                        onClick()
                    },
                    onLongClick = {}
                )
                .semantics { contentDescription = label },
            contentAlignment = Alignment.Center
        ) {
            Icon(
                icon,
                contentDescription = null,
                tint = when {
                    danger -> Color(0xFFFF9592)
                    bright -> Color.White
                    else -> Color(0xFFB0B4BA)
                },
                modifier = Modifier.size(20.dp)
            )
        }
    }

    // ---- screen ----------------------------------------------------------------------------------------------------

    private fun screen(): Pair<Int, Int> {
        if (Build.VERSION.SDK_INT >= 30) {
            val b = wm.currentWindowMetrics.bounds
            return b.width() to b.height()
        }
        val m = context.resources.displayMetrics
        return m.widthPixels to m.heightPixels
    }

    /** The screen minus the cutout and the system bars, where the box may sit. */
    private fun safeArea(): BoxRect {
        val (w, h) = screen()
        if (Build.VERSION.SDK_INT >= 30) {
            val insets = wm.currentWindowMetrics.windowInsets
                .getInsetsIgnoringVisibility(WindowInsets.Type.systemBars() or WindowInsets.Type.displayCutout())
            return BoxRect(insets.left, insets.top, w - insets.left - insets.right, h - insets.top - insets.bottom)
        }
        val r = Rect(0, (24 * density).toInt(), w, h)
        return BoxRect(r.left, r.top, r.width(), r.height())
    }

    private fun snapPx() = (BoxGeometry.SNAP_PX_DP * density).toInt()

    companion object {
        /** Android 12+ passes touches through another app's overlay only while its alpha is at most 0.8. */
        const val MAX_PASS_THROUGH_ALPHA = 0.8f
        const val GRIP_DP = 24

        /** The grey dot's touch target (the dot itself is 16 dp). */
        const val HIDDEN_DOT_DP = 48
        const val GRIP_FADE_MS = 3_000L
        const val TOOLBAR_IDLE_MS = 6_000L

        /** A toolbar button's size. */
        const val TOOL_DP = 38

        /** Ten 38 dp buttons without gaps and 4 dp padding: one row on a 411 dp screen (the S25) after the 8 dp margins. */
        const val TOOLBAR_DP = 10 * TOOL_DP + 8
        const val FADE_IN_MS = 120L
        const val FADE_OUT_MS = 250L
        const val TAIL = 400

        val LOCKED_FLAGS = WindowManager.LayoutParams.FLAG_NOT_FOCUSABLE or WindowManager.LayoutParams.FLAG_NOT_TOUCHABLE or
            WindowManager.LayoutParams.FLAG_LAYOUT_IN_SCREEN or WindowManager.LayoutParams.FLAG_HARDWARE_ACCELERATED
        val EDIT_FLAGS = WindowManager.LayoutParams.FLAG_NOT_FOCUSABLE or WindowManager.LayoutParams.FLAG_LAYOUT_IN_SCREEN or
            WindowManager.LayoutParams.FLAG_HARDWARE_ACCELERATED
    }
}
