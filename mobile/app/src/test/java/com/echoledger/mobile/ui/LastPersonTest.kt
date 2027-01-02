package com.echoledger.mobile.ui

import android.Manifest
import android.app.NotificationManager
import android.net.Uri
import androidx.lifecycle.viewModelScope
import androidx.work.Data
import androidx.work.ListenableWorker
import androidx.work.WorkInfo
import androidx.work.WorkManager
import androidx.work.testing.TestListenableWorkerBuilder
import androidx.work.testing.WorkManagerTestInitHelper
import androidx.work.workDataOf
import com.echoledger.mobile.account.LastPerson
import com.echoledger.mobile.account.SecretClip
import com.echoledger.mobile.account.SignOuts
import com.echoledger.mobile.assist.AssistHub
import com.echoledger.mobile.assist.EveryCall
import com.echoledger.mobile.calls.AddScreenshotsWorker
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
import com.echoledger.mobile.net.SignOutWorker
import com.echoledger.mobile.net.StorageWatch
import com.echoledger.mobile.notify.ActivityWorker
import com.echoledger.mobile.notify.AfterCallNotice
import com.echoledger.mobile.notify.Notifications
import com.echoledger.mobile.notify.ReadyWatchWorker
import com.echoledger.mobile.share.SharedNotesWorker
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.awaitAppIdle
import com.echoledger.mobile.testsupport.awaitJobOver
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.signInLocally
import com.echoledger.mobile.testsupport.signInUntilRead
import com.echoledger.mobile.testsupport.storeRecording
import com.echoledger.mobile.widget.WidgetStateStore
import java.io.File
import kotlinx.coroutines.cancel
import kotlinx.coroutines.runBlocking
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.GraphicsMode
import org.robolectric.shadows.ShadowLooper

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
        StorageWatch.take(app, StorageInfoDto(usedBytes = 10, totalBytes = 10, level = "full"))
        AssistHub.arm("prep", 0, Long.MAX_VALUE, AssistHub.whose)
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

    // ---- pictures picked for a call --------------------------------------------------------------------------------------

    private val screens = "/api/sessions/01JSESSIONSHOTS00000000000/screens"

    private fun picture(name: String) = CallShot(Uri.fromFile(File(app.cacheDir, name).apply { writeBytes(PNG) }), 1_000, 1_000)

    private val recording = "01JSESSIONSHOTS00000000000"

    /** One run of the job that adds the pictures of [call]. */
    private fun adds(call: String): ListenableWorker.Result {
        val input = workDataOf("local" to call, "session" to recording)
        return runBlocking { TestListenableWorkerBuilder<AddScreenshotsWorker>(app).setInputData(input).build().doWork() }
    }

    /** The job that waits for a network to add the pictures of [call]; null when none does. */
    private fun job(call: String) = WorkManager.getInstance(app).getWorkInfosForUniqueWork(AddScreenshotsWorker.workName(call)).get()
        .singleOrNull { it.state == WorkInfo.State.ENQUEUED }

    /** The network is back: Android runs the job of [call]. */
    private fun runs(call: String) {
        val job = job(call)!!
        WorkManagerTestInitHelper.getTestDriver(app)!!.setAllConstraintsMet(job.id)
        pumpUntil("the job of $call to run") {
            val now = WorkManager.getInstance(app).getWorkInfoById(job.id).get()!!
            now.state.isFinished || now.runAttemptCount > job.runAttemptCount
        }
        awaitJobOver(job.id)
    }

    private fun signsOut() {
        val out = vm.unpair()
        pumpUntil("signed out") { out.isCompleted }
    }

    /** The server's Library of whoever signs in with [key] has the recording that the call [gone] went up as; nobody else's has. */
    private fun hasGoneUp(gone: String, key: String) {
        val theirs = ServerFixtures.libraryItem(recording).replace(Regex(""""client_ref":"[^"]*""""), """"client_ref":"$gone"""")
        server.on("GET", "/api/library") {
            val items = if (it.headers["Authorization"] == "Bearer $key") listOf(theirs) else emptyList()
            FakeServer.json(200, ServerFixtures.libraryPage(items))
        }
    }

    /** With [email] and its [key], up to the end: what waited for them is sent again. */
    private fun isBack(email: String, key: String) {
        answer = server.hold().also { it.open() }
        vm.signInUntilRead(server, answer, email, key, typed = true)
        pumpUntil("$email to be here") { vm.settings.value.account?.email == email && !vm.busy.value }
    }

    /**
     * Add was tapped for a call that still waits here, whose captions had opened it on the server already, and for one that has
     * gone up, while the phone had no network. Then their person leaves, somebody else signs in, and the network is back.
     */
    @Test
    @GraphicsMode(GraphicsMode.Mode.NATIVE)
    fun `picked pictures go with the key of who picked them, once, and for nobody else`() {
        server.on("POST", screens, FakeServer.json(201, """{"data":{"id":"01JSCREEN","index":1,"at_ms":1000,"trigger":"manual"}}"""))
        app.graph.recordings.update("L1") { it.copy(serverSessionId = recording) }
        runBlocking { AddScreenshotsWorker.want(app, app.graph.recordings.get("L1")!!, listOf(picture("one.png"))) }
        CallShotsStore.want(app, "gone-up", 1, 60_000, listOf(picture("two.png"), picture("three.png")))
        AddScreenshotsWorker.uploaded(app, "gone-up", recording)
        hasGoneUp("gone-up", key = "3|eld_third")
        fun left() = CallShotsStore.picks(app).mapValues { it.value.shots.size }
        val all = mapOf("L1" to 1, "gone-up" to 2)

        signsOut()
        runs("L1")
        isBack("other@example.test", "2|eld_second")
        runs("gone-up")
        // Neither opening the app nor a sync of theirs sends or loses them, nor do they when they leave.
        val syncs = server.requestsTo("GET", "/api/library").size
        val opened = vm.retryPending()
        vm.refresh()
        pumpUntil("a sync") { opened.isCompleted && server.requestsTo("GET", "/api/library").size > syncs && !vm.syncing.value }
        signsOut()
        assertEquals("nothing went", 0, server.requestsTo("POST", screens).size)
        assertEquals("nothing is lost", all, left())
        assertTrue("and nothing runs again and again", all.keys.all { job(it) == null })

        isBack(me, "3|eld_third")
        pumpUntil("both to go again") { all.keys.all { job(it) != null } }
        for (call in all.keys) runs(call)
        assertEquals(List(3) { "Bearer 3|eld_third" }, server.requestsTo("POST", screens).map { it.headers["Authorization"] })
        assertEquals("each once", emptyMap<String, Int>(), left())
    }

    /** Nobody ever read whose account was here, and somebody types theirs on the same server: it can be the same person, or not. */
    @Test
    @GraphicsMode(GraphicsMode.Mode.NATIVE)
    fun `pictures of somebody the phone never knew go with nobody's key, but with their recording when it goes up`() {
        server.on("POST", screens, FakeServer.json(201, """{"data":{"id":"01JSCREEN","index":1,"at_ms":1000,"trigger":"manual"}}"""))
        runBlocking { app.graph.settings.update { it.copy(account = null) } }
        for (id in listOf("L1", "gone-up")) CallShotsStore.want(app, id, 1, 60_000, listOf(picture("$id.png")))
        AddScreenshotsWorker.uploaded(app, "gone-up", recording)
        isBack("other@example.test", "2|eld_second")
        runs("gone-up")
        assertEquals("nothing went", 0, server.requestsTo("POST", screens).size)
        assertEquals("nothing is lost", setOf("L1", "gone-up"), CallShotsStore.picks(app).keys)

        // A recording that still waited here goes up as ever, with the key of whoever is here, and its picture with it.
        AddScreenshotsWorker.uploaded(app, "L1", recording)
        runs("L1")
        assertEquals(listOf("Bearer 2|eld_second"), server.requestsTo("POST", screens).map { it.headers["Authorization"] })
        assertEquals(setOf("gone-up"), CallShotsStore.picks(app).keys)
    }

    /** One picture had gone when the connection broke and the person left: only the other one is left to send. */
    @Test
    @GraphicsMode(GraphicsMode.Mode.NATIVE)
    fun `a picture that is on the server already never goes a second time`() {
        var answers = 0
        server.on("POST", screens) {
            val body = """{"data":{"id":"01JSCREEN","index":1,"at_ms":1000,"trigger":"manual"}}"""
            if (++answers == 2) FakeServer.json(503, "{}") else FakeServer.json(201, body)
        }
        CallShotsStore.want(app, "gone-up", 1, 60_000, listOf(picture("one.png"), picture("two.png")))
        hasGoneUp("gone-up", key = "3|eld_third")
        assertEquals(ListenableWorker.Result.retry(), adds("gone-up"))
        signsOut()
        adds("gone-up")
        isBack(me, "3|eld_third")
        assertEquals(ListenableWorker.Result.success(), adds("gone-up"))
        assertEquals("one, the other refused, and that one again", 3, server.requestsTo("POST", screens).size)
        assertEquals(emptyMap<String, Any>(), CallShotsStore.picks(app))
    }

    /** Somebody else may delete a call that waits here: then its pictures go with it. */
    @Test
    fun `a call that is deleted takes its picked pictures with it`() {
        for (id in listOf("L1", "C1")) CallShotsStore.want(app, id, 1, 60_000, listOf(picture("one.png")))
        signsOut()
        isBack("other@example.test", "2|eld_second")
        runBlocking { Decisions.discardLater(app, "L1") }
        assertEquals("its Undo is still there", setOf("L1", "C1"), CallShotsStore.picks(app).keys)
        runBlocking { Decisions.finishDiscard(app, "L1") }
        assertEquals(setOf("C1"), CallShotsStore.picks(app).keys)
        runBlocking { Decisions.apply(app, "C1", keep = false) }
        assertEquals(emptySet<String>(), CallShotsStore.picks(app).keys)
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
        assertTrue(start, "AddScreenshotsWorker.again(this@EchoLedgerApp, graph.settings.current().reader)" in start)
    }

    /** Calls are recorded while nobody is signed in, too: what one of them asks is still there once Android has started the app again. */
    @Test
    fun `the app's start takes nothing of a call that came after the sign-out`() {
        signsOut()
        Notifications.showSaveDecision(app, app.storeRecording(id = "C9", state = "pending_decision"), clientName = null)
        runBlocking { LastPerson.finish(app) }

        assertEquals(setOf("notice: Save this recording?"), left())
    }

    @Test
    fun `a sign-out that was cut off takes nothing from whoever has signed in since`() {
        runBlocking {
            app.graph.settings.clearPairing(tellServer = true)
            app.signInLocally(server, me, "3|eld_third")
        }
        val theirs = left()
        runBlocking { LastPerson.finish(app) }

        assertTrue("the Library" in theirs)
        assertEquals(theirs, left())
    }

    /**
     * The screen is closed for good right after the first step of the sign-out that [asks] is written down, and the app lives on, as
     * it does for calls: the second step comes all the same.
     */
    private fun closedInTheMiddle(asks: () -> Unit) {
        runBlocking { WidgetStateStore.refresh(app) }
        asks()
        val end = System.nanoTime() + 20_000_000_000
        while (runBlocking { app.graph.settings.token() } != null) {
            assertTrue("the first step", System.nanoTime() < end)
            ShadowLooper.idleMainLooper()
            // The settings are written beside the main thread, which stands still here: nothing goes on from there yet.
            Thread.sleep(60)
        }
        vm.viewModelScope.cancel()
        pumpUntil("the second step") { left() == nothing && WidgetStateStore.load(app).lastTitle == null }
        pumpUntil("the end of it") { !runBlocking { app.graph.settings.leaving() } }
    }

    private fun told() = WorkManager.getInstance(app).getWorkInfosForUniqueWork(SignOutWorker.NAME).get().count { !it.state.isFinished }

    /** The job for it comes after the end of the second step, and from the main thread, which has to go on for it. */
    private fun itsServerHearsOfIt() {
        pumpUntil("the job that tells its server") { told() > 0 }
        awaitAppIdle()
        assertEquals("and its server hears of it", 1, told())
    }

    @Test
    fun `a sign-out goes to its end when its screen is closed in the middle of it`() {
        closedInTheMiddle { vm.unpair() }
        itsServerHearsOfIt()
    }

    @Test
    fun `so does one that the server has asked for`() {
        closedInTheMiddle(vm.signedOutByServer(runBlocking { app.graph.settings.current() }.signIns))
        awaitAppIdle()
        assertEquals("the server knows it already", 0, told())
    }

    @Test
    fun `so does the one of a sign-in by somebody else`() {
        val registered = FakeServer.json(201, ServerFixtures.registerResponse(token = "2|eld_second"))
        server.on("POST", "/api/auth/password|/api/devices/register", registered)
        closedInTheMiddle { vm.signIn(server.baseUrl, "other@example.test", "pw", null, "Phone") }
        itsServerHearsOfIt()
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

/** One grey dot. */
private val PNG = java.util.Base64.getDecoder().decode(
    "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAAAAAA6fptVAAAACklEQVR4nGNoAAAAggCBd81ytgAAAABJRU5ErkJggg=="
)
