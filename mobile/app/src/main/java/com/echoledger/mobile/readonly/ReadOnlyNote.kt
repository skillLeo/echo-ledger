package com.echoledger.mobile.readonly

import android.content.Context
import com.echoledger.mobile.data.ApiJson
import com.echoledger.mobile.data.UsageAccount
import com.echoledger.mobile.net.UsageQueue
import java.io.File
import kotlinx.serialization.Serializable
import kotlinx.serialization.builtins.ListSerializer

/**
 * The call that is read only now, written down for as long as it is open on the server: its id and the pairing it
 * belongs to, nothing else (no name, no app, no time). It stays until the server says that the call is gone (204 or
 * 404), so a lost connection or a crash leaves no call open there: the app's next start ends what is still written down
 * ([mine]). One of another pairing waits for that pairing; no other may end it.
 */
class ReadOnlyNote(private val file: File) {
    /** There while nothing may record by itself. Empty: that it is there says it all, so it cannot be read wrongly. */
    private val quiet = File(file.path + ".quiet")

    /**
     * Keeps [ReadOnly.quiet] for the next start of the app; not the note of the open call, which goes as soon as the server
     * has ended it, while the people may talk on. False when it could not be kept: then the mode must not begin.
     */
    fun keepQuiet(on: Boolean): Boolean = synchronized(LOCK) {
        // An older one that nobody took away is of this moment again.
        runCatching { if (on) quiet.createNewFile() || quiet.setLastModified(System.currentTimeMillis()) else quiet.delete() }
        quiet.exists() == on
    }

    /** What [ReadOnly.started] begins with. */
    fun wasQuiet(): Boolean = quiet.exists()

    /** Whether that call can still go on, on a phone that was started [upMs] ago. */
    fun isRecent(nowMs: Long, upMs: Long): Boolean = nowMs - quiet.lastModified() < minOf(upMs, ReadOnlyTraces.MOST_MS)

    @Serializable
    private data class Open(val call: String, val account: UsageAccount? = null)

    /** [call] is open on the server for [account] ([ReadOnly.Step.NoteCall]). */
    fun note(call: String, account: UsageAccount?) = synchronized(LOCK) {
        val open = read()
        if (call.isNotBlank() && open.none { it.call == call }) save(open + Open(call, account))
    }

    /** The server says that [call] is gone. */
    fun gone(call: String) = synchronized(LOCK) {
        val open = read()
        if (open.any { it.call == call }) save(open.filterNot { it.call == call })
    }

    /** The calls the pairing [current] still has to end. One noted without a pairing belongs to whoever is here now. */
    fun mine(current: UsageAccount?): List<String> = synchronized(LOCK) {
        if (current == null) emptyList() else read().filter { it.account == null || it.account.same(current) }.map { it.call }
    }

    fun isEmpty(): Boolean = synchronized(LOCK) { read().isEmpty() }

    private fun read(): List<Open> =
        runCatching { ApiJson.decodeFromString(ListSerializer(Open.serializer()), file.readText()) }.getOrDefault(emptyList())

    /** Written whole or not at all; nothing open leaves no file. */
    private fun save(open: List<Open>) {
        if (open.isEmpty()) {
            file.delete()
        } else {
            UsageQueue.writeAtomically(file, ApiJson.encodeToString(ListSerializer(Open.serializer()), open))
        }
    }

    companion object {
        private val LOCK = Any()

        /** The call that is read right now: it is noted too, and [ReadOnlyEndWorker] leaves it alone. */
        @Volatile var open: String? = null

        fun of(context: Context) = ReadOnlyNote(File(context.noBackupFilesDir, "read-only.json"))
    }
}
