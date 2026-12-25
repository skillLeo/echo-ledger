package com.echoledger.mobile.recording

import android.content.Context
import android.util.Log
import com.echoledger.mobile.AppGraph
import com.echoledger.mobile.EchoLedgerApp
import com.echoledger.mobile.calls.CallChoice
import com.echoledger.mobile.calls.CallStateMachine
import com.echoledger.mobile.calls.Decisions
import com.echoledger.mobile.calls.MissedRecordingStore
import com.echoledger.mobile.calls.MissedRecordingWorker
import com.echoledger.mobile.calls.MissedRecordings
import com.echoledger.mobile.calls.PhoneAppRecordings
import com.echoledger.mobile.calls.PhoneCallLog
import com.echoledger.mobile.calls.PostCallPrompt
import com.echoledger.mobile.calls.QuietSaved
import com.echoledger.mobile.calls.SavedAfterClose
import com.echoledger.mobile.calls.SkippedCalls
import com.echoledger.mobile.core.Owner
import com.echoledger.mobile.core.SourceApp
import com.echoledger.mobile.data.ApiJson
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.data.CallerDto
import com.echoledger.mobile.data.LanguageMarkDto
import com.echoledger.mobile.data.LocalRecording
import com.echoledger.mobile.data.MarkerDto
import com.echoledger.mobile.data.PauseDto
import com.echoledger.mobile.net.CallEndWorker
import com.echoledger.mobile.net.DiscardWorker
import com.echoledger.mobile.notify.Notifications
import com.echoledger.mobile.widget.WidgetStateStore
import java.io.File
import java.io.FileOutputStream
import java.io.RandomAccessFile
import java.time.Instant
import java.time.ZoneId
import java.util.concurrent.ConcurrentHashMap
import java.util.concurrent.Executors
import java.util.concurrent.ScheduledExecutorService
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import kotlinx.serialization.Serializable

/** What a recording's end needs to know, kept beside its sound while it runs: Stop knows it, a closed app no longer does. */
@Serializable
data class RunningNote(
    val id: String,
    val sourceApp: String,
    /** A call recorded by itself: After each call decides what becomes of it. False: started by hand, kept as it is. */
    val fromCall: Boolean = false,
    val clientId: String? = null,
    val startedAtMs: Long,
    /** Where the sound in the file begins after the start (the call was answered then), and whether an answer was seen. */
    val keptFromMs: Long = 0,
    val answered: Boolean = true,
    val channels: Int = 1,
    /** Something was heard at all, and somebody spoke ([SkippedCalls]). */
    val sound: Boolean = true,
    val spoke: Boolean = true,
    val language: String? = null,
    val languageMarks: List<LanguageMarkDto> = emptyList(),
    val markers: List<MarkerDto> = emptyList(),
    val pauses: List<PauseDto> = emptyList(),
    val provider: String? = null,
    val serverSessionId: String? = null,
    /** The choice made on the pill, and whether At the start's banner asked. */
    val pick: String? = null,
    val bannerShown: Boolean = false,
    val warning: String? = null,
    val who: String? = null,
    /** The account it was made under. */
    val owner: Owner? = null,
    /** Stop and delete was counting down to its delete. */
    val deleting: Boolean = false,
    /** Whose file our user picked for the call ([LocalRecording.pickedFile]). */
    val pickedFile: String? = null,
    /** Stopped, but it could not be saved then: the recording as Stop would have stored it. */
    val stopped: LocalRecording? = null
)

/**
 * A recording is on the phone's storage from its first second, not only from Stop: its sound and a [RunningNote] lie in the
 * app's own no-backup folder while it runs, both written through every two seconds, as the computer app does. What the
 * app leaves there when it closes in the middle (a crash, Android, an empty battery) is saved at its next start by the
 * rules Stop has ([keepAll]), and so is a recording that could not be saved at Stop (a full phone). What was deleted is
 * marked before its files go ([leave]) and never comes back.
 */
object UnfinishedRecordings {
    private const val TAG = "UnfinishedRecordings"
    private const val DIR = "recording-now"
    private const val SOUND = "ogg"
    private const val NOTE = "json"
    private const val LEAVING = "leaving"

    /** Until 2.2 the sound lay in the cache, with no note: such files are found too, once. */
    private val OLD = Regex("rec-(.+)\\.ogg")

    /** How often the sound and the note are written through to the storage: an empty battery costs no more. */
    const val EVERY_MS = 2_000L

    /** Less sound than this is nothing to keep, as on the computer. */
    const val MIN_MS = 1_000L

    /** What this process records or is still saving: nothing it left behind. */
    private val here: MutableSet<String> = ConcurrentHashMap.newKeySet()

    private val keeping = Mutex()

    private val ticks: ScheduledExecutorService by lazy {
        Executors.newSingleThreadScheduledExecutor { work -> Thread(work, "el-recording-notes").apply { isDaemon = true } }
    }

    private fun dir(context: Context) = File(context.noBackupFilesDir, DIR)

    private fun part(context: Context, id: String, kind: String) = File(dir(context), "$id.$kind")

    private fun oldSound(context: Context, id: String) = File(context.cacheDir, "rec-$id.ogg")

    // ---- while it records -------------------------------------------------------------------------------------------

    /** The file recording [id] writes its sound to, from now on this process's own. */
    fun begin(context: Context, id: String): File {
        here += id
        dir(context).mkdirs()
        return part(context, id, SOUND)
    }

    /** Keeps [note] and the sound written through every [EVERY_MS], until [Watch.close]. */
    fun watch(context: Context, id: String, note: () -> RunningNote): Watch = Watch(context.applicationContext, id, note)

    class Watch internal constructor(private val context: Context, private val id: String, private val note: () -> RunningNote) {
        private var written: RunningNote? = null
        private var closed = false
        private val run = ticks.scheduleWithFixedDelay({ look() }, 0, EVERY_MS, TimeUnit.MILLISECONDS)

        /** Written at once: the person decided something about it. */
        fun now() {
            ticks.execute { look() }
        }

        @Synchronized
        private fun look() {
            if (closed) return
            runCatching {
                note().takeIf { it != written }?.let {
                    write(context, it)
                    written = it
                }
                settle(part(context, id, SOUND))
            }.onFailure { Log.w(TAG, "the note could not be written: ${it.javaClass.simpleName}") }
        }

        /** The recording ends: nothing more is written, and what was being written is done. */
        fun close() {
            run.cancel(false)
            synchronized(this) { closed = true }
        }
    }

    private fun write(context: Context, note: RunningNote) {
        val target = part(context, note.id, NOTE)
        val tmp = File(target.parentFile, target.name + ".tmp")
        FileOutputStream(tmp).use { out ->
            out.write(ApiJson.encodeToString(RunningNote.serializer(), note).toByteArray())
            out.fd.sync()
        }
        if (!tmp.renameTo(target)) error("not renamed")
    }

    /** What [file] holds is on the storage itself when this returns, not only in Android's memory. */
    fun settle(file: File) {
        if (file.isFile) runCatching { RandomAccessFile(file, "r").use { it.fd.sync() } }
    }

    // ---- as it ends -------------------------------------------------------------------------------------------------

    /** The recording is thrown away: marked before its files go, so a delete cut short goes on at the next start. */
    fun leave(context: Context, id: String) {
        runCatching {
            dir(context).mkdirs()
            part(context, id, LEAVING).createNewFile()
        }
    }

    /** Nothing of recording [id] stays here: it is saved, or gone. Its mark goes last, and only once its sound went. */
    fun forget(context: Context, id: String) {
        val sounds = listOf(part(context, id, SOUND), oldSound(context, id))
        sounds.forEach { it.delete() }
        part(context, id, NOTE).delete()
        part(context, id, "$NOTE.tmp").delete()
        if (sounds.none { it.exists() }) part(context, id, LEAVING).delete()
        here -= id
    }

    /**
     * Stop could not save it (a full phone): its sound stays, with what Stop knew ([stopped]; null when Stop did not get
     * that far), and is tried again. False when there is no sound to keep.
     */
    fun saveLater(context: Context, note: RunningNote, stopped: LocalRecording?): Boolean {
        if (part(context, note.id, SOUND).length() == 0L) {
            forget(context, note.id)
            return false
        }
        // No room even for the note: the one written while it recorded stays, and says enough.
        runCatching { write(context, note.copy(stopped = stopped)) }
        here -= note.id
        SaveAgainWorker.schedule(context)
        return true
    }

    // ---- at the next start ------------------------------------------------------------------------------------------

    private class Left(val id: String, val sound: File?, val note: RunningNote?, val leaving: Boolean)

    private fun left(context: Context): List<Left> {
        val now = dir(context).list().orEmpty().map { it.substringBefore('.') }
        val old = context.cacheDir.list().orEmpty().mapNotNull { OLD.matchEntire(it)?.groupValues?.get(1) }
        return (now + old).distinct().filter { it !in here }.map { id ->
            Left(
                id,
                listOf(part(context, id, SOUND), oldSound(context, id)).firstOrNull { it.isFile },
                runCatching { ApiJson.decodeFromString(RunningNote.serializer(), part(context, id, NOTE).readText()) }.getOrNull(),
                part(context, id, LEAVING).exists()
            )
        }
    }

    /** The recordings still waiting here to be saved, as times and apps: their calls are not missed ones. */
    fun spans(context: Context): List<MissedRecordings.Span> = left(context).mapNotNull { left ->
        val note = left.note?.takeIf { !left.leaving && it.sourceApp != SourceApp.VOICE_NOTE.wire } ?: return@mapNotNull null
        val end = left.sound?.lastModified() ?: return@mapNotNull null
        MissedRecordings.Span(note.startedAtMs, maxOf(end, note.startedAtMs), note.sourceApp)
    }

    /**
     * Saves every recording the last process left (the app's start) or that could not be saved at Stop
     * ([SaveAgainWorker]). False when one still can't be: its sound stays for the next try.
     */
    suspend fun keepAll(context: Context): Boolean = keeping.withLock {
        val waiting = left(context)
        if (waiting.isEmpty()) return@withLock true
        val graph = (context.applicationContext as EchoLedgerApp).graph
        val settings = graph.settings.current()
        val saved = waiting.map { keep(context, graph, settings, it) }
        // A call found as missed meanwhile was recorded after all.
        runCatching { MissedRecordingWorker.withdrawCovered(context) }
        WidgetStateStore.refresh(context)
        saved.all { it }.also { if (it) Notifications.savedAfterAll(context) }
    }

    private suspend fun keep(context: Context, graph: AppGraph, settings: AppSettings, left: Left): Boolean {
        val known = CallJournal.book(context).call(left.id)
        val result = CallJournal.Result.of(known?.result)
        // Thrown away: only the files stayed.
        if (left.leaving || result == CallJournal.Result.DISCARDED) {
            forget(context, left.id)
            return true
        }
        // Saved, and the app closed before all that comes after it was asked for (its upload is the last).
        graph.recordings.get(left.id)?.let { saved ->
            // Being deleted as it was saved: its Undo is gone, so it waits for the person and is never sent by itself.
            if (left.note?.deleting == true && !saved.restoredDelete) Decisions.chooseAgain(context, left.id)
            afterSaving(context, graph, graph.recordings.get(left.id) ?: saved, null)
            forget(context, left.id)
            return true
        }
        // Saved and settled, and no longer on this phone (sent, or deleted since).
        if (result == CallJournal.Result.KEPT || result == CallJournal.Result.SKIPPED) {
            forget(context, left.id)
            return true
        }
        val stopped = left.note?.stopped?.copy(owner = madeUnder(context, left.note.owner, left.note.startedAtMs, account(settings)))
        val cut = if (stopped == null) left.sound?.let { cutShort(context, settings, left, it, known) } else null
        val meta = (stopped ?: cut?.meta)?.takeIf { left.note?.sound != false }
        if (left.sound == null || meta == null) {
            forget(context, left.id)
            graph.recordings.lines.forget(left.id)
            CallJournal.fail(context, left.id, CallJournal.CRASH, CallJournal.LOST)
            CaptureLog.add(context, "recording cut short", "no sound to save")
            return true
        }
        // One being deleted says that instead ("Deleted just before EchoLedger closed. Choose again.").
        if (cut != null && left.note?.deleting != true) SavedAfterClose.mark(context, left.id)
        val stored = try {
            graph.recordings.importPlainFile(meta, left.sound)
        } catch (failure: Exception) {
            Log.e(TAG, "saving failed again", failure)
            CaptureLog.add(context, "recording cut short", "still not saved: ${failure.javaClass.simpleName}")
            return false
        }
        // Someone else signed in while it was being saved: that sign-in could not stamp it yet.
        val account = account(graph.settings.current())
        if (account != account(settings)) {
            val startedAtMs = left.note?.startedAtMs ?: cut?.startMs ?: System.currentTimeMillis()
            val owner = madeUnder(context, left.note?.owner, startedAtMs, account)
            graph.recordings.update(stored.id) { if (it.owner == null) it.copy(owner = owner) else it }
        }
        val seconds = stored.durationMs / 1000
        CaptureLog.add(context, "recording cut short", "saved at the next ${if (cut != null) "start" else "try"}: $seconds s")
        afterSaving(context, graph, stored, cut)
        // Its note goes last: an app that closes again before this goes on with it at the start after that.
        forget(context, stored.id)
        return true
    }

    /** A recording the app was closed in, as Stop would have stored it. */
    private class Cut(
        val meta: LocalRecording,
        val outcome: CallChoice.Outcome?,
        /** A SIM call with your voice only, whose two-sided copy the Phone app has: that one takes its place. */
        val held: Boolean,
        val startMs: Long,
        val endMs: Long
    )

    /** The account signed in, by its server alone while its email is not known (as a sign-in reads the one before it). */
    fun account(settings: AppSettings): Owner? = settings.account ?: settings.serverUrl?.let { Owner.of(it, null) }

    /**
     * The account it was made under, when it is not the one signed in now ([Owner]): it never goes into someone else's
     * library. Not noted (an older version's file): the account signed in when it began.
     */
    private fun madeUnder(context: Context, noted: Owner?, startedAtMs: Long, current: Owner?): Owner? {
        val made = noted ?: MissedRecordingStore.accountAt(MissedRecordingStore.switches(context), startedAtMs, current)
        return made?.takeUnless { Owner.mayUpload(it, current) }
    }

    private fun cutShort(context: Context, settings: AppSettings, left: Left, sound: File, known: CallJournal.Call?): Cut? {
        val lastSoundMs = sound.lastModified()
        val whole = OggPages.trim(sound) ?: return null
        val note = left.note ?: known?.let {
            val byHand = it.seenBy == CallJournal.Seen.BY_HAND
            RunningNote(left.id, it.app, fromCall = !byHand, startedAtMs = lastSoundMs - whole.soundMs, channels = whole.channels)
        }
        val fromCall = note?.fromCall == true
        if (whole.soundMs < (if (fromCall) CallStateMachine.MIN_DURATION_MS else MIN_MS) || note?.sound == false) return null
        val startMs = note?.let { it.startedAtMs + it.keptFromMs } ?: (lastSoundMs - whole.soundMs)
        val endMs = maxOf(lastSoundMs, startMs + whole.soundMs)
        val skip = note?.takeIf { !it.deleting }?.let {
            val speechMs = listOf(if (it.spoke) SkippedCalls.MIN_SPEECH_MS else 0L)
            SkippedCalls.reason(it.fromCall, it.answered, whole.soundMs, settings.skipCallsShorterThanS, speechMs)
        }
        val outcome = note?.takeIf { fromCall && !it.deleting && skip == null }?.let {
            val ended = Instant.ofEpochMilli(endMs).atZone(ZoneId.systemDefault())
            CallChoice.outcome(
                settings,
                CallChoice.Pick.of(it.pick),
                quiet = CallChoice.inQuietHours(settings, ended.hour * 60 + ended.minute),
                bannerShown = it.bannerShown
            )
        }
        val sim = note?.takeIf { it.sourceApp == SourceApp.PHONE_CALL.wire }
        val held = sim != null && outcome != null && whole.channels == 2 && known?.reached(CallJournal.Stage.BOTH_AUDIO) != true &&
            PhoneAppRecordings.lineNotice(context, settings) == null
        val caller = if (sim != null) {
            PhoneCallLog.find(context, sim.startedAtMs, endMs)
        } else {
            note?.who?.let { CallerDto(name = it, source = "whatsapp_notification") }
        }
        val meta = LocalRecording(
            id = left.id,
            sourceApp = note?.sourceApp ?: SourceApp.OTHER.wire,
            clientId = note?.clientId,
            pickedFile = note?.pickedFile,
            startedAt = Instant.ofEpochMilli(startMs).toString(),
            endedAt = Instant.ofEpochMilli(endMs).toString(),
            durationMs = whole.soundMs,
            mime = "audio/ogg",
            codec = "opus",
            channels = whole.channels,
            sampleRate = Pcm.CAPTURE_RATE,
            plainSize = 0,
            sha256 = "",
            state = when {
                // Nobody knows any more what it was: the person decides.
                note == null || note.deleting || held -> WAITING

                skip != null -> SkippedCalls.STATE

                outcome != null -> CallChoice.stored(outcome).first

                else -> KEPT
            },
            transcribe = when {
                note == null || note.deleting || held || skip != null -> null
                outcome != null -> CallChoice.stored(outcome).second
                else -> RecordingService.voiceNoteTranscribe(note.sourceApp, CallChoice.Pick.of(note.pick))
            },
            skippedReason = skip?.wire,
            skippedAt = skip?.let { Instant.now().toString() },
            liveProvider = note?.provider,
            serverSessionId = note?.serverSessionId,
            serverStartedAt = note?.serverSessionId?.let { Instant.ofEpochMilli(note.startedAtMs).toString() },
            markers = note?.markers.orEmpty(),
            pauses = note?.pauses.orEmpty(),
            language = note?.language,
            languageMarks = note?.languageMarks.orEmpty(),
            callerName = caller?.name,
            callerSource = caller?.source,
            callerNumber = caller?.number,
            captureWarning = note?.warning,
            owner = madeUnder(context, note?.owner, startMs, account(settings)),
            // Its Undo went with the app, or nobody knows any more whether it was deleted: it waits for the person, as every
            // such delete does, and is never kept or sent by itself.
            restoredDelete = note == null || note.deleting
        )
        return Cut(meta, outcome, held, note?.startedAtMs ?: startMs, endMs)
    }

    /** What comes after a save at Stop, with nothing on the screen: nobody waits for a card now. */
    private suspend fun afterSaving(context: Context, graph: AppGraph, stored: LocalRecording, cut: Cut?) {
        val skipped = stored.state == SkippedCalls.STATE
        CallJournal.finish(
            context,
            stored.id,
            if (skipped) CallJournal.Result.SKIPPED else CallJournal.Result.KEPT,
            if (cut != null) "saved after EchoLedger closed" else "saved later",
            stored.durationMs
        )
        if (cut?.outcome == CallChoice.Outcome.AUDIO_QUIET) QuietSaved.mark(context, stored.id)
        if (cut?.held == true) {
            PhoneAppRecordings.schedule(context, cut.startMs, cut.endMs)
            PhoneAppRecordings.hold(context, stored.id, cut.startMs, cut.endMs)
        }
        val session = stored.serverSessionId
        when {
            skipped -> session?.let {
                DiscardWorker.enqueue(context, stored.id, it)
                graph.recordings.update(stored.id) { rec -> rec.copy(serverSessionId = null) }
            }

            stored.restoredDelete -> Unit

            // The server hears that the call is over, so every device sees it waiting.
            stored.state == WAITING -> session?.let {
                val endedMs = runCatching { Instant.parse(stored.endedAt).toEpochMilli() }.getOrDefault(System.currentTimeMillis())
                runCatching { CallEndWorker.enqueue(context, stored.id, it, endedMs, stored.durationMs) }
            }
        }
        // One left to the person waits for them, a held one for its copy; the rest goes on as after every call.
        val waits = stored.restoredDelete || cut?.held == true
        if (stored.state in GOES_ON && !waits) PostCallPrompt.quietly(context, stored)
    }

    private const val WAITING = "pending_decision"
    private const val KEPT = "queued"
    private val GOES_ON = setOf(WAITING, KEPT)

    /** Tests only: the process that recorded [id] is gone. */
    @androidx.annotation.VisibleForTesting
    internal fun processEnded() = here.clear()
}
