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
 * - With `ca_privacy_v2` the account's "During calls, keep EchoLedger windows private" (V23-12, the desktop's V23-11;
 *   [PrivateCalls]) decides how the recording pill, the captions and the Assistant card ([CALL_WINDOWS]) start: only for
 *   a new call ([setAccountDefault]: a value that changes during a call waits until it ends, [setCall]; an open window
 *   keeps its state until it closes), and a window the person showed or hid keeps that choice until it closes
 *   ([chosen]). Live Translate always starts Private.
 *   A window the account made Private says so ([fromAccount]); one whose flag did not hold says that ([failed]).
 *
 * Nothing is kept between processes: a new process starts every window Private until the settings say otherwise, so
 * the first frame of any window is already left out of a share. Public APIs only; nothing here hides EchoLedger from other software.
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
     * phone's own recorder (docs/MANUAL_QA.md, M1 and M2): until then it says only "Private · Change", and Privacy & data,
     * which Change opens, says what isn't checked yet.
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
    private val _fromAccount = MutableStateFlow(emptySet<LiveWindow>())
    private val _failed = MutableStateFlow(emptySet<LiveWindow>())
    private val _inCall = MutableStateFlow(false)
    private val _openWindows = MutableStateFlow(emptySet<LiveWindow>())

    /** The windows the person showed or hid on themselves, until each closes. */
    private val chosen = mutableSetOf<LiveWindow>()

    /** How many floating windows of each [LiveWindow] are open now ([opened], [gone]). */
    private val open = mutableMapOf<LiveWindow, Int>()

    /** A call is being recorded ([setCall]); a voice note is not a call. */
    private var callSession = false

    /** The account's switch for the call now (or the next one) and whether the account keeps it; [wanted] waits for it. */
    private var accountDefault = true
    private var accountKept = false
    private var wanted: Pair<Boolean, Boolean>? = null

    private val retriers = CopyOnWriteArrayList<() -> Unit>()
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

    /** The windows the account's switch follows (V23-12): the recording pill, the captions and the Assistant card. */
    val CALL_WINDOWS: Set<LiveWindow> = setOf(LiveWindow.PILL, LiveWindow.CAPTIONS, LiveWindow.ASSIST)

    /**
     * The call windows whose state the account's switch set: while the account keeps it, each one the person has not
     * chosen on itself. A Private one says "Set for your account · Change".
     */
    val fromAccount: StateFlow<Set<LiveWindow>> = _fromAccount.asStateFlow()

    /** The windows whose FLAG_SECURE did not hold: "Couldn't keep this window private" until [retry] holds it. */
    val failed: StateFlow<Set<LiveWindow>> = _failed.asStateFlow()

    /** The windows open now (Privacy & data's rows: a window's switch works there while it is open). */
    val openWindows: StateFlow<Set<LiveWindow>> = _openWindows.asStateFlow()

    /** A call is being recorded ([setCall]): the account's switch, changed now, applies from the next call. */
    val inCall: StateFlow<Boolean> = _inCall.asStateFlow()

    /**
     * The account's switch ([private]) and whether the account keeps it ([kept]; false: `ca_privacy_v2` is off or the
     * server says nothing, and every window starts Private). Outside a call it applies at once to the call windows that
     * are neither open nor chosen (an open one takes it when it closes); during a call it waits until the call ends: a
     * call keeps the switch as it started.
     */
    fun setAccountDefault(private: Boolean, kept: Boolean) = change {
        wanted = private to kept
        adopt()
    }

    /** A floating window of [window] opened (PrivateWindows): a flag that did not hold before is asked again now. */
    fun opened(window: LiveWindow) = change {
        open[window] = (open[window] ?: 0) + 1
        _failed.value = _failed.value - window
    }

    /**
     * A call is being recorded ([on]) or no longer is (RecordingService, as its recording starts, changes and ends; a
     * voice note is not a call). Its end lets a waiting account value apply.
     */
    fun setCall(on: Boolean) = change {
        if (callSession != on) {
            callSession = on
            adopt()
        }
    }

    /** A floating window of [window] closed (PrivateWindows); the last call window to close takes a waiting value. */
    fun gone(window: LiveWindow) = change {
        val left = (open[window] ?: 0) - 1
        if (left > 0) {
            open[window] = left
        } else {
            open.remove(window)
            _failed.value = _failed.value - window
            // Outside a call a window that wasn't chosen takes the account's switch as it closes.
            if (!callSession && window in CALL_WINDOWS && window !in chosen) set(window, accountDefault)
        }
    }

    /** [window]'s flag did not hold ([failed]) or holds again. */
    fun setFailed(window: LiveWindow, failed: Boolean) = change {
        _failed.value = if (failed) _failed.value + window else _failed.value - window
    }

    /** Try again: the floating windows set their flag again ([onRetry]). */
    fun retry() = retriers.forEach { it() }

    /** Calls [retry] at each [retry] (PrivateWindows, once per process); returns how to stop. */
    fun onRetry(retry: () -> Unit): () -> Unit {
        retriers += retry
        return { retriers -= retry }
    }

    /** Under the lock: a waiting account value is taken outside a call, for the windows neither open nor chosen. */
    private fun adopt() {
        val next = wanted ?: return
        if (callSession) return
        wanted = null
        accountDefault = next.first
        accountKept = next.second
        val follow = CALL_WINDOWS.filterTo(mutableSetOf()) { it !in chosen && it !in open }
        _captureHidden.value = if (accountDefault) _captureHidden.value + follow else _captureHidden.value - follow
    }

    /** What [window] starts as: the account's switch for a call window, Private for Live Translate. */
    private fun startsHidden(window: LiveWindow) = window !in CALL_WINDOWS || accountDefault

    /** Makes [window] Private ([hide]) or Visible. */
    fun setCaptureHidden(window: LiveWindow, hide: Boolean) = change { set(window, hide) }

    private fun set(window: LiveWindow, hide: Boolean) {
        _captureHidden.value = if (hide) _captureHidden.value + window else _captureHidden.value - window
    }

    /** The switch in [window]'s header: Private becomes Visible and back. One step, so taps never mix. */
    fun toggleCapture(window: LiveWindow) = change {
        val now = _captureHidden.value
        _captureHidden.value = if (window in now) now - window else now + window
        chosen += window
    }

    /**
     * [window] closed, or its call ended: its choice ends with it, and it opens next time as it starts ([startsHidden]:
     * the account's switch for a call window, Private otherwise).
     */
    fun closed(window: LiveWindow) = change {
        chosen -= window
        _failed.value = _failed.value - window
        set(window, startsHidden(window))
        adopt()
    }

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
            _fromAccount.value = if (accountKept) CALL_WINDOWS - chosen else emptySet()
            _openWindows.value = open.keys.toSet()
            _inCall.value = callSession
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
            chosen.clear()
            open.clear()
            callSession = false
            accountDefault = true
            accountKept = false
            wanted = null
            _failed.value = emptySet()
        }
        change { _captureHidden.value = LiveWindow.ALL }
    }
}
