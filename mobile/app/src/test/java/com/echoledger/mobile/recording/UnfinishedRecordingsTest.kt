package com.echoledger.mobile.recording

import android.app.Notification
import android.app.NotificationManager
import androidx.work.WorkInfo
import androidx.work.WorkManager
import com.echoledger.mobile.calls.CallChoice
import com.echoledger.mobile.calls.MissedRecordingWorker
import com.echoledger.mobile.calls.QuietSaved
import com.echoledger.mobile.calls.SavedAfterClose
import com.echoledger.mobile.calls.SkippedCalls
import com.echoledger.mobile.core.Owner
import com.echoledger.mobile.data.ApiJson
import com.echoledger.mobile.data.LocalRecording
import com.echoledger.mobile.data.MarkerDto
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.OggFile
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.whileSaving
import java.io.File
import java.time.Instant
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.robolectric.Shadows.shadowOf

/**
 * What the app leaves when it is closed in the middle of a recording (a crash, Android, an empty battery), and what its
 * next start makes of it: the recording is there, once, by the rules Stop has; a deleted one never comes back.
 */
class UnfinishedRecordingsTest : AppTest() {
    private val now get() = File(app.noBackupFilesDir, "recording-now")
    private val store get() = app.graph.recordings

    @Before
    fun aNewProcess() {
        UnfinishedRecordings.processEnded()
        SavedAfterClose.clear(app)
        QuietSaved.clear(app)
    }

    /** Midday, so no quiet hours are on unless a test sets them. */
    private val begun = Instant.parse("2026-12-20T12:00:00Z").toEpochMilli()

    private fun note(id: String = "r1", app: String = "voice_note", fromCall: Boolean = false) =
        RunningNote(id, app, fromCall = fromCall, startedAtMs = begun)

    /** The files a process leaves that ended [soundMs] into the recording, in the middle of writing a page. */
    private fun cutOff(note: RunningNote?, soundMs: Long = 30_000, id: String = note!!.id, channels: Int = 1): ByteArray {
        now.mkdirs()
        val whole = OggFile.bytes(soundMs, channels)
        val sound = File(now, "$id.ogg")
        sound.writeBytes(whole + OggFile.pages(20).last().copyOf(50))
        sound.setLastModified((note?.startedAtMs ?: begun) + soundMs)
        note?.let { File(now, "$id.json").writeText(ApiJson.encodeToString(RunningNote.serializer(), it)) }
        return whole
    }

    /** A call the journal saw start; the app closed during it, and is open again. */
    private fun seenCall(id: String, app: String = "whatsapp") {
        CallJournal.seen(this.app, id, app, CallJournal.Seen.HELPER)
        CallJournal.stage(this.app, id, CallJournal.Stage.STARTED)
        CallJournal.processStarted(this.app)
        assertEquals("crash", CallJournal.book(this.app).call(id)!!.failure?.reason)
    }

    private fun keepAll(): Boolean = runBlocking { UnfinishedRecordings.keepAll(app) }

    private fun settings(change: (com.echoledger.mobile.data.AppSettings) -> com.echoledger.mobile.data.AppSettings) =
        runBlocking { app.graph.settings.update(change) }

    private fun plain(rec: LocalRecording): ByteArray = store.readSlice(rec.id, 0, rec.plainSize.toInt())

    private fun uploads(id: String): List<WorkInfo> = WorkManager.getInstance(app).getWorkInfosForUniqueWork("upload-$id").get()

    private fun assertNothingLeft() = assertEquals("no file stays behind", emptyList<String>(), now.list().orEmpty().toList())

    @Test
    fun `a voice note cut short is there again, whole up to its last page, says so and is sent`() {
        val made = note().copy(
            clientId = "client-7",
            pickedFile = "client-8",
            language = "ur",
            markers = listOf(MarkerDto(atMs = 4_000, note = "idea")),
            pick = CallChoice.Pick.TRANSCRIBE.wire
        )
        val whole = cutOff(made)

        assertTrue(keepAll())

        val rec = store.all().single()
        assertEquals("r1", rec.id)
        assertEquals("voice_note", rec.sourceApp)
        assertEquals("queued", rec.state)
        assertEquals(true, rec.transcribe)
        assertEquals(30_000L, rec.durationMs)
        assertEquals("2026-12-20T12:00:00Z", rec.startedAt)
        assertEquals("2026-12-20T12:00:30Z", rec.endedAt)
        assertEquals("client-7", rec.clientId)
        assertEquals("client-8", rec.pickedFile)
        assertEquals("ur", rec.language)
        assertEquals(made.markers, rec.markers)
        assertEquals("audio/ogg" to "opus", rec.mime to rec.codec)
        assertArrayEquals("the torn page is gone, nothing else", whole, plain(rec))
        assertTrue("it says why it ends there", SavedAfterClose.has(app, rec.id))
        assertEquals("it is sent like any other", 1, uploads("r1").size)
        assertNothingLeft()
    }

    @Test
    fun `it is saved once, however often the app starts`() {
        cutOff(note())
        keepAll()
        val first = store.all().single()
        repeat(3) { assertTrue(keepAll()) }
        assertEquals(first, store.all().single())
    }

    /** Each value of After each call does with a call the app was closed in what it does with any call. */
    @Test
    fun `a call cut short follows After each call, the choice on the pill and quiet hours`() {
        data class Case(
            val setting: String,
            val pick: String?,
            val quiet: Boolean,
            val state: String,
            val transcribe: Boolean?,
            val sent: Boolean
        )
        val cases = listOf(
            Case(CallChoice.TRANSCRIBE, null, false, "queued", true, true),
            Case(CallChoice.AUDIO, null, false, "queued", false, true),
            Case(CallChoice.ASK, null, false, "pending_decision", null, false),
            Case(CallChoice.ASK, "transcribe", false, "queued", true, true),
            Case(CallChoice.ASK, "audio", false, "queued", false, true),
            Case(CallChoice.ASK, null, true, "queued", false, true)
        )
        cases.forEachIndexed { n, case ->
            val id = "call-$n"
            settings { it.copy(afterEachCall = case.setting, quietHours = case.quiet, quietFrom = "11:00", quietTo = "13:00") }
            seenCall(id)
            cutOff(note(id, "whatsapp", fromCall = true).copy(channels = 2, pick = case.pick, who = "Omar Khan"), channels = 2)

            assertTrue(keepAll())

            val rec = store.get(id)!!
            assertEquals("$case", case.state to case.transcribe, rec.state to rec.transcribe)
            assertEquals("$case", 2, rec.channels)
            assertEquals("$case", "Omar Khan", rec.callerName)
            assertEquals("$case", case.sent, uploads(id).isNotEmpty())
            assertEquals("$case", case.quiet, QuietSaved.has(app, id))
            assertTrue("$case", SavedAfterClose.has(app, id))
            val call = CallJournal.book(app).call(id)!!
            assertEquals("no longer a lost call: $case", CallJournal.Result.KEPT.wire, call.result)
            assertNull("$case", call.failure)
        }
        assertNothingLeft()
    }

    @Test
    fun `a call that is skipped at Stop is skipped here too, and never sent`() {
        settings { it.copy(afterEachCall = CallChoice.TRANSCRIBE, skipCallsShorterThanS = 10) }
        cutOff(note("short", "whatsapp", fromCall = true), soundMs = 6_000)
        cutOff(note("rang", "whatsapp", fromCall = true).copy(answered = false))
        cutOff(note("nobody", "whatsapp", fromCall = true).copy(spoke = false))

        assertTrue(keepAll())

        val reasons = store.all().associate { it.id to it.skippedReason }
        assertEquals(mapOf("short" to "too_short", "rang" to "not_answered", "nobody" to "no_speech"), reasons)
        store.all().forEach {
            assertEquals(SkippedCalls.STATE, it.state)
            assertTrue("never sent", uploads(it.id).isEmpty())
        }
    }

    @Test
    fun `nothing to hear is nothing to keep`() {
        seenCall("silent")
        cutOff(note("silent", "whatsapp", fromCall = true).copy(sound = false))
        cutOff(note("blink"), soundMs = 600)
        cutOff(note("ring", "whatsapp", fromCall = true), soundMs = 2_000)
        now.resolve("empty.ogg").writeBytes(ByteArray(0))
        now.resolve("noise.ogg").writeBytes(ByteArray(9_000) { it.toByte() })
        now.resolve("lone.json").writeText(ApiJson.encodeToString(RunningNote.serializer(), note("lone")))

        assertTrue(keepAll())

        assertEquals(emptyList<LocalRecording>(), store.all())
        assertEquals("the call stays a lost one", "crash", CallJournal.book(app).call("silent")!!.failure?.reason)
        assertNothingLeft()
    }

    @Test
    fun `a recording the person deleted never comes back`() {
        // The delete was marked; the process ended before the files went.
        cutOff(note("deleted"))
        UnfinishedRecordings.leave(app, "deleted")
        // The delete was done and written down; only the sound stayed.
        CallJournal.seen(app, "discarded", "whatsapp", CallJournal.Seen.HELPER)
        CallJournal.finish(app, "discarded", CallJournal.Result.DISCARDED)
        cutOff(note("discarded", "whatsapp", fromCall = true))
        // An older version's file of a call that was settled.
        CallJournal.seen(app, "old", "whatsapp", CallJournal.Seen.HELPER)
        CallJournal.finish(app, "old", CallJournal.Result.DISCARDED)
        File(app.cacheDir, "rec-old.ogg").writeBytes(OggFile.bytes(30_000))

        repeat(2) { assertTrue(keepAll()) }

        assertEquals(emptyList<LocalRecording>(), store.all())
        assertNothingLeft()
        assertFalse(File(app.cacheDir, "rec-old.ogg").exists())
    }

    /** Stop and delete was counting down: the app's rule for a delete whose Undo went with it. */
    @Test
    fun `one being deleted when the app closed waits for the person, and is not sent`() {
        settings { it.copy(afterEachCall = CallChoice.TRANSCRIBE) }
        cutOff(note("r1", "whatsapp", fromCall = true).copy(deleting = true))

        assertTrue(keepAll())

        val rec = store.all().single()
        assertEquals("pending_decision", rec.state)
        assertTrue(rec.restoredDelete)
        assertTrue(uploads("r1").isEmpty())
        assertEquals(com.echoledger.mobile.R.string.cc_restored_delete, com.echoledger.mobile.ui.v2.live.waitingWords(app, rec))
        // A later start changes nothing about it.
        assertTrue(keepAll())
        assertTrue(uploads("r1").isEmpty())
    }

    @Test
    fun `one that was saved just before the app closed is not saved twice, and goes on`() {
        cutOff(note())
        val sound = File(now, "r1.ogg")
        val copy = sound.readBytes()
        val saved = store.importPlainFile(meta("r1"), sound)
        // The process ended before the first file went.
        sound.writeBytes(copy)

        assertTrue(keepAll())

        assertEquals(saved, store.all().single())
        assertFalse("it was stopped, not cut short", SavedAfterClose.has(app, "r1"))
        assertEquals(1, uploads("r1").size)
        assertNothingLeft()
    }

    /** Stop writes what became of a call into the journal before it asks for the upload: the app may close in between. */
    @Test
    fun `one saved and settled whose upload was not asked for yet goes on`() {
        for ((id, state, result) in listOf(
            Triple("kept", "queued", CallJournal.Result.KEPT),
            Triple("asks", "pending_decision", CallJournal.Result.KEPT),
            Triple("skipped", SkippedCalls.STATE, CallJournal.Result.SKIPPED)
        )) {
            CallJournal.seen(app, id, "whatsapp", CallJournal.Seen.HELPER)
            CallJournal.finish(app, id, result)
            cutOff(note(id, "whatsapp", fromCall = true))
            store.importPlainFile(meta(id).copy(sourceApp = "whatsapp", state = state), File(now, "$id.ogg"))
        }
        // Sent and gone from this phone since: only its note stayed.
        CallJournal.seen(app, "sent", "whatsapp", CallJournal.Seen.HELPER)
        CallJournal.finish(app, "sent", CallJournal.Result.KEPT)
        cutOff(note("sent", "whatsapp", fromCall = true))

        assertTrue(keepAll())

        assertEquals(setOf("kept", "asks", "skipped"), store.all().map { it.id }.toSet())
        assertEquals("sent", 1, uploads("kept").size)
        assertTrue("it waits for its choice", uploads("asks").isEmpty())
        val timeout = com.echoledger.mobile.calls.DecisionTimeoutWorker.workName("asks")
        assertEquals(1, WorkManager.getInstance(app).getWorkInfosForUniqueWork(timeout).get().size)
        assertTrue("never sent", uploads("skipped").isEmpty())
        assertNothingLeft()
    }

    /** Stop had saved it only to be deleted, and the app closed before that was written: never sent by itself. */
    @Test
    fun `one saved only to be deleted waits for the person when the app closed before its delete`() {
        for ((id, marked) in listOf("r1" to false, "r2" to true)) {
            cutOff(note(id, "whatsapp", fromCall = true).copy(deleting = true))
            val sound = File(now, "$id.ogg")
            val copy = sound.readBytes()
            store.importPlainFile(meta(id).copy(sourceApp = "whatsapp", state = "pending_decision", restoredDelete = marked), sound)
            sound.writeBytes(copy)
        }

        assertTrue(keepAll())

        for (rec in store.all()) {
            assertEquals("pending_decision", rec.state)
            assertTrue(rec.restoredDelete)
            assertTrue(uploads(rec.id).isEmpty())
            val timeout = com.echoledger.mobile.calls.DecisionTimeoutWorker.workName(rec.id)
            val kept = WorkManager.getInstance(app).getWorkInfosForUniqueWork(timeout).get()
            assertTrue("nor kept by itself", kept.none { !it.state.isFinished })
        }
        assertEquals(2, store.all().size)
        assertNothingLeft()
    }

    private fun meta(id: String) = LocalRecording(
        id = id,
        sourceApp = "voice_note",
        clientId = "client-7",
        startedAt = "2026-12-20T12:00:00Z",
        endedAt = "2026-12-20T12:00:31Z",
        durationMs = 31_000,
        mime = "audio/ogg",
        codec = "opus",
        channels = 1,
        sampleRate = 48_000,
        plainSize = 0,
        sha256 = "",
        state = "queued"
    )

    /** The store's folder cannot take a file: what a full phone looks like to it. */
    private fun whileFull(block: () -> Unit) {
        val dir = File(app.noBackupFilesDir, "recordings")
        dir.deleteRecursively()
        dir.writeText("")
        try {
            block()
        } finally {
            dir.delete()
            dir.mkdirs()
        }
    }

    @Test
    fun `one that cannot be saved stays, is tried again, and is then saved as Stop had it`() {
        val sound = cutOff(note())
        whileFull {
            assertTrue(UnfinishedRecordings.saveLater(app, note(), meta("r1")))
            assertEquals(1, WorkManager.getInstance(app).getWorkInfosForUniqueWork(SaveAgainWorker.WORK).get().size)
            repeat(2) { assertFalse("still full", keepAll()) }
            assertTrue("the sound is kept", File(now, "r1.ogg").length() >= sound.size)
        }

        assertTrue(keepAll())

        val rec = store.all().single()
        assertEquals("client-7", rec.clientId)
        assertEquals("as long as Stop said", 31_000L, rec.durationMs)
        assertFalse("the app was not closed in it", SavedAfterClose.has(app, "r1"))
        assertEquals(1, uploads("r1").size)
        assertNothingLeft()
    }

    /** The file's time says when the sound ended: cutting its torn page off must not move that to the hour of the try. */
    @Test
    fun `a call that is saved only at a later try still ends when it ended`() {
        settings { it.copy(afterEachCall = CallChoice.AUDIO) }
        seenCall("call")
        cutOff(note("call", "whatsapp", fromCall = true))
        whileFull {
            repeat(2) { assertFalse("still full", keepAll()) }
            val span = UnfinishedRecordings.spans(app).single()
            assertEquals("no later call is taken for this one", begun + 30_000, span.endMs)
        }

        assertTrue(keepAll())

        assertEquals("2026-12-20T12:00:30Z", store.get("call")!!.endedAt)
        assertTrue(SavedAfterClose.has(app, "call"))
    }

    @Test
    fun `without sound there is nothing to try again`() {
        assertFalse(UnfinishedRecordings.saveLater(app, note(), meta("r1")))
        assertNothingLeft()
    }

    @Test
    fun `the files of older versions are found too, once`() {
        // A call the journal knows, a recording by hand it knows, and one nobody knows.
        seenCall("known")
        CallJournal.seen(app, "hand", "other", CallJournal.Seen.BY_HAND)
        settings { it.copy(afterEachCall = CallChoice.AUDIO) }
        for (id in listOf("known", "hand", "nobody")) {
            File(app.cacheDir, "rec-$id.ogg").apply { writeBytes(OggFile.bytes(40_000, 2)) }.setLastModified(begun + 40_000)
        }
        val other = File(app.cacheDir, "rec-notes.txt").apply { writeText("not a recording") }

        repeat(2) { assertTrue(keepAll()) }

        val saved = store.all().associateBy { it.id }
        assertEquals(setOf("known", "hand", "nobody"), saved.keys)
        assertEquals("whatsapp" to "queued", saved.getValue("known").let { it.sourceApp to it.state })
        assertEquals("other" to "queued", saved.getValue("hand").let { it.sourceApp to it.state })
        val unknown = saved.getValue("nobody")
        assertEquals("the person decides", "pending_decision", unknown.state)
        assertTrue("never kept or sent by itself", unknown.restoredDelete)
        assertTrue(uploads("nobody").isEmpty())
        assertEquals(
            "it says why it waits, not that it was deleted",
            com.echoledger.mobile.R.string.v2_rec_saved_after_close,
            com.echoledger.mobile.ui.v2.live.waitingWords(app, unknown)
        )
        saved.values.forEach {
            assertEquals("2026-12-20T12:00:00Z", it.startedAt)
            assertEquals(40_000L, it.durationMs)
            assertEquals(2, it.channels)
        }
        assertEquals(listOf(other.name), app.cacheDir.list().orEmpty().filter { it.startsWith("rec-") })
        other.delete()
    }

    @Test
    fun `a recording made under another account waits for that account`() {
        val before = Owner("https://ledger.test", "a@example.test")
        settings { it.copy(account = before) }
        cutOff(note("mine").copy(owner = before))
        assertTrue(keepAll())
        assertNull("the same person: as any other", store.get("mine")!!.owner)

        settings { it.copy(account = Owner("https://ledger.test", "b@example.test")) }
        cutOff(note("theirs").copy(owner = before))
        cutOff(note("stopped"))
        UnfinishedRecordings.saveLater(app, note("stopped").copy(owner = before), meta("stopped"))
        assertTrue(keepAll())
        assertEquals(before, store.get("theirs")!!.owner)
        assertEquals(before, store.get("stopped")!!.owner)
    }

    /** The app was closed right after the sound was stored: the note still says whose it is. */
    @Test
    fun `a recording that was stored just before the app closed gets its account from its note`() {
        val before = Owner("https://ledger.test", "a@example.test")
        settings { it.copy(account = Owner("https://ledger.test", "b@example.test")) }
        cutOff(note().copy(owner = before))
        val sound = File(now, "r1.ogg")
        val copy = sound.readBytes()
        store.importPlainFile(meta("r1"), sound)
        sound.writeBytes(copy)
        assertNull("stored without one", store.get("r1")!!.owner)

        assertTrue(keepAll())

        assertEquals(before, store.all().single().owner)
        assertNothingLeft()
    }

    @Test
    fun `someone else who signs in while a leftover is being saved does not get it`() {
        val before = Owner("https://ledger.test", "a@example.test")
        settings { it.copy(account = before) }
        app.whileSaving { settings { it.copy(account = Owner("https://ledger.test", "b@example.test")) } }
        cutOff(note().copy(owner = before))

        assertTrue(keepAll())

        assertEquals(before, store.all().single().owner)
        assertNothingLeft()
    }

    /** An account nobody has read: the phone named its server alone. */
    private val unread = Owner("https://ledger.test", null)

    /** Begun in a project under [unread], at the phone's second sign-in. */
    private fun inProject(id: String = "r1") = note(id).copy(clientId = "client-7", owner = unread, signIns = 2)

    /** Whether it is the same person again only the server can tell, by the project; an older version did not note the sign-in. */
    @Test
    fun `in a project, what is left from an account nobody ever read stays with it once someone has signed in since`() {
        settings { it.copy(account = Owner("https://ledger.test", "b@example.test"), signIns = 4) }
        cutOff(inProject("cut"))
        cutOff(inProject("older").copy(signIns = null))
        cutOff(note("stopped"))
        UnfinishedRecordings.saveLater(app, inProject("stopped"), meta("stopped"))
        cutOff(inProject("in-none").copy(clientId = null))

        assertTrue(keepAll())

        for (id in listOf("cut", "older", "stopped")) {
            assertEquals(id, unread, store.get(id)!!.owner)
            assertEquals(id, "client-7", store.get(id)!!.clientId)
        }
        assertNull("in no project it goes on as before", store.get("in-none")!!.owner)
        assertNothingLeft()
    }

    @Test
    fun `it stays with that account as well when it was stored just before the app closed`() {
        settings { it.copy(account = Owner("https://ledger.test", "b@example.test"), signIns = 4) }
        cutOff(inProject())
        val sound = File(now, "r1.ogg")
        val copy = sound.readBytes()
        store.importPlainFile(meta("r1"), sound)
        sound.writeBytes(copy)

        assertTrue(keepAll())

        assertEquals(unread, store.all().single().owner)
        assertEquals("client-7", store.all().single().clientId)
        assertNothingLeft()
    }

    @Test
    fun `it stays with that account as well when someone signs in while it is being saved`() {
        settings { it.copy(account = unread, signIns = 2) }
        app.whileSaving { settings { it.copy(account = Owner("https://ledger.test", "b@example.test"), signIns = 4) } }
        cutOff(inProject())

        assertTrue(keepAll())

        assertEquals(unread, store.all().single().owner)
        assertEquals("client-7", store.all().single().clientId)
        assertNothingLeft()
    }

    @Test
    fun `while the sign-in it began under holds a leftover belongs to it, whether its account was read by then or not`() {
        for ((n, account) in listOf(unread, Owner("https://ledger.test", "a@example.test")).withIndex()) {
            settings { it.copy(account = account, signIns = 2) }
            cutOff(inProject("cut-$n"))
            cutOff(note("stopped-$n"))
            UnfinishedRecordings.saveLater(app, inProject("stopped-$n"), meta("stopped-$n"))

            assertTrue(keepAll())

            for (id in listOf("cut-$n", "stopped-$n")) {
                assertNull("$id, $account", store.get(id)!!.owner)
                assertEquals("client-7", store.get(id)!!.clientId)
            }
        }
        assertNothingLeft()
    }

    /** An older version noted no account: the one signed in when the recording began is found by the sign-ins since. */
    @Test
    fun `an older file made before someone else signed in waits for the account it was made under`() {
        val before = Owner("https://ledger.test", "a@example.test")
        val after = Owner("https://ledger.test", "b@example.test")
        com.echoledger.mobile.calls.MissedRecordingStore.stamp(app, before, after)
        settings { it.copy(account = after) }
        for (id in listOf("old", "by-hand")) {
            File(app.cacheDir, "rec-$id.ogg").apply { writeBytes(OggFile.bytes(40_000)) }.setLastModified(begun + 40_000)
        }
        CallJournal.seen(app, "by-hand", "other", CallJournal.Seen.BY_HAND)
        assertTrue(keepAll())
        assertEquals(before, store.get("old")!!.owner)
        assertEquals(before, store.get("by-hand")!!.owner)
    }

    /** Paired before accounts were known: its own server's recordings are its own. */
    @Test
    fun `without an account the server alone tells whose it is`() {
        settings { it.copy(account = null, serverUrl = "https://ledger.test") }
        cutOff(note("same").copy(owner = Owner.of("https://ledger.test/", null)))
        cutOff(note("other").copy(owner = Owner.of("https://elsewhere.test", null)))
        assertTrue(keepAll())
        assertNull(store.get("same")!!.owner)
        assertEquals("https://elsewhere.test", store.get("other")!!.owner!!.server)
    }

    @Test
    fun `what this process records now is left alone`() {
        cutOff(note())
        UnfinishedRecordings.begin(app, "r1")
        assertTrue(keepAll())
        assertEquals(emptyList<LocalRecording>(), store.all())
        assertTrue(File(now, "r1.ogg").exists())
    }

    @Test
    fun `while it records, what is known of it is written beside it`() {
        UnfinishedRecordings.begin(app, "r1").writeBytes(OggFile.bytes(1_000))
        var known = note()
        val watch = UnfinishedRecordings.watch(app, "r1") { known }
        val file = File(now, "r1.json")
        fun written() = runCatching { ApiJson.decodeFromString(RunningNote.serializer(), file.readText()) }.getOrNull()
        pumpUntil("the first note") { written() == known }
        known = known.copy(deleting = true)
        watch.now()
        pumpUntil("the new note, at once", timeoutMs = 1_900) { written() == known }
        watch.close()
        UnfinishedRecordings.forget(app, "r1")
        Thread.sleep(UnfinishedRecordings.EVERY_MS + 300)
        assertNothingLeft()
    }

    /** The search for missed calls must not call one missed whose sound waits here. */
    @Test
    fun `a call waiting to be saved is no missed one`() {
        cutOff(note("call", "whatsapp", fromCall = true))
        cutOff(note("voice"))
        val span = MissedRecordingWorker.spans(app).single()
        assertEquals("whatsapp", span.app)
        assertEquals(begun to begun + 30_000, span.startMs to span.endMs)
    }

    /** The words, in both languages, on the notice and its going away once everything is saved. */
    @Test
    fun `the notice says the sound is kept, and goes once it is saved`() {
        com.echoledger.mobile.notify.Notifications.createChannels(app)
        shadowOf(app).grantPermissions(android.Manifest.permission.POST_NOTIFICATIONS)
        val manager = app.getSystemService(NotificationManager::class.java)
        fun shown() = shadowOf(manager).allNotifications.map { it.extras.getString(Notification.EXTRA_TITLE) }
        cutOff(note())
        com.echoledger.mobile.notify.Notifications.notSavedYet(app)
        assertEquals(listOf("Recording not saved yet"), shown())
        assertTrue(keepAll())
        assertEquals(emptyList<String>(), shown())
    }

    /** The app was closed on a full phone: its next start cannot save it either, says so, and it is tried again. */
    @Test
    fun `a start on a full phone keeps the sound and says so`() {
        com.echoledger.mobile.notify.Notifications.createChannels(app)
        shadowOf(app).grantPermissions(android.Manifest.permission.POST_NOTIFICATIONS)
        val manager = app.getSystemService(NotificationManager::class.java)
        cutOff(note())
        whileFull {
            app.keepUnfinished()
            pumpUntil("the notice") {
                shadowOf(manager).allNotifications.any { it.extras.getString(Notification.EXTRA_TITLE) == "Recording not saved yet" }
            }
            val tries = { WorkManager.getInstance(app).getWorkInfosForUniqueWork(SaveAgainWorker.WORK).get().map { it.id } }
            val waiting = tries()
            assertEquals(1, waiting.size)
            // The next try may be what starts the app: it is not called off for a new one, and the person, who has put the
            // notice away, is not told again.
            manager.cancelAll()
            val before = CaptureLog.lines(app).count { "still not saved" in it }
            app.keepUnfinished()
            pumpUntil("the next start's try") { CaptureLog.lines(app).count { "still not saved" in it } > before }
            Thread.sleep(300)
            assertEquals(waiting, tries())
            assertEquals(0, shadowOf(manager).size())
        }
        assertTrue(keepAll())
        assertTrue("it says why it ends there, however late it is saved", SavedAfterClose.has(app, store.all().single().id))
    }

    @Test
    fun `the app's start does it by itself`() = runBlocking {
        app.pairLocally(server)
        cutOff(note())
        // What onCreate starts, on its own thread.
        app.keepUnfinished()
        pumpUntil("the recording to be there") { store.get("r1") != null }
        assertNotNull(store.get("r1"))
    }
}
