package com.echoledger.mobile.overlay

import android.content.Context
import android.graphics.PixelFormat
import android.os.Build
import android.provider.Settings
import android.view.Gravity
import android.view.WindowInsets
import android.view.WindowManager
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.remember
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.ComposeView
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.unit.dp
import androidx.lifecycle.setViewTreeLifecycleOwner
import androidx.savedstate.setViewTreeSavedStateRegistryOwner
import com.echoledger.mobile.assist.AssistHub
import com.echoledger.mobile.core.LiveWindow
import com.echoledger.mobile.core.ShareGuard
import com.echoledger.mobile.ui.v2.assist.AssistAdapter
import com.echoledger.mobile.ui.v2.assist.V2AssistHost
import com.echoledger.mobile.ui.v2.components.ShareCapture
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.collectLatest
import kotlinx.coroutines.launch

/**
 * The Live Assist card over other apps while this phone's session runs. It reaches the screen only through
 * [PrivateWindows], so it is a black box in a screen share while it is Private (each session starts so; the switch in
 * its bar makes it Visible until the session ends, CA-A4), like the other live-words windows
 * ([com.echoledger.mobile.core.ShareGuard]), and still shows on the person's screen; while they hide EchoLedger's windows
 * it is the grey dot. It never reads another app's screen by itself: screen help (V23-28) takes one picture only on a
 * press of Look at screen, with Android's own dialog each time. After the call it stays while it holds screen help's
 * answers, until the person closes it.
 */
internal object AssistCardWindow {
    private var view: ReportKeys? = null

    /** Counts Back presses and focus losses while a report is open; the card closes its report on each new count. */
    private val closeReport = kotlinx.coroutines.flow.MutableStateFlow(0)

    /** How many times the card was asked to close its report (tests). */
    internal val reportCloses: kotlinx.coroutines.flow.StateFlow<Int> get() = closeReport
    private var owner: OverlayOwner? = null
    private var windowManager: WindowManager? = null
    private var params: WindowManager.LayoutParams? = null

    /** The adapter on screen (tests). */
    var showing: AssistAdapter? = null
        private set

    /** The session the card's Private or Visible choice was made in: a choice never carries into another session. */
    private var chosenFor: AssistAdapter? = null

    /** The session running now, as [follow] last heard. */
    private var running: AssistAdapter? = null

    /** The session whose card is off the screen for a picture ([hideForShot]) until [backFromShot]. */
    private var away: AssistAdapter? = null

    /** The session that just ended, while its card says so ([ENDED_VISIBLE_MS]). */
    private var ending: AssistAdapter? = null

    /** An ended session whose card stays for its screen help answers, until its Close or another session's card. */
    private var stays: AssistAdapter? = null

    /**
     * Shows the card whenever this phone's session starts and takes it away a moment after it ends; runs for the
     * process ([scope] on the main thread).
     */
    fun follow(context: Context, scope: CoroutineScope) = follow(context, scope, AssistHub.active)

    /** [follow] for the sessions [sessions] reports (tests drive their own). */
    internal fun follow(context: Context, scope: CoroutineScope, sessions: kotlinx.coroutines.flow.Flow<AssistAdapter?>) {
        val app = context.applicationContext
        scope.launch(Dispatchers.Main) {
            sessions.collectLatest { assist ->
                running = assist
                if (assist != null) {
                    show(app, assist)
                } else if (showing != null || away != null) {
                    // The session ended (its card on the screen, or away for a picture): its choice ends with it at
                    // once (CA-A4), so the card is Private again while "Live Assist ended" stays a moment, and the next
                    // session starts Private.
                    val ended = showing ?: away
                    val whose = AssistHub.whose
                    endSession()
                    ending = ended
                    try {
                        delay(ENDED_VISIBLE_MS)
                    } finally {
                        if (ending === ended) ending = null
                    }
                    // Its person has signed out meanwhile ([personLeft]): it doesn't come back for whoever is here now.
                    if (AssistHub.whose != whose) return@collectLatest
                    // Screen help's answers of the call stay on the card, with Copy all, until the person closes it;
                    // a card away for a picture then comes back with them once the picture is taken.
                    if (ended != null && keepsAnswers(app, ended)) {
                        stays = ended
                        if (showing == null && away !== ended) show(app, ended)
                    } else if (showing == null || showing === ended) {
                        hide()
                    }
                }
            }
        }
    }

    /** Screen help's flag (`ca_screen_help`, V23-28), as the server last said. */
    private fun screenHelp(app: Context): Boolean = flag(app, com.echoledger.mobile.ui.v2.shell.UiFlags.SCREEN_HELP)

    private fun flag(app: Context, name: String): Boolean =
        (app as? com.echoledger.mobile.EchoLedgerApp)?.graph?.liveSettings?.value?.uiFlags?.get(name) == true

    /** The ended session [adapter] had screen help answers: the card stays for them until its Close. */
    private suspend fun keepsAnswers(app: Context, adapter: AssistAdapter?): Boolean = adapter != null &&
        screenHelp(app) &&
        runCatching { adapter.snapshot().any { it is com.echoledger.mobile.ui.v2.assist.AssistMessage.ScreenAnswered } }.getOrDefault(false)

    /** Shows the card for [adapter]; false without the overlay permission (the session goes on, the app shows it). */
    fun show(context: Context, adapter: AssistAdapter): Boolean {
        if (showing === adapter && view != null) return true
        if (adapter !== stays) stays = null
        // Another session (one that starts within the ended card's moment too) starts Private.
        if (adapter !== chosenFor) {
            ShareGuard.closed(LiveWindow.ASSIST)
            chosenFor = adapter
        }
        hide()
        val app = context.applicationContext
        if (!Settings.canDrawOverlays(app)) return false
        val wm = app.getSystemService(WindowManager::class.java) ?: return false
        val lifecycleOwner = OverlayOwner().also { it.start() }
        val root = ReportKeys(app) { closeReport.value += 1 }.apply {
            setViewTreeLifecycleOwner(lifecycleOwner)
            setViewTreeSavedStateRegistryOwner(lifecycleOwner)
        }
        val compose = ComposeView(app).apply {
            setViewTreeLifecycleOwner(lifecycleOwner)
            setViewTreeSavedStateRegistryOwner(lifecycleOwner)
            setContent {
                if (!ShareGuard.textVisible.collectAsState().value) {
                    PrivateDot(onShow = { ShareGuard.setHidden(false) })
                    return@setContent
                }
                val hidden = LiveWindow.ASSIST in ShareGuard.captureHidden.collectAsState().value
                // The recording under the card, each second: read only by the header's time.
                val recording = com.echoledger.mobile.recording.RecordingService.live.collectAsState()
                val namesCaller = com.echoledger.mobile.recording.RunningCall.namesCaller.collectAsState()
                val flags = (app as? com.echoledger.mobile.EchoLedgerApp)?.graph?.liveSettings?.collectAsState()?.value
                // The window's own room, read again when the screen turns or changes size.
                val config = LocalConfiguration.current
                val tallest = remember(config) { room(app, wm) }
                com.echoledger.mobile.ui.v2.shell.OverlayLook(com.echoledger.mobile.ui.v2.shell.overlaySettings(app)) {
                    V2AssistHost(
                        adapter,
                        // Under the window's room less its top margin and as much below, so the window is never
                        // taller than the room under its top and the card's answer scrolls within it.
                        Modifier
                            .widthIn(max = MAX_WIDTH_DP.dp)
                            .heightIn(max = tallest.dp)
                            .padding(horizontal = 12.dp),
                        onReporting = { open ->
                            root.reportOpen = open
                            keyboard(open)
                        },
                        closeReport = closeReport.collectAsState().value,
                        share = ShareCapture(hidden, LiveWindow.ASSIST) { ShareGuard.toggleCapture(LiveWindow.ASSIST) },
                        // Collected, so the card follows a flag that changes while it shows.
                        cardV2 = com.echoledger.mobile.ui.v2.shell.UiFlags.cardV2(flags?.uiFlags.orEmpty()),
                        screenHelp = screenHelp(app),
                        // From the answer on (a ringing call has no time yet).
                        call = {
                            recording.value.takeIf { it.active && !it.waitingForAnswer }?.let {
                                com.echoledger.mobile.ui.v2.assist.CardCall(it.elapsedMs, it.who.takeIf { namesCaller.value }, it.source)
                            }
                        },
                        // After the call, Close on screen help's answers: the card goes (a newer session's card stays).
                        onClose = {
                            if (showing === adapter && AssistHub.active.value !== adapter) {
                                stays = null
                                hide()
                            }
                        }
                    )
                }
            }
        }
        root.addView(compose)
        val layout = WindowManager.LayoutParams(
            WindowManager.LayoutParams.WRAP_CONTENT,
            WindowManager.LayoutParams.WRAP_CONTENT,
            WindowManager.LayoutParams.TYPE_APPLICATION_OVERLAY,
            FloatingWindow.ASSIST_CARD.flags,
            PixelFormat.TRANSLUCENT
        ).apply {
            gravity = Gravity.TOP or Gravity.CENTER_HORIZONTAL
            y = (TOP_MARGIN_DP * app.resources.displayMetrics.density).toInt()
            title = FloatingWindow.ASSIST_CARD.title
        }
        if (!PrivateWindows.add(wm, root, layout)) {
            lifecycleOwner.stop()
            return false
        }
        view = root
        owner = lifecycleOwner
        windowManager = wm
        params = layout
        showing = adapter
        return true
    }

    /** The person signs out, or somebody else signs in over them: nothing of their card stays, whether its session runs or not. */
    fun personLeft() {
        running = null
        away = null
        ending = null
        stays = null
        endSession()
        hide()
    }

    /** The session ended: the card's Private or Visible choice ends with it. */
    internal fun endSession() {
        ShareGuard.closed(LiveWindow.ASSIST)
        chosenFor = null
    }

    /**
     * Only while a report on a suggestion is open does the card take the keyboard (for its note); otherwise it never
     * does, so typing in the call app underneath is never taken away.
     */
    internal fun keyboard(on: Boolean) {
        val v = view ?: return
        val wm = windowManager ?: return
        val p = params ?: return
        val flags = keyboardFlags(p.flags, on)
        if (flags == p.flags) return
        p.flags = flags
        PrivateWindows.update(wm, v, p)
    }

    /**
     * [flags] with the keyboard allowed ([on]) or not. While allowed, the card also hears a touch outside it
     * (FLAG_WATCH_OUTSIDE_TOUCH, as ACTION_OUTSIDE): a focusable window keeps the focus when the call app below is
     * tapped (FLAG_NOT_TOUCH_MODAL), so that touch, not a focus change, is what closes the report and gives the call
     * app its keyboard back.
     */
    internal fun keyboardFlags(flags: Int, on: Boolean): Int = if (on) {
        (flags and WindowManager.LayoutParams.FLAG_NOT_FOCUSABLE.inv()) or WindowManager.LayoutParams.FLAG_WATCH_OUTSIDE_TOUCH
    } else {
        (flags or WindowManager.LayoutParams.FLAG_NOT_FOCUSABLE) and WindowManager.LayoutParams.FLAG_WATCH_OUTSIDE_TOUCH.inv()
    }

    /** The card off the screen for a picture; the session it showed, for [backFromShot] (null: none showed). */
    fun hideForShot(): AssistAdapter? {
        val was = showing ?: return null
        hide()
        away = was
        return was
    }

    /**
     * After the picture, [adapter]'s card comes back: while its session runs, while its end shows, or while its screen
     * help answers keep it (a session that ended while its card was away too).
     */
    fun backFromShot(context: Context, adapter: AssistAdapter) {
        if (away === adapter) away = null
        val back = adapter === running || adapter === AssistHub.active.value || adapter === ending || adapter === stays
        if (back) show(context, adapter)
    }

    /** Removes the card; the session itself goes on until it is ended. */
    fun hide() {
        view?.let { v -> windowManager?.let { PrivateWindows.remove(it, v) } }
        owner?.stop()
        view = null
        owner = null
        windowManager = null
        params = null
        showing = null
    }

    /**
     * The tallest the card may be, in dp (pure): the window's height less the system bars and the display cutout, less
     * the card's top margin and as much below; never below zero.
     */
    internal fun maxHeightDp(heightPx: Int, topBarsPx: Int, bottomBarsPx: Int, density: Float): Int =
        ((heightPx - topBarsPx - bottomBarsPx) / density - 2 * TOP_MARGIN_DP).toInt().coerceAtLeast(0)

    /**
     * [maxHeightDp] for the card's window now: on Android 11 and later its own metrics (the room it has, whatever the
     * app's window is doing: split screen, a pop-up view), with its bars whether they show or not; before that, the
     * display's height less a status bar of up to 48 dp, as the pill takes it.
     */
    private fun room(app: Context, wm: WindowManager): Int {
        val density = app.resources.displayMetrics.density
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
            val metrics = wm.currentWindowMetrics
            if (!metrics.bounds.isEmpty) {
                val types = WindowInsets.Type.systemBars() or WindowInsets.Type.displayCutout()
                val bars = metrics.windowInsets.getInsetsIgnoringVisibility(types)
                return maxHeightDp(metrics.bounds.height(), bars.top, bars.bottom, density)
            }
        }
        return maxHeightDp(app.resources.displayMetrics.heightPixels, (OLD_STATUS_BAR_DP * density).toInt(), 0, density)
    }

    /** How long "Live Assist ended" stays before the card goes. */
    const val ENDED_VISIBLE_MS = 4_000L
    private const val TOP_MARGIN_DP = 48
    private const val MAX_WIDTH_DP = 420
    private const val OLD_STATUS_BAR_DP = 48
}

/**
 * The card window's root: while a report on a suggestion is open ([reportOpen]), and so the window has the keyboard,
 * Back closes the report instead of reaching the call app, and so does a touch outside the card (ACTION_OUTSIDE: the
 * call app underneath; the window watches for it only then). Losing focus once it had it (the home screen, another
 * window taking focus) closes it too, as a backup. [onClose] asks the card to close it.
 */
internal class ReportKeys(context: Context, private val onClose: () -> Unit) : android.widget.FrameLayout(context) {
    var reportOpen: Boolean = false
        set(value) {
            field = value
            if (!value) hadFocus = false
        }
    private var hadFocus = false

    override fun dispatchKeyEvent(event: android.view.KeyEvent): Boolean {
        if (reportOpen && event.keyCode == android.view.KeyEvent.KEYCODE_BACK) {
            if (event.action == android.view.KeyEvent.ACTION_UP && !event.isCanceled) onClose()
            return true
        }
        return super.dispatchKeyEvent(event)
    }

    override fun dispatchTouchEvent(ev: android.view.MotionEvent): Boolean {
        if (ev.actionMasked == android.view.MotionEvent.ACTION_OUTSIDE) {
            if (reportOpen) onClose()
            return true
        }
        // Before the window's own check, which drops a tap that came through another app's window without a word.
        com.echoledger.mobile.ui.DroppedTapNotice.onWindowTouch(context, ev)
        return super.dispatchTouchEvent(ev)
    }

    override fun onWindowFocusChanged(hasWindowFocus: Boolean) {
        super.onWindowFocusChanged(hasWindowFocus)
        if (!reportOpen) return
        if (hasWindowFocus) {
            hadFocus = true
        } else if (hadFocus) {
            hadFocus = false
            onClose()
        }
    }
}
