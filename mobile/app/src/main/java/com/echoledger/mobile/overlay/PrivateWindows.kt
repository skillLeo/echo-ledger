package com.echoledger.mobile.overlay

import android.os.Build
import android.os.Handler
import android.os.Looper
import android.view.View
import android.view.WindowManager
import androidx.annotation.RequiresApi
import com.echoledger.mobile.core.LiveWindow
import com.echoledger.mobile.core.ShareGuard

/**
 * The one way EchoLedger's floating windows reach the screen (since v1.8.1): the recording controls, captions, the
 * after-call card, the Live Assist card and Live Translate's box, grip dot and toolbar are added, changed and removed
 * here. The after-call card, its bar and the start banner never carry FLAG_SECURE, so they show in screenshots and
 * screen shares and never stop a screenshot. The recording pill (and its menu) and the windows with live words
 * ([FloatingWindow.live]: the captions, Live Assist, Live Translate) carry it as [ShareGuard.liveSecure] says for their
 * own [LiveWindow] (2.1, MOM-02, and CA-A4's switch per window since 2026-12-19, D2 for the pill): while it is Private,
 * from Android 15 only while Android reports a screen share or recording. Every later change keeps the flag right, and a
 * change of a choice or of the share reaches the windows already open at once.
 *
 * From Android 15 a Private live-words window is also marked content-sensitive, which asks Android's own screen-share
 * protection to leave it out of a share or recording, also one its callback never reports (a meeting app sharing the
 * screen over our overlays); screenshots are not affected. Neither ever hides it from the person's own screen.
 *
 * Every window drops taps that come through another app's window on top of it (tapjacking).
 *
 * Every window also holds [ShareWatch] while it is open, from before it is added, so a share already running gives a
 * new live-words window its flag from the first frame. Each window's [LiveWindow] is reported open and closed
 * ([ShareGuard.opened], [ShareGuard.gone]: the account's switch never changes a window that is open), and a flag Android
 * refused is reported ([ShareGuard.failed]) until Try again ([ShareGuard.retry]) sets it. Main thread only; a change
 * made on another thread is posted to it.
 */
internal object PrivateWindows {
    private class Open(val wm: WindowManager, val view: View, val params: WindowManager.LayoutParams, val follows: Set<LiveWindow>)

    private val open = ArrayList<Open>()
    private val main by lazy { Handler(Looper.getMainLooper()) }
    private var following = false

    /**
     * Whose choice the window titled [title] follows: its own [LiveWindow], none for the windows that always show, and
     * every one for an unknown window (the safe side: hidden while any is).
     */
    private fun follows(title: CharSequence?): Set<LiveWindow> =
        FloatingWindow.entries.firstOrNull { it.title == title?.toString() }?.let { setOfNotNull(it.live) } ?: LiveWindow.ALL

    private fun secure(follows: Set<LiveWindow>) = follows.any { ShareGuard.secure(it) }

    /** Adds [view] as a floating window with [params]; false when Android refused it (no overlay permission). */
    fun add(wm: WindowManager, view: View, params: WindowManager.LayoutParams): Boolean {
        follow()
        val live = follows(params.title)
        // Listening first: a share already running decides the flag of the very first frame.
        ShareWatch.acquire(view.context)
        params.flags = ShareGuard.windowFlags(params.flags, secure(live))
        sensitivity(view, live)
        // A floating window sits over other apps: a tap that came through another app's window on top of it (a
        // tapjacking overlay) is dropped, as the app's screens and dialogs drop it (ui/BiometricLock.kt). EchoLedger's
        // own windows never count as another app's.
        view.filterTouchesWhenObscured = true
        if (runCatching { wm.addView(view, params) }.isFailure) {
            ShareWatch.release(view.context)
            return false
        }
        open += Open(wm, view, params, live)
        live.singleOrNull()?.let { ShareGuard.opened(it) }
        return true
    }

    /** Applies [params] (moved, resized, new flags) to an open window, with the secure flag the setting asks for. */
    fun update(wm: WindowManager, view: View, params: WindowManager.LayoutParams) {
        val known = open.firstOrNull { it.view === view }
        val live = known?.follows ?: follows(params.title)
        val secure = secure(live)
        params.flags = ShareGuard.windowFlags(params.flags, secure)
        val applied = runCatching { wm.updateViewLayout(view, params) }.isSuccess
        // Only a window that is open here says whether its flag held (one already removed has nothing to hold).
        if (known != null) held(live, secure, applied)
    }

    /** Removes a window [add] opened; nothing happens for one it does not know. */
    fun remove(wm: WindowManager, view: View) {
        val index = open.indexOfFirst { it.view === view }
        if (index < 0) return
        val gone = open.removeAt(index)
        runCatching { wm.removeView(view) }
        ShareWatch.release(view.context)
        gone.follows.singleOrNull()?.let { ShareGuard.gone(it) }
    }

    /** How many floating windows are open (tests). */
    internal val count: Int get() = open.size

    /** From Android 15: a live-words window is content-sensitive while it is Private; every other window never is. */
    private fun sensitivity(view: View, follows: Set<LiveWindow>) {
        if (Build.VERSION.SDK_INT >= 35) markSensitive(view, follows.any { ShareGuard.hides(it) })
    }

    @RequiresApi(35)
    private fun markSensitive(view: View, sensitive: Boolean) {
        val wanted = if (sensitive) View.CONTENT_SENSITIVITY_SENSITIVE else View.CONTENT_SENSITIVITY_AUTO
        if (view.contentSensitivity != wanted) view.contentSensitivity = wanted
    }

    /**
     * A choice or the share changed: the open live-words windows get the flag set or cleared now. [again]: Try again,
     * so each secure window is set once more even where its flags look right.
     */
    private fun apply(again: Boolean = false) {
        open.toList().forEach { w ->
            sensitivity(w.view, w.follows)
            val secure = secure(w.follows)
            val flags = ShareGuard.windowFlags(w.params.flags, secure)
            if (flags != w.params.flags || (again && secure)) {
                w.params.flags = flags
                held(w.follows, secure, runCatching { w.wm.updateViewLayout(w.view, w.params) }.isSuccess)
            }
        }
    }

    /** Whether a window's flag holds: one that should be secure and that Android refused is reported ([ShareGuard.failed]). */
    private fun held(follows: Set<LiveWindow>, secure: Boolean, applied: Boolean) {
        val window = follows.singleOrNull() ?: return
        val failed = secure && !applied
        if (failed != (window in ShareGuard.failed.value)) ShareGuard.setFailed(window, failed)
    }

    /**
     * Listens to the choices and the share once per process: on the main thread at once, from elsewhere through the main
     * queue.
     */
    private fun follow() {
        if (following) return
        following = true
        val onChange: (Set<LiveWindow>) -> Unit = {
            if (Looper.myLooper() == Looper.getMainLooper()) apply() else main.post(::apply)
        }
        ShareGuard.observeCaptureHidden(onChange)
        ShareGuard.observeLiveSecure(onChange)
        ShareGuard.onRetry { if (Looper.myLooper() == Looper.getMainLooper()) apply(again = true) else main.post { apply(again = true) } }
    }
}

/**
 * Each of EchoLedger's floating windows: its title (as `adb shell dumpsys window` lists it, next to SECURE), its flags
 * before FLAG_SECURE, and the live-words window whose choice it follows ([live]; none: it always shows, and only the
 * others can get the flag, as [ShareGuard.liveSecure] says). Live Translate's box uses [TranslateOverlay.EDIT_FLAGS]
 * while it is being moved.
 */
internal enum class FloatingWindow(val title: String, val flags: Int, val live: LiveWindow?) {
    /** The recording pill (D2 replaces I-02: Private in a call, with its own 🔒 switch). */
    RECORDING_CONTROLS("EchoLedger recording controls", TOUCHABLE, live = LiveWindow.PILL),

    /** The recording pill's More menu (PILL-08): its own window beside the pill, following the pill's choice. */
    PILL_MENU("EchoLedger recording menu", TOUCHABLE, live = LiveWindow.PILL),
    CAPTIONS("EchoLedger captions", TOUCHABLE, live = LiveWindow.CAPTIONS),
    AFTER_CALL_CARD(
        "EchoLedger after-call card",
        WindowManager.LayoutParams.FLAG_NOT_FOCUSABLE or WindowManager.LayoutParams.FLAG_NOT_TOUCH_MODAL or
            WindowManager.LayoutParams.FLAG_LAYOUT_IN_SCREEN,
        live = null
    ),

    /** The optional small bar after a call (v2.1 UX-13): it always shows, like the card it stands in for. */
    AFTER_CALL_BAR(
        "EchoLedger after-call bar",
        WindowManager.LayoutParams.FLAG_NOT_FOCUSABLE or WindowManager.LayoutParams.FLAG_NOT_TOUCH_MODAL or
            WindowManager.LayoutParams.FLAG_LAYOUT_IN_SCREEN,
        live = null
    ),

    /** "Recording this call · Don't record" at the start of a call (2.0.5): it always shows, like the pill. */
    START_BANNER(
        "EchoLedger start banner",
        WindowManager.LayoutParams.FLAG_NOT_FOCUSABLE or WindowManager.LayoutParams.FLAG_NOT_TOUCH_MODAL or
            WindowManager.LayoutParams.FLAG_LAYOUT_IN_SCREEN,
        live = null
    ),
    LIVE_TRANSLATE("EchoLedger Live Translate", TranslateOverlay.LOCKED_FLAGS, live = LiveWindow.TRANSLATE),

    /**
     * This phone's Live Assist card: touchable; touches outside go to the call underneath. It takes the keyboard only
     * while a report on a suggestion is open ([AssistCardWindow.keyboard]).
     */
    ASSIST_CARD(
        "EchoLedger Live Assist card",
        WindowManager.LayoutParams.FLAG_NOT_FOCUSABLE or WindowManager.LayoutParams.FLAG_NOT_TOUCH_MODAL or
            WindowManager.LayoutParams.FLAG_LAYOUT_IN_SCREEN,
        live = LiveWindow.ASSIST
    ),
    LIVE_TRANSLATE_GRIP(
        "EchoLedger Live Translate grip",
        WindowManager.LayoutParams.FLAG_NOT_FOCUSABLE or WindowManager.LayoutParams.FLAG_LAYOUT_IN_SCREEN,
        live = LiveWindow.TRANSLATE
    ),
    LIVE_TRANSLATE_TOOLBAR("EchoLedger Live Translate toolbar", TOUCHABLE, live = LiveWindow.TRANSLATE),

    /** Only while the floating windows are hidden: the grey dot that shows them again, where the grip sits. */
    LIVE_TRANSLATE_DOT(
        "EchoLedger Live Translate hidden dot",
        WindowManager.LayoutParams.FLAG_NOT_FOCUSABLE or WindowManager.LayoutParams.FLAG_LAYOUT_IN_SCREEN,
        live = LiveWindow.TRANSLATE
    );

    /** Whether it shows live words (and so can carry FLAG_SECURE). */
    val liveWords: Boolean get() = live != null
}

/** Touchable, never takes the keyboard, and hears a tap outside (to close a menu). */
private const val TOUCHABLE = WindowManager.LayoutParams.FLAG_NOT_FOCUSABLE or WindowManager.LayoutParams.FLAG_LAYOUT_IN_SCREEN or
    WindowManager.LayoutParams.FLAG_WATCH_OUTSIDE_TOUCH
