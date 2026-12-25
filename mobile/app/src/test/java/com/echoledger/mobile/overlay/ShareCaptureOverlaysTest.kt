package com.echoledger.mobile.overlay

import android.view.WindowManager
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsNode
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.state.ToggleableState
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assert
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertHasClickAction
import androidx.compose.ui.test.assertIsOff
import androidx.compose.ui.test.assertIsOn
import androidx.compose.ui.test.isToggleable
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.unit.dp
import com.echoledger.mobile.R
import com.echoledger.mobile.core.LiveWindow
import com.echoledger.mobile.core.ShareGuard
import com.echoledger.mobile.data.CaptionStyle
import com.echoledger.mobile.recording.PillState
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.assist.AssistCard
import com.echoledger.mobile.ui.v2.assist.AssistFixtures
import com.echoledger.mobile.ui.v2.assist.FixtureAssistAdapter
import com.echoledger.mobile.ui.v2.assist.SHARE_TAG
import com.echoledger.mobile.ui.v2.assist.V2AssistCard
import com.echoledger.mobile.ui.v2.components.ShareCapture
import kotlinx.coroutines.flow.MutableStateFlow
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.Config
import org.robolectric.shadow.api.Shadow
import org.robolectric.shadows.ShadowSettings
import org.robolectric.shadows.ShadowWindowManagerImpl

/**
 * docs/PLAN_CALL_ASSISTANT.md CA-A4 on the phone: each floating window with live words (the captions bubble, the Live
 * Assist card, Live Translate) starts Private and has its own switch in its header ("Hide from screen shares",
 * on while Private, showing 🔒 Private or 👁 Visible), a line at its bottom ("Private · only you can see this" in green, or
 * "Visible · others can see this in screen shares and recordings" in the warning colour) and a hairline border, tinted while Visible
 * (seen in ShareCaptureShotsTest's pictures). A choice lasts until the window closes or the call ends, and Private never
 * hides the window from the person.
 */
class ShareCaptureOverlaysTest : ScreenTest() {
    private val title = "Hide from screen shares"
    private val hiddenLine = "Private · only you can see this"
    private val shownLine = "Visible · others can see this in screen shares and recordings"
    private val closers = mutableListOf<() -> Unit>()

    @Before
    fun allowOverlays() = ShadowSettings.setCanDrawOverlays(true)

    @After
    fun closeWindows() {
        closers.asReversed().forEach { runCatching { it() } }
        closers.clear()
        ShareGuard.resetForTest()
    }

    private val wm by lazy { app.getSystemService(WindowManager::class.java) }

    private fun window(kind: FloatingWindow): android.view.View = Shadow.extract<ShadowWindowManagerImpl>(wm).views.single {
        (it.layoutParams as? WindowManager.LayoutParams)?.title == kind.title
    }

    private fun secure(kind: FloatingWindow): Boolean {
        val root = checkNotNull(window(kind).parent)
        val flags = root.javaClass.getMethod("getWindowFlags").invoke(root) as Int
        return flags and WindowManager.LayoutParams.FLAG_SECURE != 0
    }

    private fun idle() = shadowOf(android.os.Looper.getMainLooper()).idleFor(java.time.Duration.ofMillis(50))

    /** Every node of a floating window's Compose content (the window's own semantics, not the test's screen). */
    private fun nodes(kind: FloatingWindow): List<SemanticsNode> {
        idle()
        val view = window(kind) as android.view.ViewGroup
        val compose = if (view is androidx.compose.ui.node.RootForTest) view else view.getChildAt(0)
        val root = (compose as? androidx.compose.ui.node.RootForTest)
            ?: ((compose as android.view.ViewGroup).getChildAt(0) as androidx.compose.ui.node.RootForTest)
        val all = mutableListOf<SemanticsNode>()
        fun walk(node: SemanticsNode) {
            all += node
            node.children.forEach(::walk)
        }
        walk(root.semanticsOwner.unmergedRootSemanticsNode)
        return all
    }

    private fun texts(kind: FloatingWindow) = nodes(kind).flatMap { n ->
        n.config.getOrNull(SemanticsProperties.Text).orEmpty().map { it.text }
    }

    private fun switchIn(kind: FloatingWindow): SemanticsNode = nodes(kind).single { n ->
        n.config.getOrNull(SemanticsProperties.ContentDescription)?.contains(title) == true
    }

    // ---- The captions bubble ----------------------------------------------------------------------------------------

    @Test
    fun `the captions' header has the switch and the bottom line, Private and Visible`() {
        var share by mutableStateOf(ShareCapture(hidden = true) {})
        var taps = 0
        show {
            CaptionPanelBody(CaptionFeed(), "EN", CaptionStyle(), 300.dp, false, { _, _ ->
            }, {}, {}, share = share.copy(onToggle = { taps++ }))
        }
        compose.onNodeWithContentDescription(title).assertIsOn()
        compose.onNodeWithText(hiddenLine).assertExists()
        compose.onNodeWithContentDescription(title).assert(SemanticsMatcher.expectValue(SemanticsProperties.StateDescription, "Private"))
        compose.onAllNodesWithText(shownLine).assertCountEquals(0)
        compose.onNodeWithContentDescription(title).performClick()
        assertEquals("the tap asks for the other way", 1, taps)

        share = ShareCapture(hidden = false) {}
        compose.onNodeWithContentDescription(title).assertIsOff()
        compose.onNodeWithText(shownLine).assertExists()
        compose.onNodeWithContentDescription(title).assert(SemanticsMatcher.expectValue(SemanticsProperties.StateDescription, "Visible"))
        compose.onAllNodesWithText(hiddenLine).assertCountEquals(0)
    }

    /**
     * Android 15+: until a whole-screen share and the phone's recorder are measured there (M1, M2), no Private claim: only
     * "Private · Change", which opens Privacy & data, where what isn't checked yet is said.
     */
    @Test
    @Config(sdk = [35])
    fun `from Android 15 a Private window says only Private and Change, never that it is hidden`() {
        show {
            CaptionPanelBody(CaptionFeed(), "EN", CaptionStyle(), 300.dp, false, { _, _ ->
            }, {}, {}, share = ShareCapture(hidden = true) {})
        }
        compose.onNodeWithText("Private · ").assertExists()
        compose.onNodeWithText("Change").assertHasClickAction()
        compose.onAllNodesWithText("not yet checked", substring = true).assertCountEquals(0)
        compose.onAllNodesWithText(hiddenLine).assertCountEquals(0)
    }

    // ---- The recording pill (D2 replaces I-02) ---------------------------------------------------------------------

    @Test
    fun `the open pill has its lock switch, and after a change the line shows under it for 2 s`() {
        var share by mutableStateOf(ShareCapture(hidden = true) {})
        var taps = 0
        val state = PillState(elapsedMs = 100_000, paused = true, mode = PillState.Mode.MENU)
        show {
            com.echoledger.mobile.ui.v2.live.V2RecordingPill(
                state,
                0L,
                title = "Omar",
                onEvent = {},
                share = share.copy(onToggle = { taps++ })
            )
        }
        compose.onNodeWithContentDescription(title).assertIsOn().performClick()
        assertEquals(1, taps)
        compose.onAllNodesWithText(hiddenLine).assertCountEquals(0)
        share = ShareCapture(hidden = false) {}
        compose.onNodeWithContentDescription(title).assertIsOff()
        compose.onNodeWithText(shownLine).assertExists()
        compose.mainClock.advanceTimeBy(2_100)
        compose.onAllNodesWithText(shownLine).assertCountEquals(0)
    }

    /** The classic design's pill has the same switch (D2, CA-A4): a real pill window, its toolbar open. */
    @Test
    fun `the classic pill's toolbar has the switch, and it turns only the pill's choice`() {
        val controls = ControlPill(
            app,
            MutableStateFlow(PillState(elapsedMs = 61_000, paused = true, mode = PillState.Mode.MENU)),
            {},
            { _, _, _ -> },
            "right",
            0.2f,
            v2 = false,
            recording = { true }
        )
        controls.show()
        closers += { controls.hide() }
        assertTrue("Private: Android 14 carries the flag", secure(FloatingWindow.RECORDING_CONTROLS))
        assertTrue(hiddenLine in texts(FloatingWindow.RECORDING_CONTROLS))
        switchIn(FloatingWindow.RECORDING_CONTROLS).config[SemanticsActions.OnClick].action?.invoke()
        pumpUntil("Visible") { shownLine in texts(FloatingWindow.RECORDING_CONTROLS) }
        assertFalse(secure(FloatingWindow.RECORDING_CONTROLS))
        assertEquals(LiveWindow.ALL - LiveWindow.PILL, ShareGuard.captureHidden.value)
    }

    @Test
    fun `a picture of the bubble alone has neither the switch nor the line`() {
        show { CaptionPanelBody(CaptionFeed(), "EN", CaptionStyle(), 300.dp, false, { _, _ -> }, {}, {}) }
        compose.onAllNodesWithText(hiddenLine).assertCountEquals(0)
        compose.onAllNodesWithText(shownLine).assertCountEquals(0)
        compose.onNode(isToggleable()).assertDoesNotExist()
    }

    @Test
    fun `the captions window starts Private, its switch makes only the captions Visible, and closing ends the choice`() {
        val panel = CaptionPanel(app, MutableStateFlow(CaptionFeed()), MutableStateFlow(PillState()), CaptionStyle(), {}, {}, {})
        panel.show()
        closers += { panel.hide() }
        // Android 14 (this test's): Private, so the flag and the screenshots note.
        assertTrue("$hiddenLine in ${texts(FloatingWindow.CAPTIONS)}", hiddenLine in texts(FloatingWindow.CAPTIONS))
        assertEquals(ToggleableState.On, switchIn(FloatingWindow.CAPTIONS).config[SemanticsProperties.ToggleableState])
        assertTrue(secure(FloatingWindow.CAPTIONS))
        assertTrue(app.getString(R.string.cc_captions_no_screenshots) in texts(FloatingWindow.CAPTIONS))

        switchIn(FloatingWindow.CAPTIONS).config[SemanticsActions.OnClick].action?.invoke()
        pumpUntil("in the window") { shownLine in texts(FloatingWindow.CAPTIONS) }
        assertEquals(ToggleableState.Off, switchIn(FloatingWindow.CAPTIONS).config[SemanticsProperties.ToggleableState])
        assertFalse("Visible: the flag goes at once", secure(FloatingWindow.CAPTIONS))
        assertEquals("only the captions", LiveWindow.ALL - LiveWindow.CAPTIONS, ShareGuard.captureHidden.value)
        assertTrue("never hidden from the person", ShareGuard.textVisible.value)

        // Closed (or the call ended): the next captions open Private.
        panel.hide()
        ShareGuard.closed(LiveWindow.CAPTIONS)
        panel.show()
        assertTrue(secure(FloatingWindow.CAPTIONS))
        pumpUntil("Private again") { hiddenLine in texts(FloatingWindow.CAPTIONS) }
    }

    @Test
    fun `the captions window takes no keyboard by itself, and leaves Back to the call's app`() {
        val panel = CaptionPanel(app, MutableStateFlow(CaptionFeed()), MutableStateFlow(PillState()), CaptionStyle(), {}, {}, {})
        panel.show()
        closers += { panel.hide() }
        val root = checkNotNull(window(FloatingWindow.CAPTIONS).parent)
        val flags = root.javaClass.getMethod("getWindowFlags").invoke(root) as Int
        assertTrue(flags and WindowManager.LayoutParams.FLAG_NOT_FOCUSABLE != 0)
    }

    // ---- The Live Assist card -----------------------------------------------------------------------------------------

    @Test
    fun `the Live Assist card's bar has the switch and the line, and without them it is the card alone`() {
        var share by mutableStateOf<ShareCapture?>(null)
        var taps = 0
        val state = AssistCard.reduce(AssistFixtures.clientCall)
        show { V2AssistCard(state, true, {}, {}, {}, share = share) }
        compose.onAllNodesWithText(hiddenLine).assertCountEquals(0)
        compose.onNodeWithTag(SHARE_TAG).assertDoesNotExist()

        share = ShareCapture(hidden = true) { taps++ }
        compose.onNodeWithTag(SHARE_TAG).assertIsOn().performClick()
        compose.onNodeWithText(hiddenLine).assertExists()
        assertEquals(1, taps)
        share = ShareCapture(hidden = false) {}
        compose.onNodeWithTag(SHARE_TAG).assertIsOff()
        compose.onNodeWithText(shownLine).assertExists()
    }

    @Test
    fun `the collapsed Live Assist dot has no switch of its own`() {
        val state = AssistCard.reduce(AssistFixtures.clientCall)
        show { V2AssistCard(state, false, {}, {}, {}, share = ShareCapture(hidden = true) {}) }
        compose.onNodeWithTag(SHARE_TAG).assertDoesNotExist()
        compose.onAllNodesWithText(hiddenLine).assertCountEquals(0)
    }

    @Test
    @Config(sdk = [35])
    fun `the Live Assist window's switch turns only the card's choice`() {
        assertTrue(AssistCardWindow.show(app, FixtureAssistAdapter(meetingType = null, stepMs = 0)))
        closers += { AssistCardWindow.hide() }
        pumpUntil("the card drawn") { nodes(FloatingWindow.ASSIST_CARD).any { it.config.contains(SemanticsActions.OnClick) } }
        // The card opens collapsed (a dot, its only button): open it to reach its bar.
        nodes(FloatingWindow.ASSIST_CARD).first { it.config.contains(SemanticsActions.OnClick) }
            .config[SemanticsActions.OnClick].action?.invoke()
        // Card v2: its header's switch says Private; a line only once there is something to say (Visible here).
        pumpUntil("its switch") { runCatching { switchIn(FloatingWindow.ASSIST_CARD) }.isSuccess }
        assertEquals(ToggleableState.On, switchIn(FloatingWindow.ASSIST_CARD).config[SemanticsProperties.ToggleableState])
        assertTrue("no Private line", texts(FloatingWindow.ASSIST_CARD).none { it.startsWith("Private") && it != "Private" })

        switchIn(FloatingWindow.ASSIST_CARD).config[SemanticsActions.OnClick].action?.invoke()
        pumpUntil("in the card") { shownLine in texts(FloatingWindow.ASSIST_CARD) }
        assertEquals("only the card", LiveWindow.ALL - LiveWindow.ASSIST, ShareGuard.captureHidden.value)
    }

    // ---- Live Translate's box -----------------------------------------------------------------------------------------

    @Test
    fun `Live Translate's box makes room for its line, the same in both states, and none without it`() {
        val box = TranslateTextView(app, subtitles = false)
        box.style(16, 2, com.echoledger.mobile.translate.BoxBackground.DARK, showOriginal = false, language = "en")
        val plain = box.preferredHeight()
        box.share(true)
        val hidden = box.preferredHeight()
        box.share(false)
        val shown = box.preferredHeight()
        assertTrue("the line takes room: $plain → $hidden", hidden > plain)
        assertEquals("both states have a line", hidden, shown)
        box.share(null)
        assertEquals(plain, box.preferredHeight())
    }

    @Test
    fun `Live Translate opens Private and its toolbar switch makes only it Visible, still on screen`() {
        val overlay = TranslateOverlay(app, subtitles = false, actions = NoTranslateActions)
        assertTrue(overlay.show(null, 0.8f, showGrip = true))
        closers += { overlay.hideAll() }
        overlay.showToolbar()
        val label = app.getString(R.string.share_switch)
        val toolbar = nodes(FloatingWindow.LIVE_TRANSLATE_TOOLBAR)
        val switch = toolbar.single { it.config.getOrNull(SemanticsProperties.ContentDescription)?.contains(label) == true }
        assertEquals("Private from the start", ToggleableState.On, switch.config[SemanticsProperties.ToggleableState])
        assertTrue(secure(FloatingWindow.LIVE_TRANSLATE))
        switch.config[SemanticsActions.OnClick].action?.invoke()
        idle()
        assertFalse("Visible: the flag goes", secure(FloatingWindow.LIVE_TRANSLATE))
        assertEquals(LiveWindow.ALL - LiveWindow.TRANSLATE, ShareGuard.captureHidden.value)
        pumpUntil("the toolbar's switch shows Visible") {
            nodes(FloatingWindow.LIVE_TRANSLATE_TOOLBAR).single {
                it.config.getOrNull(SemanticsProperties.ContentDescription)?.contains(label) == true
            }.config[SemanticsProperties.ToggleableState] == ToggleableState.Off
        }
        assertEquals(android.view.View.VISIBLE, window(FloatingWindow.LIVE_TRANSLATE).visibility)
    }

    private object NoTranslateActions : TranslateBoxActions {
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

        override fun onPlaced(placement: com.echoledger.mobile.translate.BoxPlacement) = Unit
    }
}
