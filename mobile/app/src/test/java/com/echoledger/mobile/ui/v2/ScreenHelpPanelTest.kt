package com.echoledger.mobile.ui.v2

import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.graphics.toPixelMap
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.assertContentDescriptionEquals
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.captureToImage
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onAllNodesWithContentDescription
import androidx.compose.ui.test.onAllNodesWithTag
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performTextInput
import com.echoledger.mobile.assist.ScreenHelp
import com.echoledger.mobile.assist.ScreenLooks
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.ui.v2.assist.AssistCard
import com.echoledger.mobile.ui.v2.assist.AssistMessage
import com.echoledger.mobile.ui.v2.assist.CARD_V2_CONSENT_TAG
import com.echoledger.mobile.ui.v2.assist.CARD_V2_HELP_TAG
import com.echoledger.mobile.ui.v2.assist.CARD_V2_SCREEN_SWITCH_TAG
import com.echoledger.mobile.ui.v2.assist.CardState
import com.echoledger.mobile.ui.v2.assist.CodeBlock
import com.echoledger.mobile.ui.v2.assist.EndStatus
import com.echoledger.mobile.ui.v2.assist.LiveMode
import com.echoledger.mobile.ui.v2.assist.PlanItem
import com.echoledger.mobile.ui.v2.assist.SCREEN_HELP_AFTER_TAG
import com.echoledger.mobile.ui.v2.assist.SCREEN_HELP_ANSWER_TAG
import com.echoledger.mobile.ui.v2.assist.SCREEN_HELP_ASK_FIRST_TAG
import com.echoledger.mobile.ui.v2.assist.SCREEN_HELP_ASK_TAG
import com.echoledger.mobile.ui.v2.assist.SCREEN_HELP_CLOSE_TAG
import com.echoledger.mobile.ui.v2.assist.SCREEN_HELP_CODE_TAG
import com.echoledger.mobile.ui.v2.assist.SCREEN_HELP_ERROR_TAG
import com.echoledger.mobile.ui.v2.assist.SCREEN_HELP_LOOKED_TAG
import com.echoledger.mobile.ui.v2.assist.SCREEN_HELP_LOOK_TAG
import com.echoledger.mobile.ui.v2.assist.SCREEN_HELP_MORE_TAG
import com.echoledger.mobile.ui.v2.assist.SCREEN_HELP_ONE_LINE_TAG
import com.echoledger.mobile.ui.v2.assist.SCREEN_HELP_QUICK_TAG
import com.echoledger.mobile.ui.v2.assist.SCREEN_HELP_SEND_ANYWAY_TAG
import com.echoledger.mobile.ui.v2.assist.SCREEN_HELP_SHEET_TAG
import com.echoledger.mobile.ui.v2.assist.SCREEN_HELP_TAG
import com.echoledger.mobile.ui.v2.assist.SCREEN_HELP_TURN_ON_TAG
import com.echoledger.mobile.ui.v2.assist.ScreenAnswer
import com.echoledger.mobile.ui.v2.assist.ScreenAnswers
import com.echoledger.mobile.ui.v2.assist.ScreenAsk
import com.echoledger.mobile.ui.v2.assist.ScreenError
import com.echoledger.mobile.ui.v2.assist.ScreenHelpActions
import com.echoledger.mobile.ui.v2.assist.ScreenHelpUi
import com.echoledger.mobile.ui.v2.assist.ScreenHelpWords
import com.echoledger.mobile.ui.v2.assist.ScreenState
import com.echoledger.mobile.ui.v2.assist.SuggestionKind
import com.echoledger.mobile.ui.v2.assist.V2AssistCardV2
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.annotation.GraphicsMode

/**
 * Screen help on card v2 (V23-28): nothing of it without its flag or until ⋯ turns it on for the call; the first-time
 * sheet with no warning line; Look at screen and Ask; the line to say at once while it looks; the question before an
 * unchecked picture or a question with a key goes; the answer's Say and Code; its chips while the request is kept;
 * a button that never changes size; the plan's lines; and the answers after the call.
 */
class ScreenHelpPanelTest : ScreenTest() {
    private val ready = AssistMessage.Ready(
        "s1",
        LiveMode.Balanced,
        emptyList(),
        false,
        null,
        rewrites = listOf("shorter"),
        keyWords = true
    )
    private val live = AssistCard.reduce(listOf(ready), CardState(cardV2 = true))

    /** What the panel's actions were called with, in order. */
    private val did = mutableListOf<String>()
    private val actions = ScreenHelpActions(
        onSheetDone = { did += "sheet $it" },
        onLook = { did += "look [$it]" },
        onAsk = { did += "ask [$it]" },
        onLookCloser = { did += "closer" },
        onAgain = { kind, of -> did += "again $kind $of" },
        onKeep = { did += "keep" },
        onSendAnyway = { did += "send anyway" },
        onDropLook = { did += "drop" },
        onCopy = { did += "copy [$it]" },
        onPlans = { did += "plans" },
        onTyping = { did += "typing $it" },
        onClose = { did += "close" }
    )

    private fun card(state: CardState, ui: ScreenHelpUi?, switched: IntArray = IntArray(1)) = show {
        V2AssistCardV2(state, {}, {}, {}, {}, {}, screenHelp = ui, onScreenHelpSwitch = { switched[0]++ })
    }

    private fun ui(
        looks: ScreenLooks.State = ScreenLooks.State(on = true),
        screen: ScreenState = ScreenState(),
        available: Boolean = true
    ) = ScreenHelpUi(looks, screen, available = available, actions = actions)

    private fun answered(answer: ScreenAnswer) = ScreenState(answers = listOf(answer.copy(atMs = 1_000)))

    /** Kept: its chips ask again about it. */
    private val kept = ScreenLooks.State(on = true, canAgain = true, lastAtMs = 1_000)

    @Test
    fun `without its flag the card has no screen help, and with it the switch is in the card's menu, off`() {
        val switched = IntArray(1)
        var ui: ScreenHelpUi? by mutableStateOf(null)
        show { V2AssistCardV2(live, {}, {}, {}, {}, {}, screenHelp = ui, onScreenHelpSwitch = { switched[0]++ }) }
        compose.onNodeWithContentDescription("More").performClick()
        compose.onAllNodesWithTag(CARD_V2_SCREEN_SWITCH_TAG).assertCountEquals(0)
        compose.onAllNodesWithText("Screen help", substring = true).assertCountEquals(0)
        compose.onNodeWithContentDescription("More").performClick()
        ui = ui(ScreenLooks.State(on = false))
        compose.waitForIdle()
        // Off by default: nothing of it on the card until the person turns it on.
        compose.onAllNodesWithTag(SCREEN_HELP_TAG).assertCountEquals(0)
        compose.onNodeWithContentDescription("More").performClick()
        compose.onNodeWithText("Screen help: Off").performClick()
        assertEquals(1, switched[0])
        ui = ui(ScreenLooks.State(on = true))
        compose.waitForIdle()
        compose.onNodeWithTag(SCREEN_HELP_LOOK_TAG).assertExists()
        compose.onNodeWithContentDescription("More").performClick()
        compose.onNodeWithText("Screen help: On for this call").assertExists()
    }

    @Test
    fun `the first time, the sheet says what it does with no warning line, and Turn on or Not now answers it`() {
        card(live, ScreenHelpUi(ScreenLooks.State(), ScreenState(), sheet = true, actions = actions))
        compose.onNodeWithTag(SCREEN_HELP_SHEET_TAG).assertExists()
        compose.onNodeWithText("Turn on screen help?").assertExists()
        compose.onNodeWithText(
            "Apps that keep their screen private, like password managers, come out black and are never sent."
        ).assertExists()
        // D9: no warning lines in the product.
        listOf("test", "exam", "interview", "not for").forEach {
            compose.onAllNodes(hasText(it, substring = true, ignoreCase = true) and hasAnyAncestor(hasTestTag(SCREEN_HELP_SHEET_TAG)))
                .assertCountEquals(0)
        }
        compose.onNodeWithText("Not now").performClick()
        compose.onNodeWithTag(SCREEN_HELP_TURN_ON_TAG).performClick()
        assertEquals(listOf("sheet false", "sheet true"), did)
    }

    @Test
    fun `on, it says once what it does, and Look at screen sends the typed question while Ask sends it alone`() {
        card(live, ui())
        compose.onNodeWithTag(SCREEN_HELP_ONE_LINE_TAG).assertExists()
        compose.onNodeWithText("The phone can't check a picture for passwords, keys or test pages", substring = true).assertExists()
        compose.onNodeWithTag(SCREEN_HELP_LOOK_TAG).performClick()
        compose.onNodeWithTag(SCREEN_HELP_ASK_TAG).performClick()
        val field = compose.onNode(hasSetTextAction() and hasText("Ask about the screen", substring = true))
        field.performTextInput("  What does this error mean?  ")
        compose.onNodeWithContentDescription("Ask without a picture").performClick()
        // The field closes with its question sent, and the card's window gives the keyboard back.
        compose.onAllNodes(hasSetTextAction() and hasText("Ask about the screen", substring = true)).assertCountEquals(0)
        compose.onNodeWithTag(SCREEN_HELP_ASK_TAG).performClick()
        compose.onNode(hasSetTextAction() and hasText("Ask about the screen", substring = true)).performTextInput("Which line?")
        compose.onNodeWithTag(SCREEN_HELP_LOOK_TAG).performClick()
        assertEquals(
            listOf(
                "look []",
                "typing true",
                "ask [What does this error mean?]",
                "typing false",
                "typing true",
                "look [Which line?]",
                "typing false"
            ),
            did
        )
    }

    @Test
    fun `Look at screen keeps its place and size while it looks, and the line to say shows at once`() {
        var looks by mutableStateOf(ScreenLooks.State(on = true))
        show { V2AssistCardV2(live, {}, {}, {}, {}, {}, screenHelp = ScreenHelpUi(looks, ScreenState(), actions = actions)) }
        val before = compose.onNodeWithTag(SCREEN_HELP_LOOK_TAG).fetchSemanticsNode().boundsInRoot
        compose.onAllNodesWithTag(SCREEN_HELP_QUICK_TAG).assertCountEquals(0)
        looks = looks.copy(capturing = true)
        compose.waitForIdle()
        val looking = compose.onNodeWithTag(SCREEN_HELP_LOOK_TAG)
        looking.assertIsNotEnabled()
        assertEquals("Looking", looking.fetchSemanticsNode().config.getOrNull(SemanticsProperties.Text)?.joinToString())
        assertEquals(before, looking.fetchSemanticsNode().boundsInRoot)
        compose.onNodeWithText("Let me take a quick look at this.").assertExists()
        // Only one look at a time.
        looking.performClick()
        assertTrue(did.isEmpty())
    }

    @Test
    fun `a picture the phone couldn't check, or a question with a key, asks first`() {
        var looks by mutableStateOf(ScreenLooks.State(on = true, capturing = false, ask = ScreenLooks.Ask.Unread))
        show { V2AssistCardV2(live, {}, {}, {}, {}, {}, screenHelp = ScreenHelpUi(looks, ScreenState(), actions = actions)) }
        compose.onNodeWithTag(SCREEN_HELP_ASK_FIRST_TAG).assertExists()
        compose.onNodeWithText("Couldn't check this screen for passwords or keys. Send it anyway?").assertExists()
        // While it asks, nothing else goes.
        compose.onNodeWithTag(SCREEN_HELP_LOOK_TAG).assertIsNotEnabled()
        compose.onNodeWithTag(SCREEN_HELP_SEND_ANYWAY_TAG).performClick()
        looks = looks.copy(ask = ScreenLooks.Ask.Secret)
        compose.waitForIdle()
        compose.onNodeWithText("This question seems to have a password or key in it. Send it anyway?").assertExists()
        compose.onNodeWithText("Don't send").performClick()
        assertEquals(listOf("send anyway", "drop"), did)
    }

    @Test
    fun `an answer says what to say with its key words but never their marks, and Copy takes it plain`() {
        val answer = ScreenAnswer("sh1", say = "Click ⟦Save⟧, then reload the page.", looked = true)
        card(live, ui(kept.copy(looked = ScreenLooks.Looked(1_000, kept = false, keeping = false, canKeep = true)), answered(answer)))
        compose.onNodeWithText("Click Save, then reload the page.").assertExists()
        compose.onAllNodesWithText("⟦", substring = true).assertCountEquals(0)
        // No Code view without code.
        compose.onAllNodesWithText("Code").assertCountEquals(0)
        compose.onNodeWithTag(SCREEN_HELP_LOOKED_TAG).assertExists()
        compose.onNodeWithText("Not saved", substring = true).assertExists()
        compose.onNodeWithContentDescription("Copy what to say").performClick()
        compose.onNodeWithText("Keep").performClick()
        compose.onNodeWithText("Look closer").performClick()
        assertEquals(listOf("copy [Click Save, then reload the page.]", "keep", "closer"), did)
    }

    @Test
    fun `its chips ask again about the kept request, also a question alone, and go when it is no longer kept`() {
        val answer = ScreenAnswer("sh1", say = "It's the cache.", looked = false)
        var looks by mutableStateOf(kept)
        // As the host passes it: the card's own screen answers.
        val state = AssistCard.reduce(live, AssistMessage.ScreenAnswered(answer.copy(atMs = 1_000)))
        show { V2AssistCardV2(state, {}, {}, {}, {}, {}, screenHelp = ScreenHelpUi(looks, state.screen, actions = actions)) }
        compose.onNodeWithContentDescription("Change this answer").assertExists()
        // One row of chips (D3): the answer's three, Explain in Urdu in its ⋯; the card's own three wait.
        compose.onAllNodesWithText("Shorter").assertCountEquals(1)
        compose.onNode(hasText("Explain in Urdu") and hasAnyAncestor(hasTestTag(SCREEN_HELP_ANSWER_TAG))).assertDoesNotExist()
        listOf("Shorter", "More detail").forEach {
            compose.onNode(hasText(it) and hasAnyAncestor(hasTestTag(SCREEN_HELP_ANSWER_TAG))).performClick()
        }
        // The answer's ⋯ has its own name: the card's ⋯ is the screen's one More.
        compose.onAllNodesWithContentDescription("More").assertCountEquals(1)
        compose.onNodeWithTag(SCREEN_HELP_MORE_TAG).assertContentDescriptionEquals("More for this answer")
        compose.onNodeWithTag(SCREEN_HELP_MORE_TAG).performClick()
        compose.onNodeWithText("Explain in Urdu").performClick()
        compose.onNode(hasText("Go deeper") and hasAnyAncestor(hasTestTag(SCREEN_HELP_ANSWER_TAG))).performClick()
        assertEquals(
            listOf(ScreenHelp.Again.Shorter, ScreenHelp.Again.Detailed, ScreenHelp.Again.Urdu, ScreenHelp.Again.Deeper).map {
                "again $it sh1"
            },
            did
        )
        // Five minutes on, the request is gone: the answer stays, its chips go.
        looks = ScreenLooks.State(on = true)
        compose.waitForIdle()
        compose.onNodeWithText("It's the cache.").assertExists()
        compose.onAllNodesWithContentDescription("Change this answer").assertCountEquals(0)
        compose.onAllNodesWithTag(SCREEN_HELP_MORE_TAG).assertCountEquals(0)
    }

    @Test
    fun `the card's next answer brings its own chips back, and the screen answer's go`() {
        val answer = ScreenAnswer("sh1", say = "It's the cache.", looked = false)
        var state by mutableStateOf(AssistCard.reduce(live, AssistMessage.ScreenAnswered(answer.copy(atMs = 1_000))))
        show { V2AssistCardV2(state, {}, {}, {}, {}, {}, screenHelp = ScreenHelpUi(kept, state.screen, actions = actions)) }
        compose.onNode(hasText("Shorter") and hasAnyAncestor(hasTestTag(SCREEN_HELP_ANSWER_TAG))).assertExists()
        state = AssistCard.reduce(
            listOf(
                AssistMessage.Turn("t1", other = true, text = "Is it ready?", final = true),
                AssistMessage.SuggestionStart("g1", "t1", SuggestionKind.Answer, false, null, LiveMode.Balanced, false),
                AssistMessage.Token("g1", "Nearly: one more build."),
                AssistMessage.SuggestionEnd("g1", EndStatus.Done)
            ),
            state
        )
        compose.waitForIdle()
        compose.onAllNodesWithText("Shorter").assertCountEquals(1)
        compose.onNode(hasText("Shorter") and hasAnyAncestor(hasTestTag(SCREEN_HELP_ANSWER_TAG))).assertDoesNotExist()
        compose.onNodeWithText("It's the cache.").assertExists()
    }

    @Test
    @GraphicsMode(GraphicsMode.Mode.NATIVE)
    fun `Look at screen is tonal, so Help me now is the card's one filled button`() {
        card(live, ui())
        // Each one's fill, just inside its top edge (no words there).
        fun fill(tag: String) = compose.onNodeWithTag(tag).captureToImage().toPixelMap().let { it[it.width / 2, 3] }
        val help = fill(CARD_V2_HELP_TAG)
        val look = fill(SCREEN_HELP_LOOK_TAG)
        assertTrue("Look at screen not filled as Help me now: $look and $help", look != help)
    }

    @Test
    fun `while a chip's answer comes the answer stays, its chips grey, and a line says a better one is coming`() {
        val answer = ScreenAnswer("sh1", say = "It's the cache.")
        // As the host passes it: the card's own screen answers, the newest after the card's.
        val state = AssistCard.reduce(live, AssistMessage.ScreenAnswered(answer.copy(atMs = 1_000)))
        val screen = state.screen.copy(asked = ScreenAsk(looked = true, atMs = 2_000, rewriteOf = "sh1", again = true))
        card(state, ui(kept, screen))
        compose.onNodeWithText("It's the cache.").assertExists()
        compose.onAllNodesWithTag(SCREEN_HELP_QUICK_TAG).assertCountEquals(0)
        compose.onNodeWithText("Working on a better answer…").assertExists()
        compose.onNode(hasText("Shorter") and hasAnyAncestor(hasTestTag(SCREEN_HELP_ANSWER_TAG))).performClick()
        assertTrue(did.isEmpty())
    }

    @Test
    fun `Code lays a change out as steps, the code left to right with Copy, and a check line that warns on data`() {
        val long = (1..20).joinToString("\n") { "UPDATE users SET plan = 'pro' WHERE id = $it;" }
        val answer = ScreenAnswer(
            "sh1",
            intent = "code",
            say = "I'd change ⟦the plan column⟧ for those users.",
            where = "migrations/2026_12.sql",
            plan = listOf(PlanItem("migrations/2026_12.sql", "new")),
            code = listOf(CodeBlock("sql", long, "migrations/2026_12.sql", null))
        )
        card(live, ui(kept, answered(answer)))
        compose.onNodeWithText("Code").performClick()
        codeFirst("Where it goes")
        compose.onNodeWithText("Steps (for you, not to read out)").assertExists()
        compose.onNodeWithText("Where it goes").assertExists()
        compose.onNodeWithText("Files to change").assertDoesNotExist()
        compose.onNodeWithContentDescription("Files to change").assertExists()
        compose.onNodeWithText("This changes data. Check it before you run it.").assertExists()
        compose.onNodeWithText("Show all (20 lines)").performScrollTo().performClick()
        compose.onAllNodesWithText("Show all", substring = true).assertCountEquals(0)
        compose.onNode(hasText("Copy") and hasAnyAncestor(hasTestTag(SCREEN_HELP_CODE_TAG))).performScrollTo().performClick()
        assertEquals(listOf("copy [$long]"), did)
        // What to say is under the steps, still without marks.
        compose.onNodeWithText("I'd change the plan column for those users.").assertExists()
    }

    /** The code shows first, without scrolling: where it goes and the files to change come under it. */
    private fun codeFirst(where: String) {
        // Where each starts in the answer's scroll, seen or not.
        val code = compose.onNodeWithTag(SCREEN_HELP_CODE_TAG).assertIsDisplayed().fetchSemanticsNode().positionInRoot.y
        val place = compose.onNodeWithText(where).fetchSemanticsNode().positionInRoot.y
        assertTrue("the code ($code) above where it goes ($place)", code < place)
        val files = compose.onNodeWithContentDescription(app.getString(com.echoledger.mobile.R.string.sh_files)).fetchSemanticsNode()
        assertTrue("the code above the files", code < files.positionInRoot.y)
    }

    @Test
    @org.robolectric.annotation.Config(qualifiers = "ur-ldrtl-w411dp-h2400dp-mdpi")
    fun `in urdu too the code shows first, left to right, without scrolling`() {
        val answer = ScreenAnswer(
            "sh1",
            intent = "code",
            say = "میں ⟦plan⟧ کالم بدلوں گا۔",
            where = "migrations/2026_12.sql",
            plan = listOf(PlanItem("migrations/2026_12.sql", "new"), PlanItem("app/Models/User.php", "edit")),
            code = listOf(CodeBlock("sql", "UPDATE users SET plan = 'pro' WHERE id = 7;", "migrations/2026_12.sql", null))
        )
        card(live, ui(kept, answered(answer)))
        compose.onNodeWithText(app.getString(com.echoledger.mobile.R.string.sh_code)).performClick()
        codeFirst(app.getString(com.echoledger.mobile.R.string.sh_where))
        compose.onNodeWithText("UPDATE users SET plan = 'pro' WHERE id = 7;", substring = true).assertIsDisplayed()
    }

    /** After the call in Urdu, each answer's time reads as the clock does ("9:05 AM", never "AM 9:05"). */
    @Test
    @org.robolectric.annotation.Config(qualifiers = "ur-ldrtl-w411dp-h2400dp-mdpi")
    fun `after the call in urdu each answer's time reads left to right`() {
        val at = 1_766_394_300_000L
        val ended = AssistCard.reduce(listOf(ready, AssistMessage.Ended), CardState(cardV2 = true)).let {
            it.copy(screen = ScreenState(answers = listOf(ScreenAnswer("sh1", say = "محفوظ کریں دبائیں۔", atMs = at))))
        }
        card(ended, ui(ScreenLooks.State(on = false), ended.screen))
        val time = ScreenHelpWords.time(at, android.text.format.DateFormat.is24HourFormat(app))
        compose.onNodeWithText("\u2066$time\u2069").assertExists()
    }

    @Test
    fun `a test page and a private app say why nothing was sent`() {
        var looks by mutableStateOf(ScreenLooks.State(on = true, line = ScreenLooks.Line.TestPage))
        show { V2AssistCardV2(live, {}, {}, {}, {}, {}, screenHelp = ScreenHelpUi(looks, ScreenState(), actions = actions)) }
        compose.onNodeWithText("Screen help isn't for tests and exams. Your question names one, so nothing was sent.").assertExists()
        looks = looks.copy(line = ScreenLooks.Line.PrivateApp)
        compose.waitForIdle()
        compose.onNodeWithText("This app keeps its screen private, so screen help can't see it.").assertExists()
    }

    @Test
    fun `the plan's limits say See plans, and a few looks left are counted`() {
        var screen by mutableStateOf(ScreenState(error = ScreenError("screen_help_limit", "")))
        var planLine by mutableStateOf(false)
        show {
            V2AssistCardV2(live, {}, {}, {}, {}, {}, screenHelp = ScreenHelpUi(kept, screen, planLineSays = planLine, actions = actions))
        }
        compose.onNodeWithText("You've used this month's screen looks.").assertExists()
        compose.onNode(hasText("See plans") and hasAnyAncestor(hasTestTag(SCREEN_HELP_ERROR_TAG))).performClick()
        assertEquals(listOf("plans"), did)
        screen = ScreenState(error = ScreenError("deeper_locked", ""))
        compose.waitForIdle()
        compose.onNodeWithText("Go deeper on the screen isn't in your plan.").assertExists()
        // Said once: when the card's plan line says screen help isn't in the plan, the panel doesn't say it again.
        screen = ScreenState(error = ScreenError("screen_help_not_in_plan", ""))
        planLine = true
        compose.waitForIdle()
        compose.onAllNodesWithTag(SCREEN_HELP_ERROR_TAG).assertCountEquals(0)
        screen = answered(ScreenAnswer("sh1", say = "Fine.", looksLeft = 3))
        compose.waitForIdle()
        compose.onNodeWithText("3 screen looks left").assertExists()
        screen = answered(ScreenAnswer("sh1", say = "Fine.", looksLeft = 40))
        compose.waitForIdle()
        compose.onAllNodesWithText("screen looks left", substring = true).assertCountEquals(0)
    }

    @Test
    fun `over HTTP it says screen help can't look on this connection, with no button that can't work`() {
        card(live, ui(available = false))
        compose.onNodeWithText("Screen help can't look at your screen on this connection.").assertExists()
        compose.onAllNodesWithTag(SCREEN_HELP_LOOK_TAG).assertCountEquals(0)
        compose.onAllNodesWithTag(SCREEN_HELP_ASK_TAG).assertCountEquals(0)
    }

    @Test
    fun `on, the recording notice says it can read what's shared on screen`() {
        val client = AssistCard.reduce(
            listOf(ready, AssistMessage.MeetingChosen(com.echoledger.mobile.ui.v2.assist.MeetingType.ExistingClient)),
            CardState(cardV2 = true, oneClick = true)
        )
        var looks by mutableStateOf(ScreenLooks.State(on = false))
        show { V2AssistCardV2(client, {}, {}, {}, {}, {}, screenHelp = ScreenHelpUi(looks, ScreenState(), actions = actions)) }
        val notice = compose.onNodeWithTag(CARD_V2_CONSENT_TAG)
        val off = notice.fetchSemanticsNode().config.getOrNull(SemanticsProperties.Text)?.joinToString().orEmpty()
        assertFalse(off, off.contains("screen"))
        looks = ScreenLooks.State(on = true)
        compose.waitForIdle()
        val on = notice.fetchSemanticsNode().config.getOrNull(SemanticsProperties.Text)?.joinToString().orEmpty()
        assertTrue(on, on.contains(ScreenHelp.CONSENT_SCREEN))
        assertTrue(on, on.endsWith("?"))
    }

    @Test
    fun `after the call its answers stay with Copy all until Close`() {
        val one = ScreenAnswer("sh1", say = "Click ⟦Save⟧.", code = listOf(CodeBlock("js", "save()", null, null)))
        val two = ScreenAnswer("sh2", say = "Reload it.")
        val ended = AssistCard.reduce(listOf(ready, AssistMessage.Ended), CardState(cardV2 = true)).let {
            it.copy(
                screen = ScreenState(
                    answers = listOf(one.copy(atMs = 1_000), two.copy(atMs = 2_000), ScreenAnswer("sh3", say = "Half", partial = true))
                )
            )
        }
        card(ended, ui(ScreenLooks.State(on = false), ended.screen))
        compose.onNodeWithTag(SCREEN_HELP_AFTER_TAG).assertExists()
        compose.onNodeWithText("Screen help answers from this call (2)").assertExists()
        compose.onAllNodesWithText("Half").assertCountEquals(0)
        compose.onAllNodesWithTag(SCREEN_HELP_LOOK_TAG).assertCountEquals(0)
        compose.onNodeWithText("Copy all").performClick()
        compose.onNodeWithTag(SCREEN_HELP_CLOSE_TAG).performClick()
        assertEquals(listOf("copy [${ScreenAnswers.copyAll(listOf(one, two))}]", "close"), did)
        assertFalse(did.first().contains("⟦"))
    }

    @Test
    fun `a request's first words take the line to say's place, and a new look's line shows over the last answer`() {
        val answer = ScreenAnswer("sh1", say = "It's the cache.")
        var screen by mutableStateOf(answered(answer).copy(asked = ScreenAsk(looked = true, atMs = 3_000)))
        show { V2AssistCardV2(live, {}, {}, {}, {}, {}, screenHelp = ScreenHelpUi(kept, screen, actions = actions)) }
        compose.onNodeWithTag(SCREEN_HELP_QUICK_TAG).assertExists()
        compose.onAllNodesWithText("It's the cache.").assertCountEquals(0)
        screen =
            ScreenAnswers.reduce(
                ScreenAnswers.reduce(screen, AssistMessage.ScreenStart("sh2")),
                AssistMessage.SayDelta("sh2", "The ⟦port⟧", false)
            )
        compose.waitForIdle()
        compose.onAllNodesWithTag(SCREEN_HELP_QUICK_TAG).assertCountEquals(0)
        compose.onNodeWithText("The port").assertExists()
        compose.onNodeWithContentDescription("Copy what to say").assertIsNotEnabled()
        screen = ScreenAnswers.reduce(screen, AssistMessage.ScreenAnswered(ScreenAnswer("sh2", say = "The ⟦port⟧ is taken.")))
        compose.waitForIdle()
        compose.onNodeWithContentDescription("Copy what to say").assertIsEnabled()
    }
}
