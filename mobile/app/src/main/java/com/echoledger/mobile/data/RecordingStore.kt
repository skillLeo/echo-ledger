package com.echoledger.mobile.data

import android.content.Context
import com.echoledger.mobile.calls.Decisions
import com.echoledger.mobile.calls.SkippedCalls
import com.echoledger.mobile.madad.call.LastLines
import com.echoledger.mobile.recording.RecordingShots
import com.echoledger.mobile.recording.UnfinishedRecordings
import java.io.File
import java.io.InputStream
import java.security.MessageDigest
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.update
import kotlinx.serialization.Serializable

/** Local metadata for an encrypted recording kept in app-private, no-backup storage. */
@Serializable
data class LocalRecording(
    val id: String,
    val sourceApp: String,
    val clientId: String? = null,
    val startedAt: String,
    val endedAt: String,
    val durationMs: Long,
    val mime: String,
    val codec: String,
    val channels: Int,
    val sampleRate: Int,
    val plainSize: Long,
    val sha256: String,
    /**
     * "pending_decision" (call, awaiting Keep/Discard) | "queued" | "uploading" | "uploaded" | "failed" | "skipped"
     * (since v1.5: an unanswered, short or silent call, kept on the phone for a day so it can be restored) |
     * "discarding" (since v1.8.1: discarded from the after-call chip, its file kept until [discardAt] for Undo).
     */
    val state: String,
    val lastError: String? = null,
    val liveSegments: List<SegmentDto> = emptyList(),
    val liveProvider: String? = null,
    /** The open server session captions used (v1.1); Keep finishes it, Discard deletes it. */
    val serverSessionId: String? = null,
    /** Bookmarks (time order) and pause gaps in recorded time, sent with the create or finish call. */
    val markers: List<MarkerDto> = emptyList(),
    val pauses: List<PauseDto> = emptyList(),
    /** The transcription language chosen when the recording ended (null = automatic). */
    val language: String? = null,
    /** The language chip changes during the recording (since v1.2). */
    val languageMarks: List<LanguageMarkDto> = emptyList(),
    /** Who the call was with, from WhatsApp's call notification or the phone's call log (since v1.2). */
    val callerName: String? = null,
    val callerSource: String? = null,
    /** A SIM phone call's number from the call log (since v1.2). */
    val callerNumber: String? = null,
    /** Why the recording may be one-sided, in the helper's words (since v1.3); shown on the after-call card and the recording. */
    val captureWarning: String? = null,
    /** A title typed before Keep (since v1.3); sent with the recording, else the server names it. */
    val title: String? = null,
    /** An imported file (since 1.4): the server skips it when the same file is already in the Library. */
    val skipDuplicate: Boolean = false,
    /** Since v1.5, for state "skipped": why ([com.echoledger.mobile.calls.SkippedCalls.Reason] wire value) and when. */
    val skippedReason: String? = null,
    val skippedAt: String? = null,
    /** Since v1.5: the account it was made under, once someone else signed in here ([com.echoledger.mobile.core.Owner]); null = this phone's account. */
    val owner: com.echoledger.mobile.core.Owner? = null,
    /** Since v1.8.1, for state "discarding": when the after-call chip's Undo time is over and the file goes (an instant). */
    val discardAt: String? = null,
    /** Since v1.8.1, for state "discarding": the state Undo brings back ("pending_decision", or "queued" for a kept call). */
    val discardedFrom: String? = null,
    /**
     * Since v1.8.1: the server session an upload reached while the call was being discarded; it is deleted with the
     * call, and an Undo brings it back ([restoreServerCopy]: its delete may have run, so the server restores it first).
     */
    val serverCopy: String? = null,
    val restoreServerCopy: Boolean = false,
    /** Since v1.8.1: the reference a fresh upload uses when its first server copy could no longer be restored. */
    val clientRef: String? = null,
    /** 2.0.0-j: false after "Save audio" (kept as audio, transcribed later); true after "Transcribe"; null: as before. */
    val transcribe: Boolean? = null,
    /**
     * Since 2.0.5, for state "discarding": the process whose screen shows this Delete's Undo (the after-call card, an
     * in-app toast); null when the Undo lives in a notification, which outlives the process.
     */
    val undoIn: String? = null,
    /**
     * Since 2.0.5: waiting for the person, never kept or sent by itself ("Choose again"): back because its Delete was due
     * after the process with its Undo had gone ("Deleted just before EchoLedger closed."), or, with [notDeletedYet], a
     * Delete that could not be shown with an Undo while EchoLedger kept running ("Not deleted yet."). So is a recording
     * found with nothing that says what it was ([UnfinishedRecordings]).
     */
    val restoredDelete: Boolean = false,
    val notDeletedYet: Boolean = false,
    /**
     * UX-08: the call's end is on its way to the session the captions opened ([com.echoledger.mobile.net.CallEndWorker]
     * queued and not through yet: offline, or just after the call). The server counts a call as waiting once it has the
     * end, or once the call started more than 4 hours before (its end there or not), so this phone counts it in
     * Activity's number itself until one of those (com.echoledger.mobile.ui.ActivityBadge.bell). A call made under
     * another account is counted here whatever this says: only that account's number has it.
     */
    val endPending: Boolean = false,
    /**
     * UX-08: the server said the session the captions opened is gone (404 to the call's end): it will never count this
     * call, so this phone counts it in Activity's number until the person decides. Its upload makes a new session.
     */
    val sessionGone: Boolean = false,
    /**
     * UX-08: the `started_at` this phone sent when captions opened the call's server session (its own clock, before the
     * ring was cut off: [startedAt] can be a few seconds later). The server counts the call as waiting 4 hours after it,
     * by the server's clock (com.echoledger.mobile.ui.ActivityBadge.bell). Null with no session, and in older recordings.
     */
    val serverStartedAt: String? = null,
    /**
     * STO-C: when this recording was first kept on the phone because the account's storage was full (state
     * [com.echoledger.mobile.core.StorageRules.HELD], epoch ms), and the plan's days it may wait before the person is
     * asked (`full_device_days`). It is never deleted for it, and goes again once the storage has room.
     */
    val storageHeldAt: Long? = null,
    val storageHeldDays: Int? = null,
    /**
     * Whose file our user picked for the call while it ran (madad). Right before each try to send it the phone looks who else
     * can see that file ([com.echoledger.mobile.net.PickedFile]). Null: nobody's, or it was filed by hand since.
     */
    val pickedFile: String? = null,
    /**
     * The project a person picked for this recording, on its card or as they imported it; null for the one of Custom words, which
     * nobody picked for it. Kept as the project, not as a yes: filed somewhere else since, it is not picked any more ([isPicked]).
     */
    val pickedClient: String? = null,
    /** A person picked "No project" for it on its card. False too in a record from before, which doesn't know ([isTakenOut]). */
    val pickedNoClient: Boolean = false
)

/** Whether a person picked the project this recording is in (`client_picked`, docs/API.md). */
val LocalRecording.isPicked: Boolean get() = clientId != null && clientId == pickedClient

/**
 * Whether a person took this recording out of every project: picked "No project", or one that is gone by now. Its captions may
 * have put it into the project of Custom words on the server, which keeps that one unless it is told (`client_id: null`). An
 * empty project that nobody picked is never told: the recording may have been filed on another device.
 */
val LocalRecording.isTakenOut: Boolean get() = clientId == null && (pickedNoClient || pickedClient != null)

/** Whether [reader] ([AppSettings.reader]) may read what this recording says of itself ([com.echoledger.mobile.core.Owner.mayRead]). */
fun LocalRecording.isReadableBy(reader: com.echoledger.mobile.core.Owner?): Boolean =
    com.echoledger.mobile.core.Owner.mayRead(owner, reader)

/**
 * This recording as [reader] may see it. One of somebody else's stays in every list with its app, its day and its length, and
 * says no more: no title, nobody's name or number, no project, no language and no word. Only a picture of it: what is stored
 * stays whole, and its own person finds all of it again.
 */
fun LocalRecording.asSeenBy(reader: com.echoledger.mobile.core.Owner?): LocalRecording = if (isReadableBy(reader)) {
    this
} else {
    copy(
        title = null,
        clientId = null,
        pickedClient = null,
        pickedNoClient = false,
        pickedFile = null,
        callerName = null,
        callerSource = null,
        callerNumber = null,
        language = null,
        languageMarks = emptyList(),
        liveSegments = emptyList(),
        markers = emptyList()
    )
}

/**
 * Encrypted recordings live in `noBackupFilesDir/recordings/<id>.elr` (Tink streaming AEAD) with a JSON metadata file.
 * Never a shared folder. Plain sound exists only while it is recorded and until it is saved here, in the app's own
 * no-backup folder ([UnfinishedRecordings]).
 */
class RecordingStore(context: Context, private val cipher: RecordingCipher) {
    private val dir = File(context.noBackupFilesDir, "recordings").apply { mkdirs() }

    private val app: Context = context.applicationContext ?: context

    /** What stood on the screen of its calls, until that is on the server too: it goes with a recording, however that goes. */
    internal val lines = LastLines(File(context.noBackupFilesDir, "last-lines"), cipher)

    private val _changes = MutableStateFlow(0L)

    /** Counts every save and delete, so a screen listing the recordings reloads the moment one changes (A6.M12). */
    val changes: StateFlow<Long> = _changes.asStateFlow()

    fun encryptedFile(id: String) = File(dir, "$id.elr")

    private fun metaFile(id: String) = File(dir, "$id.json")

    /**
     * Encrypts [plain] into storage, computing size + SHA-256 of the plaintext on the way. [plain] is deleted last, once
     * the encrypted copy is on the storage itself and listed: whenever the app or the phone stops, one of the two is there.
     */
    fun importPlainFile(meta: LocalRecording, plain: File): LocalRecording {
        val digest = MessageDigest.getInstance("SHA-256")
        var size = 0L
        encryptOrClean(meta.id) {
            plain.inputStream().use { input ->
                cipher.encrypting(encryptedFile(meta.id).outputStream(), meta.id).use { out ->
                    val buf = ByteArray(64 * 1024)
                    while (true) {
                        val n = input.read(buf)
                        if (n < 0) break
                        digest.update(buf, 0, n)
                        out.write(buf, 0, n)
                        size += n
                    }
                }
            }
        }
        UnfinishedRecordings.settle(encryptedFile(meta.id))
        val stored = meta.copy(plainSize = size, sha256 = digest.digest().joinToString("") { "%02x".format(it) })
        encryptOrClean(meta.id) {
            save(stored)
            UnfinishedRecordings.settle(metaFile(meta.id))
            if (get(meta.id) == null) throw java.io.IOException("the recording could not be listed")
        }
        linesFollow(stored)
        plain.delete()
        return stored
    }

    /** Imports an external stream (shared voice note) directly into encrypted storage. */
    fun importStream(meta: LocalRecording, input: InputStream): LocalRecording {
        val digest = MessageDigest.getInstance("SHA-256")
        var size = 0L
        encryptOrClean(meta.id) {
            input.use { src ->
                cipher.encrypting(encryptedFile(meta.id).outputStream(), meta.id).use { out ->
                    val buf = ByteArray(64 * 1024)
                    while (true) {
                        val n = src.read(buf)
                        if (n < 0) break
                        digest.update(buf, 0, n)
                        out.write(buf, 0, n)
                        size += n
                    }
                }
            }
        }
        val stored = meta.copy(plainSize = size, sha256 = digest.digest().joinToString("") { "%02x".format(it) })
        save(stored)
        return stored
    }

    /** Runs [write]; when it fails, the encrypted file (half-written, or never listed) goes, so no orphan is left behind. */
    private inline fun encryptOrClean(id: String, write: () -> Unit) {
        try {
            write()
        } catch (e: Throwable) {
            encryptedFile(id).delete()
            throw e
        }
    }

    /** Reads [length] plaintext bytes at [offset] through Tink's seekable decrypting channel (no plaintext on disk). */
    fun readSlice(id: String, offset: Long, length: Int): ByteArray {
        val channel = java.nio.channels.FileChannel.open(encryptedFile(id).toPath(), java.nio.file.StandardOpenOption.READ)
        cipher.seekableDecrypting(channel, id).use { plain ->
            plain.position(offset)
            val buffer = java.nio.ByteBuffer.allocate(length)
            while (buffer.hasRemaining()) {
                if (plain.read(buffer) < 0) break
            }
            return buffer.array().copyOf(buffer.position())
        }
    }

    fun save(meta: LocalRecording) {
        val tmp = File(dir, "${meta.id}.json.tmp")
        tmp.writeText(ApiJson.encodeToString(LocalRecording.serializer(), meta))
        tmp.renameTo(metaFile(meta.id))
        announceChange()
    }

    fun get(id: String): LocalRecording? = metaFile(id).takeIf {
        it.exists()
    }?.let { runCatching { ApiJson.decodeFromString(LocalRecording.serializer(), it.readText()) }.getOrNull() }

    fun all(): List<LocalRecording> = dir.listFiles { f -> f.extension == "json" }.orEmpty()
        .mapNotNull { runCatching { ApiJson.decodeFromString(LocalRecording.serializer(), it.readText()) }.getOrNull() }
        .sortedByDescending { it.startedAt }

    fun pendingDecisions(): List<LocalRecording> = all().filter { it.state == "pending_decision" }

    /** Reads, changes and saves one recording as one step against [deleteIf] (since v1.8.1). */
    fun update(id: String, transform: (LocalRecording) -> LocalRecording): LocalRecording? =
        synchronized(this) { get(id)?.let(transform)?.also(::save)?.also(::linesFollow) }

    /** A recording that is on its way out, skipped or kept as audio only needs no lines, whatever Undo brings back. */
    private fun linesFollow(meta: LocalRecording) {
        if (meta.transcribe == false || meta.state == Decisions.DISCARDING || meta.state == SkippedCalls.STATE) lines.forget(meta.id)
    }

    /**
     * Deletes the recording only while [still] holds, in the same step as the check (since v1.8.1): an [update] made
     * meanwhile (an Undo) either comes first and keeps it, or finds it gone. The deleted recording, or null.
     * [uploaded]: see [delete].
     */
    fun deleteIf(id: String, uploaded: Boolean = false, still: (LocalRecording) -> Boolean): LocalRecording? = synchronized(this) {
        get(id)?.takeIf(still)?.also { delete(id, uploaded) }
    }

    /**
     * Deletes the phone's copy. A recording deleted for good (Discard or Stop and delete once their Undo time is over, a
     * Delete, an expired skipped call) also loses its list of screenshots ([RecordingShots]; the pictures stay in the
     * gallery). [uploaded]: only the phone's copy goes because the server now has the recording, so the list stays.
     */
    fun delete(id: String, uploaded: Boolean = false) {
        encryptedFile(id).delete()
        metaFile(id).delete()
        if (!uploaded) {
            RecordingShots.forget(app, id)
            lines.forget(id)
            // Its call may still have results on their way.
            com.echoledger.mobile.recording.RecordingService.deleted(id)
        }
        announceChange()
    }

    /** Wakes whoever watches [changes]. */
    internal fun announceChange() {
        _changes.update { it + 1 }
    }
}
