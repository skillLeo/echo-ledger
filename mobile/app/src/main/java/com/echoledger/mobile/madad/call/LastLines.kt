package com.echoledger.mobile.madad.call

import com.echoledger.mobile.core.Owner
import com.echoledger.mobile.data.ApiJson
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.data.RecordingCipher
import com.echoledger.mobile.recording.UnfinishedRecordings
import java.io.File
import java.io.FileOutputStream
import java.io.IOException
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.put

/** Whose a session is: the account its recording was sent as, and the workspace this phone was in. */
@Serializable
internal data class Whose(val owner: Owner? = null, val workspace: Long? = null) {
    /** Whether [now] may send it: the same account, and no other workspace. One that is not known is no other one. */
    fun mayGoAs(now: Whose): Boolean =
        Owner.mayUpload(owner, now.owner) && (workspace == null || now.workspace == null || workspace == now.workspace)

    /** Whether [now] is surely in the workspace it was sent to: only then "not found" says that it is gone. */
    fun isHomeOf(now: Whose): Boolean = mayGoAs(now) && workspace != null && workspace == now.workspace

    companion object {
        fun now(settings: AppSettings) = Whose(UnfinishedRecordings.account(settings), settings.plan.workspaceId)
    }
}

/**
 * What stood on the screen of a call stays with its recording: the last record of every line waits here in one file, from
 * the end of the call until the server has it (docs/MADAD_API.md, `PUT /api/madad/calls/{session}/lines`). Lines only:
 * never a card, a sentence or the deal. The computer's is desktop/src-tauri/src/madad/last_records.rs.
 *
 * - First the file belongs to the recording ([keep]) and goes with it, however that goes
 *   ([com.echoledger.mobile.data.RecordingStore]).
 * - Once the recording is on the server ([uploaded]) it belongs to the session, with the account and the workspace the
 *   recording was sent to. Nobody else sends it ([com.echoledger.mobile.net.LastLinesWorker]).
 *
 * It is deleted as soon as the server has it or says that it never will, at once when the recording is saved as audio only
 * or deleted, and after [KEPT_MS] in any case. It holds what people said: it is encrypted like a recording, and nothing of
 * it is ever in a log line or an error.
 */
internal class LastLines(private val dir: File, private val cipher: RecordingCipher) {
    /** What waits for a session: [body] is sent as it is. No `toString`: it is what people said. */
    class Kept(val whose: Whose, val body: String)

    /** A recording that reached the server. */
    private class Sent(val session: String, val whose: Whose, val wanted: Boolean)

    // Both under the lock, and only for this process: a call ends with the process it was in.
    private val gone = LinkedHashSet<String>()
    private val sent = LinkedHashMap<String, Sent>()

    /**
     * The call of [recording] is over, and [snapshot] is its whole record in parts. Its lines wait beside the recording, or
     * for its session when a short call was on the server before its last words were done: then that session, which somebody
     * has to send them to now.
     */
    fun keep(recording: String, contract: String, snapshot: List<String>): String? {
        val lines = snapshot.flatMap(::linesOf)
        if (lines.isEmpty() || !SAFE.matches(recording)) return null
        val body = buildJsonObject {
            put("contract", contract)
            put("lines", JsonArray(lines))
        }.toString()
        synchronized(this) {
            if (recording in gone) return null
            val there = sent[recording]
            if (there == null) write(recording + RECORDING, Whose(), body, null)
            if (there?.wanted != true) return null
            write(there.session + SESSION, there.whose, body, null)
            return there.session
        }
    }

    /**
     * The recording is on the server as [session], sent as [whose], and the phone's copy goes next. [wanted]: its live
     * captions are there too, and it is not audio only. True: lines wait for the session now.
     */
    @Synchronized
    fun uploaded(recording: String, session: String, whose: Whose, wanted: Boolean): Boolean {
        if (!SAFE.matches(recording) || !SAFE.matches(session) || recording in gone) return false
        sent[recording] = Sent(session, whose, wanted)
        while (sent.size > REMEMBERED) sent.remove(sent.keys.first())
        val first = File(dir, recording + RECORDING)
        try {
            // The days count from the end of the call.
            if (wanted && first.exists()) write(session + SESSION, whose, read(first).body, first.lastModified())
        } catch (fault: Exception) {
            failed("kept", fault)
        }
        first.delete()
        return File(dir, session + SESSION).exists()
    }

    /** What waits for [session]. Null: nothing, or nothing of use to anybody. Throws when it can't be read for now. */
    fun waiting(session: String, now: Long = System.currentTimeMillis()): Kept? {
        if (!SAFE.matches(session)) return null
        val file = File(dir, session + SESSION)
        if (!file.exists()) return null
        val kept = if (isOld(file, now)) {
            null
        } else {
            try {
                read(file)
            } catch (broken: IllegalArgumentException) {
                null
            }
        }
        if (kept == null) done(session)
        return kept
    }

    /** The server has the lines of [session], or will never take them. */
    @Synchronized
    fun done(session: String) {
        if (SAFE.matches(session)) File(dir, session + SESSION).delete()
    }

    /** [recording] is deleted, skipped or saved as audio only: its lines go, also when they are not written yet. */
    @Synchronized
    fun forget(recording: String) {
        gone += recording
        while (gone.size > REMEMBERED) gone.remove(gone.first())
        sent.remove(recording)?.let { done(it.session) }
        if (SAFE.matches(recording)) File(dir, recording + RECORDING).delete()
    }

    /** [sessions] were deleted in the library: their lines are never sent, also when they are not written yet. */
    @Synchronized
    fun forgetSessions(sessions: Collection<String>) {
        sent.filterValues { it.session in sessions }.keys.forEach(::forget)
        sessions.forEach(::done)
    }

    /** What is too old goes, sent or not, and so does what is no file of lines. The sessions whose lines still wait. */
    @Synchronized
    fun tidy(now: Long = System.currentTimeMillis()): List<String> = dir.listFiles().orEmpty().mapNotNull { file ->
        val name = file.name.substringBeforeLast('.')
        val kind = file.name.removePrefix(name)
        if (isOld(file, now) || !SAFE.matches(name) || (kind != RECORDING && kind != SESSION)) {
            file.delete()
            null
        } else {
            name.takeIf { kind == SESSION }
        }
    }

    private fun isOld(file: File, now: Long) = now - file.lastModified() > KEPT_MS

    /** The lines of a part of the snapshot, and nothing else that stands in it. */
    private fun linesOf(part: String): List<JsonElement> =
        Json.parseToJsonElement(part).jsonObject["data"]?.jsonObject?.get("lines")?.jsonArray.orEmpty()

    /** Whole or not at all. The first row says whose it is, the rest is what is sent. */
    private fun write(name: String, whose: Whose, body: String, madeAt: Long?) {
        dir.mkdirs()
        val half = File(dir, name + HALF)
        try {
            FileOutputStream(half).use { file ->
                cipher.encrypting(file, name).use { out ->
                    out.write(ApiJson.encodeToString(Whose.serializer(), whose).encodeToByteArray())
                    out.write('\n'.code)
                    out.write(body.encodeToByteArray())
                }
            }
            UnfinishedRecordings.settle(half)
            madeAt?.let(half::setLastModified)
            if (!half.renameTo(File(dir, name))) throw IOException("not renamed")
        } finally {
            half.delete()
        }
    }

    /** Throws [IllegalArgumentException] for what is no file of lines, and anything else when it can't be read for now. */
    private fun read(file: File): Kept {
        val text = file.inputStream().use { cipher.decrypting(it, file.name).use { plain -> plain.readBytes() } }.decodeToString()
        val end = text.indexOf('\n')
        require(end > 0) { "no lines of a call" }
        return Kept(ApiJson.decodeFromString(Whose.serializer(), text.substring(0, end)), text.substring(end + 1))
    }

    companion object {
        private const val RECORDING = ".recording"
        private const val SESSION = ".session"
        private const val HALF = ".half"
        private val SAFE = Regex("[A-Za-z0-9_-]{1,128}")

        /** So long the lines of a call wait, counted from its end. */
        const val KEPT_MS = 14 * 24 * 60 * 60_000L

        /** So many recordings are remembered for a call whose last words come late. */
        private const val REMEMBERED = 200

        /** Only the kind of the fault: its text could hold what was said. */
        internal fun failed(what: String, fault: Exception) {
            android.util.Log.w("LastLines", "the last lines of a call could not be $what: ${fault.javaClass.simpleName}")
        }
    }
}
