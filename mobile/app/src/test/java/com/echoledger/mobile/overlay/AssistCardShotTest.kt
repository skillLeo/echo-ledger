package com.echoledger.mobile.overlay

import android.os.Looper
import com.echoledger.mobile.assist.AssistHub
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.assist.AssistAdapter
import com.echoledger.mobile.ui.v2.assist.AssistMessage
import com.echoledger.mobile.ui.v2.assist.HintLevel
import com.echoledger.mobile.ui.v2.assist.MeetingType
import com.echoledger.mobile.ui.v2.assist.ScreenAnswer
import com.echoledger.mobile.ui.v2.assist.SendKind
import com.echoledger.mobile.ui.v2.assist.ThinkingLevel
import com.echoledger.mobile.ui.v2.shell.UiFlags
import java.time.Duration
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.emptyFlow
import kotlinx.coroutines.runBlocking
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Before
import org.junit.Test
import org.robolectric.Shadows.shadowOf
import org.robolectric.shadows.ShadowSettings

/**
 * The Live Assist card off the screen for a picture (the pill's screenshot or screen help's look) while its call ends:
 * the ended card's screen help answers stay on it as when it was showing, and it comes back after the picture.
 */
class AssistCardShotTest : AppTest() {
    private val scope = CoroutineScope(SupervisorJob())
    private val sessions = MutableStateFlow<AssistAdapter?>(null)

    /** A session whose card has screen help answers ([answered]) or none. */
    private class Session(answered: Boolean) : AssistAdapter {
        private val said = if (answered) listOf(AssistMessage.ScreenAnswered(ScreenAnswer("sh1", say = "Click Save."))) else emptyList()
        override val messages: Flow<AssistMessage> = emptyFlow()
        override val meetingType: MeetingType? = null
        override suspend fun snapshot(): List<AssistMessage> = said
        override fun send(kind: SendKind) = Unit
        override fun setHintLevel(level: HintLevel) = Unit
        override fun setThinking(level: ThinkingLevel) = Unit
        override fun feedback(suggestionId: String, used: Boolean) = Unit
        override fun reportShown(suggestionId: String, renderMs: Long) = Unit
        override fun end() = Unit
    }

    @Before
    fun screenHelpOn() {
        ShadowSettings.setCanDrawOverlays(true)
        runBlocking { app.graph.settings.update { it.copy(uiFlags = it.uiFlags + (UiFlags.SCREEN_HELP to true)) } }
        pumpUntil("the app sees the flag") { app.graph.liveSettings.value?.uiFlags?.get(UiFlags.SCREEN_HELP) == true }
        AssistCardWindow.follow(app, scope, sessions)
    }

    @After
    fun stop() {
        scope.cancel()
        AssistCardWindow.hide()
    }

    private fun idle(ms: Long) = shadowOf(Looper.getMainLooper()).idleFor(Duration.ofMillis(ms))

    private fun running(answered: Boolean): Session {
        val session = Session(answered)
        sessions.value = session
        idle(50)
        assertEquals(session, AssistCardWindow.showing)
        return session
    }

    @Test
    fun `a call that ends while its card is away for a picture keeps its answers, and the card comes back after it`() {
        val session = running(answered = true)
        assertEquals(session, AssistCardWindow.hideForShot())
        assertNull(AssistCardWindow.showing)

        sessions.value = null
        idle(AssistCardWindow.ENDED_VISIBLE_MS + 100)
        assertNull("never back while Android's dialog is up", AssistCardWindow.showing)
        AssistCardWindow.backFromShot(app, session)
        assertEquals("back with its answers until Close", session, AssistCardWindow.showing)
        idle(60_000)
        assertEquals(session, AssistCardWindow.showing)
    }

    @Test
    fun `a picture that ends within the ended card's moment brings the card back, and its answers keep it`() {
        val session = running(answered = true)
        AssistCardWindow.hideForShot()
        sessions.value = null
        idle(1_000)
        AssistCardWindow.backFromShot(app, session)
        assertEquals("Live Assist ended shows its moment", session, AssistCardWindow.showing)
        idle(AssistCardWindow.ENDED_VISIBLE_MS)
        assertEquals("its answers stay", session, AssistCardWindow.showing)
    }

    /** Showing, away for a picture, in its last moment, or kept for its answers: whoever signs in next sees none of it. */
    @Test
    fun `when its person leaves, nothing of the card stays or comes back`() {
        val moments = mapOf<String, (Session) -> Unit>(
            "while the call is helped" to {},
            "away for a picture" to { AssistCardWindow.hideForShot() },
            "as its end shows" to {
                sessions.value = null
                idle(1_000)
            },
            "kept for its answers" to {
                sessions.value = null
                idle(AssistCardWindow.ENDED_VISIBLE_MS + 100)
            }
        )
        for ((moment, until) in moments) {
            val session = running(answered = true)
            until(session)

            AssistHub.personLeft()
            AssistCardWindow.personLeft()
            sessions.value = null
            assertNull(moment, AssistCardWindow.showing)
            idle(AssistCardWindow.ENDED_VISIBLE_MS + 100)
            AssistCardWindow.backFromShot(app, session)
            assertNull(moment, AssistCardWindow.showing)
        }
    }

    @Test
    fun `without answers, a call that ended while its card was away is gone once its moment is over`() {
        val session = running(answered = false)
        AssistCardWindow.hideForShot()
        sessions.value = null
        idle(AssistCardWindow.ENDED_VISIBLE_MS + 100)
        AssistCardWindow.backFromShot(app, session)
        assertNull(AssistCardWindow.showing)
    }

    @Test
    fun `a running call's card comes back after the picture, and a kept card after another picture`() {
        val session = running(answered = true)
        AssistCardWindow.hideForShot()
        AssistCardWindow.backFromShot(app, session)
        assertEquals(session, AssistCardWindow.showing)

        // The call ends with its card showing: its answers keep it; the pill's next picture takes it away and back.
        sessions.value = null
        idle(AssistCardWindow.ENDED_VISIBLE_MS + 100)
        assertEquals(session, AssistCardWindow.showing)
        assertEquals(session, AssistCardWindow.hideForShot())
        AssistCardWindow.backFromShot(app, session)
        assertEquals(session, AssistCardWindow.showing)
    }
}
