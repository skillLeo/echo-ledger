package com.echoledger.mobile.ui.v2

import android.content.Context
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onAllNodesWithTag
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performTextInput
import com.echoledger.mobile.assist.ScreenLooks
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.assist.AssistAdapter
import com.echoledger.mobile.ui.v2.assist.AssistMessage
import com.echoledger.mobile.ui.v2.assist.CARD_V2_TAG
import com.echoledger.mobile.ui.v2.assist.CardV2
import com.echoledger.mobile.ui.v2.assist.HintLevel
import com.echoledger.mobile.ui.v2.assist.LiveMode
import com.echoledger.mobile.ui.v2.assist.MeetingType
import com.echoledger.mobile.ui.v2.assist.SCREEN_HELP_LOOK_TAG
import com.echoledger.mobile.ui.v2.assist.SCREEN_HELP_SHEET_TAG
import com.echoledger.mobile.ui.v2.assist.SCREEN_HELP_TAG
import com.echoledger.mobile.ui.v2.assist.SCREEN_HELP_TURN_ON_TAG
import com.echoledger.mobile.ui.v2.assist.ScreenRequest
import com.echoledger.mobile.ui.v2.assist.SendKind
import com.echoledger.mobile.ui.v2.assist.ThinkingLevel
import com.echoledger.mobile.ui.v2.assist.V2AssistHost
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.emptyFlow
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/**
 * The host's screen help (V23-28): off for each call until ⋯ turns it on; the first time on this phone its sheet first,
 * then never again; a press is the only thing that asks Android for a picture; a question alone goes to the session.
 */
class ScreenHelpHostTest : ScreenTest() {
    private class Session(override val messages: Flow<AssistMessage> = emptyFlow()) : AssistAdapter {
        override val meetingType: MeetingType? = null
        override val screenHelp: Boolean = true
        val asked = mutableListOf<ScreenRequest>()

        override suspend fun snapshot() = listOf<AssistMessage>(
            AssistMessage.Ready("s1", LiveMode.Balanced, emptyList(), false, null, rewrites = listOf("shorter"), keyWords = true)
        )

        override fun screenHelp(request: ScreenRequest): Boolean {
            asked += request
            return true
        }

        override fun send(kind: SendKind) = Unit

        override fun setHintLevel(level: HintLevel) = Unit

        override fun setThinking(level: ThinkingLevel) = Unit

        override fun feedback(suggestionId: String, used: Boolean) = Unit

        override fun reportShown(suggestionId: String, renderMs: Long) = Unit

        override fun end() = Unit
    }

    /** Each time Android's dialog would be asked for. */
    private var captures = 0
    private lateinit var looks: ScreenLooks

    @Before
    fun looks() {
        looks = ScreenLooks(
            capture = { _, _ ->
                captures++
                true
            },
            keeper = { _, _ -> false },
            liveRecording = { null }
        )
        ScreenLooks.replace(looks)
    }

    @After
    fun noLooks() {
        ScreenLooks.replace(null)
    }

    private fun prefs() = app.getSharedPreferences(CardV2.PREFS, Context.MODE_PRIVATE)

    private fun open(session: Session = Session()): Session {
        show { V2AssistHost(session, startExpanded = true, cardV2 = true, screenHelp = true) }
        pumpUntil("card v2") { compose.onAllNodesWithTag(CARD_V2_TAG).fetchSemanticsNodes().isNotEmpty() }
        return session
    }

    private fun switch(words: String) {
        compose.onNodeWithContentDescription("More").performClick()
        compose.onNodeWithText(words).performClick()
        compose.waitForIdle()
    }

    @Test
    fun `the first time its sheet comes first, Turn on is kept, and after that the switch turns it on at once`() {
        open()
        compose.onAllNodesWithTag(SCREEN_HELP_TAG).assertCountEquals(0)
        assertFalse(looks.state.value.on)
        switch("Screen help: Off")
        compose.onNodeWithTag(SCREEN_HELP_SHEET_TAG).assertExists()
        // Nothing is on, and nothing is asked of Android, until Turn on.
        assertFalse(looks.state.value.on)
        compose.onNodeWithTag(SCREEN_HELP_TURN_ON_TAG).performClick()
        compose.waitForIdle()
        assertTrue(prefs().getBoolean(CardV2.SCREEN_INTRO, false))
        assertTrue(looks.state.value.on)
        compose.onAllNodesWithTag(SCREEN_HELP_SHEET_TAG).assertCountEquals(0)
        assertEquals(0, captures)
        compose.onNodeWithTag(SCREEN_HELP_LOOK_TAG).performClick()
        assertEquals(1, captures)
        switch("Screen help: On for this call")
        assertFalse(looks.state.value.on)
        compose.onAllNodesWithTag(SCREEN_HELP_TAG).assertCountEquals(0)
        switch("Screen help: Off")
        compose.onAllNodesWithTag(SCREEN_HELP_SHEET_TAG).assertCountEquals(0)
        assertTrue(looks.state.value.on)
    }

    @Test
    fun `Not now leaves it off, and the sheet comes again next time`() {
        open()
        switch("Screen help: Off")
        compose.onNodeWithText("Not now").performClick()
        compose.waitForIdle()
        assertFalse(looks.state.value.on)
        assertFalse(prefs().getBoolean(CardV2.SCREEN_INTRO, false))
        switch("Screen help: Off")
        compose.onNodeWithTag(SCREEN_HELP_SHEET_TAG).assertExists()
    }

    @Test
    fun `a question alone goes to the session with no picture, and its chips can ask again`() {
        prefs().edit().putBoolean(CardV2.SCREEN_INTRO, true).commit()
        val session = open()
        switch("Screen help: Off")
        compose.onNodeWithText("Ask").performClick()
        compose.onNode(
            hasSetTextAction() and hasText("Ask about the screen", substring = true)
        ).performTextInput("Why does the build fail?")
        compose.onNodeWithContentDescription("Ask without a picture").performClick()
        pumpUntil("the request") { session.asked.isNotEmpty() }
        assertEquals("Why does the build fail?", session.asked.single().question)
        assertNull(session.asked.single().frame)
        assertEquals(0, captures)
        assertTrue(looks.state.value.canAgain)
    }
}
