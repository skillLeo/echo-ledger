package com.echoledger.mobile.overlay

import android.view.KeyEvent
import android.view.WindowManager
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.performSemanticsAction
import com.echoledger.mobile.core.ShareGuard
import com.echoledger.mobile.data.CaptionStyle
import com.echoledger.mobile.madad.CallPerson
import com.echoledger.mobile.madad.SavedCall
import com.echoledger.mobile.madad.call.CallBubble
import com.echoledger.mobile.madad.call.CallPeople
import com.echoledger.mobile.madad.call.CallUnlock
import com.echoledger.mobile.madad.call.CallUnlockActivity
import com.echoledger.mobile.madad.call.PeopleHost
import com.echoledger.mobile.madad.call.PlayedCall
import com.echoledger.mobile.madad.call.Story
import com.echoledger.mobile.madad.call.WhoAnswer
import com.echoledger.mobile.madad.keeper.Keeper
import com.echoledger.mobile.madad.keeper.MadadLibrary
import com.echoledger.mobile.madad.keeper.Recorded
import com.echoledger.mobile.recording.PillState
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import java.time.Duration
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.async
import kotlinx.coroutines.flow.MutableStateFlow
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.robolectric.Robolectric
import org.robolectric.Shadows.shadowOf
import org.robolectric.shadow.api.Shadow
import org.robolectric.shadows.ShadowSettings
import org.robolectric.shadows.ShadowWindowManagerImpl

/** "Who is this call with?" in the real window over the call's app: whose the keyboard and Back are, and the app lock. */
@OptIn(ExperimentalCoroutinesApi::class)
class PickInWindowTest : ScreenTest() {
    private val scope = CoroutineScope(Dispatchers.Unconfined)
    private val people = CallPeople(
        object : PeopleHost {
            override suspend fun unlocked() = true

            override suspend fun everybody() = listOf(CallPerson("p_1", "Harbor Foods"))

            override suspend fun maybe() = WhoAnswer()

            override suspend fun add(name: String) = CallPerson("p_new", name)
        },
        scope
    )
    private val closers = mutableListOf<() -> Unit>()

    @Before
    fun begin() {
        MadadLibrary.need()
        ShadowSettings.setCanDrawOverlays(true)
    }

    @After
    fun closeAll() {
        closers.asReversed().forEach { runCatching { it() } }
        CallUnlockActivity.prompt = asked
        ShareGuard.resetForTest()
    }

    private val asked = CallUnlockActivity.prompt

    private fun window() = Shadow.extract<ShadowWindowManagerImpl>(app.getSystemService(WindowManager::class.java)).views.single {
        (it.layoutParams as? WindowManager.LayoutParams)?.title == FloatingWindow.CAPTIONS.title
    }

    private val params get() = window().layoutParams as WindowManager.LayoutParams

    private val hasKeyboard get() = params.flags and WindowManager.LayoutParams.FLAG_NOT_FOCUSABLE == 0

    private fun until(what: String, check: () -> Boolean) = pumpUntil(what) {
        shadowOf(android.os.Looper.getMainLooper()).idleFor(Duration.ofMillis(50))
        check()
    }

    /** A person's press: the button is there as soon as the window shows the running call. */
    private fun ask() {
        val label = SavedCall.words("en").word("L.pickT")
        val button = SemanticsMatcher("asks who the call is with") { it.config.getOrNull(SemanticsActions.OnClick)?.label == label }
        until("the button") { compose.onAllNodes(button).fetchSemanticsNodes(atLeastOneRootRequired = false).isNotEmpty() }
        compose.onNode(button).performSemanticsAction(SemanticsActions.OnClick)
    }

    private fun back() {
        for (action in listOf(KeyEvent.ACTION_DOWN, KeyEvent.ACTION_UP)) window().dispatchKeyEvent(KeyEvent(action, KeyEvent.KEYCODE_BACK))
    }

    @Test
    fun `the keyboard and Back are the window's only while the question is open`() {
        val play = PlayedCall(Story(), true, Recorded(false, "on", "Google Meet", "en", "ur", null)) { Keeper() }
        closers += { play.call.forget() }
        play.until(20_000)
        val panel = CaptionPanel(app, MutableStateFlow(CaptionFeed()), MutableStateFlow(PillState()), CaptionStyle(), {}, {}, {})
        panel.call = CallBubble(MutableStateFlow(play.call), { "en" }, {}, {}, people)
        panel.show()
        closers += { panel.hide() }
        assertFalse("the keyboard is the call's app's", hasKeyboard)
        val small = params.width

        ask()
        until("the question") { hasKeyboard }
        assertEquals("the whole screen", WindowManager.LayoutParams.MATCH_PARENT, params.width)
        back()
        until("the call again") { !hasKeyboard }
        assertFalse(people.now.value.open)
        assertEquals("the small window where it was", small, params.width)

        // Closed with the question open: the window that comes next takes no keyboard and shows no names.
        ask()
        until("the question once more") { hasKeyboard }
        panel.hide()
        until("its end") { !people.now.value.open }
        panel.show()
        until("the window") { panel.showing }
        assertFalse(hasKeyboard)
    }

    @Test
    fun `the app lock is asked on a page of its own, and only a yes counts`() {
        for (answer in listOf(true, false)) {
            CallUnlockActivity.prompt = { _, done -> done(answer) }
            val unlocked = scope.async { CallUnlock.ask(app) }
            val page = shadowOf(app).nextStartedActivity
            assertEquals(CallUnlockActivity::class.java.name, page.component?.className)
            assertTrue(CallUnlock.isAsked)
            Robolectric.buildActivity(CallUnlockActivity::class.java, page).setup()
            until("the answer") { unlocked.isCompleted }
            assertEquals(answer, unlocked.getCompleted())
            assertFalse(CallUnlock.isAsked)
        }

        // Away without an answer: that is a no. And a page nobody waits for asks nothing.
        CallUnlockActivity.prompt = { _, _ -> }
        val left = scope.async { CallUnlock.ask(app) }
        Robolectric.buildActivity(CallUnlockActivity::class.java, shadowOf(app).nextStartedActivity).setup().destroy()
        until("the no") { left.isCompleted }
        assertFalse(left.getCompleted())
        var prompts = 0
        CallUnlockActivity.prompt = { _, _ -> prompts++ }
        assertTrue(Robolectric.buildActivity(CallUnlockActivity::class.java).setup().get().isFinishing)
        assertEquals(0, prompts)
    }
}
