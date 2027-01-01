package com.echoledger.mobile.ui

import android.Manifest
import android.app.NotificationManager
import android.net.Uri
import androidx.work.Data
import androidx.work.ListenableWorker
import androidx.work.testing.TestListenableWorkerBuilder
import androidx.work.workDataOf
import com.echoledger.mobile.account.SecretClip
import com.echoledger.mobile.account.SignOuts
import com.echoledger.mobile.assist.AssistHub
import com.echoledger.mobile.assist.EveryCall
import com.echoledger.mobile.calls.CallChoice
import com.echoledger.mobile.calls.CallShot
import com.echoledger.mobile.calls.CallShotsStore
import com.echoledger.mobile.calls.MissedItem
import com.echoledger.mobile.calls.MissedNotice
import com.echoledger.mobile.calls.MissedReason
import com.echoledger.mobile.core.NotifyCategory
import com.echoledger.mobile.core.ReadyProblem
import com.echoledger.mobile.core.SharedNotes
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
import kotlinx.coroutines.runBlocking
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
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
        for (notice in listOf("Transcript ready", "Transcribing…", "Missed recording")) if (notice in notices()) add("notice: $notice")
        if (DeviceReports(app).lastAt() != null) add("a device report")
        if (SecretClip.waiting) add("a secret on the clipboard")
        if (SignOuts.signOuts.value == signOuts) add("the codes on an open page")
        if (CallShotsStore.wanted(app, "L1") != null) add("the pictures picked for a call")
        if (StorageWatch.known(app) != null) add("the storage")
        if (AssistHub.armedNow() != null) add("a prep that waits for a call")
        if (!EveryCall.Budget.of(app).mayStart("2027-01")) add("the month without minutes")
    }

    private val everything = setOf(
        "the words of a search",
        "the Library",
        "notice: Transcript ready",
        "notice: Transcribing…",
        "notice: Missed recording",
        "a device report",
        "a secret on the clipboard",
        "the codes on an open page",
        "the pictures picked for a call",
        "the storage",
        "a prep that waits for a call",
        "the month without minutes"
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
        phoneSays()
        DeviceReports(app).sent()
        SecretClip.copy(app, "Recovery codes", "aaaa-1111")
        signOuts = SignOuts.signOuts.value
        CallShotsStore.want(app, "L1", 1, 60_000, listOf(CallShot(Uri.parse("file:///a.png"), 1, 1)))
        StorageWatch.take(app, StorageInfoDto(usedBytes = 10, totalBytes = 10, level = "full"))
        AssistHub.arm("prep", 0, Long.MAX_VALUE)
        EveryCall.Budget.of(app).refused("budget_exhausted", "2027-01")
        assertEquals(everything, left())
        assertEquals(ofThePhone, notices() - setOf("Transcript ready", "Transcribing…", "Missed recording"))
    }

    @After
    fun nobodyIsHere() {
        AssistHub.disarm()
        SecretClip.clearNow(app)
    }

    private fun ready(key: String) =
        Notifications.activity(app, key, "Transcript ready", "Call with Sample Caller", session, category = NotifyCategory.TRANSCRIPTION)

    private fun phoneSays() {
        shade.notify(Notifications.ID_FOREGROUND, Notifications.recording(app, "Recording call", "0:12"))
        Notifications.readinessAlert(app, ReadyProblem("helper", "The helper is not running", "Start it again.", null, blocking = true))
        Notifications.storageHeld(app, app.storeRecording(id = "L2"))
        Notifications.sharedProgress(app, "L3", "Uploading 40%", 40)
    }

    private fun signsIn(email: String, typed: Boolean) = vm.signInUntilRead(server, answer, email, "2|eld_second", typed)

    @Test
    fun `a sign-out takes it along, and leaves what says how the phone records`() {
        val out = vm.unpair()
        pumpUntil("signed out") { out.isCompleted }

        assertEquals(nothing, left())
        assertEquals(ofThePhone, notices())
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

        answersTooLate("/api/activity", activity("A3"))
        answersTooLate("/api/library", library)
        val late = mapOf(
            "Activity" to said<ActivityWorker>(),
            "Notify me when ready" to said<ReadyWatchWorker>(watched),
            "a shared note" to said<SharedNotesWorker>(shared)
        )
        assertEquals(late.mapValues { emptyList<String>() }, late)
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
