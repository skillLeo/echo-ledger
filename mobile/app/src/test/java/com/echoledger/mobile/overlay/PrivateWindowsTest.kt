package com.echoledger.mobile.overlay

import android.os.Looper
import android.view.MotionEvent
import android.view.View
import android.view.WindowManager
import android.view.WindowManager.LayoutParams.FLAG_SECURE
import androidx.compose.ui.semantics.SemanticsProperties
import com.echoledger.mobile.core.LiveWindow
import com.echoledger.mobile.core.ShareGuard
import com.echoledger.mobile.data.CaptionStyle
import com.echoledger.mobile.recording.PillState
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.composeRootOf
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.storeRecording
import com.echoledger.mobile.translate.BoxBackground
import com.echoledger.mobile.translate.BoxPlacement
import com.echoledger.mobile.translate.BoxState
import com.echoledger.mobile.ui.DroppedTapNotice
import com.echoledger.mobile.ui.fingerDown
import com.echoledger.mobile.ui.obscuredTapProblems
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.runBlocking
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.Config
import org.robolectric.shadow.api.Shadow
import org.robolectric.shadows.ShadowSettings
import org.robolectric.shadows.ShadowToast
import org.robolectric.shadows.ShadowWindowManagerImpl

/**
 * The owner's decisions (2.0.5, 2.1's MOM-02 in docs/PLAN_BUGS_PILL.md, and 2026-12-19's docs/PLAN_CALL_ASSISTANT.md
 * CA-A4): the recording controls and the after-call card never carry FLAG_SECURE, whatever the choices, so they show in
 * screenshots and screen shares and never stop a screenshot. The live-words windows (captions, Live Assist, Live
 * Translate's box, grip, dot and toolbar) start Private and carry it only while their own switch says Private: from
 * Android 15 only while Android's screen-recording callback reports a share, before that whenever they are open, when the
 * captions say screenshots are blocked. Private, a window still shows its words on the phone. The flag holds from the
 * first frame, through every change the windows make, and follows each choice and the share while they are open. The
 * flags are read from what the window manager holds (each window's
 * own copy), not from the params object the overlay keeps. Tests without a Config run on Android 14 (AppTest).
 *
 * A change on the main thread reaches the windows at once, so most tests never idle the looper: idling runs animation
 * frames and moves the clock, which would let the after-call card and the Live Translate toolbar time out.
 */
class PrivateWindowsTest : AppTest() {
    private val wm by lazy { app.getSystemService(WindowManager::class.java) }
    private val closers = mutableListOf<() -> Unit>()

    @Before
    fun allowOverlays() = ShadowSettings.setCanDrawOverlays(true)

    @After
    fun closeWindows() {
        closers.asReversed().forEach { runCatching { it() } }
        closers.clear()
        DecisionPopup.hide()
        idle()
        ShareWatch.registrar = null
    }

    private fun idle() = shadowOf(Looper.getMainLooper()).idleFor(java.time.Duration.ofMillis(50))

    /** Title → flags as the window manager has them, for each EchoLedger window on screen. */
    private fun onScreen(): Map<String, Int> = Shadow.extract<ShadowWindowManagerImpl>(wm).views.mapNotNull { view ->
        val title = (view.layoutParams as? WindowManager.LayoutParams)?.title?.toString() ?: return@mapNotNull null
        title to view.flagsInWindowManager()
    }.filter { it.first.startsWith("EchoLedger") }.toMap()

    /** The window's flags as last sent to the window manager (ViewRootImpl copies them on add and on every update). */
    private fun View.flagsInWindowManager(): Int {
        val root = checkNotNull(parent) { "not in a window" }
        return root.javaClass.getMethod("getWindowFlags").invoke(root) as Int
    }

    private fun secure(flags: Int?) = flags != null && flags and FLAG_SECURE != 0

    private fun flagsOf(window: FloatingWindow): Int = checkNotNull(onScreen()[window.title]) { "${window.title} is not on screen" }

    /** Every live-words window hidden from screen shares and recordings, or every one shown in them, saved as the settings do. */
    private fun live(hidden: Boolean) = LiveWindow.entries.forEach { ShareGuard.setCaptureHidden(it, hidden) }

    /** One window's own choice, saved. */
    private fun live(window: LiveWindow, hidden: Boolean) = ShareGuard.setCaptureHidden(window, hidden)

    private fun block(on: Boolean) = runBlocking { app.graph.settings.update { it.copy(blockScreens = on) } }

    /**
     * Paused, so its dot holds still: the pulse of a live recording never lets the looper go idle. With [menu], the v2 pill
     * open with its More menu (a window of its own). A recording is under way, so the pill's watchdog leaves it.
     */
    private fun pill(menu: Boolean = false) = ControlPill(
        app,
        MutableStateFlow(
            PillState(elapsedMs = 61_000, paused = true, mode = if (menu) PillState.Mode.MENU else PillState.Mode.PILL, more = menu)
        ),
        {},
        { _, _, _ -> },
        "right",
        0.2f,
        v2 = menu,
        recording = { true }
    ).also {
        it.show()
        closers += { it.hide() }
    }

    private fun captions() = CaptionPanel(app, MutableStateFlow(CaptionFeed()), MutableStateFlow(PillState()), CaptionStyle(), {
    }, {}, {}).also {
        it.show()
        closers += { it.hide() }
    }

    private fun afterCallCard() {
        val rec = app.storeRecording(id = "call-1", durationMs = 252_000)
        assertTrue(DecisionPopup.show(app, rec, "dark", DecisionPopup.Mode.ASK))
    }

    /** Live Translate's box with its grip dot and, from a long-press on the grip, its toolbar. */
    private fun liveTranslate(toolbar: Boolean = true): TranslateOverlay =
        TranslateOverlay(app, subtitles = false, actions = NoActions).also {
            assertTrue(it.show(null, 0.8f, showGrip = true))
            closers += { it.hideAll() }
            if (toolbar) it.showToolbar()
        }

    /** Every kind of floating window that is on screen while nothing is hidden (the grey dot shows only while hidden). */
    private val usual = FloatingWindow.entries - FloatingWindow.LIVE_TRANSLATE_DOT

    /** This phone's Live Assist card, on a session that says nothing. */
    private fun assistCard() {
        val quiet = object : com.echoledger.mobile.ui.v2.assist.AssistAdapter {
            override val messages = kotlinx.coroutines.flow.emptyFlow<com.echoledger.mobile.ui.v2.assist.AssistMessage>()
            override val meetingType: com.echoledger.mobile.ui.v2.assist.MeetingType? = null

            override suspend fun snapshot() = emptyList<com.echoledger.mobile.ui.v2.assist.AssistMessage>()

            override fun send(kind: com.echoledger.mobile.ui.v2.assist.SendKind) = Unit

            override fun setHintLevel(level: com.echoledger.mobile.ui.v2.assist.HintLevel) = Unit

            override fun setThinking(level: com.echoledger.mobile.ui.v2.assist.ThinkingLevel) = Unit

            override fun feedback(suggestionId: String, used: Boolean) = Unit

            override fun reportShown(suggestionId: String, renderMs: Long) = Unit

            override fun end() = Unit
        }
        assertTrue(AssistCardWindow.show(app, quiet))
        closers += { AssistCardWindow.hide() }
    }

    @Test
    fun `the Live Assist card takes the keyboard and watches outside touches only while a report is open, and an outside tap closes it`() {
        assistCard()
        val card = onScreenView(FloatingWindow.ASSIST_CARD)
        fun flags() = onScreen().getValue(FloatingWindow.ASSIST_CARD.title)
        assertTrue(flags() and WindowManager.LayoutParams.FLAG_NOT_FOCUSABLE != 0)
        assertEquals(0, flags() and WindowManager.LayoutParams.FLAG_WATCH_OUTSIDE_TOUCH)
        // A report opens: the note needs the keyboard, and a tap on the call app below must still close it.
        AssistCardWindow.keyboard(true)
        (card as ReportKeys).reportOpen = true
        assertEquals(0, flags() and WindowManager.LayoutParams.FLAG_NOT_FOCUSABLE)
        assertTrue(flags() and WindowManager.LayoutParams.FLAG_WATCH_OUTSIDE_TOUCH != 0)
        assertTrue("touches beside the card still reach the call", flags() and WindowManager.LayoutParams.FLAG_NOT_TOUCH_MODAL != 0)
        // The outside tap is taken by the card's root and asks the card to close the report (it then gives the keyboard back).
        val before = AssistCardWindow.reportCloses.value
        assertTrue(card.dispatchTouchEvent(android.view.MotionEvent.obtain(0L, 0L, android.view.MotionEvent.ACTION_OUTSIDE, 0f, 0f, 0)))
        assertEquals(before + 1, AssistCardWindow.reportCloses.value)
        AssistCardWindow.keyboard(false)
        assertTrue(flags() and WindowManager.LayoutParams.FLAG_NOT_FOCUSABLE != 0)
        assertEquals(0, flags() and WindowManager.LayoutParams.FLAG_WATCH_OUTSIDE_TOUCH)
    }

    private fun everyWindow(): TranslateOverlay {
        pill(menu = true)
        captions()
        afterCallCard()
        assertTrue(AfterCallBar.show(app, app.storeRecording(id = "call-2", durationMs = 158_000), "dark"))
        closers += { AfterCallBar.hide() }
        assertTrue(StartBanner.show(app, "dark") {})
        closers += { StartBanner.hide() }
        assistCard()
        return liveTranslate()
    }

    /** The windows that show live words, and the ones that always show. */
    private val liveWords = usual.filter { it.liveWords }.map { it.title }.toSet()
    private val alwaysShown = usual.filterNot { it.liveWords }.map { it.title }.toSet()

    private fun assertSecureAsDecided(why: String, hidden: Boolean) {
        val shown = onScreen()
        assertEquals("every kind of floating window is on screen", usual.map { it.title }.toSet(), shown.keys)
        shown.forEach { (title, flags) ->
            when (title) {
                in alwaysShown -> assertFalse("$why: $title always shows", secure(flags))
                else -> assertEquals("$why: $title", hidden, secure(flags))
            }
        }
    }

    /** Each EchoLedger window on screen, with the root view of its window. */
    private fun windowRoots(): Map<FloatingWindow, View> = Shadow.extract<ShadowWindowManagerImpl>(wm).views.mapNotNull { view ->
        val title = (view.layoutParams as? WindowManager.LayoutParams)?.title?.toString() ?: return@mapNotNull null
        FloatingWindow.entries.firstOrNull { it.title == title }?.let { it to view.rootView }
    }.toMap()

    @Test
    fun `every floating window drops taps that come through another app's window, the grey dot too`() {
        everyWindow()
        val roots = windowRoots()
        assertEquals("every kind of floating window is on screen", usual.toSet(), roots.keys)
        roots.forEach { (window, root) -> assertEquals(window.title, emptyList<String>(), obscuredTapProblems(root)) }
        ShareGuard.setHidden(true)
        idle()
        val dot = checkNotNull(windowRoots()[FloatingWindow.LIVE_TRANSLATE_DOT]) { "the grey dot is on screen" }
        assertEquals(FloatingWindow.LIVE_TRANSLATE_DOT.title, emptyList<String>(), obscuredTapProblems(dot))
    }

    /** A tap that came through a screen filter lands on [root], a floating window: it says why nothing happened, once. */
    private fun assertSaysWhy(window: FloatingWindow, root: View) {
        DroppedTapNotice.reset()
        val before = ShadowToast.shownToastCount()
        root.dispatchTouchEvent(fingerDown(MotionEvent.FLAG_WINDOW_IS_OBSCURED))
        assertEquals("${window.title} says one thing", before + 1, ShadowToast.shownToastCount())
        assertEquals(window.title, app.getString(com.echoledger.mobile.R.string.v2_tap_covered_window), ShadowToast.getTextOfLatestToast())
    }

    @Test
    fun `every floating window says why a tap through a screen filter did nothing, the grey dot too`() {
        everyWindow()
        val roots = windowRoots()
        assertEquals("every kind of floating window is on screen", usual.toSet(), roots.keys)
        roots.forEach { (window, root) -> assertSaysWhy(window, root) }
        ShareGuard.setHidden(true)
        idle()
        assertSaysWhy(
            FloatingWindow.LIVE_TRANSLATE_DOT,
            checkNotNull(windowRoots()[FloatingWindow.LIVE_TRANSLATE_DOT]) { "the grey dot is on screen" }
        )
    }

    @Test
    fun `a floating window's line leaves the app's name out, in English and Urdu`() {
        for (language in listOf("en", "ur")) {
            val config = android.content.res.Configuration(app.resources.configuration)
            config.setLocale(java.util.Locale.forLanguageTag(language))
            val words = app.createConfigurationContext(config).getString(com.echoledger.mobile.R.string.v2_tap_covered_window)
            assertFalse("$language: $words", words.contains("EchoLedger", ignoreCase = true))
        }
    }

    @Test
    fun `while a screen share is reported a dropped tap says nothing, and says why again after it`() {
        captions()
        val root = onScreenView(FloatingWindow.CAPTIONS)
        DroppedTapNotice.reset()
        ShareGuard.setShared(true)
        val before = ShadowToast.shownToastCount()
        root.dispatchTouchEvent(fingerDown(MotionEvent.FLAG_WINDOW_IS_OBSCURED))
        assertEquals("the app's icon would show in the share", before, ShadowToast.shownToastCount())
        ShareGuard.setShared(false)
        assertSaysWhy(FloatingWindow.CAPTIONS, root)
    }

    @Test
    fun `a plain tap on a floating window says nothing about screen filters`() {
        DroppedTapNotice.reset()
        captions()
        val before = ShadowToast.shownToastCount()
        val root = onScreenView(FloatingWindow.CAPTIONS)
        root.dispatchTouchEvent(fingerDown(0))
        root.dispatchTouchEvent(fingerDown(MotionEvent.FLAG_WINDOW_IS_PARTIALLY_OBSCURED))
        assertEquals(before, ShadowToast.shownToastCount())
    }

    @Test
    fun `a tap outside Live Translate's toolbar closes it`() {
        liveTranslate(toolbar = true)
        val toolbar = onScreenView(FloatingWindow.LIVE_TRANSLATE_TOOLBAR)
        toolbar.dispatchTouchEvent(MotionEvent.obtain(0L, 0L, MotionEvent.ACTION_OUTSIDE, 0f, 0f, 0))
        assertFalse("closed", FloatingWindow.LIVE_TRANSLATE_TOOLBAR.title in onScreen())
        assertTrue("the box stays", FloatingWindow.LIVE_TRANSLATE.title in onScreen())
    }

    @Test
    fun `no floating window reaches the screen except through PrivateWindows`() {
        val adds = Regex("""\.addView\(\s*\w+\s*,\s*\w*[pP]arams\b|\b\w*(wm|[wW]indowManager)\w*\s*\??\.\s*addView\(""")
        val offenders = java.io.File("src/main/java/com/echoledger/mobile").walkTopDown()
            .filter { it.isFile && it.extension == "kt" && it.name != "PrivateWindows.kt" }
            .filter { adds.containsMatchIn(it.readText()) }
            .map { it.name }
            .toList()
        assertEquals("they would miss the secure flag and the refusal of obscured taps", emptyList<String>(), offenders)
    }

    @Test
    fun `the after-call card, its bar and the start banner are the windows that always show`() {
        // D2 replaces I-02: the pill and its menu are Private in a call too, with their own switch.
        assertEquals(
            setOf(
                FloatingWindow.AFTER_CALL_CARD.title,
                FloatingWindow.AFTER_CALL_BAR.title,
                FloatingWindow.START_BANNER.title
            ),
            alwaysShown
        )
        live(true)
        everyWindow()
        assertSecureAsDecided("with the switch on", hidden = true)
    }

    @Test
    fun `with the switch off every floating window is plain, and Block screenshots never changes the floating windows`() {
        everyWindow()
        live(false)
        assertSecureAsDecided("switch off", hidden = false)
        block(true)
        assertSecureAsDecided("switch off with Block screenshots", hidden = false)
        live(true)
        assertSecureAsDecided("switch on with Block screenshots", hidden = true)
    }

    @Test
    fun `each window keeps its own flags beside the secure one`() {
        live(true)
        everyWindow()
        usual.forEach { window ->
            val flags = flagsOf(window)
            assertEquals("${window.title} keeps its flags", window.flags, flags and window.flags)
            // Android adds hardware acceleration to a window of a hardware-accelerated app; nothing else is added.
            assertEquals("${window.title} gains only FLAG_SECURE", 0, flags and (window.flags or FLAG_SECURE or HARDWARE).inv())
            assertEquals(window.title, window.liveWords, secure(flags))
        }
    }

    private companion object {
        const val HARDWARE = WindowManager.LayoutParams.FLAG_HARDWARE_ACCELERATED

        /** WindowManager.SCREEN_RECORDING_STATE_VISIBLE and _NOT_VISIBLE (Android 15). */
        const val SHARED = 1
        const val NOT_SHARED = 0

        /** The captions' note on Android 14 and older (docs/PLAN_BUGS_PILL.md, MOM-02). */
        const val NO_SCREENSHOTS = "Screenshots are blocked while captions are open"
    }

    @Test
    fun `changing the setting reaches the windows already open, both ways`() {
        live(true)
        everyWindow()
        assertSecureAsDecided("open", hidden = true)
        live(false)
        assertSecureAsDecided("turned off", hidden = false)
        live(true)
        assertSecureAsDecided("turned on again", hidden = true)
    }

    @Test
    fun `the switch turned off over an open Live Translate box clears its flag, and the card never had one`() {
        live(true)
        afterCallCard()
        liveTranslate(toolbar = false)
        assertFalse(secure(flagsOf(FloatingWindow.AFTER_CALL_CARD)))
        assertTrue(secure(flagsOf(FloatingWindow.LIVE_TRANSLATE)))

        live(false)

        assertFalse(secure(flagsOf(FloatingWindow.AFTER_CALL_CARD)))
        assertFalse(secure(flagsOf(FloatingWindow.LIVE_TRANSLATE)))
        assertFalse(secure(flagsOf(FloatingWindow.LIVE_TRANSLATE_GRIP)))
    }

    @Test
    fun `a choice changed on another thread reaches the windows through the main thread`() {
        live(false)
        captions()
        liveTranslate(toolbar = false)
        assertFalse(secure(flagsOf(FloatingWindow.CAPTIONS)))
        // From a background thread, the way a call ending on the recorder's thread closes the windows' choices.
        val change = Thread { LiveWindow.entries.forEach { ShareGuard.closed(it) } }
        change.start()
        change.join(10_000)
        assertFalse("the change finished", change.isAlive)
        assertEquals(LiveWindow.ALL, ShareGuard.captureHidden.value)
        assertFalse("not from the other thread itself", secure(flagsOf(FloatingWindow.CAPTIONS)))
        idle()
        assertTrue(secure(flagsOf(FloatingWindow.CAPTIONS)))
        assertTrue(secure(flagsOf(FloatingWindow.LIVE_TRANSLATE)))
        assertTrue(secure(flagsOf(FloatingWindow.LIVE_TRANSLATE_GRIP)))
    }

    /** CA-A4: nothing is kept between processes; a new one opens every window Private from its first frame. */
    @Test
    fun `a new process opens every window Private from the first frame, whatever was chosen before`() {
        live(false)
        ShareGuard.resetForTest() // a new process
        captions()
        liveTranslate(toolbar = false)
        assertTrue(secure(flagsOf(FloatingWindow.CAPTIONS)))
        assertTrue(secure(flagsOf(FloatingWindow.LIVE_TRANSLATE)))
    }

    @Test
    fun `Live Translate keeps the flag while it is moved, locked, restyled and hidden`() {
        live(true)
        val box = liveTranslate(toolbar = false)
        listOf(BoxState.EDIT, BoxState.LOCKED, BoxState.PAUSED, BoxState.HIDDEN, BoxState.LOCKED).forEach { state ->
            box.state(state)
            assertTrue("$state keeps FLAG_SECURE", secure(flagsOf(FloatingWindow.LIVE_TRANSLATE)))
        }
        box.state(BoxState.EDIT)
        assertEquals(TranslateOverlay.EDIT_FLAGS or FLAG_SECURE, flagsOf(FloatingWindow.LIVE_TRANSLATE))
        box.style(22, 3, BoxBackground.DARK, showOriginal = true, language = "EN", opacity = 0.7f)
        assertTrue(secure(flagsOf(FloatingWindow.LIVE_TRANSLATE)))

        live(false)
        box.state(BoxState.LOCKED)
        assertEquals(TranslateOverlay.LOCKED_FLAGS, flagsOf(FloatingWindow.LIVE_TRANSLATE))
    }

    @Test
    fun `the recording controls keep their own choice when they move, and Block screenshots never changes them`() {
        block(true)
        val controls = pill()
        controls.avoid(400)
        controls.avoid(null)
        assertTrue("Private: Android 14 carries the flag", secure(flagsOf(FloatingWindow.RECORDING_CONTROLS)))
        live(LiveWindow.PILL, false)
        controls.avoid(400)
        assertFalse("Visible stays plain as it moves", secure(flagsOf(FloatingWindow.RECORDING_CONTROLS)))
        live(LiveWindow.CAPTIONS, false)
        assertFalse(secure(flagsOf(FloatingWindow.RECORDING_CONTROLS)))
    }

    @Test
    fun `closed windows are forgotten and a later change leaves them alone`() {
        val before = PrivateWindows.count
        val controls = pill()
        afterCallCard()
        captions()
        assertEquals(before + 3, PrivateWindows.count)

        controls.hide()
        DecisionPopup.hide()
        closers.forEach { runCatching { it() } }
        closers.clear()
        assertEquals(before, PrivateWindows.count)
        live(false)
        assertTrue(onScreen().isEmpty())
    }

    @Test
    fun `without the overlay permission nothing opens and nothing is counted`() {
        ShadowSettings.setCanDrawOverlays(false)
        val before = PrivateWindows.count
        pill()
        assertFalse(TranslateOverlay(app, subtitles = false, actions = NoActions).show(BoxPlacement(0.1f, 0.1f, 0.5f, 0.2f), 0.8f, true))
        assertEquals(before, PrivateWindows.count)
        assertTrue(onScreen().isEmpty())
    }

    // ---- the screen-recording callback (Android 15+): the windows hide during a share, and only then carry the flag ----

    /** Android's screen-recording callback as the windows meet it: [state] is what Android says now. */
    private class FakeRecordings(var state: Int = NOT_SHARED) : ShareWatch.Registrar {
        val callbacks = mutableListOf<java.util.function.Consumer<Int>>()
        var removed = 0

        override fun add(context: android.content.Context, callback: java.util.function.Consumer<Int>): Int {
            callbacks += callback
            return state
        }

        override fun remove(context: android.content.Context, callback: java.util.function.Consumer<Int>) {
            assertTrue("only a registered callback is removed", callbacks.remove(callback))
            removed++
        }

        fun say(now: Int) {
            state = now
            callbacks.toList().forEach { it.accept(now) }
        }
    }

    private fun recordings(state: Int = NOT_SHARED): FakeRecordings {
        shadowOf(app).grantPermissions(ShareWatch.PERMISSION)
        return FakeRecordings(state).also { ShareWatch.registrar = it }
    }

    @Test
    @Config(sdk = [35])
    fun `on Android 15 a screen share makes the hidden live words a black box in it, still readable on the phone`() {
        val android = recordings()
        liveTranslate(toolbar = false)
        pill()
        assertEquals("one callback for all the windows", 1, android.callbacks.size)
        assertTrue(ShareGuard.textVisible.value)
        assertEquals(null, dotView())
        assertFalse("no share: no black box, screenshots work", secure(flagsOf(FloatingWindow.LIVE_TRANSLATE)))

        android.say(SHARED)
        idle()
        assertTrue(ShareGuard.shared.value)
        // The owner's decision (2026-12-19): hidden from capture is never hidden from the person.
        assertTrue("the words stay on the phone's own screen", ShareGuard.textVisible.value)
        assertEquals(View.VISIBLE, boxView().visibility)
        assertEquals("no grey dot in their place", null, dotView())
        assertTrue("a black box in the share", secure(flagsOf(FloatingWindow.LIVE_TRANSLATE)))
        assertTrue(secure(flagsOf(FloatingWindow.LIVE_TRANSLATE_GRIP)))
        assertTrue("the pill is Private in a call too (D2)", secure(flagsOf(FloatingWindow.RECORDING_CONTROLS)))

        android.say(NOT_SHARED)
        idle()
        assertFalse(ShareGuard.shared.value)
        assertTrue(ShareGuard.textVisible.value)
        assertEquals(View.VISIBLE, boxView().visibility)
        assertEquals(null, dotView())
        assertFalse("the share ended: the flag goes with it", secure(flagsOf(FloatingWindow.LIVE_TRANSLATE)))
    }

    @Test
    @Config(sdk = [35])
    fun `on Android 15 a share already running when the first window opens makes it a black box at once, still readable`() {
        recordings(state = SHARED)
        liveTranslate(toolbar = false)
        assertTrue(ShareGuard.textVisible.value)
        assertEquals(View.VISIBLE, boxView().visibility)
        assertTrue(secure(flagsOf(FloatingWindow.LIVE_TRANSLATE)))
    }

    /** 2026-12-19: each window follows its own choice; a share leaves out only the windows hidden from it. */
    @Test
    @Config(sdk = [35])
    fun `on Android 15 a share leaves out only the windows whose own choice hides them`() {
        val android = recordings()
        live(LiveWindow.TRANSLATE, false)
        everyWindow()
        android.say(SHARED)
        assertTrue(secure(flagsOf(FloatingWindow.CAPTIONS)))
        assertTrue(secure(flagsOf(FloatingWindow.ASSIST_CARD)))
        listOf(FloatingWindow.LIVE_TRANSLATE, FloatingWindow.LIVE_TRANSLATE_GRIP, FloatingWindow.LIVE_TRANSLATE_TOOLBAR).forEach {
            assertFalse("${it.title} shows in the share, as chosen", secure(flagsOf(it)))
        }
        live(LiveWindow.CAPTIONS, false)
        assertFalse("shown during the share: its flag goes at once", secure(flagsOf(FloatingWindow.CAPTIONS)))
        assertTrue("the others stay as they were", secure(flagsOf(FloatingWindow.ASSIST_CARD)))
        live(LiveWindow.TRANSLATE, true)
        assertTrue("hidden during the share: its flag comes at once", secure(flagsOf(FloatingWindow.LIVE_TRANSLATE)))
        assertTrue(secure(flagsOf(FloatingWindow.LIVE_TRANSLATE_TOOLBAR)))
    }

    @Test
    fun `on Android 14 a window Private on its own carries the flag, the others stay plain`() {
        live(false)
        live(LiveWindow.ASSIST, true)
        everyWindow()
        assertTrue(secure(flagsOf(FloatingWindow.ASSIST_CARD)))
        assertFalse(secure(flagsOf(FloatingWindow.CAPTIONS)))
        assertFalse(secure(flagsOf(FloatingWindow.LIVE_TRANSLATE)))
        onScreen().filterKeys { it in alwaysShown }.forEach { (title, flags) -> assertFalse(title, secure(flags)) }
    }

    /** The toolbar's switch turns Live Translate's own choice the other way (CA-A4: until it closes). */
    @Test
    @Config(sdk = [35])
    fun `Live Translate's toolbar switch turns its own choice and leaves the others alone`() {
        recordings(state = SHARED)
        liveTranslate(toolbar = true)
        captions()
        assertTrue(secure(flagsOf(FloatingWindow.LIVE_TRANSLATE)))
        val label = app.getString(com.echoledger.mobile.R.string.share_switch)
        val toolbar = onScreenView(FloatingWindow.LIVE_TRANSLATE_TOOLBAR) as android.view.ViewGroup
        val node = toolbarNode(toolbar, label)
        assertEquals(
            "a switch, on while hidden",
            androidx.compose.ui.state.ToggleableState.On,
            node.config[SemanticsProperties.ToggleableState]
        )
        node.config[androidx.compose.ui.semantics.SemanticsActions.OnClick].action?.invoke()
        idle()
        assertFalse("shown in the share now", secure(flagsOf(FloatingWindow.LIVE_TRANSLATE)))
        assertTrue("the captions keep theirs", secure(flagsOf(FloatingWindow.CAPTIONS)))
        assertEquals(LiveWindow.ALL - LiveWindow.TRANSLATE, ShareGuard.captureHidden.value)
        assertEquals(
            androidx.compose.ui.state.ToggleableState.Off,
            toolbarNode(toolbar, label).config[SemanticsProperties.ToggleableState]
        )
    }

    /** The semantics node labelled [label] in a Compose window (the toolbar's switch). */
    private fun toolbarNode(window: android.view.ViewGroup, label: String): androidx.compose.ui.semantics.SemanticsNode {
        idle()
        val root = composeRootOf(window)
        fun walk(node: androidx.compose.ui.semantics.SemanticsNode): androidx.compose.ui.semantics.SemanticsNode? {
            val described = SemanticsProperties.ContentDescription in node.config &&
                label in node.config[SemanticsProperties.ContentDescription]
            if (described) return node
            return node.children.firstNotNullOfOrNull(::walk)
        }
        return checkNotNull(walk(root.semanticsOwner.unmergedRootSemanticsNode)) { "no $label in the toolbar" }
    }

    @Test
    @Config(sdk = [35])
    fun `on Android 15 with the switch off the windows stay readable in a share`() {
        val android = recordings()
        live(false)
        pill()
        pumpUntil("the switch to reach the windows") { ShareGuard.captureHidden.value.isEmpty() }
        liveTranslate(toolbar = false)

        android.say(SHARED)
        idle()
        assertTrue(ShareGuard.shared.value)
        assertTrue(ShareGuard.textVisible.value)
        assertEquals(View.VISIBLE, boxView().visibility)
        assertEquals(null, dotView())
        assertFalse("plain in the share", secure(flagsOf(FloatingWindow.LIVE_TRANSLATE)))
    }

    @Test
    @Config(sdk = [35])
    fun `the last window closing stops listening and forgets the share`() {
        val android = recordings()
        val box = liveTranslate(toolbar = false)
        val controls = pill()
        android.say(SHARED)
        assertTrue(ShareGuard.shared.value)

        controls.hide()
        assertEquals("still listening while a window is open", 0, android.removed)
        box.hideAll()
        assertEquals(1, android.removed)
        assertTrue(android.callbacks.isEmpty())
        assertFalse(ShareGuard.shared.value)
        assertTrue(ShareGuard.textVisible.value)
    }

    @Test
    @Config(sdk = [35])
    fun `without the screen-recording permission nothing listens`() {
        val android = FakeRecordings().also { ShareWatch.registrar = it }
        shadowOf(app).denyPermissions(ShareWatch.PERMISSION)
        liveTranslate(toolbar = false)
        assertTrue(android.callbacks.isEmpty())
    }

    @Test
    fun `before Android 15 there is no callback, the window starts Private, and Private sets the flag without any signal`() {
        val android = recordings()
        liveTranslate(toolbar = false)
        assertTrue(android.callbacks.isEmpty())
        assertTrue(ShareGuard.textVisible.value)
        assertTrue("Private from the start", secure(flagsOf(FloatingWindow.LIVE_TRANSLATE)))
        live(false)
        assertFalse("Visible: plain", secure(flagsOf(FloatingWindow.LIVE_TRANSLATE)))
        live(true)
        assertTrue("FLAG_SECURE without any signal", secure(flagsOf(FloatingWindow.LIVE_TRANSLATE)))
        live(false)
        assertFalse(secure(flagsOf(FloatingWindow.LIVE_TRANSLATE)))
    }

    @Test
    @Config(sdk = [29])
    fun `on Android 10 each window is secure while Private, the pill by its own choice`() {
        assertEquals("Private by default", LiveWindow.ALL, ShareGuard.captureHidden.value)
        live(true)
        liveTranslate(toolbar = false)
        pill()
        assertTrue(secure(flagsOf(FloatingWindow.LIVE_TRANSLATE)))
        assertTrue(secure(flagsOf(FloatingWindow.RECORDING_CONTROLS)))
        live(LiveWindow.PILL, false)
        assertFalse(secure(flagsOf(FloatingWindow.RECORDING_CONTROLS)))
        assertTrue(secure(flagsOf(FloatingWindow.LIVE_TRANSLATE)))
        live(false)
        assertFalse(secure(flagsOf(FloatingWindow.LIVE_TRANSLATE)))
    }

    // ---- 2.1 (MOM-02): screenshots work during calls ------------------------------------------------------------------

    /** Every live-words window on screen is secure and every other one plain ([why] names the moment). */
    private fun assertOnlyLiveWordsSecure(why: String) {
        val shown = onScreen()
        assertTrue("$why: a live-words window is on screen", shown.keys.any { it in liveWords })
        shown.forEach { (title, flags) ->
            val live = FloatingWindow.entries.first { it.title == title }.liveWords
            assertEquals("$why: $title", live, secure(flags))
        }
    }

    /** The texts the captions window shows now. */
    private fun captionTexts(): List<String> {
        idle()
        val root = composeRootOf(onScreenView(FloatingWindow.CAPTIONS))
        val texts = mutableListOf<String>()
        fun walk(node: androidx.compose.ui.semantics.SemanticsNode) {
            val key = androidx.compose.ui.semantics.SemanticsProperties.Text
            if (key in node.config) node.config[key].forEach { texts += it.text }
            node.children.forEach(::walk)
        }
        walk(root.semanticsOwner.unmergedRootSemanticsNode)
        return texts
    }

    /** CA-A4 (D2): Private in every call, on Android 14 too, where nothing reports a share. */
    @Test
    fun `on Android 14 every live-words window is secure by default, and the pill and the card plain`() {
        everyWindow()
        assertSecureAsDecided("by default on Android 14", hidden = true)
        live(false)
        assertSecureAsDecided("made Visible", hidden = false)
    }

    @Test
    @Config(sdk = [35])
    fun `from Android 15 every window is Private, yet none is secure until Android reports a share, and none after it`() {
        val android = recordings()
        assertEquals("Private by default", LiveWindow.ALL, ShareGuard.captureHidden.value)
        everyWindow()
        assertSecureAsDecided("no share: screenshots work", hidden = false)

        android.say(SHARED)
        assertOnlyLiveWordsSecure("in a share")

        android.say(NOT_SHARED)
        onScreen().forEach { (title, flags) -> assertFalse("the share ended: $title", secure(flags)) }
    }

    @Test
    @Config(sdk = [35])
    fun `from Android 15 a share already running gives a new live-words window the flag from its first frame`() {
        recordings(state = SHARED)
        captions()
        pill()
        assertTrue("checked before the main thread runs anything", secure(flagsOf(FloatingWindow.CAPTIONS)))
        assertTrue("the pill too (D2)", secure(flagsOf(FloatingWindow.RECORDING_CONTROLS)))
    }

    @Test
    @Config(sdk = [35])
    fun `from Android 15 the live words are marked sensitive for Android's own share protection, the others never`() {
        recordings()
        everyWindow()
        fun sensitivity() = Shadow.extract<ShadowWindowManagerImpl>(wm).views.mapNotNull { view ->
            val title = (view.layoutParams as? WindowManager.LayoutParams)?.title?.toString() ?: return@mapNotNull null
            FloatingWindow.entries.firstOrNull { it.title == title }?.let { it to view.contentSensitivity }
        }
        sensitivity().forEach { (window, value) ->
            val wanted = if (window.liveWords) View.CONTENT_SENSITIVITY_SENSITIVE else View.CONTENT_SENSITIVITY_AUTO
            assertEquals(window.title, wanted, value)
        }
        live(false)
        sensitivity().forEach { (window, value) -> assertEquals("switch off: ${window.title}", View.CONTENT_SENSITIVITY_AUTO, value) }
        // Each window by its own choice (2026-12-19): only the captions hidden, only the captions sensitive.
        live(LiveWindow.CAPTIONS, true)
        sensitivity().forEach { (window, value) ->
            val wanted = if (window.live == LiveWindow.CAPTIONS) View.CONTENT_SENSITIVITY_SENSITIVE else View.CONTENT_SENSITIVITY_AUTO
            assertEquals("captions only: ${window.title}", wanted, value)
        }
    }

    @Test
    fun `on Android 14 Private captions say screenshots are blocked, and Visible ones nothing`() {
        captions()
        assertTrue("Private by default: the note", NO_SCREENSHOTS in captionTexts())
        live(false)
        assertFalse(NO_SCREENSHOTS in captionTexts())
        live(true)
        assertTrue(NO_SCREENSHOTS in captionTexts())
        assertTrue("the flag the note explains", secure(flagsOf(FloatingWindow.CAPTIONS)))
        live(false)
        assertFalse(NO_SCREENSHOTS in captionTexts())
    }

    @Test
    @Config(sdk = [35])
    fun `from Android 15 the captions never say screenshots are blocked`() {
        recordings()
        live(true)
        captions()
        assertFalse(NO_SCREENSHOTS in captionTexts())
    }

    // ---- Live Translate while the floating windows are hidden (review of v1.8.1) -------------------------------------

    private fun boxView(): android.view.View = Shadow.extract<ShadowWindowManagerImpl>(wm).views.single {
        (it.layoutParams as? WindowManager.LayoutParams)?.title == FloatingWindow.LIVE_TRANSLATE.title
    }

    private fun dotView(): android.view.View? = Shadow.extract<ShadowWindowManagerImpl>(wm).views.firstOrNull {
        (it.layoutParams as? WindowManager.LayoutParams)?.title == FloatingWindow.LIVE_TRANSLATE_DOT.title
    }

    private fun tap(view: android.view.View) {
        val x = view.width / 2f
        val y = view.height / 2f
        val down = android.os.SystemClock.uptimeMillis()
        view.dispatchTouchEvent(android.view.MotionEvent.obtain(down, down, android.view.MotionEvent.ACTION_DOWN, x, y, 0))
        view.dispatchTouchEvent(android.view.MotionEvent.obtain(down, down + 50, android.view.MotionEvent.ACTION_UP, x, y, 0))
        idle()
    }

    @Test
    fun `hidden before Live Translate opens, its box is never drawn, from the first frame`() {
        ShareGuard.setHidden(true)
        liveTranslate(toolbar = false)
        // Checked before the main thread runs anything: no frame with text slips out.
        assertEquals(android.view.View.INVISIBLE, boxView().visibility)
        assertTrue("the grey dot is there at once", dotView() != null)
        assertEquals(android.view.View.GONE, onScreenView(FloatingWindow.LIVE_TRANSLATE_GRIP).visibility)
    }

    private fun onScreenView(window: FloatingWindow): android.view.View = Shadow.extract<ShadowWindowManagerImpl>(wm).views.single {
        (it.layoutParams as? WindowManager.LayoutParams)?.title == window.title
    }

    @Test
    fun `in Game and in Watch mode the grey dot shows the floating windows again`() {
        live(true)
        listOf(false, true).forEach { subtitles ->
            ShareGuard.setHidden(false)
            val box = TranslateOverlay(app, subtitles = subtitles, actions = NoActions)
            assertTrue(box.show(null, 0.8f, showGrip = true))
            closers += { box.hideAll() }
            assertEquals("mode $subtitles: no dot while shown", null, dotView())

            ShareGuard.setHidden(true)
            idle()
            val dot = checkNotNull(dotView()) { "mode $subtitles: the grey dot replaces the grip" }
            assertTrue("the dot is secure like every live-words window", secure(flagsOf(FloatingWindow.LIVE_TRANSLATE_DOT)))
            assertEquals(android.view.View.INVISIBLE, boxView().visibility)

            tap(dot)
            assertFalse("mode $subtitles: the tap is Show EchoLedger windows", ShareGuard.hiddenByUser.value)
            idle()
            assertEquals(null, dotView())
            assertEquals(android.view.View.VISIBLE, boxView().visibility)
            box.hideAll()
        }
    }

    @Test
    fun `a hidden box never becomes touchable, and Edit going on locks the moment it is hidden`() {
        live(true)
        val box = liveTranslate(toolbar = false)
        ShareGuard.setHidden(true)
        idle()
        box.state(BoxState.EDIT)
        assertEquals("no Edit while hidden", TranslateOverlay.LOCKED_FLAGS or FLAG_SECURE, flagsOf(FloatingWindow.LIVE_TRANSLATE))

        ShareGuard.setHidden(false)
        idle()
        assertEquals(TranslateOverlay.EDIT_FLAGS or FLAG_SECURE, flagsOf(FloatingWindow.LIVE_TRANSLATE))

        ShareGuard.setHidden(true)
        idle()
        assertEquals(
            "hiding while editing locks at once",
            TranslateOverlay.LOCKED_FLAGS or FLAG_SECURE,
            flagsOf(FloatingWindow.LIVE_TRANSLATE)
        )
    }

    @Test
    fun `while hidden the Live Translate notification offers Show and no Edit, and its Edit leaves the box locked`() {
        live(true)
        val controller = buildService(
            com.echoledger.mobile.translate.LiveTranslateService::class.java,
            android.content.Intent(app, com.echoledger.mobile.translate.LiveTranslateService::class.java)
        ).create()
        controller.get().openForTest()
        idle()
        val nm = app.getSystemService(android.app.NotificationManager::class.java)
        fun actions() = shadowOf(nm).getNotification(com.echoledger.mobile.translate.LiveTranslateService.NOTIFICATION_ID)
            .actions.orEmpty().map { it.title.toString() }
        assertEquals(listOf("Pause", "Edit", "Hide", "Stop"), actions())

        ShareGuard.setHidden(true)
        idle()
        assertEquals("while hidden: Show, and no Edit", listOf("Pause", "Show", "Stop"), actions())
        // The notification's Edit sent anyway (an old notification): the box stays locked.
        controller.withIntent(
            android.content.Intent(app, com.echoledger.mobile.translate.LiveTranslateService::class.java)
                .setAction(com.echoledger.mobile.translate.LiveTranslateService.ACTION_EDIT)
        ).startCommand(0, 2)
        idle()
        assertEquals(TranslateOverlay.LOCKED_FLAGS or FLAG_SECURE, flagsOf(FloatingWindow.LIVE_TRANSLATE))

        controller.withIntent(
            android.content.Intent(app, com.echoledger.mobile.translate.LiveTranslateService::class.java)
                .setAction(com.echoledger.mobile.translate.LiveTranslateService.ACTION_SHOW)
        ).startCommand(0, 3)
        idle()
        assertFalse(ShareGuard.hiddenByUser.value)
        assertEquals(
            "shown again it is still locked: the Edit sent while hidden did nothing",
            TranslateOverlay.LOCKED_FLAGS or FLAG_SECURE,
            flagsOf(FloatingWindow.LIVE_TRANSLATE)
        )
        assertEquals(listOf("Pause", "Edit", "Hide", "Stop"), actions())
        controller.get().onStop()
    }

    @Test
    fun `the notice asking to share the sound goes once Live Translate is on`() {
        val nm = app.getSystemService(android.app.NotificationManager::class.java)
        nm.notify(
            com.echoledger.mobile.translate.LiveTranslateService.NOTIFICATION_PROBLEM_ID,
            androidx.core.app.NotificationCompat.Builder(app, com.echoledger.mobile.translate.LiveTranslateService.CHANNEL)
                .setSmallIcon(com.echoledger.mobile.R.drawable.ic_stat_rec)
                .setContentText("EchoLedger couldn't tell which app is playing, so Android asks to share the sound.")
                .build()
        )
        val controller = buildService(
            com.echoledger.mobile.translate.LiveTranslateService::class.java,
            android.content.Intent(app, com.echoledger.mobile.translate.LiveTranslateService::class.java)
        ).create()
        controller.get().openForTest(com.echoledger.mobile.translate.TranslateMode.WATCH)
        idle()
        assertEquals(null, shadowOf(nm).getNotification(com.echoledger.mobile.translate.LiveTranslateService.NOTIFICATION_PROBLEM_ID))
        controller.get().onStop()
    }

    @Test
    fun `turning the grip on while hidden adds no grip over the grey dot`() {
        ShareGuard.setHidden(true)
        val box = TranslateOverlay(app, subtitles = false, actions = NoActions)
        assertTrue(box.show(null, 0.8f, showGrip = false))
        closers += { box.hideAll() }
        idle()
        box.showGrip(true)
        idle()
        assertEquals("the grey dot stands for it", View.GONE, onScreenView(FloatingWindow.LIVE_TRANSLATE_GRIP).visibility)
        assertTrue(dotView() != null)

        ShareGuard.setHidden(false)
        idle()
        assertEquals(View.VISIBLE, onScreenView(FloatingWindow.LIVE_TRANSLATE_GRIP).visibility)
        assertNull(dotView())
    }

    private object NoActions : TranslateBoxActions {
        override fun onGripTap() = Unit

        override fun onDone() = Unit

        override fun onTouched() = Unit

        override fun onPause() = Unit

        override fun onResume() = Unit

        override fun onHide() = Unit

        override fun onStop() = Unit

        override fun onTextSize(step: Int) = Unit

        override fun onOpacity(step: Float) = Unit

        override fun onToggleOriginal() = Unit

        override fun onLanguage() = Unit

        override fun onPlaced(placement: BoxPlacement) = Unit
    }
}
