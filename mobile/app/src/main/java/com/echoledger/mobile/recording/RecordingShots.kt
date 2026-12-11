package com.echoledger.mobile.recording

import android.content.Context
import android.net.Uri
import com.echoledger.mobile.data.ApiJson
import java.io.File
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
 * The screenshot service adds to it ([add]) and the recording store forgets a recording deleted for good ([forget]).
 * It holds the pictures' content URIs (never the pictures) in a small JSON file in the app's files. The application
 * attaches its context once at start ([attach]), so [forRecording] needs none. Safe from any thread.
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

    @Volatile private var app: Context? = null

    /** The application's context, set once as the app starts (EchoLedgerApp.onCreate). */
    fun attach(context: Context) {
        app = context.applicationContext ?: context
    }

    /** [id]'s screenshots in the order they were taken; empty when none were taken (or the app has not started). */
    @Synchronized
    fun forRecording(id: String): List<Shot> {
        val context = app ?: return emptyList()
        return read(context).recordings[id].orEmpty()
            .sortedBy { it.timeMs }
            .mapNotNull { stored -> runCatching { Shot(Uri.parse(stored.uri), stored.timeMs, stored.offsetMs) }.getOrNull() }
    }

    /** Adds [shot] to [recordingId]'s screenshots (the screenshot service, once the picture is saved). */
    @Synchronized
    fun add(context: Context, recordingId: String, shot: Shot) {
        if (app == null) attach(context)
        val book = read(context)
        val shots = (book.recordings[recordingId].orEmpty() + Stored(shot.uri.toString(), shot.timeMs, shot.offsetMs))
            .takeLast(MAX_PER_RECORDING)
        val recordings = (book.recordings - recordingId + (recordingId to shots))
            .entries
            .sortedBy { (_, list) -> list.maxOfOrNull { it.timeMs } ?: 0L }
            .takeLast(MAX_RECORDINGS)
            .associate { it.key to it.value }
        write(context, Book(recordings))
    }

    /**
     * Forgets [id]'s screenshots (the pictures stay in the gallery): the recording store, when it deletes a recording
     * for good.
     */
    @Synchronized
    fun forget(context: Context, id: String) {
        if (app == null) attach(context)
        val book = read(context)
        if (id in book.recordings) write(context, Book(book.recordings - id))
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
