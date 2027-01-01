package com.echoledger.mobile.ui

import android.Manifest
import android.app.NotificationManager
import android.net.Uri
import androidx.work.Data
import androidx.work.ListenableWorker
import androidx.work.testing.TestListenableWorkerBuilder
import androidx.work.workDataOf
import com.echoledger.mobile.account.LastPerson
import com.echoledger.mobile.account.SecretClip
import com.echoledger.mobile.account.SignOuts
import com.echoledger.mobile.assist.AssistHub
import com.echoledger.mobile.assist.EveryCall
import com.echoledger.mobile.calls.CallChoice
import com.echoledger.mobile.calls.CallShot
import com.echoledger.mobile.calls.CallShotsStore
import com.echoledger.mobile.calls.Decisions
import com.echoledger.mobile.calls.MissedItem
import com.echoledger.mobile.calls.MissedNotice
import com.echoledger.mobile.calls.MissedReason
import com.echoledger.mobile.core.LineEdit
import com.echoledger.mobile.core.NotifyCategory
import com.echoledger.mobile.core.ReadyProblem
import com.echoledger.mobile.core.SharedNotes
import com.echoledger.mobile.data.SegmentDto
import com.echoledger.mobile.data.StorageInfoDto
import com.echoledger.mobile.help.DeviceReports
import com.echoledger.mobile.net.StorageWatch
import com.echoledger.mobile.notify.ActivityWorker
import com.echoledger.mobile.notify.AfterCallNotice
import com.echoledger.mobile.notify.Notifications
import com.echoledger.mobile.notify.ReadyWatchWorker
import com.echoledger.mobile.share.SharedNotesWorker
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.signInLocally
import com.echoledger.mobile.testsupport.signInUntilRead
import com.echoledger.mobile.testsupport.storeRecording
import com.echoledger.mobile.widget.WidgetStateStore
import java.io.File
import kotlinx.coroutines.runBlocking
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.robolectric.Shadows.shadowOf

/**
 * What the phone kept for the person who was here, beside the recordings that wait for them: nothing of it is left after a
 * sign-out, nor for somebody else who signs in over them, from the first moment on, also while the phone does not know yet who
 * that is. Whoever signs in over themselves keeps it.
 */
class LastPersonTest : AppTest() {
    private val me = "owner@example.test"
    private val session = ServerFixtures.SESSION_ID
    private val nothing = emptySet<String>()
    private lateinit var vm: MainViewModel
    private lateinit var answer: FakeServer.Hold
    private var signOuts = 0

    private val shade get() = app.getSystemService(NotificationManager::class.java)

    private fun notices(): List<String> =
        shade.activeNotifications.map { it.notification.extras.getCharSequence("android.title").toString() }.sorted()

    /** Each thing that is the person's and still here. */
    private fun left(): Set<String> = buildSet {
        val settings = runBlocking { app.graph.settings.current() }
        if (settings.recentSearches.isNotEmpty()) add("the words of a search")
        if (vm.library.value.isNotEmpty()) add("the Library")
        (notices() - ofThePhone).forEach { add("notice: $it") }
        if (DeviceReports(app).lastAt() != null) add("a device report")
        if (SecretClip.waiting) add("a secret on the clipboard")
        if (SignOuts.signOuts.value == signOuts) add("the codes on an open page")
        if (CallShotsStore.wanted(app, "S1") != null) add("the pictures picked for a call")
        if (StorageWatch.known(app) != null) add("the storage")
        if (AssistHub.armedNow() != null) add("a prep that waits for a call")
        if (!EveryCall.Budget.of(app).mayStart("2027-01")) add("the month without minutes")
        if (app.graph.unsavedLines.lines.value.isNotEmpty()) add("words typed in a line")
    }

    private val everything = setOf(
        "the words of a search",
        "the Library",
        "notice: Transcript ready",
        "notice: Transcribing…",
        "notice: Missed recording",
        "notice: Save this recording?",
        "notice: Saved · Call with Sample Caller · 1:00",
        "notice: Deleted · Call with Sample Caller · 1:00",
        "notice: Saved as audio",
        "notice: 2 calls saved as audio",
        "notice: Call Assistant isn't helping on this call. The call is still recording.",
        "a device report",
        "a secret on the clipboard",
        "the codes on an open page",
        "the pictures picked for a call",
        "the storage",
        "a prep that waits for a call",
        "the month without minutes",
        "words typed in a line"
    )

    /** What the phone says of itself: it stays, whoever is here. */
    private val ofThePhone = listOf(
        "Calls are not being recorded: the helper is not running",
        "Not saved to your account: storage full",
        "Recording call",
        "Shared voice note"
    )

    @Before
    fun somebodyWasHere() {
        shadowOf(app).grantPermissions(Manifest.permission.POST_NOTIFICATIONS)
        vm = MainViewModel(app).clearedAfterTest()
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(listOf(ServerFixtures.libraryItem(session)))))
        server.on("GET", "/api/clients", FakeServer.json(200, ServerFixtures.clients()))
        answer = server.hold()
        runBlocking {
            app.signInLocally(server, me, "1|eld_first")
            val asked = mapOf(CallChoice.NOTIFY_FLAG to true)
            app.graph.settings.update { it.copy(recentSearches = listOf("salary"), uiFlags = asked) }
            app.graph.library.refresh()
        }
        Notifications.createChannels(app)
        AfterCallNotice.ensureChannel(app)
        ready("A1")
        AfterCallNotice.transcribing(app, app.storeRecording(id = "L1", callerName = "Sample Caller"))
        runBlocking { MissedNotice.post(app, listOf(MissedItem("M1", "whatsapp", 1, 60, MissedReason.HELPER_NOT_ARMED.wire, "", 2))) }
        callsHaveEnded()
        phoneSays()
        DeviceReports(app).sent()
        SecretClip.copy(app, "Recovery codes", "aaaa-1111")
        signOuts = SignOuts.signOuts.value
        // For a call that has gone up, and for one that still waits on this phone.
        for (id in listOf("S1", "L1")) CallShotsStore.want(app, id, 1, 60_000, listOf(CallShot(Uri.parse("file:///a.png"), 1, 1)))
        StorageWatch.take(app, StorageInfoDto(usedBytes = 10, totalBytes = 10, level = "full"))
        AssistHub.arm("prep", 0, Long.MAX_VALUE)
        EveryCall.Budget.of(app).refused("budget_exhausted", "2027-01")
        app.graph.unsavedLines.waits(typed().id, null, failed = true)
        assertEquals(everything, left())
        assertEquals(ofThePhone, notices() - everything.map { it.removePrefix("notice: ") }.toSet())
    }

    @After
    fun nobodyIsHere() {
        AssistHub.disarm()
        SecretClip.clearNow(app)
    }

    private fun ready(key: String) =
        Notifications.activity(app, key, "Transcript ready", "Call with Sample Caller", session, category = NotifyCategory.TRANSCRIPTION)

    /** What the phone asks and says right after a call, each about a call of its own, and why nothing helped on one. */
    private fun callsHaveEnded() {
        fun call(id: String, state: String = "queued") = app.storeRecording(id = id, state = state, callerName = "Sample Caller")
        Notifications.showSaveDecision(app, call("C1", "pending_decision"), clientName = null)
        Notifications.savedWithUndo(app, call("C2"))
        Notifications.discardedWithUndo(app, call("C3", "discarding"))
        Notifications.choiceLine(app, call("C4"), transcribe = false, timeoutMs = 60_000)
        Notifications.groupedLine(app, count = 2, timeoutMs = 60_000)
        Notifications.everyCallOff(app, "This month's minutes are used up.")
    }

    private fun phoneSays() {
        shade.notify(Notifications.ID_FOREGROUND, Notifications.recording(app, "Recording call", "0:12"))
        Notifications.readinessAlert(app, ReadyProblem("helper", "The helper is not running", "Start it again.", null, blocking = true))
        Notifications.storageHeld(app, app.storeRecording(id = "L2"))
        Notifications.sharedProgress(app, "L3", "Uploading 40%", 40)
    }

    /** Words in a line of one of their recordings, about to be saved. */
    private fun typed() = app.graph.unsavedLines.sending(
        session,
        "Sample call",
        LineEdit(ServerFixtures.TRANSCRIPT_ID, 0, SegmentDto(1, "Me", 0, 900, "Hello.")),
        "Hello there."
    )

    private fun signsIn(email: String, typed: Boolean) = vm.signInUntilRead(server, answer, email, "2|eld_second", typed)

    @Test
    fun `a sign-out takes it along, and leaves what says how the phone records`() {
        val out = vm.unpair()
        pumpUntil("signed out") { out.isCompleted }

        assertEquals(nothing, left())
        assertEquals(ofThePhone, notices())
    }

    /** Its question is gone from the shade, the call is not: it waits in the app, for its own person too. */
    @Test
    fun `a call that waits for its choice still waits when its person is back`() {
        val out = vm.unpair()
        pumpUntil("signed out") { out.isCompleted }
        signsIn(me, typed = true)
        answer.open()

        pumpUntil("the call in the app") { vm.pending.value.any { it.id == "C1" } }
        val call = vm.pending.value.single { it.id == "C1" }
        assertEquals("pending_decision" to "Sample Caller", call.state to call.callerName)
    }

    @Test
    fun `so does a sign-in that the server has ended`() {
        vm.signedOutByServer(runBlocking { app.graph.settings.current().signIns })()

        pumpUntil("all of it to go") { left() == nothing }
        assertEquals(ofThePhone, notices())
    }

    @Test
    fun `somebody else who signs in over them finds nothing of it`() {
        signsIn("other@example.test", typed = true)

        assertEquals(nothing, left())
        assertEquals(ofThePhone, notices())
        answer.open()
    }

    @Test
    fun `nor does one whom the phone does not know yet, whoever it is`() {
        signsIn(me, typed = false)

        assertEquals(nothing, left())
        answer.open()
    }

    @Test
    fun `who signs in over themselves keeps it`() {
        signsIn(me, typed = true)

        assertEquals(everything, left())
        answer.open()
    }

    /** They go up with it once its person is back, and go with it when it is deleted. */
    @Test
    fun `the pictures picked for a recording that still waits here stay with it`() {
        fun picked() = CallShotsStore.wanted(app, "L1")?.shots?.size
        val out = vm.unpair()
        pumpUntil("signed out") { out.isCompleted }
        assertEquals("after the sign-out", 1, picked())

        signsIn("other@example.test", typed = true)
        answer.open()
        assertEquals("with somebody else here", 1, picked())

        runBlocking { Decisions.discardLater(app, "L1") }
        assertEquals("its Undo is still there", 1, picked())
        runBlocking { Decisions.finishDiscard(app, "L1") }
        assertNull("deleted", picked())
    }

    /** Android closes the app right after the first of the two steps of a sign-out: its next start takes the second one. */
    @Test
    fun `a sign-out that was cut off in the middle ends at the app's next start`() {
        runBlocking { WidgetStateStore.refresh(app) }
        assertEquals("Call with Acme", WidgetStateStore.load(app).lastTitle)
        runBlocking { app.graph.settings.clearPairing(tellServer = true) }
        assertTrue("only the first step", left().containsAll(listOf("the Library", "notice: Transcript ready", "the storage")))

        // Where there is nothing left to do, nothing happens.
        repeat(2) {
            runBlocking { LastPerson.finish(app) }
            assertEquals(nothing, left())
            assertEquals(ofThePhone, notices())
            assertNull("the home screen", WidgetStateStore.load(app).lastTitle)
        }
        // The start reads the settings a moment after the app is up, off the main thread, and looks then.
        val start = File("src/main/java/com/echoledger/mobile/EchoLedgerApp.kt").readText()
            .substringAfter("val warm = Runnable {").substringBefore("main.postDelayed(warm, SETTINGS_WARM_MS)")
        assertTrue(start, "graph.scope.launch(Dispatchers.IO)" in start && "LastPerson.finish(this@EchoLedgerApp)" in start)
    }

    @Test
    fun `the app's start takes nothing from whoever is signed in`() {
        runBlocking { LastPerson.finish(app) }

        assertEquals(everything, left())
    }

    /** Calls one after the other are asked about in one notice: never the last person's with the next one's. */
    @Test
    fun `the next person's call is asked about alone`() {
        fun asks(id: String, caller: String) = AfterCallNotice.ask(
            app,
            app.storeRecording(id = id, state = "pending_decision", callerName = caller),
            runBlocking { app.graph.settings.current() }
        )
        asks("L4", "Sample Caller")
        assertEquals("the last person's own", listOf("Sample Caller · call saved"), notices().filter { "call" in it && "Caller" in it })

        signsIn("other@example.test", typed = true)
        asks("L5", "Next Caller")

        assertEquals(listOf("Next Caller · call saved"), notices() - ofThePhone)
        answer.open()
    }

    // ---- what comes late -----------------------------------------------------------------------------------------------

    /** The server answers [path] only once the person who asked has signed out. */
    private fun answersTooLate(path: String, body: String) = server.on("GET", path) {
        runBlocking { app.graph.settings.clearPairing() }
        FakeServer.json(200, body)
    }

    private inline fun <reified W : ListenableWorker> said(input: Data = Data.EMPTY): List<String> {
        runBlocking { app.signInLocally(server, me, "1|eld_first") }
        shade.cancelAll()
        val job = TestListenableWorkerBuilder<W>(app).setInputData(input).build().startWork()
        pumpUntil("the job") { job.isDone }
        return notices()
    }

    @Test
    fun `what was asked for the last person and comes after the sign-out is said to nobody`() {
        // Of recordings of its own: one that was asked about ("Notify me when ready") is not said a second time.
        fun activity(vararg ids: String) = ids.joinToString(",", """{"unread_count":${ids.size},"data":[""", "]}") {
            """{"id":"$it","kind":"transcript_ready","title":"Transcript ready","body":"Call","session_id":"s-$it","read":false}"""
        }
        val library = ServerFixtures.libraryPage(listOf(ServerFixtures.libraryItem(session)))
        SharedNotes.remember(app, listOf("L1"))
        SharedNotes.linkSession(app, "L1", session)
        server.on("GET", "/api/activity", FakeServer.json(200, activity()))
        assertEquals("the first look only learns what is there", emptyList<String>(), said<ActivityWorker>())
        val watched = workDataOf("session" to session, "round" to 0)
        val shared = workDataOf("ids" to arrayOf("L1"), "round" to 0)

        server.on("GET", "/api/activity", FakeServer.json(200, activity("A2")))
        assertEquals("in time", listOf("Transcript ready"), said<ActivityWorker>())
        assertEquals("in time", listOf("Transcript ready"), said<ReadyWatchWorker>(watched))
        assertEquals("in time", listOf("Voice note transcribed"), said<SharedNotesWorker>(shared))

        val many = (1..9).map { "B$it" }.toTypedArray()
        server.on("GET", "/api/activity", FakeServer.json(200, activity(*many)))
        assertEquals("in time, much at once is one notice", 1, said<ActivityWorker>().size)

        answersTooLate("/api/activity", activity("A3"))
        answersTooLate("/api/library", library)
        val one = said<ActivityWorker>()
        answersTooLate("/api/activity", activity(*many.map { "late-$it" }.toTypedArray()))
        val late = mapOf(
            "Activity" to one,
            "much Activity at once" to said<ActivityWorker>(),
            "Notify me when ready" to said<ReadyWatchWorker>(watched),
            "a shared note" to said<SharedNotesWorker>(shared)
        )
        assertEquals(late.mapValues { emptyList<String>() }, late)
    }

    @Test
    fun `an edited line that is refused once somebody else is here is said to nobody`() {
        val path = "/api/transcripts/${ServerFixtures.TRANSCRIPT_ID}"
        val late = server.hold()
        server.on("PATCH", path) { FakeServer.json(503, """{"message":"Try again."}""").also { late.await() } }
        val saving = listOf(vm.saveLine(typed()), vm.saveLine(typed()))
        pumpUntil("the server to be asked") { server.requestsTo("PATCH", path).isNotEmpty() }
        signsIn("other@example.test", typed = true)
        val said = vm.message.value

        late.open()
        pumpUntil("the answer") { saving.all { it.isCompleted } }

        assertEquals("the second one's turn never comes", 1, server.requestsTo("PATCH", path).size)
        assertEquals(nothing, left())
        assertEquals(said, vm.message.value)
        answer.open()
    }

    @Test
    fun `a storage that is read as the person signs out is nobody's`() {
        StorageWatch.forget(app)
        val full = """{"data":{"used_bytes":10,"total_bytes":10,"level":"full"}}"""
        server.on("GET", "/api/v1/storage", FakeServer.json(200, full))
        assertEquals(10L, runBlocking { StorageWatch.refresh(app) }?.usedBytes)
        StorageWatch.forget(app)

        answersTooLate("/api/v1/storage", full)

        assertNull(runBlocking { StorageWatch.refresh(app) })
        assertNull(StorageWatch.known(app))
    }
}
