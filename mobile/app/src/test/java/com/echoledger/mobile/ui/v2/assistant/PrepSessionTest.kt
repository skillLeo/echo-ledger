package com.echoledger.mobile.ui.v2.assistant

import android.content.Context
import androidx.test.core.app.ApplicationProvider
import com.echoledger.mobile.R
import com.echoledger.mobile.assist.AssistHub
import com.echoledger.mobile.testsupport.EndsTheApp
import java.io.File
import java.nio.file.Files
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.async
import kotlinx.coroutines.test.TestScope
import kotlinx.coroutines.test.advanceTimeBy
import kotlinx.coroutines.test.runCurrent
import kotlinx.coroutines.test.runTest
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/**
 * One prep page's state (V23-24): the prep is made on the server only when something is sent, the composer follows
 * the server's limits (never the app's own numbers), a voice note's file is gone after upload, failure and cancel, Get
 * ready runs and is polled, and Start with nothing recording arms the prep for the next call.
 */
@OptIn(ExperimentalCoroutinesApi::class)
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class PrepSessionTest {
    @get:Rule(order = Int.MIN_VALUE)
    val endsTheApp = EndsTheApp()

    private val context: Context = ApplicationProvider.getApplicationContext()
    private val res get() = context.resources
    private lateinit var dir: File
    private lateinit var data: FakeGetReady
    private lateinit var recorder: FakeRecorder

    @Before
    fun setUp() {
        dir = Files.createTempDirectory("notes").toFile()
        data = FakeGetReady()
        recorder = FakeRecorder()
        AssistHub.reset()
        context.getSharedPreferences(AssistantPrefs.FILE, Context.MODE_PRIVATE).edit().clear().commit()
    }

    @After
    fun tearDown() {
        AssistHub.reset()
        dir.deleteRecursively()
    }

    private fun TestScope.session(
        kind: CallKind = CallKind.Interview,
        given: Prep? = null,
        plan: AssistantPlan? = data.plan,
        tiersOn: Boolean = true
    ) = PrepSession(
        kind,
        given,
        data,
        backgroundScope,
        res,
        AssistantPrefs(context),
        VoiceNote(dir, recorder),
        plan,
        tiersOn,
        profileName = "Ayesha",
        clock = { testScheduler.currentTime }
    )

    private fun attachment(name: String = "job.pdf", mime: String = "application/pdf"): Attachment {
        val f = File(dir, "copy-$name").apply { writeBytes(ByteArray(64)) }
        return Attachment(f, name, mime)
    }

    @Test
    fun `nothing is made on the server until something is sent, and then only once`() = runTest {
        val s = session()
        assertNull(s.page.value.prep)
        assertTrue(data.calls.none { it.startsWith("create") })
        val one = async { s.addText("job", "Senior designer at Acme") }
        val two = async { s.addText("cv", "Five years of product design") }
        assertTrue(one.await())
        assertTrue(two.await())
        assertEquals(1, data.calls.count { it.startsWith("create") })
        // The profile's first name is how Me introduces themself.
        assertTrue(data.calls.any { it.startsWith("patch p1 my_name") })
        assertEquals(setOf("job", "cv"), s.page.value.items.map { it.section }.toSet())
    }

    @Test
    fun `a refusal is said with the server's own number`() = runTest {
        val s = session()
        assertTrue(s.addText("job", "Something"))
        data.refuse["text p1 job"] = FakeGetReady.refusal(403, """{"code":"limit_reached","limit":"files","value":7}""")
        assertFalse(s.addText("job", "More"))
        val line = s.page.value.errors["job"]!!
        assertTrue(line, line.contains("7"))
        assertEquals(res.getString(R.string.ca_limit_files, 7), line)
    }

    @Test
    fun `the composer follows the server's limits, and a file over them is never sent`() = runTest {
        data.limits = PrepLimits(files = 1, voiceNotes = 1)
        val s = session(plan = AssistantPlan(prepLimits = PrepLimits(files = 99)))
        assertTrue(s.sendFile("job", attachment()))
        // The prep's own limits win over the plan's.
        assertEquals(1L, s.limits?.files)
        val second = attachment("cv.pdf")
        assertFalse(s.sendFile("cv", second))
        assertEquals(res.getString(R.string.ca_limit_files, 1), s.page.value.errors["cv"])
        assertFalse("the copy is deleted", second.file.exists())
        assertEquals(1, data.sentFiles.size)
        assertEquals(
            res.getQuantityString(R.plurals.ca_limits_files, 1, 1, 1) + " · " + res.getQuantityString(R.plurals.ca_limits_voice, 1, 0, 1),
            PrepRules.limitsLine(res, s.page.value.items, s.limits)
        )
    }

    @Test
    fun `with no limits from the server the phone refuses nothing and says no numbers`() = runTest {
        data.limits = null
        val s = session(plan = AssistantPlan())
        repeat(4) { assertTrue(s.sendFile("job", attachment("f$it.pdf"))) }
        assertNull(s.filesFull("job"))
        assertNull(s.voiceFull())
        assertNull(PrepRules.limitsLine(res, s.page.value.items, s.limits))
        assertTrue(data.sentFiles.all { it.second })
    }

    @Test
    fun `a sent file's copy is deleted after upload and after a refusal`() = runTest {
        val s = session()
        val ok = attachment()
        assertTrue(s.sendFile("job", ok))
        assertTrue("it existed while sent", data.sentFiles.single().second)
        assertFalse(ok.file.exists())
        val refused = attachment("big.pdf")
        data.refuse["file p1 job application/pdf"] = FakeGetReady.refusal(422, """{"code":"file_too_large","limit":"file_mb","value":20}""")
        assertFalse(s.sendFile("job", refused))
        assertFalse(refused.file.exists())
        assertEquals(res.getString(R.string.ca_err_file_too_large, 20), s.page.value.errors["job"])
    }

    @Test
    fun `a voice note's file is gone after it was sent`() = runTest {
        val s = session()
        s.startVoice("cv")
        val note = recorder.file!!
        assertNotNull(s.page.value.recording)
        assertTrue(note.exists())
        s.sendVoice()
        runCurrent()
        assertNull(s.page.value.recording)
        assertTrue("it existed while sent", data.sentFiles.single().second)
        assertFalse(note.exists())
        assertEquals("voice", s.page.value.items.single().kind)
        assertTrue(dir.listFiles().orEmpty().isEmpty())
    }

    @Test
    fun `a voice note's file is gone after the upload failed`() = runTest {
        val s = session()
        s.addText("job", "A job")
        data.refuse["voice p1 cv"] = FakeGetReady.refusal(422, """{"code":"voice_unreadable"}""")
        s.startVoice("cv")
        val note = recorder.file!!
        s.sendVoice()
        runCurrent()
        assertFalse(note.exists())
        assertEquals(res.getString(R.string.ca_err_voice_unreadable), s.page.value.errors["cv"])
        assertTrue(dir.listFiles().orEmpty().isEmpty())
    }

    @Test
    fun `a voice note's file is gone after it was cancelled, and when the page closes mid-recording`() = runTest {
        val s = session()
        s.startVoice("cv")
        val first = recorder.file!!
        s.cancelVoice()
        assertFalse(first.exists())
        assertNull(s.page.value.recording)
        s.startVoice("cv")
        val second = recorder.file!!
        s.close()
        assertFalse(second.exists())
        assertTrue(data.calls.none { it.startsWith("voice") })
        assertTrue(dir.listFiles().orEmpty().isEmpty())
    }

    @Test
    fun `a voice note still being sent when the page goes is deleted too`() = runTest {
        val s = session()
        s.addText("job", "A job")
        data.hold = CompletableDeferred()
        s.startVoice("cv")
        val note = recorder.file!!
        s.sendVoice()
        runCurrent()
        assertTrue(note.exists())
        backgroundScope.coroutineContext[kotlinx.coroutines.Job]!!.children.forEach { it.cancel() }
        runCurrent()
        assertFalse(note.exists())
    }

    @Test
    fun `a voice note is refused before recording once the prep has all the server allows`() = runTest {
        data.limits = PrepLimits(voiceNotes = 1)
        val s = session()
        s.startVoice("cv")
        s.sendVoice()
        runCurrent()
        s.startVoice("cv")
        assertNull(s.page.value.recording)
        assertEquals(res.getQuantityString(R.plurals.ca_limit_voice_notes, 1, 1), s.page.value.errors["cv"])
        // A microphone that can't open says so, and leaves nothing behind.
        data.limits = null
        val other = session(CallKind.General, plan = AssistantPlan())
        recorder.startFails = true
        other.startVoice("notes")
        assertEquals(res.getString(R.string.ca_voice_no_mic), other.page.value.errors["notes"])
        assertTrue(dir.listFiles().orEmpty().isEmpty())
    }

    @Test
    fun `Get ready runs with the tier chosen, shows its progress and is asked again until it is ready`() = runTest {
        val s = session()
        assertEquals(listOf(Tier.Light, Tier.Standard), s.page.value.tiers)
        assertEquals("the server's default first", Tier.Standard, s.page.value.tier)
        s.chooseTier(Tier.Light)
        s.addText("job", "A job")
        s.prepare()
        runCurrent()
        assertTrue(data.calls.contains("prepare p1 light"))
        assertEquals(PrepView.Result, s.page.value.view)
        assertEquals(ReadyState.Building, PrepRules.readyState(s.page.value.prep))
        data.finishBuild()
        advanceTimeBy(PrepRules.POLL_MS + 1)
        runCurrent()
        assertEquals(ReadyState.Ready, PrepRules.readyState(s.page.value.prep))
        assertEquals("You are ready.", s.page.value.prep?.build?.result?.summary)
        // Kept for next time.
        assertEquals("light", AssistantPrefs(context).tier)
    }

    @Test
    fun `without ca_tiers no tier is offered or sent`() = runTest {
        val s = session(tiersOn = false)
        assertNull(s.page.value.tiers)
        s.addText("job", "A job")
        s.prepare()
        runCurrent()
        assertTrue(data.calls.contains("prepare p1 null"))
    }

    @Test
    fun `a fix after Get ready changes it, the corrections the server allows are its own`() = runTest {
        val s = session()
        s.addText("job", "A job")
        assertTrue(s.correct("I left that job in March."))
        assertTrue(data.calls.contains("correct p1"))
        data.refuse["correct p1"] = FakeGetReady.refusal(429, """{"code":"corrections_used"}""")
        assertFalse(s.correct("Another"))
        assertEquals(res.getString(R.string.ca_err_corrections_used), s.page.value.errors[PrepSession.RESULT])
    }

    @Test
    fun `Start with nothing recording arms the prep for the next call`() = runTest {
        val s = session(CallKind.Client)
        s.armForCall()
        runCurrent()
        val id = s.page.value.prep!!.id
        assertTrue(data.calls.any { it == "patch $id scheduled_at,status" })
        assertTrue(data.calls.contains("arm $id"))
        val now = testScheduler.currentTime
        assertEquals(listOf(AssistHub.Armed(id, now - PrepSession.ARM_EARLY_MS, 1_000_000L)), AssistHub.armed.value)
        assertTrue(s.page.value.armed)
    }

    @Test
    fun `a prep armed while its person leaves waits for nobody`() = runTest {
        val s = session(CallKind.Client)
        s.armForCall()
        AssistHub.personLeft()
        runCurrent()
        assertTrue("${data.calls}", data.calls.any { it.startsWith("arm ") })
        assertEquals(emptyList<AssistHub.Armed>(), AssistHub.armed.value)
    }

    @Test
    fun `a later time waits on the phone from two minutes before it until ten minutes after it`() = runTest {
        val s = session(CallKind.Client)
        val at = testScheduler.currentTime + 60 * 60_000L
        s.setAt(at)
        s.armForCall()
        runCurrent()
        val id = s.page.value.prep!!.id
        assertFalse("the server arms it two minutes before", data.calls.contains("arm $id"))
        assertEquals(listOf(AssistHub.Armed(id, at - PrepSession.ARM_EARLY_MS, at + PrepSession.ARM_WAIT_MS)), AssistHub.armed.value)
        // Not armed now: a call before its window doesn't use it.
        AssistHub.now = { testScheduler.currentTime }
        assertNull(AssistHub.armedNow())
        AssistHub.now = { at - PrepSession.ARM_EARLY_MS }
        assertEquals(id, AssistHub.armedNow())
        AssistHub.now = { at + PrepSession.ARM_WAIT_MS }
        assertNull(AssistHub.armedNow())
    }

    @Test
    fun `a saved prep's time with +00 00 is read, and Start keeps the time chosen`() = runTest {
        val at = testScheduler.currentTime + 3 * 60 * 60_000L
        val iso = java.time.Instant.ofEpochMilli(at).atOffset(java.time.ZoneOffset.UTC).toString().replace("Z", "+00:00")
        val given = Prep("p7", meetingType = "existing_client", status = "scheduled", scheduledAt = iso, title = "Acme")
        data.preps[given.id] = given
        val s = session(CallKind.Client, given)
        assertTrue(s.page.value.later)
        assertEquals(at, s.page.value.atMs)
        s.armForCall()
        runCurrent()
        assertEquals("the time chosen, not now", at, PrepRules.epochOf(data.preps.getValue("p7").scheduledAt))
        assertEquals(listOf(AssistHub.Armed("p7", at - PrepSession.ARM_EARLY_MS, at + PrepSession.ARM_WAIT_MS)), AssistHub.armed.value)
    }

    @Test
    fun `a quick question answered by voice brings its words back, and nothing is added or kept`() = runTest {
        data.limits = data.limits?.copy(voiceWords = true)
        val s = session()
        s.addText("job", "A job")
        val items = s.page.value.items
        s.startVoice("extra", quick = "notice")
        assertEquals("notice", s.page.value.recording?.quick)
        assertTrue("the page waits while it records", s.page.value.held)
        data.hold = CompletableDeferred()
        s.sendVoice()
        runCurrent()
        assertEquals("read meanwhile", "notice", s.page.value.hearing)
        assertTrue(s.page.value.held)
        data.hold!!.complete(Unit)
        runCurrent()
        assertEquals(Spoken("notice", "Two weeks", 1), s.page.value.spoken)
        assertNull(s.page.value.hearing)
        assertFalse(s.page.value.held)
        assertEquals("no bubble", items, s.page.value.items)
        assertTrue("no voice note", data.calls.none { it.startsWith("voice") })
        assertTrue(data.calls.contains("words ${s.page.value.prep!!.id}"))
        assertTrue("its file existed when sent, and is gone", data.sentFiles.last().second)
        assertEquals(emptyList<File>(), dir.listFiles()?.filter { it.isFile }.orEmpty())
    }

    @Test
    fun `a quick answer where nothing was heard says so under its question, and a full prep's voice notes don't stop it`() = runTest {
        data.limits = data.limits?.copy(voiceWords = true, voiceNotes = 0)
        data.heard = "  "
        val s = session()
        s.addText("job", "A job")
        s.startVoice("extra", quick = "notice")
        s.sendVoice()
        runCurrent()
        assertEquals(QuickLine("I couldn't hear your answer. Try again.", error = true), s.page.value.quickLines["notice"])
        assertNull("never at the foot of the page", s.page.value.errors[PrepSession.RESULT])
        assertNull(s.page.value.spoken)
    }

    /** Speaks an answer to quick question [key] and lets the server answer. */
    private fun TestScope.speak(s: PrepSession, key: String = "notice") {
        s.startVoice("extra", quick = key)
        s.sendVoice()
        runCurrent()
    }

    @Test
    fun `each quick answer's refusal is said under its own question, in the desktop's words`() = runTest {
        data.limits = data.limits?.copy(voiceWords = true, voiceSeconds = 60)
        val s = session()
        s.addText("job", "A job")
        data.refuse["words p1"] = FakeGetReady.refusal(422, """{"code":"voice_unreadable"}""")
        speak(s)
        assertEquals("I couldn't hear your answer. Try again.", s.page.value.quickLines["notice"]?.text)
        // One too long is an answer, never a voice note: the plan's longest from the server.
        data.refuse["words p1"] = FakeGetReady.refusal(422, """{"code":"voice_too_long"}""")
        speak(s, "salary")
        assertEquals(QuickLine("Answers can be up to 1:00.", error = true), s.page.value.quickLines["salary"])
        assertEquals("the first keeps its own", "I couldn't hear your answer. Try again.", s.page.value.quickLines["notice"]?.text)
        // A limit says the plan's words; the microphone stays.
        data.refuse["words p1"] = FakeGetReady.refusal(403, """{"code":"limit_reached","limit":"voice_notes_month","value":100}""")
        speak(s)
        assertEquals("You've used this month's 100 voice notes.", s.page.value.quickLines["notice"]?.text)
        assertTrue(s.quickVoice())
        // Heard at last: its words for its field, and its line goes.
        speak(s)
        assertNull(s.page.value.quickLines["notice"])
        assertEquals(Spoken("notice", "Two weeks", 1), s.page.value.spoken)
        s.spokenUsed()
        assertNull("once", s.page.value.spoken)
        assertNull(s.page.value.errors[PrepSession.RESULT])
    }

    @Test
    fun `when the server can't hear spoken words now the microphones go and that question says to type instead`() = runTest {
        data.limits = data.limits?.copy(voiceWords = true)
        val s = session()
        s.addText("job", "A job")
        data.refuse["words p1"] = FakeGetReady.refusal(503, """{"code":"voice_not_set_up"}""")
        speak(s)
        assertEquals(QuickLine("Speaking isn't available right now. Type your answer.", error = false), s.page.value.quickLines["notice"])
        assertFalse(s.quickVoice())
        s.startVoice("extra", quick = "salary")
        assertNull("nothing records", s.page.value.recording)
    }

    @Test
    fun `a new result clears the refusals under the quick questions, the note that speaking is off stays`() = runTest {
        data.limits = data.limits?.copy(voiceWords = true)
        val s = session()
        s.addText("job", "A job")
        data.refuse["words p1"] = FakeGetReady.refusal(422, """{"code":"voice_unreadable"}""")
        speak(s, "salary")
        assertTrue(s.page.value.quickLines.getValue("salary").error)
        // A change it took (Update my prep, Something wrong? Tell me): the refusal goes with the old result.
        assertTrue(s.correct("When can you start?\nIn two weeks"))
        assertEquals(emptyMap<String, QuickLine>(), s.page.value.quickLines)
        data.refuse["words p1"] = FakeGetReady.refusal(422, """{"code":"voice_unreadable"}""")
        speak(s, "salary")
        data.refuse["words p1"] = FakeGetReady.refusal(503, """{"code":"voice_not_set_up"}""")
        speak(s)
        assertEquals(setOf("salary", "notice"), s.page.value.quickLines.keys)
        // Get ready again: only the note stays.
        s.prepare()
        runCurrent()
        assertEquals(setOf("notice"), s.page.value.quickLines.keys)
        assertFalse(s.page.value.quickLines.getValue("notice").error)
        // A prepared answer in the person's own words is a new result too.
        s.quickRefused("salary", "No")
        assertTrue(s.ownAnswer(0, "My own words"))
        assertEquals(setOf("notice"), s.page.value.quickLines.keys)
    }

    @Test
    fun `typing a new answer takes away its question's line, and only that one`() = runTest {
        val s = session()
        s.quickRefused("notice", "I couldn't hear your answer. Try again.")
        s.quickRefused("salary", "I couldn't hear your answer. Try again.")
        s.quickTyped("notice")
        assertEquals(setOf("salary"), s.page.value.quickLines.keys)
        s.quickTyped("notice")
        assertEquals(setOf("salary"), s.page.value.quickLines.keys)
    }

    @Test
    fun `without voice words from the server a quick question takes no spoken answer`() = runTest {
        val s = session()
        s.addText("job", "A job")
        assertFalse(s.quickVoice())
        s.startVoice("extra", quick = "notice")
        assertNull("nothing records", s.page.value.recording)
        assertTrue(data.calls.none { it.startsWith("words") || it.startsWith("voice") })
    }

    @Test
    fun `an interview offers the saved CVs`() = runTest {
        val s = session()
        s.open()
        runCurrent()
        assertEquals(listOf("Ayesha CV.pdf"), s.page.value.library.map { it.name })
        s.addSaved("cv", s.page.value.library.single())
        runCurrent()
        assertEquals("saved_cv", s.page.value.items.single().kind)
    }

    @Test
    fun `a moved bubble keeps its words, a deleted one goes`() = runTest {
        val s = session()
        s.addText("job", "Five years at Acme")
        val item = s.page.value.items.single()
        s.move(item, "cv")
        runCurrent()
        assertEquals("cv", s.page.value.items.single().section)
        assertEquals("Five years at Acme", s.page.value.items.single().text)
        assertTrue(s.edit(s.page.value.items.single(), "Six years at Acme"))
        assertTrue(s.page.value.items.single().edited)
        s.remove(s.page.value.items.single())
        runCurrent()
        assertTrue(s.page.value.items.isEmpty())
    }

    @Test
    fun `a saved prep opens with its own tier, and a tier chosen on it is saved as its mode before Start`() = runTest {
        val given = Prep("p7", meetingType = "existing_client", status = "draft", title = "Acme", mode = "fast")
        data.preps[given.id] = given
        val s = session(CallKind.Client, given)
        assertEquals(Tier.Light, s.page.value.tier)
        s.chooseTier(Tier.Standard)
        s.armForCall()
        runCurrent()
        assertEquals(listOf("patch p7 mode", "patch p7 scheduled_at,status"), data.calls.filter { it.startsWith("patch p7") })
        assertEquals("balanced", data.preps.getValue("p7").mode)
        // The same tier again: nothing to save.
        s.chooseTier(Tier.Standard)
        runCurrent()
        assertEquals(1, data.calls.count { it == "patch p7 mode" })
    }

    @Test
    fun `the first CV sent while none is saved is offered for next time, and Save keeps it`() = runTest {
        data.saved.clear()
        val s = session()
        s.open()
        runCurrent()
        assertTrue(s.sendFile("cv", attachment("Ayesha CV.pdf")))
        assertEquals("Ayesha CV.pdf", s.page.value.cvOffer)
        s.saveCv()
        runCurrent()
        assertNull(s.page.value.cvOffer)
        assertEquals(listOf("Ayesha CV.pdf"), s.page.value.library.map { it.name })
        assertEquals("its copy was there when it was saved", "Ayesha CV.pdf" to true, data.sentFiles.last())
        assertTrue("no copy is left behind", dir.listFiles().orEmpty().none { it.name.startsWith("cv-offer-") })
        // A CV saved now: the next one isn't offered.
        assertTrue(s.sendFile("cv", attachment("Second.pdf")))
        assertNull(s.page.value.cvOffer)
    }

    @Test
    fun `Not now and leaving the page let the CV's copy go, and nothing is offered before the saved CVs are known`() = runTest {
        data.saved.clear()
        val s = session()
        s.open()
        runCurrent()
        assertTrue(s.sendFile("job", attachment("job.pdf")))
        assertNull("not the CV's box", s.page.value.cvOffer)
        assertTrue(s.sendFile("cv", attachment("CV.pdf")))
        assertEquals("CV.pdf", s.page.value.cvOffer)
        s.notNowCv()
        assertNull(s.page.value.cvOffer)
        assertTrue(dir.listFiles().orEmpty().none { it.name.startsWith("cv-offer-") })
        assertTrue(s.sendFile("cv", attachment("CV again.pdf")))
        s.close()
        assertTrue("leaving the page deletes it", dir.listFiles().orEmpty().none { it.name.startsWith("cv-offer-") })
        // The saved CVs not read (yet): nothing offered.
        val unread = session()
        assertTrue(unread.sendFile("cv", attachment("CV2.pdf")))
        assertNull(unread.page.value.cvOffer)
        assertFalse(data.calls.contains("saveCv"))
    }
}
