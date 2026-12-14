package com.echoledger.mobile.recording

import android.content.Context
import android.net.Uri
import com.echoledger.mobile.data.ApiJson
import java.io.File
import java.util.concurrent.ExecutorService
import java.util.concurrent.Executors
import kotlinx.serialization.Serializable

/**
 * One screenshot taken with the pill's Take a screenshot during a recording: the picture's MediaStore [uri] (in
 * Pictures/Screenshots), when it was taken ([timeMs], wall-clock epoch ms) and where in the recording ([offsetMs] from
 * the recording's start).
 */
data class Shot(val uri: Uri, val timeMs: Long, val offsetMs: Long)

/**
 * The screenshots taken during each recording (PILL-08). After the call the recording page says "2 screenshots from
 * this call · Add" from this (MOM-03).
 *
 * Kept by the phone's own id for the recording, which the upload sends as its client reference: MOM-03 looks the
 * pictures up by that (the phone's recording before it is sent, the server's item's client reference after), never by
 * the server's session id. A copy sent again goes with a client reference of its own; [forReference] finds its
 * recording's pictures by that too. The application hands them to MOM-03 as a call's own pictures (CallPictures.ours).
 *
 * The screenshot service adds to it ([add]) and the recording store forgets a recording deleted for good ([forget]).
 * It holds the pictures' content URIs (never the pictures) in a small JSON file in the app's files. The application
 * attaches its context once at start ([attach]), so [forRecording] needs none. Safe from any thread; [forget] never
 * touches the file on the caller's thread (the store deletes on the main thread).
 */
object RecordingShots {
    @Serializable
    internal data class Stored(val uri: String, val timeMs: Long, val offsetMs: Long)

    @Serializable
    internal data class Book(val recordings: Map<String, List<Stored>> = emptyMap())

    /** At most this many pictures are kept per recording, and this many recordings (the oldest go first). */
    const val MAX_PER_RECORDING = 200
    const val MAX_RECORDINGS = 100

    private const val FILE = "recording-shots.json"

    /** The recordings deleted for good that this process still remembers, so a late picture can't bring one back. */
    private const val MAX_GONE = 200

    @Volatile private var app: Context? = null

    /** Recordings deleted for good in this process: their list is gone at once, and a picture that comes after is not kept. */
    private val gone = LinkedHashSet<String>()

    /** [forget]'s file writes, one at a time and in order, off the caller's thread. */
    private val disk: ExecutorService = Executors.newSingleThreadExecutor { Thread(it, "el-recording-shots").apply { isDaemon = true } }

    /** The application's context, set once as the app starts (EchoLedgerApp.onCreate). */
    fun attach(context: Context) {
        synchronized(this) {
            app = context.applicationContext ?: context
            // A new start: what was deleted before it is out of the file already.
            gone.clear()
        }
    }

    /** [id]'s screenshots in the order they were taken; empty when none were taken (or the app has not started). */
    @Synchronized
    fun forRecording(id: String): List<Shot> {
        val context = app ?: return emptyList()
        if (id in gone) return emptyList()
        return read(context).recordings[id].orEmpty()
            .sortedBy { it.timeMs }
            .mapNotNull { stored -> runCatching { Shot(Uri.parse(stored.uri), stored.timeMs, stored.offsetMs) }.getOrNull() }
    }

    /**
     * The screenshots of the recording a call's page names by [ref] (MOM-03): the phone's own id for it, or the client
     * reference a copy sent again went with, which [idOf] turns back into the phone's id (null: none here).
     */
    fun forReference(ref: String, idOf: (String) -> String?): List<Shot> =
        forRecording(ref).ifEmpty { idOf(ref)?.takeIf { it != ref }?.let(::forRecording).orEmpty() }

    /**
     * Adds [shot] to [recordingId]'s screenshots (the screenshot service, once the picture is saved). False, and nothing
     * kept, when the recording was deleted for good meanwhile.
     */
    @Synchronized
    fun add(context: Context, recordingId: String, shot: Shot): Boolean {
        if (app == null) app = context.applicationContext ?: context
        if (recordingId in gone) return false
        val book = read(context)
        val shots = (book.recordings[recordingId].orEmpty() + Stored(shot.uri.toString(), shot.timeMs, shot.offsetMs))
            .takeLast(MAX_PER_RECORDING)
        val recordings = (book.recordings - recordingId + (recordingId to shots))
            .entries
            .sortedBy { (_, list) -> list.maxOfOrNull { it.timeMs } ?: 0L }
            .takeLast(MAX_RECORDINGS)
            .associate { it.key to it.value }
        write(context, Book(recordings))
        return true
    }

    /**
     * Forgets [id]'s screenshots (the pictures stay in the gallery): the recording store, when it deletes a recording
     * for good. [forRecording] and [add] know at once; the file is written on a thread of its own.
     */
    fun forget(context: Context, id: String) {
        val own = context.applicationContext ?: context
        synchronized(this) {
            if (app == null) app = own
            gone += id
            while (gone.size > MAX_GONE) gone.remove(gone.first())
        }
        disk.execute {
            synchronized(this) {
                val book = read(own)
                if (id in book.recordings) write(own, Book(book.recordings - id))
            }
        }
    }

    /** Waits until the file writes asked for so far are done (tests). */
    internal fun drain() {
        disk.submit {}.get()
    }

    private fun file(context: Context) = File(context.filesDir, FILE)

    private fun read(context: Context): Book =
        runCatching { ApiJson.decodeFromString(Book.serializer(), file(context).readText()) }.getOrNull() ?: Book()

    private fun write(context: Context, book: Book) {
        runCatching {
            val target = file(context)
            val tmp = File(target.parentFile, target.name + ".tmp")
            tmp.writeText(ApiJson.encodeToString(Book.serializer(), book))
            if (!tmp.renameTo(target)) {
                target.delete()
                tmp.renameTo(target)
            }
        }
    }
}
