package com.echoledger.mobile.ui

import android.Manifest
import android.app.Notification
import android.app.NotificationManager
import android.net.Uri
import android.widget.FrameLayout
import android.widget.TextView
import com.echoledger.mobile.R
import com.echoledger.mobile.calls.AfterCallActions
import com.echoledger.mobile.calls.CallChoice
import com.echoledger.mobile.calls.CallPictures
import com.echoledger.mobile.calls.CallScreenshots
import com.echoledger.mobile.calls.CallShot
import com.echoledger.mobile.calls.CallShots
import com.echoledger.mobile.calls.Decisions
import com.echoledger.mobile.calls.PostCallPrompt
import com.echoledger.mobile.core.Owner
import com.echoledger.mobile.data.ApiJson
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.data.LocalRecording
import com.echoledger.mobile.data.MarkerDto
import com.echoledger.mobile.data.SegmentDto
import com.echoledger.mobile.data.asSeenBy
import com.echoledger.mobile.notify.AfterCallNotice
import com.echoledger.mobile.notify.Notifications
import com.echoledger.mobile.overlay.AfterCallBar
import com.echoledger.mobile.overlay.DecisionPopup
import com.echoledger.mobile.recording.LiveRecording
import com.echoledger.mobile.recording.PillState
import com.echoledger.mobile.recording.RecordingService
import com.echoledger.mobile.recording.RunningCall
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.awaitAppIdle
import com.echoledger.mobile.testsupport.peekRecording
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.signInLocally
import com.echoledger.mobile.testsupport.signOutLocally
import com.echoledger.mobile.testsupport.storeRecording
import com.echoledger.mobile.ui.v2.live.CallCardScreen
import com.echoledger.mobile.ui.v2.live.callCardTitle
import kotlinx.coroutines.runBlocking
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.robolectric.Shadows.shadowOf
import org.robolectric.shadows.ShadowSettings

/**
 * A recording that waits on this phone and was made by somebody else stays in every list, with its app, its day and its length,
 * and can be kept or deleted. It says nothing more of itself, and nothing of it is changed: its own person finds every word again.
 */
class SomebodyElsesRecordingTest : AppTest() {
    private val zainab = "zainab@example.test"
    private val owner = "owner@example.test"
    private lateinit var vm: MainViewModel

    /** Everything a recording can say of itself speaks of Zainab. */
    private fun whole(id: String, state: String = "pending_decision") = app.storeRecording(id = id, state = state).let { stored ->
        app.graph.recordings.update(stored.id) {
            it.copy(
                title = "Rent of Zainab",
                clientId = "zainab-project",
                pickedFile = "zainab-file",
                callerName = "Zainab",
                callerSource = "whatsapp_notification of Zainab",
                callerNumber = "+92 300 Zainab",
                language = "ur",
                liveSegments = listOf(SegmentDto(1, "Me", 0, 900, "Zainab, the rent is forty thousand.")),
                markers = listOf(MarkerDto(atMs = 500, note = "Zainab's note"))
            )
        }!!
    }

    private val words = listOf("Zainab", "zainab", "forty thousand", "\"ur\"")

    private fun said(rec: LocalRecording): List<String> {
        // Whose it is stands in it as well: the address is told in "waits for …" (since v1.5), never as a word of the recording.
        val json = ApiJson.encodeToString(LocalRecording.serializer(), rec.copy(owner = null))
        return words.filter { it in json }
    }

    @Before
    fun zainabWasHere() {
        ShadowSettings.setCanDrawOverlays(true)
        shadowOf(app).grantPermissions(Manifest.permission.POST_NOTIFICATIONS)
        Notifications.createChannels(app)
        runBlocking { app.signInLocally(server, zainab, "1|eld_first") }
        vm = MainViewModel(app).clearedAfterTest()
    }

    @After
    fun noCard() {
        CallPictures.ours = CallShots { emptyList() }
        AfterCallBar.hide()
        DecisionPopup.resetForTest()
        DecisionPopup.drainForTest()
    }

    private fun signsIn(email: String) = runBlocking { app.signInLocally(server, email, "2|eld_second") }

    private fun listed(id: String): LocalRecording {
        pumpUntil("$id in the list") { vm.pending.value.any { it.id == id } }
        return vm.pending.value.single { it.id == id }
    }

    private fun reader(): Owner? = runBlocking { app.graph.settings.current() }.reader

    // ---- the lists -----------------------------------------------------------------------------------------------------

    @Test
    fun `it stays in the list with its app, its day and its length, and its own person finds every word again`() {
        val ids = listOf("pending_decision", "queued", "uploading", "failed", "skipped", "held").map { whole("rec-$it", it).id }
        for (id in ids) assertEquals("$id, to its own person", words, said(listed(id)))

        signsIn(owner)
        pumpUntil("the other person's list") { vm.settings.value.reader?.email == owner && said(listed(ids[0])).isEmpty() }
        assertEquals("all of them", ids.toSet(), vm.pending.value.map { it.id }.toSet())
        for (id in ids) {
            val (here, kept) = listed(id) to app.peekRecording(id)!!
            assertEquals("$id says nothing of itself", emptyList<String>(), said(here))
            fun frame(rec: LocalRecording) = listOf(rec.state, rec.sourceApp, rec.startedAt, rec.durationMs, rec.plainSize)
            assertEquals("$id", frame(kept), frame(here))
            assertEquals("$id is kept whole", words, said(kept))
        }

        signsIn(zainab)
        pumpUntil("her own list") { said(listed(ids[0])) == words }
        for (id in ids) assertEquals(id, words, said(listed(id)))
    }

    /** The next person's key is saved before the list has been read again with the marks that their sign-in has just written. */
    @Test
    fun `it says nothing from the moment the next person's key is there, before the list is read again`() {
        whole("hers")
        assertEquals(words, said(listed("hers")))
        fun key(token: String, email: String) = runBlocking {
            app.graph.settings.saveToken(token) { it.copy(signIns = it.signIns + 1, account = Owner.of(server.baseUrl, email)) }
        }
        key("2|eld_second", owner)
        // A page can be drawn between any two tasks of the main thread: what it has right after the one that says who is here.
        val main = shadowOf(android.os.Looper.getMainLooper())
        val givenUp = System.nanoTime() + 20_000_000_000
        while (vm.settings.value.reader?.email != owner && System.nanoTime() < givenUp) {
            if (main.isIdle) Thread.sleep(1) else main.runOneTask()
        }
        assertEquals("somebody else is here", owner, vm.settings.value.reader?.email)
        val drawn = vm.pending.value
        assertEquals(listOf("hers"), drawn.map { it.id })
        assertEquals("nothing of it", emptyList<String>(), said(drawn.single()))
        assertEquals("it is hers in this list, too", zainab, drawn.single().owner?.email)

        key("3|eld_third", zainab)
        pumpUntil("she is back") { said(listed("hers")) == words }
    }

    @Test
    fun `while nobody is signed in nobody reads them, and one without an account is read by whoever is`() {
        val old = whole("old")
        runBlocking { app.signOutLocally() }
        assertNull(reader())
        pumpUntil("nobody's list") { said(listed("old")).isEmpty() }
        assertNull("it was never somebody else's: nobody has signed in since", app.peekRecording("old")!!.owner)

        signsIn(zainab)
        pumpUntil("read again") { said(listed("old")) == words }
        assertEquals("by whoever is here", old.title, old.copy(owner = null).asSeenBy(Owner.of(server.baseUrl, owner)).title)
        // A sign-in whose account was never read: nobody can tell whose it is.
        val unread = old.copy(owner = Owner.of(server.baseUrl, null))
        for (somebody in listOf(owner, null)) assertEquals(emptyList<String>(), said(unread.asSeenBy(Owner.of(server.baseUrl, somebody))))
    }

    @Test
    fun `it can be kept and deleted, and nothing of it is changed`() {
        listOf("keep", "named", "gone").forEach { whole(it) }
        signsIn(owner)
        pumpUntil("somebody else is here") { vm.settings.value.reader?.email == owner }

        val stored = app.peekRecording("keep")
        val changes = listOf(
            vm.setPendingTitle("keep", "My own title"),
            vm.setPendingTitle("keep", ""),
            vm.setPendingClient("keep", null),
            vm.setPendingClient("keep", "my-project"),
            vm.setPendingLanguage("keep", "en")
        )
        pumpUntil("the changes") { changes.all { it.isCompleted } }
        assertEquals(stored, app.peekRecording("keep"))
        assertNull("no question about a language", vm.learn.value)

        val decided = listOf(
            vm.decide("keep", keep = true, transcribe = false),
            vm.decide("named", keep = true, title = ""),
            vm.decide("gone", keep = false)
        )
        pumpUntil("the choices") { decided.all { it.isCompleted } }
        for (id in listOf("keep", "named")) {
            val kept = app.peekRecording(id)!!
            assertEquals(id, "queued" to "Rent of Zainab", kept.state to kept.title)
            assertEquals(id, words, said(kept))
        }
        assertNull(app.peekRecording("gone"))

        // Her own can be changed as ever.
        signsIn(zainab)
        pumpUntil("she is back") { vm.settings.value.reader?.email == zainab }
        val named = vm.setPendingTitle("keep", "Rent")
        pumpUntil("named") { named.isCompleted }
        assertEquals("Rent", app.peekRecording("keep")!!.title)
    }

    // ---- a call that ends while somebody else is here --------------------------------------------------------------------

    private fun notices() = app.getSystemService(NotificationManager::class.java).activeNotifications.map { it.notification }

    /** All that the notices in the shade say, buttons too. */
    private fun shade(): String = notices().joinToString("\n") { notice ->
        val extras = notice.extras
        val lines = listOf("android.title", "android.text", "android.bigText", "android.subText").map { extras.getCharSequence(it) } +
            extras.getCharSequenceArray("android.textLines").orEmpty() + notice.actions.orEmpty().map { it.title }
        lines.filterNotNull().joinToString(" | ")
    }

    private fun settled(change: (AppSettings) -> AppSettings) {
        runBlocking { app.graph.settings.update(change) }
        pumpUntil("the app to see it") { app.graph.liveSettings.value == runBlocking { app.graph.settings.current() } }
    }

    /** Three calls in a row were transcribed: the next card offers "Always transcribe". */
    private fun offersAlways() = settled {
        it.copy(callChoiceHintShown = true, callChoiceStreak = "transcribe", callChoiceStreakCount = 3, callChoiceAlwaysOffered = false)
    }

    private fun streak() = runBlocking { app.graph.settings.current() }.let { it.callChoiceStreak to it.callChoiceStreakCount }

    @Test
    fun `the card after the call names nobody, offers nothing and counts nothing`() {
        offersAlways()
        PostCallPrompt.show(app, whole("hers"), "dark")
        val own = DecisionPopup.shown as CallCardScreen.Ask
        assertEquals("Rent of Zainab" to CallChoice.Pick.TRANSCRIBE, own.title to own.always)
        DecisionPopup.resetForTest()

        val answers = mapOf<String, () -> Unit>(
            "transcribed" to { DecisionPopup.transcribe(app) },
            "kept" to { DecisionPopup.audio(app, chosen = true) },
            "deleted" to { DecisionPopup.delete(app) }
        )
        answers.keys.forEach { whole(it) }
        signsIn(owner)
        offersAlways()
        for ((id, answer) in answers) {
            PostCallPrompt.show(app, app.peekRecording(id)!!, "dark")
            val card = DecisionPopup.shown as CallCardScreen.Ask
            assertEquals(CallCardScreen.Ask("WhatsApp", card.durationMs, "whatsapp"), card)
            answer()
            DecisionPopup.drainForTest()
            shadowOf(android.os.Looper.getMainLooper()).idleFor(java.time.Duration.ofMillis(20_000))
            // The line is over without Undo: now a choice would be counted, in a step of its own.
            DecisionPopup.drainForTest()
            assertEquals("no habit of whoever is here: $id", "transcribe" to 3, streak())
            DecisionPopup.resetForTest()
        }
    }

    @Test
    fun `the notices after the call name nobody and repeat no word of it`() {
        whole("hers")
        fun all() {
            val rec = app.peekRecording("hers")!!
            Notifications.showSaveDecision(app, rec.copy(id = "a"), clientName = "Zainab's project")
            Notifications.savedWithUndo(app, rec.copy(id = "b"))
            Notifications.discardedWithUndo(app, rec.copy(id = "c"))
            Notifications.choiceLine(app, rec.copy(id = "d"), transcribe = true, timeoutMs = 60_000)
            AfterCallNotice.ensureChannel(app)
            AfterCallNotice.transcribing(app, rec.copy(id = "e"))
        }
        all()
        assertEquals("to her own person", listOf("Zainab", "forty thousand"), listOf("Zainab", "forty thousand").filter { it in shade() })
        assertEquals(5, notices().size)

        app.getSystemService(NotificationManager::class.java).cancelAll()
        signsIn(owner)
        pumpUntil("somebody else is here") { app.graph.liveSettings.value?.reader?.email == owner }
        all()
        assertEquals(5, notices().size)
        assertEquals(shade(), emptyList<String>(), words.filter { it in shade() })
        assertTrue(shade(), "WhatsApp" in shade() && "1:00" in shade())
    }

    @Test
    fun `the quiet notice asks about it alone, without a name, a hint or an offer, and its answer counts for nobody`() {
        fun asks(id: String) {
            PostCallPrompt.show(app, app.peekRecording(id)!!, "dark")
            AfterCallActions.drainForTest()
        }
        listOf("hers", "hers-2").forEach { whole(it) }
        val start = CallScreenshots.epochMs(app.peekRecording("hers")!!.startedAt)!!
        CallPictures.ours = CallShots { listOf(CallShot(Uri.parse("file:///shots/1.png"), start + 3_000, 3_000)) }
        signsIn(owner)
        offersAlways()
        settled { it.copy(uiFlags = it.uiFlags + (CallChoice.NOTIFY_FLAG to true), afterCallBar = true) }
        asks("hers")
        assertEquals(listOf("WhatsApp · call saved | WhatsApp · 1:00 | Transcribe | Delete"), shade().lines())
        assertTrue("the small bar too", AfterCallBar.isShowing)
        assertEquals("WhatsApp", AfterCallBar.shown?.let { callCardTitle(app.resources, it) })

        // Her next one, and the first call of whoever is here now, each ask for themselves.
        asks("hers-2")
        app.storeRecording(id = "own", state = "pending_decision", callerName = "Sample Caller")
        asks("own")
        assertEquals(3, notices().size)
        assertEquals(emptyList<String>(), words.filter { it in shade() })
        assertTrue(shade(), "Sample Caller · call saved" in shade())
        assertEquals("the pictures of one's own call alone", 1, "Add screenshots".toRegex().findAll(shade()).count())

        runBlocking {
            AfterCallActions.transcribe(app, listOf("hers"))
            AfterCallActions.swiped(app, listOf("hers-2"))
        }
        assertEquals("transcribe" to 3, streak())
        runBlocking { AfterCallActions.transcribe(app, listOf("own")) }
        assertEquals("their own counts", "transcribe" to 4, streak())
    }

    /** The sentence that explains the question once is kept for the first call of their own, and Delete in the notice is no habit. */
    @Test
    fun `the first question about it explains nothing and uses nothing up, and its Delete counts for nobody`() {
        whole("hers")
        signsIn(owner)
        settled { it.copy(callChoiceHintShown = false, callChoiceStreak = "transcribe", callChoiceStreakCount = 2) }
        fun keptForTheirOwn() = assertFalse(runBlocking { app.graph.settings.current() }.callChoiceHintShown)
        PostCallPrompt.show(app, app.peekRecording("hers")!!, "dark")
        assertFalse("on the card", (DecisionPopup.shown as CallCardScreen.Ask).hint)
        DecisionPopup.drainForTest()
        keptForTheirOwn()
        DecisionPopup.resetForTest()

        settled { it.copy(uiFlags = it.uiFlags + (CallChoice.NOTIFY_FLAG to true)) }
        PostCallPrompt.show(app, app.peekRecording("hers")!!, "dark")
        AfterCallActions.drainForTest()
        assertEquals(listOf("WhatsApp · call saved | WhatsApp · 1:00 | Transcribe | Delete"), shade().lines())
        keptForTheirOwn()

        notices().single().actions.single { it.title.toString() == "Delete" }.actionIntent.send()
        pumpUntil("it to be on its way out") { app.peekRecording("hers")?.state == Decisions.DISCARDING && "Deleted" in shade() }
        awaitAppIdle()
        assertEquals("transcribe" to 2, streak())
    }

    // ---- a call that still runs --------------------------------------------------------------------------------------------

    @Test
    fun `a call that still runs names its caller only to the person it began under`() {
        fun said(notice: Notification) = notice.extras.getCharSequence("android.title").toString()
        fun notice() = said(notices().single { it.extras.getCharSequence("android.text") == "0:12" })
        fun draws(paused: Boolean = false) = Notifications.recording(app, "Recording call with Zainab", "0:12", paused, call = true)
        fun big() = notices().single { it.extras.getCharSequence("android.text") == "0:12" }.bigContentView
            .apply(app, FrameLayout(app)).findViewById<TextView>(R.id.rec_title).text.toString()
        val names = RunningCall.namesCaller
        try {
            RecordingService.pillState.value = PillState(who = "Zainab", call = true)
            RecordingService.live.value = LiveRecording(active = true, who = "Zainab")
            app.getSystemService(NotificationManager::class.java).notify(Notifications.ID_FOREGROUND, draws())
            assertEquals("Recording call with Zainab", notice())
            // The phone notes whose call it is a moment after its start.
            shadowOf(android.os.Looper.getMainLooper()).idle()
            Thread.sleep(300)
            assertTrue(names.value)

            signsIn(owner)
            pumpUntil("the name to go") { !names.value && notice() == "Recording call" }
            assertEquals("open in the shade too", "Recording call", big())
            assertEquals("and it stays away", "Recording call", said(draws()))
            assertEquals("the recording goes on", "Zainab", RecordingService.live.value.who)

            signsIn(zainab)
            pumpUntil("it is hers") { names.value }
            assertEquals("Recording call with Zainab", said(draws()))

            // Nobody is signed in: to nobody, also while it is paused, and of a call that begins then.
            RecordingService.pillState.value = PillState(who = "Zainab", call = true, paused = true)
            app.getSystemService(NotificationManager::class.java).notify(Notifications.ID_FOREGROUND, draws(paused = true))
            assertEquals("Paused · Recording call with Zainab" to "Paused · Recording call with Zainab", notice() to big())
            runBlocking { app.signOutLocally() }
            pumpUntil("nobody to be here") { !names.value && notice() == "Paused · Recording call" }
            assertEquals("Paused · Recording call", big())
            RecordingService.live.value = LiveRecording()
            pumpUntil("the call to end") { names.value }
            RecordingService.live.value = LiveRecording(active = true, who = "Zainab")
            pumpUntil("the next one to name nobody") { !names.value }
            assertEquals("Recording call", said(draws()))
        } finally {
            RecordingService.live.value = LiveRecording()
            RecordingService.pillState.value = PillState(mode = PillState.Mode.HIDDEN)
        }
    }
}
