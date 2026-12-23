package com.echoledger.mobile.ui.v2.assistant

import androidx.compose.foundation.layout.Column
import androidx.compose.runtime.Composable
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsActions.OnLongClick
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assert
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertIsOn
import androidx.compose.ui.test.getUnclippedBoundsInRoot
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.longClick
import androidx.compose.ui.test.onAllNodesWithContentDescription
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.test.performTouchInput
import com.echoledger.mobile.assist.PracticeEvent
import com.echoledger.mobile.share.ShareChooserBody
import com.echoledger.mobile.share.ShareStep
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import java.io.File
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.annotation.Config

/** Call Assistant's screens on the phone (V23-24): the hub's choices, the composer's one button, practice's fixed bar. */
class AssistantScreenTest : ScreenTest() {
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.Unconfined)

    @After
    fun stopSessions() = scope.cancel()

    private fun v2(content: @Composable () -> Unit) = show { EchoV2Theme(darkTheme = false, language = EchoLanguage.English) { content() } }

    private val chosen = mutableListOf<CallKind>()
    private val opened = mutableListOf<String>()
    private val startedPreps = mutableListOf<String>()

    private val hubActions = object : HubActions {
        override fun choose(kind: CallKind) {
            chosen += kind
        }
        override fun open(prep: Prep) {
            opened += prep.id
        }
        override fun start(prep: Prep) {
            startedPreps += prep.id
        }
        override fun helpNow(endOther: Boolean) = Unit
        override fun howSeen(practice: Boolean) = Unit
        override fun retry() = Unit
        override fun everyCall(on: Boolean) {
            everyCall += on
        }
        override fun delete(prep: Prep) {
            deleted += prep.id
        }
    }

    private val deleted = mutableListOf<String>()

    private val everyCall = mutableListOf<Boolean>()

    @Test
    fun theHubOffersThreeChoicesAndFreeOnlyOnTheFreePlan() {
        var ui by mutableStateOf(HubUi(free = true, comingUp = emptyList(), past = emptyList()))
        v2 { AssistantHub(ui, hubActions) }
        CallKind.MAIN.forEach { compose.onNodeWithTag("$CHOICE_TAG-${it.wire}").assertExists() }
        compose.onAllNodesWithText("Free").assertCountEquals(1)
        compose.onNodeWithTag("$CHOICE_TAG-practice").performClick()
        assertEquals(listOf(CallKind.Practice), chosen)

        ui = ui.copy(free = false)
        compose.waitForIdle()
        compose.onAllNodesWithText("Free").assertCountEquals(0)
    }

    @Test
    fun comingUpStartsOnlyAPrepThatWaitsForItsCallAndOpensAnyOther() {
        val armed = Prep("a1", meetingType = "interview", title = "Acme interview", status = "armed")
        val scheduled = Prep("s1", meetingType = "existing_client", title = "Weekly", status = "scheduled")
        val draft = Prep("d1", meetingType = "existing_client", title = "Draft", status = "draft")
        v2 { AssistantHub(HubUi(comingUp = listOf(armed, scheduled, draft), past = emptyList()), hubActions) }
        compose.onNodeWithTag("$CONTINUE_TAG-a1").assertDoesNotExist()
        compose.onNodeWithTag("$SESSION_START_TAG-s1").assertDoesNotExist()
        compose.onNodeWithTag("$SESSION_START_TAG-d1").assertDoesNotExist()

        compose.onNodeWithTag("$SESSION_START_TAG-a1").performClick()
        compose.onNodeWithTag("$CONTINUE_TAG-s1").performClick()
        compose.onNodeWithTag("$CONTINUE_TAG-d1").performClick()
        assertEquals("Start only on the armed one", listOf("a1"), startedPreps)
        assertEquals("Continue opens the others", listOf("s1", "d1"), opened)
    }

    /** The row's TalkBack action [label], run as a screen reader runs it. */
    private fun talkBackAction(tag: String, label: String) {
        val action = compose.onNodeWithTag(tag).fetchSemanticsNode().config[SemanticsActions.CustomActions].single { it.label == label }
        compose.runOnIdle { action.action() }
    }

    private val noRowActions = SemanticsMatcher("no long press and no TalkBack actions") {
        OnLongClick !in it.config && SemanticsActions.CustomActions !in it.config
    }

    @Test
    fun aComingUpRowsLongPressOpensItsMenuWhoseDeleteAsksFirstAndPastSessionsHaveNone() {
        val armed = Prep("a1", meetingType = "interview", title = "Acme interview", status = "armed")
        val draft = Prep("d1", meetingType = "existing_client", title = "Draft", status = "draft")
        val done = Prep("x1", meetingType = "general", title = "Supplier call", status = "done")
        v2 { AssistantHub(HubUi(comingUp = listOf(armed, draft), past = listOf(done)), hubActions) }
        // No button of its own on the row: the title and the time keep the row's width.
        compose.onAllNodesWithContentDescription("Delete", substring = true).assertCountEquals(0)
        compose.onNodeWithTag("$SESSION_TAG-x1").assert(noRowActions)
        compose.onNodeWithTag("$SESSION_TAG-d1").assert(
            SemanticsMatcher("the long press says More options") { it.config.getOrNull(OnLongClick)?.label == "More options" }
        )

        compose.onNodeWithTag("$SESSION_TAG-d1").performTouchInput { longClick() }
        compose.onNodeWithText("Delete").performClick()
        compose.onNodeWithText("Delete this session?").assertExists()
        compose.onNodeWithText(
            "Its notes, files and voice notes are deleted. Your project files and saved CVs stay. Sessions started from it keep their reports."
        ).assertExists()
        compose.onNodeWithText("Cancel").performClick()
        compose.onNodeWithText("Delete this session?").assertDoesNotExist()
        assertEquals("nothing without a yes", emptyList<String>(), deleted)
        assertEquals("a long press opens nothing", emptyList<String>(), opened)
    }

    @Test
    fun screenReadersFindDeleteOnTheRowItselfAndItAsksFirst() {
        val armed = Prep("a1", meetingType = "interview", title = "Acme interview", status = "armed")
        v2 { AssistantHub(HubUi(comingUp = listOf(armed), past = emptyList()), hubActions) }
        talkBackAction("$SESSION_TAG-a1", "Delete")
        compose.onNodeWithTag(DELETE_CONFIRM_TAG).performClick()
        assertEquals(listOf("a1"), deleted)
        compose.onNodeWithText("Delete this session?").assertDoesNotExist()
    }

    @Test
    fun whileADeleteIsUnderWayNoOtherRowCanBeDeleted() {
        val one = Prep("d1", meetingType = "existing_client", title = "One", status = "draft")
        val two = Prep("d2", meetingType = "existing_client", title = "Two", status = "draft")
        v2 { AssistantHub(HubUi(comingUp = listOf(one, two), past = emptyList(), deleting = "d1"), hubActions) }
        compose.onNodeWithTag("$SESSION_TAG-d1").assert(noRowActions)
        compose.onNodeWithTag("$SESSION_TAG-d2").assert(noRowActions)
    }

    @Test
    fun anUntitledDraftIsNamedByItsKindAndSaysItsFirstFileElseWhenItWasSaved() {
        val withFile = Prep(
            "u1",
            meetingType = "interview",
            status = "draft",
            items = listOf(PrepItem("i1", "job", "file", name = "Job ad.pdf"))
        )
        val saved = Prep("u2", meetingType = "existing_client", status = "draft", goals = "Ship it", updatedAt = "2026-12-20T09:30:00Z")
        v2 { AssistantHub(HubUi(comingUp = listOf(withFile, saved), past = emptyList()), hubActions) }
        compose.onNodeWithTag("$SESSION_TAG-u1").assert(hasText("Job interview")).assert(hasText("Job ad.pdf", substring = true))
        // The day keeps its own direction inside the line (isolated), so the two are looked for apart.
        compose.onNodeWithTag("$SESSION_TAG-u2")
            .assert(hasText("Client or boss meeting"))
            .assert(hasText("Saved", substring = true))
            .assert(hasText("20 Dec", substring = true))
    }

    @Test
    fun theShareSheetNamesAnUntitledDraftAsComingUpDoes() {
        val withFile = Prep(
            "u1",
            meetingType = "interview",
            status = "draft",
            items = listOf(PrepItem("i1", "job", "file", name = "Job ad.pdf"))
        )
        v2 {
            Column {
                ShareChooserBody(
                    ShareStep.Choose(listOf(withFile)),
                    onChoose = {},
                    onPart = { _, _ -> },
                    onDone = {}
                )
            }
        }
        compose.onNodeWithText("Job interview").assertExists()
        compose.onNodeWithText("Job ad.pdf", substring = true).assertExists()
    }

    @Test
    fun onAPhoneTheThreeChoicesGoOneUnderAnotherAtTheSameWidth() {
        v2 { AssistantHub(HubUi(comingUp = emptyList(), past = emptyList()), hubActions) }
        val bounds = CallKind.MAIN.map { compose.onNodeWithTag("$CHOICE_TAG-${it.wire}").getUnclippedBoundsInRoot() }
        assertEquals(1, bounds.map { it.right - it.left }.distinct().size)
        assertTrue("one under another", bounds.zipWithNext().all { (a, b) -> b.top >= a.bottom })
    }

    @Test
    @Config(qualifiers = "w720dp-h1400dp-mdpi")
    fun onAWideScreenTheThreeChoicesAreEqualTilesSideBySide() {
        v2 { AssistantHub(HubUi(comingUp = emptyList(), past = emptyList()), hubActions) }
        val bounds = CallKind.MAIN.map { compose.onNodeWithTag("$CHOICE_TAG-${it.wire}").getUnclippedBoundsInRoot() }
        assertEquals(1, bounds.map { it.right - it.left }.distinct().size)
        assertEquals(1, bounds.map { it.bottom - it.top }.distinct().size)
        assertEquals("side by side", 1, bounds.map { it.top }.distinct().size)
    }

    private val boxActions = object : BoxActions {
        val sent = mutableListOf<String>()
        override suspend fun text(section: String, text: String): Boolean {
            sent += "$section:$text"
            return true
        }
        override fun attach(section: String, how: AttachHow) = Unit
        override fun saved(section: String, cv: LibraryFile) = Unit
        override suspend fun edit(item: PrepItem, text: String) = true
        override fun move(item: PrepItem, section: String) = Unit
        override fun remove(item: PrepItem) = Unit
        override fun voiceStart(section: String) = false
        override fun voiceSend() = Unit
        override fun voiceCancel() = Unit
        override fun level() = 0f
    }

    @Test
    fun theMicrophoneBecomesSendOnceSomethingIsTypedInThatPlace() {
        val boxes = PrepRules.boxesOf(CallKind.Interview)
        v2 { BoxComposer(boxes[0], emptyList(), boxes, boxActions) }
        val slot = compose.onNodeWithTag("$VOICE_TAG-job")
        val before = slot.getUnclippedBoundsInRoot()
        val mic = slot.fetchSemanticsNode().config.getOrNull(SemanticsProperties.ContentDescription)?.first().orEmpty()
        assertTrue(mic, mic.startsWith("Record a voice note for"))

        compose.onNode(hasSetTextAction() and hasAnyAncestor(hasTestTag("$BOX_TAG-job"))).performTextInput("Senior designer")
        compose.waitForIdle()
        assertEquals("Send", slot.fetchSemanticsNode().config.getOrNull(SemanticsProperties.ContentDescription)?.first())
        assertEquals("the button stays where it was", before, slot.getUnclippedBoundsInRoot())

        slot.performClick()
        compose.waitForIdle()
        assertEquals(listOf("job:Senior designer"), boxActions.sent)
    }

    private val pressed = mutableListOf<String>()

    private val practiceActions = object : PracticeActions {
        override fun next() = Unit
        override fun done() = Unit
        override fun retry() = Unit
        override fun urduFirst() = Unit
        override fun inEnglish() = Unit
        override fun hintMore() = Unit
        override fun explain() {
            pressed += "explain"
        }
        override fun repeat() = Unit
        override fun setSlower(on: Boolean) = Unit
        override fun end() = Unit
        override fun again(questions: List<com.echoledger.mobile.assist.PracticeQuestion>?) {
            pressed += "again ${questions?.map { it.q }}"
        }
        override fun startCall() = Unit
        override fun close() = Unit
    }

    @Test
    fun practicesButtonsStayInPlaceFromTheQuestionToTheFeedback() {
        val question = PracticeEvent.Question("q-1", "o-1", 1, 5, "Tell me about yourself.")
        var ui by mutableStateOf(PracticeUi(phase = PracticePhase.Question, question = question, asked = 1, total = 5))
        v2 { PracticeScreen(ui, practiceActions, now = { 0L }) }
        val done = compose.onNodeWithTag(DONE_ANSWERING_TAG).getUnclippedBoundsInRoot()
        val next = compose.onNodeWithTag(NEXT_TAG).getUnclippedBoundsInRoot()

        ui = ui.copy(
            phase = PracticePhase.Feedback,
            spoke = true,
            heard = "I design payment apps.",
            feedback = PracticeEvent.Feedback("q-1", 1, "Clear and short.", "Name one result.", null, null, 40, 130, 0, null)
        )
        compose.waitForIdle()
        compose.onNodeWithTag(FEEDBACK_TAG).assertExists()
        assertEquals("Try again takes I'm done's place", done, compose.onNodeWithTag(RETRY_TAG).getUnclippedBoundsInRoot())
        assertEquals("Next question stays where it was", next, compose.onNodeWithTag(NEXT_TAG).getUnclippedBoundsInRoot())
    }

    @Test
    fun whileTheMicrophoneOpensAgainItSaysStartingAndTheQuestionIsNeverSaidOverThePhonesVoice() {
        val question = PracticeEvent.Question("q-1", "o-1", 1, 5, "Tell me about yourself.")
        var ui by mutableStateOf(
            PracticeUi(phase = PracticePhase.Question, question = question, asked = 1, total = 5, urduFirst = true, starting = true)
        )
        v2 { PracticeScreen(ui, practiceActions, now = { 0L }) }
        compose.onNodeWithText("Starting…").assertExists()
        compose.onNodeWithTag(DONE_ANSWERING_TAG).assertIsNotEnabled()
        fun live() = compose.onNodeWithText("Tell me about yourself.").fetchSemanticsNode().config.getOrNull(SemanticsProperties.LiveRegion)
        assertEquals("the phone reads it aloud", null, live())

        ui = ui.copy(starting = false, readAloud = false)
        compose.waitForIdle()
        compose.onNodeWithText("Starting…").assertDoesNotExist()
        assertEquals("no voice on this phone: a screen reader says it", LiveRegionMode.Polite, live())
    }

    @Test
    fun theAnswerStaysHiddenUntilThePersonAnswered() {
        val question = PracticeEvent.Question("q-1", "o-1", 1, 5, "Tell me about yourself.", prepared = true)
        var ui by mutableStateOf(
            PracticeUi(phase = PracticePhase.Question, question = question, prepared = "I'm Ayesha, a designer.", asked = 1, total = 5)
        )
        v2 { PracticeScreen(ui, practiceActions, now = { 0L }) }
        compose.onNodeWithTag(PREPARED_TAG).assertDoesNotExist()
        compose.onAllNodesWithText("I'm Ayesha, a designer.", substring = true).assertCountEquals(0)

        ui = ui.copy(
            phase = PracticePhase.Feedback,
            spoke = true,
            feedback = PracticeEvent.Feedback("q-1", 1, "Clear.", null, null, null, 20, 120, 0, "I'm Ayesha, a designer.")
        )
        compose.waitForIdle()
        compose.onNodeWithTag(PREPARED_TAG).assertExists()
    }

    @Test
    fun whenTheCorrectionsAreUsedItAsksForGetReadyAgain() {
        val context = app.applicationContext
        val prep = Prep(
            "p1",
            meetingType = "interview",
            items = listOf(PrepItem("i1", "job", "text", text = "Designer", position = 0)),
            build = PrepBuild(status = "ready", tier = "standard", correctionsLeft = 0, result = PrepResult(summary = "A designer role."))
        )
        val session = PrepSession(
            CallKind.Interview,
            prep,
            FakeGetReady(),
            scope,
            context.resources,
            AssistantPrefs(context.getSharedPreferences("assistant-screen-test", 0)),
            VoiceNote(File(context.cacheDir, "screen-notes"), FakeRecorder()),
            null,
            tiersOn = false
        )
        val host = object : PrepHost {
            override fun back() = Unit
            override fun start(endOther: Boolean) = Unit
            override fun practise(question: Int?) = Unit
            override fun speak(key: String) = Unit
            override fun pickTime() = Unit
            override fun copyConsent() = Unit
            override fun replace() = Unit
        }
        v2 {
            val page by session.page.collectAsState()
            PrepScreen(page, session, boxActions, host)
        }
        compose.onNodeWithTag(TELL_TAG).performScrollTo()
        compose.onNodeWithText("Press Get ready again.").assertExists()
        compose.onNodeWithText("Get ready again").assertExists()
    }

    private fun quickPage(voiceWords: Boolean?, data: FakeGetReady = FakeGetReady()): PrepSession {
        val context = app.applicationContext
        val prep = Prep(
            "p1",
            meetingType = "interview",
            items = listOf(PrepItem("i1", "job", "text", text = "Designer", position = 0)),
            build = PrepBuild(
                status = "stale",
                tier = "standard",
                correctionsLeft = 3,
                result = PrepResult(
                    summary = "A designer role.",
                    missingInfo = listOf(PrepResult.MissingInfo("notice", "What is your notice period?"))
                )
            ),
            limits = PrepLimits(voiceNotes = 2, voiceWords = voiceWords)
        )
        data.preps[prep.id] = prep
        return PrepSession(
            CallKind.Interview,
            prep,
            data,
            scope,
            context.resources,
            AssistantPrefs(context.getSharedPreferences("assistant-screen-test", 0)),
            VoiceNote(File(context.cacheDir, "screen-notes"), FakeRecorder()),
            null,
            tiersOn = false
        )
    }

    private fun showPage(session: PrepSession) {
        val host = object : PrepHost {
            override fun back() = Unit
            override fun start(endOther: Boolean) = Unit
            override fun practise(question: Int?) = Unit
            override fun speak(key: String) = session.startVoice("extra", quick = key)
            override fun pickTime() = Unit
            override fun copyConsent() = Unit
            override fun replace() = Unit
        }
        v2 {
            val page by session.page.collectAsState()
            PrepScreen(page, session, boxActions, host)
        }
    }

    @Test
    fun aQuickQuestionHasNoMicrophoneUnlessTheServerReadsSpokenWords() {
        showPage(quickPage(voiceWords = null))
        compose.onNodeWithTag(QUICK_TAG).performScrollTo()
        compose.onNodeWithTag("$QUICK_MIC_TAG-notice").assertDoesNotExist()
        compose.onAllNodesWithContentDescription("Answer by speaking", substring = true).assertCountEquals(0)
    }

    @Test
    fun whileAQuickAnswerRecordsOrIsReadEditPrepAndGetReadyAgainWait() {
        val data = FakeGetReady()
        val session = quickPage(voiceWords = true, data)
        showPage(session)
        compose.onNodeWithTag(QUICK_TAG).performScrollTo()
        compose.onNodeWithContentDescription("Answer by speaking: What is your notice period?").performClick()
        compose.onNodeWithTag(EDIT_PREP_TAG).assertIsNotEnabled()
        compose.onNodeWithTag(GET_READY_AGAIN_TAG).assertIsNotEnabled()

        // Done and Cancel, as the desktop's: no voice note is spoken of.
        compose.onNodeWithTag("$QUICK_CANCEL_TAG-notice").assert(hasText("Cancel"))
        data.hold = kotlinx.coroutines.CompletableDeferred()
        compose.onNodeWithTag("$QUICK_DONE_TAG-notice").assert(hasText("Done")).performClick()
        compose.onNodeWithText("Reading your answer…").assertExists()
        compose.onNodeWithTag(EDIT_PREP_TAG).assertIsNotEnabled()
        data.hold!!.complete(Unit)
        compose.waitForIdle()
        compose.onNodeWithText("Reading your answer…").assertDoesNotExist()
        compose.onNodeWithText("Two weeks").assertExists()
        compose.onNodeWithTag(EDIT_PREP_TAG).assertIsEnabled()
        compose.onNodeWithTag(GET_READY_AGAIN_TAG).assertIsEnabled()
        assertTrue("words only: no voice note", data.calls.none { it.startsWith("voice") })
    }

    /** Speaks an answer to the notice question and lets the server answer. */
    private fun speakToNotice() {
        compose.onNodeWithContentDescription("Answer by speaking: What is your notice period?").performClick()
        compose.onNodeWithTag("$QUICK_DONE_TAG-notice").performClick()
        compose.waitForIdle()
    }

    @Test
    fun aQuickQuestionsOwnLineIsSaidUnderItAndWithItsField() {
        val data = FakeGetReady()
        data.heard = " "
        showPage(quickPage(voiceWords = true, data))
        compose.onNodeWithTag(QUICK_TAG).performScrollTo()
        val unheard = "I couldn't hear your answer. Try again."
        speakToNotice()
        compose.onNodeWithTag("$QUICK_LINE_TAG-notice").assert(hasText(unheard))
        // Read with its field, as its error; never at the foot of the page.
        compose.onNodeWithTag("$QUICK_FIELD_TAG-notice").assert(SemanticsMatcher.expectValue(SemanticsProperties.Error, unheard))
        compose.onAllNodesWithText(unheard).assertCountEquals(1)
        // A new answer typed: its line has said its piece.
        compose.onNodeWithTag("$QUICK_FIELD_TAG-notice").performTextInput("A month")
        compose.onNodeWithTag("$QUICK_LINE_TAG-notice").assertDoesNotExist()
        compose.onNodeWithTag("$QUICK_FIELD_TAG-notice").assert(SemanticsMatcher.keyNotDefined(SemanticsProperties.Error))
        // Heard: the words go after what was typed, nothing the person wrote is lost.
        data.heard = "or two weeks"
        speakToNotice()
        compose.onNodeWithTag("$QUICK_FIELD_TAG-notice").assert(hasText("A month or two weeks"))
        // The server can't hear spoken words now: a note (not an error) says to type, and the microphone goes.
        data.refuse["words p1"] = FakeGetReady.refusal(503, """{"code":"voice_not_set_up"}""")
        speakToNotice()
        val off = "Speaking isn't available right now. Type your answer."
        compose.onNodeWithTag("$QUICK_LINE_TAG-notice").assert(hasText(off))
        compose.onNodeWithTag("$QUICK_FIELD_TAG-notice")
            .assert(SemanticsMatcher.expectValue(SemanticsProperties.StateDescription, off))
            .assert(SemanticsMatcher.keyNotDefined(SemanticsProperties.Error))
        compose.onNodeWithTag("$QUICK_MIC_TAG-notice").assertDoesNotExist()
        compose.onNodeWithTag("$QUICK_FIELD_TAG-notice").assert(hasText("A month or two weeks"))
    }

    @Test
    fun aQuickAnswersCancelDropsTheRecordingAndSendsNothing() {
        val data = FakeGetReady()
        val session = quickPage(voiceWords = true, data)
        showPage(session)
        compose.onNodeWithTag(QUICK_TAG).performScrollTo()
        compose.onNodeWithContentDescription("Answer by speaking: What is your notice period?").performClick()
        compose.onNodeWithTag(EDIT_PREP_TAG).assertIsNotEnabled()
        compose.onNodeWithTag("$QUICK_CANCEL_TAG-notice").performClick()
        compose.waitForIdle()
        assertTrue("nothing sent", data.calls.none { it.startsWith("words") || it.startsWith("voice") })
        compose.onNodeWithTag("$QUICK_DONE_TAG-notice").assertDoesNotExist()
        compose.onNodeWithTag(EDIT_PREP_TAG).assertIsEnabled()
        compose.onNodeWithContentDescription("Answer by speaking: What is your notice period?").assertIsEnabled()
        assertTrue("the recording's file is gone", File(app.applicationContext.cacheDir, "screen-notes").listFiles().orEmpty().isEmpty())
    }

    @Test
    fun explainInUrduShowsItsLineOrSaysWhyNotAndTheTimerIsNeverSaid() {
        val question = PracticeEvent.Question("q-1", "o-1", 1, 5, "Tell me about yourself.")
        var ui by mutableStateOf(
            PracticeUi(phase = PracticePhase.Question, question = question, asked = 1, total = 5, listeningSinceMs = 0)
        )
        v2 { PracticeScreen(ui, practiceActions, now = { 61_000L }, languageHelp = "roman_urdu") }
        compose.onNodeWithText("Explain in Roman Urdu").performClick()
        assertEquals(listOf("explain"), pressed)
        // The ticking time is drawn but never read out.
        compose.onNodeWithText("1:01").assertDoesNotExist()
        compose.onNodeWithTag(PRACTICE_TIMER_TAG).assertIsDisplayed()
            .assert(SemanticsMatcher.keyNotDefined(SemanticsProperties.Text))
            .assert(SemanticsMatcher.keyNotDefined(SemanticsProperties.ContentDescription))

        ui = ui.copy(explain = true)
        compose.onNodeWithText("Explaining…").assertExists()
        ui = ui.copy(suggestionId = "g-1", suggestion = "Say it.\nRoman Urdu: Woh poochh rahe hain")
        compose.onNodeWithTag(EXPLANATION_TAG).assertExists()
        compose.onNodeWithText("Woh poochh rahe hain").assertExists()
        ui = ui.copy(suggestion = "Say it.", suggestionDone = true)
        compose.onNodeWithText("No explanation came for this one.").assertExists()
    }

    @Test
    fun theEndOffersThePractiseAgainQuestionsByTheirCountElsePracticeAgain() {
        val two = listOf(PracticeRecord("q-1", "Why us?", true), PracticeRecord("q-2", "Your weakness?", false))
        var ui by mutableStateOf(PracticeUi(phase = PracticePhase.Done, asked = 2, total = 2, log = two))
        v2 {
            PracticeScreen(
                ui,
                practiceActions,
                now = { 0L },
                againQuestions = { PracticeController.againQuestions(ui.again, emptyMap()) }
            )
        }
        compose.onNodeWithText("Practice these 2 again").performClick()
        ui = ui.copy(log = two.take(1))
        compose.onNodeWithText("Practice this one again").performClick()
        ui = ui.copy(log = emptyList())
        compose.onNodeWithText("Practice again").performClick()
        assertEquals(listOf("again [Why us?, Your weakness?]", "again [Why us?]", "again null"), pressed)
    }

    @Test
    fun practiceThisStartsThePracticeAtThatQuestion() {
        val context = app.applicationContext
        val result = PrepResult(
            summary = "A designer role.",
            questions = listOf(
                PrepResult.PreparedQuestion("Why Acme?", "Because of growth.", "role", false),
                PrepResult.PreparedQuestion("", "x", "role", false),
                PrepResult.PreparedQuestion("Your weakness?", "Patience.", "role", false)
            )
        )
        val prep = Prep(
            "p1",
            meetingType = "interview",
            items = listOf(PrepItem("i1", "job", "text", text = "Designer", position = 0)),
            build = PrepBuild(status = "ready", tier = "standard", result = result)
        )
        val session = PrepSession(
            CallKind.Interview,
            prep,
            FakeGetReady(),
            scope,
            context.resources,
            AssistantPrefs(context.getSharedPreferences("assistant-screen-test", 0)),
            VoiceNote(File(context.cacheDir, "screen-notes"), FakeRecorder()),
            null,
            tiersOn = false
        )
        val practised = mutableListOf<Int?>()
        val host = object : PrepHost {
            override fun back() = Unit
            override fun start(endOther: Boolean) = Unit
            override fun practise(question: Int?) {
                practised += question
            }
            override fun speak(key: String) = Unit
            override fun pickTime() = Unit
            override fun copyConsent() = Unit
            override fun replace() = Unit
        }
        v2 {
            val page by session.page.collectAsState()
            PrepScreen(page, session, boxActions, host)
        }
        compose.onNodeWithText("Your weakness?").performScrollTo().performClick()
        compose.onNodeWithTag("$PRACTICE_THIS_TAG-1").performScrollTo().performClick()
        assertEquals("its place among the questions with words", listOf<Int?>(1), practised)
    }

    @Test
    fun onEveryCallIsASwitchThatSaysWhatItDoes() {
        var ui by mutableStateOf(HubUi(everyCall = null))
        v2 { AssistantHub(ui, hubActions) }
        compose.onNodeWithTag(EVERY_CALL_TAG).assertDoesNotExist()
        ui = ui.copy(everyCall = false)
        compose.onNodeWithText("On every call").assertExists()
        compose.onNodeWithText(
            "Starts Call Assistant on every call that records by itself, with no prep. Each call uses your plan's Call Assistant minutes.",
            substring = true
        ).assertExists()
        compose.onNodeWithTag(EVERY_CALL_TAG).performClick()
        assertEquals(listOf(true), everyCall)
        // A plan with no Call Assistant minutes on calls: it could never start, so it isn't offered.
        ui = ui.copy(liveInPlan = false)
        compose.onNodeWithTag(EVERY_CALL_TAG).assertDoesNotExist()
        compose.onNodeWithText("On every call").assertDoesNotExist()
        ui = ui.copy(liveInPlan = true)
        compose.onNodeWithTag(EVERY_CALL_TAG).assertExists()
    }

    @Test
    fun onEveryCallLeftOnOnAPlanWithNoMinutesCanBeTurnedOff() {
        var ui by mutableStateOf(HubUi(everyCall = true, liveInPlan = false))
        v2 { AssistantHub(ui, hubActions) }
        // Turned on before the plan changed: still shown, so it can be turned off.
        compose.onNodeWithTag(EVERY_CALL_TAG).assertIsOn().performClick()
        assertEquals(listOf(false), everyCall)
        // Off: it could never start again on this plan, so it goes.
        ui = ui.copy(everyCall = false)
        compose.onNodeWithTag(EVERY_CALL_TAG).assertDoesNotExist()
    }
}
