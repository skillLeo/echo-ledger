package com.echoledger.mobile.overlay

import android.animation.Animator
import android.animation.AnimatorListenerAdapter
import android.animation.ValueAnimator
import android.content.Context
import android.graphics.PixelFormat
import android.os.Build
import android.os.Handler
import android.os.Looper
import android.provider.Settings
import android.view.Gravity
import android.view.View
import android.view.WindowInsets
import android.view.WindowManager
import android.view.animation.DecelerateInterpolator
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.gestures.detectDragGestures
import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.SideEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.derivedStateOf
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.platform.ComposeView
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontFamily
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.lifecycle.setViewTreeLifecycleOwner
import androidx.savedstate.setViewTreeSavedStateRegistryOwner
import com.echoledger.mobile.core.LiveWindow
import com.echoledger.mobile.core.ShareGuard
import com.echoledger.mobile.data.CaptionStyle
import com.echoledger.mobile.madad.CallActions
import com.echoledger.mobile.madad.CallLook
import com.echoledger.mobile.madad.CallTheme
import com.echoledger.mobile.madad.agreed.cardOnScreen
import com.echoledger.mobile.madad.call.BubbleWindow
import com.echoledger.mobile.madad.call.CallBubble
import com.echoledger.mobile.madad.call.CallBubbleBody
import com.echoledger.mobile.madad.call.NoChecks
import com.echoledger.mobile.madad.call.followed
import com.echoledger.mobile.recording.CaptureLog
import com.echoledger.mobile.recording.PillEvent
import com.echoledger.mobile.recording.PillState
import com.echoledger.mobile.recording.RecordingService
import com.echoledger.mobile.ui.DarkColors
import com.echoledger.mobile.ui.Radius
import com.echoledger.mobile.ui.v2.components.ShareCapture
import com.echoledger.mobile.ui.v2.components.ShareCaptureButton
import com.echoledger.mobile.ui.v2.components.ShareCaptureLine
import com.echoledger.mobile.ui.v2.components.shareCaptureBorder
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.launch

/** One caption line: who spoke ("Me", "Client", "Speaker") and what was said. */
data class CaptionLine(val speaker: String, val text: String)

/**
 * The live captions of the recording in progress: final lines and the line still being heard, and a notice in their
 * place; [calm] draws it muted ("Connecting…", captions unavailable right now), not as a warning.
 */
data class CaptionFeed(
    val lines: List<CaptionLine> = emptyList(),
    val partial: CaptionLine? = null,
    val notice: String? = null,
    val calm: Boolean = false,
    /** With [notice]: live captions refused for the plan (API 2.0.0-ch), so the panel offers See plans. */
    val seePlans: SeePlans? = null,
    /** Why this call has no checks, once and above everything: the lines that come push it out of sight. */
    val noChecks: String? = null
) {
    /** What stands above the lines. */
    val above: Int get() = listOfNotNull(noChecks, notice, seePlans.takeIf { notice != null }).size

    /** [notice] in place of the one shown; See plans only with the refusal for the plan it comes with. */
    fun noticed(notice: String?, calm: Boolean, seePlans: SeePlans? = null) = copy(notice = notice, calm = calm, seePlans = seePlans)
}

/** See plans beside live captions refused for the plan: [plan] is the key of the plan that has them (null: none named). */
data class SeePlans(val plan: String?)

private val GLASS = Color(0xFF1E1F23)

/**
 * A touchable overlay window that takes no keyboard: the base of the recording controls, their More menu and the
 * captions (only the question who a call is with is typed in, [CaptionPanel]). It opens, moves and closes through [PrivateWindows]: the recording controls and their menu never carry
 * FLAG_SECURE, the captions carry it as [com.echoledger.mobile.core.ShareGuard.liveSecure] says for them.
 */
private abstract class OverlayWindow(protected val context: Context, kind: FloatingWindow) {
    protected val wm: WindowManager = context.getSystemService(WindowManager::class.java)

    /** The window's root: a [WindowHost] around the ComposeView, or the [PillHost]. */
    protected var view: View? = null
    private var owner: OverlayOwner? = null
    protected val density = context.resources.displayMetrics.density
    protected val params = WindowManager.LayoutParams(
        WindowManager.LayoutParams.WRAP_CONTENT,
        WindowManager.LayoutParams.WRAP_CONTENT,
        WindowManager.LayoutParams.TYPE_APPLICATION_OVERLAY,
        kind.flags,
        PixelFormat.TRANSLUCENT
    ).apply {
        gravity = Gravity.TOP or Gravity.START
        title = kind.title
    }

    val showing: Boolean get() = view != null

    protected fun screenWidth(): Int = context.resources.displayMetrics.widthPixels

    protected fun screenHeight(): Int = context.resources.displayMetrics.heightPixels

    protected fun dp(value: Int): Int = (value * density).toInt()

    /**
     * The part of the screen the floating windows may use now ([PillFrame]): on Android 11 and later the window's bounds
     * less the system bars and the display cutout, whether they show or not (a bar that slides in never covers the pill);
     * before that, the display's size less a status bar of up to 48 dp.
     */
    protected fun screenFrame(): PillFrame {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
            val metrics = wm.currentWindowMetrics
            val b = metrics.bounds
            if (!b.isEmpty) {
                val bars = WindowInsets.Type.systemBars() or WindowInsets.Type.displayCutout()
                val i = metrics.windowInsets.getInsetsIgnoringVisibility(bars)
                return PillFrame.of(Sides(b.left, b.top, b.right, b.bottom), Sides(i.left, i.top, i.right, i.bottom))
            }
        }
        val metrics = context.resources.displayMetrics
        return PillFrame.of(Sides(0, 0, metrics.widthPixels, metrics.heightPixels), Sides(0, dp(OLD_STATUS_BAR_DP), 0, 0))
    }

    /**
     * Opens the window with [content]. Without a [host] a [WindowHost] is the window and hears a touch outside it
     * ([onOutside]); with one, the view [host] wraps around the ComposeView is the window and handles its own touches.
     */
    protected fun attach(content: @Composable () -> Unit, onOutside: () -> Unit = {}, host: ((ComposeView) -> View)? = null): Boolean {
        if (view != null) return true
        if (!Settings.canDrawOverlays(context)) return false
        val lifecycleOwner = OverlayOwner().also { it.start() }
        val compose = ComposeView(context).apply {
            setViewTreeLifecycleOwner(lifecycleOwner)
            setViewTreeSavedStateRegistryOwner(lifecycleOwner)
            setContent(content)
        }
        val root = host?.invoke(compose) ?: WindowHost(compose, lifecycleOwner, onOutside)
        // Compose looks for its owners from the window's root, so a host around the ComposeView carries them too.
        root.setViewTreeLifecycleOwner(lifecycleOwner)
        root.setViewTreeSavedStateRegistryOwner(lifecycleOwner)
        root.addOnLayoutChangeListener { v, _, _, _, _, _, _, _, _ -> onSized(v) }
        if (!PrivateWindows.add(wm, root, params)) {
            lifecycleOwner.stop()
            return false
        }
        view = root
        owner = lifecycleOwner
        return true
    }

    protected open fun onSized(v: View) = Unit

    protected fun move(x: Int, y: Int) {
        params.x = x
        params.y = y
        view?.let { PrivateWindows.update(wm, it, params) }
    }

    /** Puts the window at [x] from the side [gravity] names and [y] from the top; nothing is sent when nothing changes. */
    protected fun put(gravity: Int, x: Int, y: Int) {
        if (params.gravity == gravity && params.x == x && params.y == y) return
        params.gravity = gravity
        params.x = x
        params.y = y
        view?.let { PrivateWindows.update(wm, it, params) }
    }

    /** Whether the screen point ([x], [y]) falls on this window, as it is on the screen now. */
    fun contains(x: Float, y: Float): Boolean {
        val v = view ?: return false
        val at = IntArray(2)
        v.getLocationOnScreen(at)
        return PillPlacement.inside(x, y, at[0], at[1], v.width, v.height)
    }

    open fun hide() {
        view?.let { PrivateWindows.remove(wm, it) }
        owner?.stop()
        view = null
        owner = null
    }
}

/**
 * The recording controls (since v1.3, replacing the old click-through "Listening" bubble; internally "the pill"): a small
 * pill ("● 02:14") on the right edge in the top part of the screen, away from a call screen's mute and end buttons.
 * Drag it anywhere on the screen clear of its bars and cutout ([PillFrame]): it follows the finger and glides to the
 * nearer edge, or the edge it is flung towards, and remembers where, upright and in landscape apart (PILL-08). Tap it
 * for the controls, or shrink it to a dot. It is anchored to its edge, so opening and closing grow and shrink it towards
 * the middle of the screen without a jump; open, and with its menu, it stays above the 80 % line ([PillPlacement.arrange]).
 * The v2 pill's More menu has its own window beside it. A pill whose recording has gone closes by itself after three
 * seconds ([PillWatchdog]). Nothing in it takes the keyboard.
 */
class ControlPill internal constructor(
    context: Context,
    private val state: StateFlow<PillState>,
    private val onEvent: (PillEvent) -> Unit,
    /** The pill was dropped: its edge, and its height as a share of the screen's, upright or in [landscape]. */
    private val onMoved: (edge: String, yFraction: Float, landscape: Boolean) -> Unit,
    edge: String,
    /** Its height upright, and in landscape. */
    yFraction: Float,
    yFractionLandscape: Float = yFraction,
    /** The v2 pill (`ui_v2.recording_controls`, decided at the recording's start; since 2.0.0-a). */
    private val v2: Boolean = false,
    /** Whether a recording is under way, and whether one is being saved: the watchdog asks once a second. */
    private val recording: () -> Boolean = { RecordingService.isRecording },
    private val saving: () -> Boolean = { RecordingService.isSaving },
    /** The part of the screen it may use; null: the screen's own, less its bars and cutout (tests give their own). */
    private val frame: (() -> PillFrame)? = null
) {
    private val main = Handler(Looper.getMainLooper())
    private val window = PillWindow(context, PillEdge.of(edge), yFraction, yFractionLandscape)
    private val menu = MenuWindow(context)

    fun show() = window.open()

    /** Closes the pill and its menu; safe to call again, and [show] opens them again. */
    fun hide() = window.hide()

    /** Keeps the pill below [bottomPx] (the caption panel's lower edge) while the panel is open; null lets it go back. */
    fun avoid(bottomPx: Int?) = window.avoid(bottomPx)

    /** The pill's window is on the screen (tests). */
    internal val showing: Boolean get() = window.showing

    /** The More menu's window is on the screen (tests). */
    internal val menuShowing: Boolean get() = menu.showing

    private inner class PillWindow(
        context: Context,
        private var edge: PillEdge,
        private var uprightY: Float,
        private var landscapeY: Float
    ) : OverlayWindow(context, FloatingWindow.RECORDING_CONTROLS),
        PillHost.Drag {
        private var avoidBelow: Int? = null
        private var host: PillHost? = null
        private var glide: ValueAnimator? = null

        /** Follows the state and Hide EchoLedger windows for the More menu while the pill is open (not from composition). */
        private var watch: CoroutineScope? = null
        private var fromX = 0
        private var fromY = 0

        /** The frame a drag began in: read once, not at every move. */
        private var dragFrame: PillFrame? = null
        private val watchdog = PillWatchdog()
        private val looks = object : Runnable {
            override fun run() {
                if (!showing) return
                if (watchdog.check(recording(), saving())) {
                    CaptureLog.add(context, "pill", "closed: no recording for ${PillWatchdog.MISSES} s")
                    hide()
                } else {
                    main.postDelayed(this, PillWatchdog.EVERY_MS)
                }
            }
        }

        /** The edge the pill rests on, for the menu beside it. */
        val side: PillEdge get() = edge

        private val busy: Boolean get() = host?.dragging == true || glide != null

        /** The part of the screen the pill and its menu use now. */
        fun frameNow(): PillFrame = frame?.invoke() ?: screenFrame()

        fun open() {
            if (!showing) {
                // Anchored to its edge before the first frame: it opens where it was left, with no move after.
                place()
                val opened = attach(
                    { PillContent() },
                    host = { compose ->
                        PillHost(context, drag = this, onOutside = ::outside, onConfiguration = ::rotated).also {
                            it.addView(compose)
                            host = it
                        }
                    }
                )
                if (!opened) {
                    host = null
                    return
                }
                watchdog.reset()
                main.removeCallbacks(looks)
                main.postDelayed(looks, PillWatchdog.EVERY_MS)
                watchState()
            }
            if (!busy) place()
            follow(state.value, ShareGuard.hiddenByUser.value)
        }

        /**
         * The More menu's window opens and closes as the state says, from the main thread and never from inside the pill's
         * composition: a window added or removed while Compose applies a frame may leave the pill's own recomposition behind.
         */
        private fun watchState() {
            watch?.cancel()
            watch = CoroutineScope(SupervisorJob() + Dispatchers.Main.immediate).also { scope ->
                scope.launch { state.collect { follow(it, ShareGuard.hiddenByUser.value) } }
                scope.launch { ShareGuard.hiddenByUser.collect { follow(state.value, it) } }
            }
        }

        override fun hide() {
            watch?.cancel()
            watch = null
            main.removeCallbacks(looks)
            stopGlide()
            menu.hide()
            super.hide()
            host = null
        }

        fun avoid(bottomPx: Int?) {
            avoidBelow = bottomPx
            if (busy) return // the drop or the glide's end places it with the panel in mind
            place()
            if (menu.showing) menu.place()
        }

        private fun margin() = dp(8)

        /** The height kept for [frame]'s orientation: a move in landscape leaves the upright place as it was. */
        private fun yFraction(frame: PillFrame) = if (frame.landscape) landscapeY else uprightY

        /**
         * Where the pill's top and its menu go in [frame]: from where it rests (where it was left, under the caption panel
         * while that is open), its height now and the menu's ([menuHeight], null while it is closed).
         */
        fun arrangement(frame: PillFrame, menuHeight: Int?): PillPlace = PillPlacement.arrange(
            frame,
            PillPlacement.restingTop(frame, yFraction(frame), margin(), avoidBelow),
            view?.height ?: 0,
            menuHeight,
            margin(),
            dp(MENU_GAP_DP)
        )

        /** Anchored to its edge, its top where [arrangement] says: never a drag's or glide's business. */
        fun place() {
            val frame = frameNow()
            val anchor = PillPlacement.anchored(edge, frame, margin())
            put(anchor.gravity, anchor.x, arrangement(frame, if (menu.showing) menu.height else null).pillTop)
        }

        /** Placed again unless a drag or a glide has it: the drop or the glide's end places it. */
        fun settle() {
            if (!busy) place()
        }

        /** The pill grew or shrank (it is anchored, so it stays put unless the line under it says otherwise): the menu follows. */
        override fun onSized(v: View) {
            settle()
            if (menu.showing) menu.place()
        }

        /** The screen turned or changed size: the pill and its menu go back to their edge, at the height kept for it. */
        private fun rotated() {
            main.post {
                if (!showing || host?.dragging == true) return@post
                stopGlide()
                place()
                if (menu.showing) menu.place()
            }
        }

        /** A touch outside the pill closes its controls, unless it lands in the pill's own More menu. */
        private fun outside(x: Float, y: Float) {
            if (menu.showing && menu.contains(x, y)) return
            onEvent(PillEvent.CloseMenu)
        }

        /** The More menu shows while the v2 pill is open with More on, and not while it is dragged or hidden. */
        fun follow(s: PillState, hidden: Boolean) {
            val wanted = v2 && !hidden && showing && host?.dragging != true && s.mode == PillState.Mode.MENU && s.more
            when {
                wanted -> menu.open()

                menu.showing -> {
                    menu.hide()
                    // A pill raised for its menu goes back to where it rests.
                    if (showing) settle()
                }
            }
        }

        // ---- the drag (PillHost): from the left with absolute x while it moves, then a glide to an edge ---------------

        override fun onDragStart() {
            stopGlide()
            menu.hide()
            if (state.value.more) onEvent(PillEvent.CloseMore)
            val width = view?.width ?: return
            val frame = frameNow().also { dragFrame = it }
            val anchoredRight = (params.gravity and Gravity.HORIZONTAL_GRAVITY_MASK) == Gravity.RIGHT
            fromX = PillPlacement.leftOf(if (anchoredRight) PillEdge.RIGHT else PillEdge.LEFT, params.x, width, frame)
            fromY = params.y
            put(Gravity.TOP or Gravity.LEFT, fromX, fromY)
        }

        override fun onDrag(dx: Float, dy: Float) {
            val v = view ?: return
            val frame = dragFrame ?: frameNow().also { dragFrame = it }
            val (x, y) = PillPlacement.dragged(fromX, fromY, dx, dy, v.width, v.height, frame)
            put(Gravity.TOP or Gravity.LEFT, x, y)
        }

        override fun onDrop(velocityX: Float, velocityY: Float) {
            val frame = dragFrame ?: frameNow()
            dragFrame = null
            val width = view?.width ?: return
            edge = PillPlacement.edge(params.x, width, frame, velocityX, PillPlacement.FLING_DP_PER_S * density)
            val height = PillPlacement.fraction(params.y, frame, margin())
            if (frame.landscape) landscapeY = height else uprightY = height
            onMoved(edge.wire, height, frame.landscape)
            // The glide ends exactly where the edge's anchor holds the pill, so there is no jump at its end.
            glideTo(PillPlacement.restingLeft(edge, width, frame, margin()), arrangement(frame, null).pillTop)
            follow(state.value, ShareGuard.hiddenByUser.value)
        }

        /**
         * About 200 ms, slowing down, to the edge; then anchored to that edge at the same place. ValueAnimator follows the
         * system's animator scale; with animations off (Remove animations) the pill goes there at once.
         */
        private fun glideTo(x: Int, y: Int) {
            stopGlide()
            if (!animated()) {
                place()
                return
            }
            val startX = params.x
            val startY = params.y
            glide = ValueAnimator.ofFloat(0f, 1f).apply {
                duration = PillPlacement.GLIDE_MS
                interpolator = DecelerateInterpolator()
                addUpdateListener {
                    val f = it.animatedValue as Float
                    put(Gravity.TOP or Gravity.LEFT, PillPlacement.step(startX, x, f), PillPlacement.step(startY, y, f))
                }
                addListener(object : AnimatorListenerAdapter() {
                    override fun onAnimationEnd(animation: Animator) {
                        if (glide !== animation) return // stopped: a new drag or the pill closing took over
                        glide = null
                        place()
                    }
                })
                start()
            }
        }

        /** Animations are on: neither the animator nor the phone's own setting (Remove animations, Animator duration scale) is off. */
        private fun animated(): Boolean = ValueAnimator.areAnimatorsEnabled() &&
            Settings.Global.getFloat(context.contentResolver, Settings.Global.ANIMATOR_DURATION_SCALE, 1f) != 0f

        private fun stopGlide() {
            val running = glide ?: return
            glide = null
            running.cancel()
        }

        @Composable
        private fun PillContent() {
            val s by state.collectAsState()
            // The pill stays on the person's screen (Private only leaves it out of screen shares, D2): only their own Hide
            // EchoLedger windows makes it a plain grey dot, no clock, language or buttons, until a tap shows them again.
            val private = ShareGuard.hiddenByUser.collectAsState().value
            // A drag belongs to the window (PillHost); the classic pill and its toolbar's header take a tap here.
            val tap = Modifier.pointerInput(Unit) { detectTapGestures(onTap = { onEvent(PillEvent.Tap) }) }
            if (private && s.mode != PillState.Mode.HIDDEN) {
                PrivateDot(onShow = { ShareGuard.setHidden(false) })
                return
            }
            if (v2) {
                // Its own clock for the Undo countdown ("Undo · 4 s"), ticking only while there is one: a pill that ticks
                // all the time recomposes four times a second for nothing.
                val discarding = s.discarding
                val now by androidx.compose.runtime.produceState(System.currentTimeMillis(), discarding) {
                    value = System.currentTimeMillis()
                    while (discarding) {
                        kotlinx.coroutines.delay(V2_TICK_MS)
                        value = System.currentTimeMillis()
                    }
                }
                com.echoledger.mobile.ui.v2.shell.OverlayLook(com.echoledger.mobile.ui.v2.shell.overlaySettings(context)) {
                    val pillPrivate = LiveWindow.PILL in ShareGuard.captureHidden.collectAsState().value
                    val namesCaller = com.echoledger.mobile.recording.RunningCall.namesCaller.collectAsState().value
                    com.echoledger.mobile.ui.v2.live.V2RecordingPill(
                        if (namesCaller) s else s.copy(who = null),
                        now,
                        title = null,
                        onEvent = onEvent,
                        share = ShareCapture(pillPrivate, LiveWindow.PILL) { ShareGuard.toggleCapture(LiveWindow.PILL) }
                    )
                }
                return
            }
            // The classic design's pill has the same Private or Visible switch (D2, CA-A4).
            val pillPrivate = LiveWindow.PILL in ShareGuard.captureHidden.collectAsState().value
            val share = ShareCapture(pillPrivate, LiveWindow.PILL) { ShareGuard.toggleCapture(LiveWindow.PILL) }
            when (s.mode) {
                PillState.Mode.HIDDEN -> Unit
                PillState.Mode.DOT -> PillDot(s, onOpen = { onEvent(PillEvent.Tap) }, share = share)
                PillState.Mode.PILL -> PillView(s, tap, onEvent, share = share)
                PillState.Mode.MENU -> PillToolbar(s, header = tap, onEvent = onEvent, share = share)
            }
        }
    }

    /**
     * The v2 pill's More menu (PILL-08): its own window, on the pill's edge, under the pill when it fits there, else over
     * it, else under the pill raised for it; never under the status bar, never past the 80 % line (a call screen's answer
     * and hang-up buttons) and never taller than its room (it scrolls past that). A touch outside it, but not on the
     * pill, closes it; the pill's own buttons (More among them) keep working while it is open.
     */
    private inner class MenuWindow(context: Context) : OverlayWindow(context, FloatingWindow.PILL_MENU) {
        /** The most the menu may grow to, and its widest (px). */
        private val most = mutableIntStateOf(0)
        private val widest = mutableIntStateOf(0)

        /** Its height as last measured; 0 before. */
        val height: Int get() = view?.height ?: 0

        fun open() {
            if (showing) {
                place()
                return
            }
            place()
            attach(
                { MenuContent() },
                host = { compose ->
                    // Shown once it is measured and placed: never a frame in the wrong place.
                    PillHost(context, drag = null, onOutside = ::outside).apply {
                        addView(compose)
                        visibility = View.INVISIBLE
                    }
                }
            )
        }

        fun place() {
            val frame = window.frameNow()
            val m = window.arrangement(frame, height).menu ?: return
            most.intValue = m.maxHeight
            widest.intValue = (frame.width - 2 * dp(8)).coerceAtLeast(0)
            val anchor = PillPlacement.anchored(window.side, frame, dp(8))
            put(anchor.gravity, anchor.x, m.y)
        }

        /** Measured: the pill rises if the menu needs the room under it, then the menu takes its place. */
        override fun onSized(v: View) {
            window.settle()
            place()
            if (v.visibility != View.VISIBLE) v.post { if (view === v) v.visibility = View.VISIBLE }
        }

        private fun outside(x: Float, y: Float) {
            if (window.contains(x, y)) return
            onEvent(PillEvent.CloseMore)
        }

        @Composable
        private fun MenuContent() {
            val s by state.collectAsState()
            val widest = (widest.intValue / density).dp
            val tallest = (most.intValue / density).dp
            com.echoledger.mobile.ui.v2.shell.OverlayLook(com.echoledger.mobile.ui.v2.shell.overlaySettings(context)) {
                Box(Modifier.widthIn(max = widest).heightIn(max = tallest)) {
                    com.echoledger.mobile.ui.v2.live.V2PillMenu(state = s, onEvent = onEvent)
                }
            }
        }
    }
}

/**
 * Live captions (since v1.3): a compact panel, at most 30 % of the screen high, that scrolls (with "Jump to latest"
 * when you scroll back), moves by its title bar and closes with its own ×. Closing it never stops the recording.
 */
class CaptionPanel(
    context: Context,
    private val feed: StateFlow<CaptionFeed>,
    private val language: StateFlow<PillState>,
    style: CaptionStyle,
    private val onClose: () -> Unit,
    private val onNextLanguage: () -> Unit,
    private val onMoved: (bottomPx: Int) -> Unit
) {
    private val window = PanelWindow(context)

    /** With the call window switched on (madad): a call with checks is shown in place of the captions of before. */
    internal var call: CallBubble? = null

    /** The caption style (B4): text size, compact (no speaker labels) and speaker colours. */
    private val style = style.sanitized()

    fun show() = window.open()

    fun hide() = window.hide()

    val showing: Boolean get() = window.showing

    private inner class PanelWindow(context: Context) : OverlayWindow(context, FloatingWindow.CAPTIONS) {
        fun open() {
            if (showing) return
            params.width = smallWidth()
            attach({ PanelContent() })
            (view as? WindowHost)?.onBack = { call?.people?.close() }
            move((screenWidth() - params.width) / 2, dp(48))
        }

        /** The keyboard is this window's only while a name is looked for in it. Else it stays with the call's app. */
        private fun keyboard(on: Boolean) {
            val none = WindowManager.LayoutParams.FLAG_NOT_FOCUSABLE
            val flags = if (on) params.flags and none.inv() else params.flags or none
            if (flags == params.flags) return
            params.flags = flags
            params.softInputMode =
                if (on) WindowManager.LayoutParams.SOFT_INPUT_ADJUST_RESIZE else WindowManager.LayoutParams.SOFT_INPUT_ADJUST_UNSPECIFIED
            view?.let { PrivateWindows.update(wm, it, params) }
        }

        override fun onSized(v: View) = moved(v)

        private fun smallWidth() = dp(style.panelWidthDp((screenWidth() / density).toInt()))

        /** The call's own screen, over everything, or the small window again where it was. */
        private var full by mutableStateOf(false)
        private var small = 0 to 0

        private fun size(whole: Boolean) {
            if (whole == full) return
            full = whole
            if (whole) small = params.x to params.y
            // Between the system's bars, also after the phone is turned.
            params.width = if (whole) WindowManager.LayoutParams.MATCH_PARENT else smallWidth()
            params.height = if (whole) WindowManager.LayoutParams.MATCH_PARENT else WindowManager.LayoutParams.WRAP_CONTENT
            if (whole) move(0, 0) else move(small.first, small.second)
        }

        /** The recording controls make room for the small window. The whole screen has its own. */
        private fun moved(v: View) = onMoved(if (full) 0 else params.y + v.height)

        fun dragBy(dx: Float, dy: Float) {
            val maxY = screenHeight() - (view?.height ?: 0) - dp(24)
            move(params.x + dx.toInt(), (params.y + dy.toInt()).coerceIn(dp(24), maxOf(dp(24), maxY)))
            view?.let(::moved)
        }

        /** The call with its checks, when there is one to show. */
        @Composable
        private fun Call(share: ShareCapture): Boolean {
            val bubble = call ?: return false
            val checked = bubble.calls.collectAsState().value ?: return false
            // A record that takes no words shows none: the captions of before have them.
            if (checked.noChecks.collectAsState().value == NoChecks.NOT_HERE) return false
            val controls = language.collectAsState()
            // Read apart from the clock, or the whole call would be drawn again each second.
            val stopArmed by remember { derivedStateOf { controls.value.stopArmedTicks != null } }
            CallTheme(bubble.language(), dark = true) {
                val now = followed(checked)
                val card = cardOnScreen(checked.card, now, CallLook.words.code)
                val scope = rememberCoroutineScope()
                val actions = remember(checked, card) {
                    // The whole screen would stand over the share sheet.
                    val send = { scope.launch { if (checked.card?.send() == true) size(false) } }
                    CallActions(
                        send = checked::send,
                        back = { size(false) },
                        languages = onNextLanguage,
                        mark = bubble.mark,
                        pause = { bubble.tap(PillEvent.TogglePause) },
                        resume = { bubble.tap(PillEvent.TogglePause) },
                        stop = { bubble.tap(PillEvent.Stop) },
                        sendCard = if (card?.canGo == true) ({ send() }) else null,
                        card = card
                    )
                }
                CallBubbleBody(
                    now,
                    bubble,
                    actions,
                    BubbleWindow(
                        full,
                        (screenHeight() * 0.26f / density).dp,
                        share.hidden,
                        share,
                        { controls.value.elapsedMs },
                        stopArmed,
                        ::dragBy,
                        ::size,
                        onClose,
                        ::keyboard
                    )
                )
            }
            return true
        }

        @Composable
        private fun PanelContent() {
            // Hidden by the person (Hide EchoLedger windows): the captions are not drawn at all (the grey dot stays).
            // Private, they still show here: only what is captured leaves them out.
            if (!ShareGuard.textVisible.collectAsState().value) {
                // An empty window over the whole screen would take every touch from the call's app.
                SideEffect { size(false) }
                return
            }
            val f by feed.collectAsState()
            val s by language.collectAsState()
            val hidden = LiveWindow.CAPTIONS in ShareGuard.captureHidden.collectAsState().value
            val noScreenshots = ShareGuard.blocksScreenshots(hidden, ShareGuard.detectsShares())
            val share = ShareCapture(hidden, LiveWindow.CAPTIONS) { ShareGuard.toggleCapture(LiveWindow.CAPTIONS) }
            if (Call(share)) return
            SideEffect { size(false) }
            CaptionPanelBody(
                f,
                s.language,
                style,
                (screenHeight() * 0.30f / density).dp,
                noScreenshots,
                ::dragBy,
                onNextLanguage,
                onClose,
                share = share,
                // Only when the person taps it: Plan, with the upgrade at the plan that has live captions.
                onSeePlans = { plan -> com.echoledger.mobile.ui.v2.assist.openUpgrade(context, plan) }
            )
        }
    }
}

/**
 * The caption bubble's content: its title row (drag, language, the Private or Visible switch, close), the screenshots
 * line when [noScreenshots], then the notice or a hint, then the lines, at most [maxHeight] tall, following the newest
 * line until the person scrolls back, and at the bottom the line that says who can see it ([share], CA-A4: green with the
 * quiet hairline border while Private, the warning colour with a tinted one while Visible). Without [share] (a picture of the
 * bubble alone) the title row has no switch and the border is the plain one.
 */
@Composable
internal fun CaptionPanelBody(
    f: CaptionFeed,
    language: String,
    style: CaptionStyle,
    maxHeight: androidx.compose.ui.unit.Dp,
    noScreenshots: Boolean,
    dragBy: (Float, Float) -> Unit,
    onNextLanguage: () -> Unit,
    onClose: () -> Unit,
    share: ShareCapture? = null,
    /** See plans beside live captions refused for the plan ([CaptionFeed.seePlans]): the plan's key, or null. */
    onSeePlans: (String?) -> Unit = {}
) {
    val list = rememberLazyListState()
    val atEnd by remember { derivedStateOf { !list.canScrollForward } }
    val follow = remember { mutableStateOf(true) }
    val count = f.lines.size + (if (f.partial != null) 1 else 0)
    LaunchedEffect(count, f.partial?.text) { if (follow.value && count > 0) list.scrollToItem(f.above + count - 1) }
    LaunchedEffect(atEnd) { follow.value = atEnd }
    Column(
        Modifier
            .fillMaxWidth()
            .heightIn(max = maxHeight)
            .background(GLASS.copy(alpha = 0.95f), RoundedCornerShape(Radius.lg))
            .then(
                if (share != null) {
                    Modifier.shareCaptureBorder(share.hidden, RoundedCornerShape(Radius.lg))
                } else {
                    Modifier.border(1.dp, DarkColors.border, RoundedCornerShape(Radius.lg))
                }
            )
    ) {
        Row(
            Modifier
                .fillMaxWidth()
                .pointerInput(Unit) {
                    detectDragGestures { change, amount ->
                        change.consume()
                        dragBy(amount.x, amount.y)
                    }
                }
                .padding(start = 14.dp, end = 4.dp, top = 4.dp),
            verticalAlignment = Alignment.CenterVertically,
            horizontalArrangement = Arrangement.spacedBy(8.dp)
        ) {
            Text(
                androidx.compose.ui.res.stringResource(com.echoledger.mobile.R.string.v2_cap_panel_title),
                color = DarkColors.textMuted,
                fontSize = 12.sp,
                modifier = Modifier.weight(1f)
            )
            val changeLanguage = androidx.compose.ui.res.stringResource(com.echoledger.mobile.R.string.v2_cap_panel_language)
            Text(
                language,
                color = DarkColors.text,
                fontSize = 12.sp,
                fontWeight = FontWeight.SemiBold,
                modifier = Modifier
                    .border(1.dp, DarkColors.border, RoundedCornerShape(12.dp))
                    .clickable(role = Role.Button, onClickLabel = changeLanguage) { onNextLanguage() }
                    .padding(horizontal = 10.dp, vertical = 4.dp)
            )
            if (share != null) ShareCaptureButton(share)
            val closeCaptions = androidx.compose.ui.res.stringResource(com.echoledger.mobile.R.string.v2_cap_panel_close)
            Text(
                "×",
                color = DarkColors.text,
                fontSize = 22.sp,
                modifier = Modifier
                    .size(44.dp)
                    .clickable(role = Role.Button, onClickLabel = closeCaptions) { onClose() }
                    .padding(top = 6.dp),
                textAlign = androidx.compose.ui.text.style.TextAlign.Center
            )
        }
        // Android 14 and older, Private: this window blocks screenshots while it is open (MOM-02).
        if (noScreenshots) {
            Text(
                androidx.compose.ui.res.stringResource(com.echoledger.mobile.R.string.cc_captions_no_screenshots),
                color = DarkColors.textMuted,
                fontSize = 12.sp,
                modifier = Modifier.padding(start = 14.dp, end = 14.dp, bottom = 4.dp)
            )
        }
        val waitingWords = androidx.compose.ui.res.stringResource(com.echoledger.mobile.R.string.v2_cap_panel_empty)
        Box(Modifier.weight(1f, fill = false)) {
            LazyColumn(state = list, modifier = Modifier.fillMaxWidth().padding(start = 14.dp, end = 14.dp, bottom = 10.dp)) {
                f.noChecks?.let { why ->
                    item { Text(why, Modifier.padding(bottom = 4.dp), color = DarkColors.textMuted, fontSize = 13.sp) }
                }
                f.notice?.let { notice ->
                    // A calm notice ("Connecting…", unavailable for now) is muted; one the person must act on, a warning.
                    item { Text(notice, color = if (f.calm) DarkColors.textMuted else DarkColors.warning, fontSize = 13.sp) }
                    f.seePlans?.let { ask ->
                        item {
                            Text(
                                androidx.compose.ui.res.stringResource(com.echoledger.mobile.R.string.v2_cap_see_plans),
                                color = DarkColors.text,
                                fontSize = 13.sp,
                                fontWeight = FontWeight.SemiBold,
                                modifier = Modifier
                                    .padding(top = 8.dp)
                                    .border(1.dp, DarkColors.border, RoundedCornerShape(12.dp))
                                    .clickable(role = Role.Button) { onSeePlans(ask.plan) }
                                    .padding(horizontal = 12.dp, vertical = 6.dp)
                            )
                        }
                    }
                }
                if (f.lines.isEmpty() && f.partial == null && f.notice == null) {
                    item { Text(waitingWords, color = DarkColors.textMuted, fontSize = 13.sp) }
                }
                val shown =
                    bubbleLines(f.lines.map { it.speaker to it.text }, f.partial?.let { it.speaker to it.text }, style.compact)
                items(shown) { CaptionText(it, style) }
            }
            if (!atEnd && count > 0) {
                Text(
                    androidx.compose.ui.res.stringResource(com.echoledger.mobile.R.string.v2_cap_panel_latest),
                    color = DarkColors.text,
                    fontSize = 12.sp,
                    fontWeight = FontWeight.SemiBold,
                    modifier = Modifier
                        .align(Alignment.BottomEnd)
                        .padding(10.dp)
                        .background(GLASS, RoundedCornerShape(12.dp))
                        .border(1.dp, DarkColors.border, RoundedCornerShape(12.dp))
                        .clickable(role = Role.Button) { follow.value = true }
                        .padding(horizontal = 10.dp, vertical = 6.dp)
                )
                LaunchedEffect(follow.value) { if (follow.value && count > 0) list.animateScrollToItem(f.above + count - 1) }
            }
        }
        // CA-A4: the line at the bottom says who can see the captions.
        if (share != null) {
            ShareCaptureLine(share.hidden, Modifier.padding(start = 14.dp, end = 14.dp, bottom = 8.dp), window = share.window)
        }
    }
}

@Composable
private fun CaptionText(line: BubbleLine, style: CaptionStyle) {
    Text(
        line.text,
        color = if (line.client) bubbleColour(style.clientColor, DarkColors.client) else bubbleColour(style.meColor, DarkColors.text),
        fontSize = style.textSp.sp,
        fontWeight = if (line.partial) FontWeight.Normal else FontWeight.Medium,
        modifier = Modifier.padding(vertical = 3.dp).widthIn(max = 420.dp)
    )
}

/** How often the v2 pill reads the clock for its Undo countdown. */
private const val V2_TICK_MS = 250L

/** The gap between the pill and its More menu. */
private const val MENU_GAP_DP = 8

/** Before Android 11 the status bar is not asked: the pill keeps under one this tall, as it did. */
private const val OLD_STATUS_BAR_DP = 48
