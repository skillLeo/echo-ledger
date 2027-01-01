package com.echoledger.mobile.overlay

import android.os.Looper
import android.provider.Settings
import android.view.ViewGroup
import android.view.WindowManager
import androidx.compose.ui.node.RootForTest
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsNode
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import com.echoledger.mobile.recording.LiveRecording
import com.echoledger.mobile.recording.PillState
import com.echoledger.mobile.recording.RecordingService
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.signInLocally
import com.echoledger.mobile.ui.v2.assist.AssistAdapter
import com.echoledger.mobile.ui.v2.assist.AssistMessage
import com.echoledger.mobile.ui.v2.assist.HintLevel
import com.echoledger.mobile.ui.v2.assist.MeetingType
import com.echoledger.mobile.ui.v2.assist.SendKind
import com.echoledger.mobile.ui.v2.assist.ThinkingLevel
import com.echoledger.mobile.ui.v2.shell.UiFlags
import java.time.Duration
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.emptyFlow
import kotlinx.coroutines.runBlocking
import org.junit.After
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.robolectric.Shadows.shadowOf
import org.robolectric.shadow.api.Shadow
import org.robolectric.shadows.ShadowSettings
import org.robolectric.shadows.ShadowWindowManagerImpl

/** What floats over other apps during a call names its caller only to the person the call began under. */
class RunningCallWindowsTest : AppTest() {
    private val closers = mutableListOf<() -> Unit>()

    private val windows = listOf(FloatingWindow.RECORDING_CONTROLS, FloatingWindow.ASSIST_CARD)

    @Before
    fun allowOverlays() {
        ShadowSettings.setCanDrawOverlays(true)
        animatorScale(0f)
    }

    @After
    fun closeWindows() {
        closers.forEach { runCatching(it) }
        RecordingService.live.value = LiveRecording()
        animatorScale(1f)
        // The last frame that the windows asked for: lost with this test, it would leave the next one's windows without any.
        idle()
    }

    private fun idle() = shadowOf(Looper.getMainLooper()).idleFor(Duration.ofMillis(50))

    /** At 0, as Remove animations sets it, the red dot of a recording stands still: its pulse never lets the looper go idle. */
    private fun animatorScale(scale: Float) {
        Settings.Global.putFloat(app.contentResolver, Settings.Global.ANIMATOR_DURATION_SCALE, scale)
    }

    /** All that a floating window says. */
    private fun says(window: FloatingWindow): String = nodes(window).joinToString(" | ") { node ->
        val said = node.config.getOrNull(SemanticsProperties.Text).orEmpty().map { it.text } +
            node.config.getOrNull(SemanticsProperties.ContentDescription).orEmpty()
        said.joinToString(" | ")
    }

    private fun nodes(window: FloatingWindow): List<SemanticsNode> {
        idle()
        val windows = Shadow.extract<ShadowWindowManagerImpl>(app.getSystemService(WindowManager::class.java)).views
        val view = windows.single { (it.layoutParams as? WindowManager.LayoutParams)?.title == window.title } as ViewGroup
        val roots = generateSequence(listOf<Any>(view)) { level ->
            level.filterIsInstance<ViewGroup>().flatMap { group -> (0 until group.childCount).map(group::getChildAt) }.ifEmpty { null }
        }
        fun all(node: SemanticsNode): List<SemanticsNode> = listOf(node) + node.children.flatMap(::all)
        return roots.flatten().filterIsInstance<RootForTest>().toList().flatMap { all(it.semanticsOwner.unmergedRootSemanticsNode) }
    }

    /** Waits until both windows name the caller, or neither does any more: each draws once it has read the settings. */
    private fun await(what: String, named: Boolean) {
        var said = emptyList<String>()
        val done = runCatching {
            pumpUntil(what) {
                said = windows.map(::says)
                said.all { ("Zainab" in it) == named }
            }
        }
        assertTrue("$what: $said", done.isSuccess)
    }

    private fun signsIn(email: String, key: String) = runBlocking { app.signInLocally(server, email, key) }

    @Test
    fun `the pill and the assistant's card lose the caller's name while somebody else is here`() {
        signsIn("zainab@example.test", "1|eld_first")
        runBlocking { app.graph.settings.update { it.copy(uiFlags = it.uiFlags + (UiFlags.CARD_V2 to true)) } }
        val call = PillState(who = "Zainab's sister", call = true, source = "whatsapp", elapsedMs = 61_000)
        RecordingService.live.value = LiveRecording(active = true, who = call.who, source = "whatsapp", elapsedMs = 61_000)
        val pill = ControlPill(app, MutableStateFlow(call), {}, { _, _, _ -> }, "right", 0.2f, v2 = true, recording = { true })
        pill.show()
        closers += pill::hide
        val quiet = object : AssistAdapter {
            override val messages = emptyFlow<AssistMessage>()
            override val meetingType: MeetingType? = null

            override suspend fun snapshot() = emptyList<AssistMessage>()

            override fun send(kind: SendKind) = Unit

            override fun setHintLevel(level: HintLevel) = Unit

            override fun setThinking(level: ThinkingLevel) = Unit

            override fun feedback(suggestionId: String, used: Boolean) = Unit

            override fun reportShown(suggestionId: String, renderMs: Long) = Unit

            override fun end() = Unit
        }
        AssistCardWindow.show(app, quiet)
        closers += AssistCardWindow::hide
        // The card begins as a small dot: a tap opens it.
        fun dot() = nodes(FloatingWindow.ASSIST_CARD).mapNotNull { it.config.getOrNull(SemanticsActions.OnClick)?.action }.singleOrNull()
        pumpUntil("the assistant's dot") { dot() != null }
        dot()!!.invoke()
        await("both to name her caller to her", named = true)

        signsIn("owner@example.test", "2|eld_second")
        await("the name to go while somebody else is here", named = false)
        assertTrue("the call goes on: ${says(windows[0])}", "1:01" in says(windows[0]))

        signsIn("zainab@example.test", "3|eld_third")
        await("the name to be back with her", named = true)
    }
}
