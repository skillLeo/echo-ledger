package com.echoledger.mobile.core

import android.view.WindowManager
import java.util.concurrent.CopyOnWriteArrayList
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow

/**
 * EchoLedger's floating windows in screenshots and screen shares (since v1.8.1; the owner's decisions of 2.0.5 in
 * docs/PLAN_CALL_CHOICE.md, of 2.1 in docs/PLAN_BUGS_PILL.md, MOM-02, and of 2026-12-19 in docs/PLAN_CALL_ASSISTANT.md,
 * D2 and CA-A4: private by default in every call, one switch per window).
 *
 * - The recording controls (the pill and its menu), the after-call card, its bar and the start banner never carry
 *   FLAG_SECURE: they show in every screenshot and screen share, and never stop a screenshot.
 * - Each window with live words ([LiveWindow]: the captions, the Live Assist card, Live Translate's box with its grip, dot
 *   and toolbar) starts Private ([captureHidden]) and has its own switch in its header to make it Visible. A choice
 *   lasts until that window closes or its call ends ([closed]); the next one starts Private again. Private means:
 *   - Android 15 and later ([detectsShares]): FLAG_SECURE only while Android's screen-recording
 *     callback reports a share or recording ([shared], [com.echoledger.mobile.overlay.ShareWatch]), cleared when it ends,
 *     so the person's own screenshots work during a call. The callback counts only the app's visible activities, never
 *     its overlay windows (AOSP ScreenRecordingCallbackController.uidHasRecordedActivity; measured on the S25,
 *     docs/SCREEN_SHARE_MATRIX.md), so the hidden windows are also marked content-sensitive
 *     ([com.echoledger.mobile.overlay.PrivateWindows]), which asks Android's own screen-share protection to leave them out
 *     of a share it does not tell the app about, without touching screenshots.
 *   - Android 14 and older: nothing reports a share, so a Private window carries the flag while it is open and the
 *     captions say screenshots are blocked ([blocksScreenshots]).
 * - Private is never hidden from the person: a window keeps its words on their own screen in a share ([textVisible]
 *   follows only their own Hide); FLAG_SECURE leaves it out of what is captured.
 * - The person's own Hide EchoLedger windows (the pill's menu, the Quick Settings tile) shrinks every floating window to
 *   a grey dot until they show them again; it lasts the session only.
 *
 * Nothing is kept between processes: a new process starts every window Private, so the first frame of any window is
 * already left out of a share. Public APIs only; nothing here hides EchoLedger from other software.
 *
 * Safe from any thread: changes are made under one lock and listeners are told in order, on the thread that made the
 * change.
 */
object ShareGuard {
    /** Android reports screen shares and recordings to the app: the screen-recording callback, Android 15 and later. */
    fun detectsShares(sdk: Int = platform()): Boolean = sdk >= 35

    /**
     * The first value of the retired switch Hide EchoLedger's live words (2.0.5 to 2026-12-19; on where Android reports
     * shares), still read from older settings files. The windows themselves start Private ([captureHidden]).
     */
    fun defaultHideLive(sdk: Int = platform()): Boolean = detectsShares(sdk)

    /**
     * Whether a floating window carries FLAG_SECURE: one with live words, while it is hidden from screen shares and
     * recordings ([hideLive]) and, where Android reports shares ([detects]), only while it reports one ([shared]).
     */
    fun secureWindow(liveWords: Boolean, hideLive: Boolean, shared: Boolean, detects: Boolean): Boolean =
        liveWords && hideLive && (shared || !detects)

    /** Screenshots are blocked while a hidden window is open: Android 14 and older (the captions' note). */
    fun blocksScreenshots(hideLive: Boolean, detects: Boolean): Boolean = hideLive && !detects

    /**
     * Whether a Private window may say "Private · only you can see this". On Android 14 and older a Private window carries
     * FLAG_SECURE whenever it is open (measured on the S25, docs/SCREEN_SHARE_MATRIX.md). From Android 15 it relies on the
     * share callback and Android's own screen-share protection, not yet measured for a whole-screen Meet share or the
     * phone's own recorder (docs/MANUAL_QA.md, M1 and M2): until then it says "Private · not yet checked on this phone".
     */
    fun privateClaimChecked(sdk: Int = platform()): Boolean = !detectsShares(sdk)

    /** The Android version the rules above follow (tests of the pure rules pick one). */
    internal fun platform(): Int = platformForTest ?: android.os.Build.VERSION.SDK_INT

    @Volatile
    private var platformForTest: Int? = null

    /** A floating window's [flags] with FLAG_SECURE set or cleared for [secure]; every other flag stays as it is. */
    fun windowFlags(flags: Int, secure: Boolean): Int = if (secure) {
        flags or WindowManager.LayoutParams.FLAG_SECURE
    } else {
        flags and WindowManager.LayoutParams.FLAG_SECURE.inv()
    }

    private val lock = Any()
    private val _captureHidden = MutableStateFlow(LiveWindow.ALL)
    private val _shared = MutableStateFlow(false)
    private val _hiddenByUser = MutableStateFlow(false)
    private val _textVisible = MutableStateFlow(true)
    private val _liveSecure = MutableStateFlow(emptySet<LiveWindow>())
    private val listeners = CopyOnWriteArrayList<(Boolean) -> Unit>()
    private val hiddenListeners = CopyOnWriteArrayList<(Set<LiveWindow>) -> Unit>()
    private val liveSecureListeners = CopyOnWriteArrayList<(Set<LiveWindow>) -> Unit>()

    /** The Private windows, left out of screen shares and recordings; every one until the person makes one Visible. */
    val captureHidden: StateFlow<Set<LiveWindow>> = _captureHidden.asStateFlow()

    /** Whether [window] is Private now. */
    fun hides(window: LiveWindow): Boolean = window in _captureHidden.value

    /** The windows that carry FLAG_SECURE now ([secureWindow]). */
    val liveSecure: StateFlow<Set<LiveWindow>> = _liveSecure.asStateFlow()

    /** Whether [window]'s windows carry FLAG_SECURE now. */
    fun secure(window: LiveWindow): Boolean = window in _liveSecure.value

    /** Android reported the app in a screen share or recording (Android 15+, its own screens only). */
    val shared: StateFlow<Boolean> = _shared.asStateFlow()

    /** The person hid every floating window (the grey dot). Starts false in every process. */
    val hiddenByUser: StateFlow<Boolean> = _hiddenByUser.asStateFlow()

    /**
     * Whether the live-words windows show their words on the person's screen now: always, unless they hid the windows
     * themselves. Hidden from screen shares and recordings never hides them from the person.
     */
    val textVisible: StateFlow<Boolean> = _textVisible.asStateFlow()

    /** Makes [window] Private ([hide]) or Visible. */
    fun setCaptureHidden(window: LiveWindow, hide: Boolean) = change {
        _captureHidden.value = if (hide) _captureHidden.value + window else _captureHidden.value - window
    }

    /** The switch in [window]'s header: Private becomes Visible and back. One step, so taps never mix. */
    fun toggleCapture(window: LiveWindow) = change {
        val now = _captureHidden.value
        _captureHidden.value = if (window in now) now - window else now + window
    }

    /** [window] closed, or its call ended: its choice ends with it, and it opens Private next time. */
    fun closed(window: LiveWindow) = setCaptureHidden(window, true)

    fun setShared(shared: Boolean) = change { _shared.value = shared }

    fun setHidden(hidden: Boolean) = change { _hiddenByUser.value = hidden }

    /** Hides the windows, or shows them again (the tile); returns whether they are hidden now. One step, so taps never mix. */
    fun toggleHidden(): Boolean {
        var hidden = false
        change {
            hidden = !_hiddenByUser.value
            _hiddenByUser.value = hidden
        }
        return hidden
    }

    /** Calls [listener] with [textVisible] now and on every change; returns how to stop. For views that are not Compose. */
    fun observe(listener: (Boolean) -> Unit): () -> Unit {
        synchronized(lock) {
            listeners += listener
            listener(_textVisible.value)
        }
        return { listeners -= listener }
    }

    /** Calls [listener] with [captureHidden] now and on every change; returns how to stop (content sensitivity, the boxes). */
    fun observeCaptureHidden(listener: (Set<LiveWindow>) -> Unit): () -> Unit {
        synchronized(lock) {
            hiddenListeners += listener
            listener(_captureHidden.value)
        }
        return { hiddenListeners -= listener }
    }

    /** Calls [listener] with [liveSecure] now and on every change; returns how to stop (the live-words windows' flag). */
    fun observeLiveSecure(listener: (Set<LiveWindow>) -> Unit): () -> Unit {
        synchronized(lock) {
            liveSecureListeners += listener
            listener(_liveSecure.value)
        }
        return { liveSecureListeners -= listener }
    }

    /** Applies [block] and tells the listeners what changed, all under the lock, so no thread sees a stale result. */
    private inline fun change(block: () -> Unit) {
        synchronized(lock) {
            val before = _captureHidden.value
            block()
            val hidden = _captureHidden.value
            if (hidden != before) hiddenListeners.forEach { it(hidden) }
            val detects = detectsShares()
            val secure = hidden.filterTo(mutableSetOf()) {
                secureWindow(liveWords = true, hideLive = true, shared = _shared.value, detects = detects)
            }
            if (secure != _liveSecure.value) {
                _liveSecure.value = secure
                liveSecureListeners.forEach { it(secure) }
            }
            val visible = !_hiddenByUser.value
            if (visible != _textVisible.value) {
                _textVisible.value = visible
                listeners.forEach { it(visible) }
            }
        }
    }

    /**
     * Back to a new process's state (tests), on Android's own version or, for the pure rules, on [platform]. Secure-flag
     * listeners stay: the floating windows' own ones are registered once per process (PrivateWindows), and a test stops
     * the ones it added.
     */
    internal fun resetForTest(platform: Int? = null) {
        synchronized(lock) {
            platformForTest = platform
            listeners.clear()
            _shared.value = false
            _hiddenByUser.value = false
            _textVisible.value = true
        }
        change { _captureHidden.value = LiveWindow.ALL }
    }
}
