package com.echoledger.mobile.core

import android.view.WindowManager
import java.util.concurrent.CopyOnWriteArrayList
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow

/**
 * EchoLedger's floating windows in screenshots and screen shares (since v1.8.1; the owner's decisions of 2.0.5 in
 * docs/PLAN_CALL_CHOICE.md and of 2.1 in docs/PLAN_BUGS_PILL.md, MOM-02; words in docs/v2/copy/call-choice.md).
 *
 * - The recording controls (the pill and its menu), the after-call card, its bar and the start banner never carry
 *   FLAG_SECURE: they show in every screenshot and screen share, and never stop a screenshot.
 * - The windows with live words (captions, the Live Assist card, Live Translate's box, grip, dot and toolbar) follow
 *   Settings › Privacy & data › "Hide EchoLedger's live words in screen shares" ([hideLive]):
 *   - Android 15 and later ([detectsShares]; on by default): FLAG_SECURE only while Android's screen-recording callback
 *     reports a share or recording ([shared], [com.echoledger.mobile.overlay.ShareWatch]), cleared when it ends, so the
 *     person's own screenshots work during a call. The callback counts only the app's visible activities, never its
 *     overlay windows (AOSP ScreenRecordingCallbackController.uidHasRecordedActivity; measured on the S25,
 *     docs/SCREEN_SHARE_MATRIX.md), so the windows are also marked content-sensitive
 *     ([com.echoledger.mobile.overlay.PrivateWindows]), which asks Android's own screen-share protection to leave them out
 *     of a share it does not tell the app about, without touching screenshots.
 *   - Android 14 and older: nothing reports a share, so the switch alone decides and it is off by default ([defaultHideLive]).
 *     On, the windows carry the flag while they are open and the captions say screenshots are blocked
 *     ([blocksScreenshots]).
 * - While Android reports a share the live-words windows also hide their text ([textVisible]) while the setting is on.
 * - The person's own Hide EchoLedger windows (the pill's menu, the Quick Settings tile) shrinks every floating window to
 *   a grey dot until they show them again; it lasts the session only.
 *
 * The setting survives the process ([Memory], restored by EchoLedgerApp before any window or the tile can ask), so a
 * window opened before the settings store has loaded already has the right flag. Public APIs only; nothing here hides
 * EchoLedger from other software.
 *
 * Safe from any thread: changes are made under one lock and listeners are told in order, on the thread that made the
 * change.
 */
object ShareGuard {
    /** The live-words windows show their text: never while the person hid them, nor while shared with the setting on. */
    fun showsText(hideLive: Boolean, shared: Boolean, hiddenByUser: Boolean): Boolean = !hiddenByUser && !(shared && hideLive)

    /** Android reports screen shares and recordings to the app: the screen-recording callback, Android 15 and later. */
    fun detectsShares(sdk: Int = platform()): Boolean = sdk >= 35

    /**
     * The switch's first value: on where Android reports shares, so screenshots still work; off on Android 14 and older,
     * where on blocks screenshots while live words are open.
     */
    fun defaultHideLive(sdk: Int = platform()): Boolean = detectsShares(sdk)

    /**
     * Whether a floating window carries FLAG_SECURE: one with live words, while Hide live words is on and, where Android
     * reports shares ([detects]), only while it reports one ([shared]).
     */
    fun secureWindow(liveWords: Boolean, hideLive: Boolean, shared: Boolean, detects: Boolean): Boolean =
        liveWords && hideLive && (shared || !detects)

    /** Screenshots are blocked while live words are open: Android 14 and older with the switch on (the captions' note). */
    fun blocksScreenshots(hideLive: Boolean, detects: Boolean): Boolean = hideLive && !detects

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

    /** Where the setting is kept between processes. */
    interface Memory {
        fun read(): Saved?

        fun write(saved: Saved)
    }

    /** The setting as kept between processes: Hide EchoLedger's live words. */
    data class Saved(val hideLive: Boolean)

    private val lock = Any()
    private var memory: Memory? = null
    private val _hideLive = MutableStateFlow(defaultHideLive())
    private val _shared = MutableStateFlow(false)
    private val _hiddenByUser = MutableStateFlow(false)
    private val _textVisible = MutableStateFlow(true)
    private val _liveSecure = MutableStateFlow(false)
    private val listeners = CopyOnWriteArrayList<(Boolean) -> Unit>()
    private val secureListeners = CopyOnWriteArrayList<(Boolean) -> Unit>()
    private val liveSecureListeners = CopyOnWriteArrayList<(Boolean) -> Unit>()

    /** Hide EchoLedger's live words; [defaultHideLive] until it has been read. */
    val hideLive: StateFlow<Boolean> = _hideLive.asStateFlow()

    /** Whether the live-words windows carry FLAG_SECURE now ([secureWindow]). */
    val liveSecure: StateFlow<Boolean> = _liveSecure.asStateFlow()

    /** Android reported the app in a screen share or recording (Android 15+, its own screens only). */
    val shared: StateFlow<Boolean> = _shared.asStateFlow()

    /** The person hid every floating window (the grey dot). Starts false in every process. */
    val hiddenByUser: StateFlow<Boolean> = _hiddenByUser.asStateFlow()

    /** Whether the live-words windows show their text now ([showsText]). */
    val textVisible: StateFlow<Boolean> = _textVisible.asStateFlow()

    fun setHideLive(hide: Boolean) = change { _hideLive.value = hide }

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

    /**
     * At process start: the last saved setting ([defaultHideLive] when nothing was saved), the floating windows shown and
     * nothing in a screen share; every later change of the setting is saved to [memory].
     */
    fun restore(memory: Memory) {
        val saved = runCatching { memory.read() }.getOrNull()
        synchronized(lock) {
            this.memory = null
            change {
                _hideLive.value = saved?.hideLive ?: defaultHideLive()
                _hiddenByUser.value = false
                _shared.value = false
            }
            this.memory = memory
        }
    }

    /** Calls [listener] with [textVisible] now and on every change; returns how to stop. For views that are not Compose. */
    fun observe(listener: (Boolean) -> Unit): () -> Unit {
        synchronized(lock) {
            listeners += listener
            listener(_textVisible.value)
        }
        return { listeners -= listener }
    }

    /** Calls [listener] with [hideLive] now and on every change; returns how to stop (the windows' content sensitivity). */
    fun observeHideLive(listener: (Boolean) -> Unit): () -> Unit {
        synchronized(lock) {
            secureListeners += listener
            listener(_hideLive.value)
        }
        return { secureListeners -= listener }
    }

    /** Calls [listener] with [liveSecure] now and on every change; returns how to stop (the live-words windows' flag). */
    fun observeLiveSecure(listener: (Boolean) -> Unit): () -> Unit {
        synchronized(lock) {
            liveSecureListeners += listener
            listener(_liveSecure.value)
        }
        return { liveSecureListeners -= listener }
    }

    /** Applies [block] and tells the listeners what changed, all under the lock, so no thread sees a stale result. */
    private inline fun change(block: () -> Unit) {
        synchronized(lock) {
            val before = _hideLive.value
            block()
            val hide = _hideLive.value
            if (hide != before) {
                memory?.let { m -> runCatching { m.write(Saved(hide)) } }
                secureListeners.forEach { it(hide) }
            }
            val secure = secureWindow(liveWords = true, hideLive = hide, shared = _shared.value, detects = detectsShares())
            if (secure != _liveSecure.value) {
                _liveSecure.value = secure
                liveSecureListeners.forEach { it(secure) }
            }
            val visible = showsText(hide, _shared.value, _hiddenByUser.value)
            if (visible != _textVisible.value) {
                _textVisible.value = visible
                listeners.forEach { it(visible) }
            }
        }
    }

    /**
     * Back to the defaults (tests), on Android's own version or, for the pure rules, on [platform]. Secure-flag listeners
     * stay: the floating windows' own ones are registered once per process (PrivateWindows), and a test stops the ones it
     * added.
     */
    internal fun resetForTest(platform: Int? = null) {
        synchronized(lock) {
            platformForTest = platform
            memory = null
            listeners.clear()
            _shared.value = false
            _hiddenByUser.value = false
            _textVisible.value = true
        }
        setHideLive(defaultHideLive())
    }
}
