package com.echoledger.mobile.net

import android.content.Context
import com.echoledger.mobile.EchoLedgerApp
import com.echoledger.mobile.core.StorageRules
import com.echoledger.mobile.data.FreeUpDto
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.StorageInfoDto
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow

/**
 * The person's storage as this phone last read it (`GET /api/v1/storage`, STO-C): read when the app opens or comes back,
 * every few minutes while it is open, after an upload the server refused for storage, and taken from what Free up space
 * and Restore audio answer. Each new answer sends again the recordings held on this phone that now fit
 * ([StorageRules.toResume]). An older server (no storage there) leaves it null: nothing new shows.
 */
object StorageWatch {
    /** How often the open app reads it again. */
    const val REFRESH_MS = 5 * 60_000L

    /** The clock the waits are measured with (tests set it). */
    @Volatile
    var clock: () -> Long = System::currentTimeMillis

    private val state = MutableStateFlow<StorageInfoDto?>(null)
    val info: StateFlow<StorageInfoDto?> = state.asStateFlow()

    private fun graph(context: Context) = (context.applicationContext as EchoLedgerApp).graph

    /**
     * Reads the storage again; null (and nothing shown) signed out, offline, or from a server without it. [resume] false
     * (just after a refusal for storage) sends nothing: the server counted uploads still under way, so the next read does.
     */
    suspend fun refresh(context: Context, resume: Boolean = true): StorageInfoDto? {
        val settings = graph(context).settings
        val signIn = settings.current().signIns
        val api = graph(context).api() ?: return null
        val answer = try {
            api.storageInfo()
        } catch (e: NotPairedException) {
            keep(context, null)
            return null
        } catch (e: java.io.IOException) {
            // Offline or a passing error: what was read last stays.
            return state.value
        }
        // Signed out while the server answered: it is nobody's here ([forget]).
        if (settings.current().signIns != signIn) return null
        when {
            answer == null -> keep(context, null)

            resume -> take(context, answer)

            else -> {
                keep(context, answer)
                noteRefusalStorage(context, answer)
            }
        }
        return answer
    }

    /**
     * A fresh answer (GET, free-up, restore): kept, and the held recordings that now fit go again, once there's more room
     * than at the last refusal and its wait has passed ([StorageRules.mayRelease]).
     */
    fun take(context: Context, info: StorageInfoDto) {
        keep(context, info)
        if (noteRefusalStorage(context, info)) return
        val refusal = refusal(context)
        if (!StorageRules.mayRelease(refusal, info.usedBytes, info.totalBytes, info.unlimited, clock())) return
        resumeHeld(context, info)
    }

    /** A refusal that didn't say the storage takes this read as its own; true when it did (nothing goes then). */
    private fun noteRefusalStorage(context: Context, info: StorageInfoDto): Boolean {
        val refusal = refusal(context) ?: return false
        if (refusal.usedBytes != null) return false
        saveRefusal(context, StorageRules.snapshot(refusal, info.usedBytes, info.totalBytes))
        return true
    }

    /** An upload was refused for storage: the storage is full until the server says otherwise. */
    fun markFull(fullDeviceDays: Int?) {
        val now = state.value ?: return
        state.value = now.copy(level = StorageRules.Level.FULL.wire, fullDeviceDays = fullDeviceDays ?: now.fullDeviceDays)
    }

    /**
     * An upload refused for storage, with the storage the refusal gave ([usedBytes] and [totalBytes], null when it said
     * none): held recordings wait for more room than this, and a while ([StorageRules.refused]).
     */
    fun refused(context: Context, usedBytes: Long?, totalBytes: Long?) {
        saveRefusal(context, StorageRules.refused(refusal(context), usedBytes, totalBytes, clock()))
        ensureWatch(context)
    }

    /** An upload went through: the storage had room after all, so the waits start over. */
    fun uploaded(context: Context) {
        if (prefs(
                context
            ).contains(REF_AT)
        ) {
            prefs(context).edit().remove(REF_USED).remove(REF_TOTAL).remove(REF_AT).remove(REF_COUNT).apply()
        }
    }

    /** The last refusal for storage, or null. */
    fun refusal(context: Context): StorageRules.Refusal? {
        val p = prefs(context)
        if (!p.contains(REF_AT)) return null
        return StorageRules.Refusal(
            usedBytes = p.getLong(REF_USED, -1).takeIf { it >= 0 },
            totalBytes = p.getLong(REF_TOTAL, -1).takeIf { it >= 0 },
            atMs = p.getLong(REF_AT, 0),
            count = p.getInt(REF_COUNT, 1)
        )
    }

    private fun saveRefusal(context: Context, r: StorageRules.Refusal) {
        prefs(context).edit()
            .putLong(REF_USED, r.usedBytes ?: -1)
            .putLong(REF_TOTAL, r.totalBytes ?: -1)
            .putLong(REF_AT, r.atMs)
            .putInt(REF_COUNT, r.count)
            .apply()
    }

    /** The recordings kept on this phone for storage, oldest first. */
    fun held(context: Context) = graph(context).recordings.all()
        .filter { it.state == StorageRules.HELD }
        .sortedBy { it.storageHeldAt ?: Long.MAX_VALUE }

    /** Sends again each held recording that fits now (never one while the storage is full); the ids sent. */
    fun resumeHeld(context: Context, info: StorageInfoDto): List<String> {
        val graph = graph(context)
        val held = held(context)
        if (held.isEmpty()) return emptyList()
        val ids = StorageRules.toResume(
            held.map { StorageRules.Held(it.id, it.plainSize) },
            info.totalBytes,
            StorageRules.Level.of(info.level),
            info.freeBytes
        )
        val sent = ids.filter { id ->
            graph.recordings.update(id) { if (it.state == StorageRules.HELD) it.copy(state = "queued", lastError = null) else it }
                ?.state == "queued"
        }
        sent.forEach { UploadWorker.retryNow(context, it) }
        if (held.size == sent.size) StorageResumeWorker.stop(context)
        return sent
    }

    /** The background watch (every couple of hours, with a network) runs only while something is held. */
    fun ensureWatch(context: Context) {
        if (held(context).isNotEmpty()) StorageResumeWorker.schedule(context) else StorageResumeWorker.stop(context)
    }

    /**
     * The storage this phone knows: the one read in this run of the app, else the last one kept on the phone (the
     * recorder and the background workers run without the app open).
     */
    fun known(context: Context): StorageInfoDto? = state.value ?: runCatching {
        prefs(context).getString(LAST, null)?.let { STORE_JSON.decodeFromString(StorageInfoDto.serializer(), it) }
    }.getOrNull()?.also { if (state.value == null) state.value = it }

    /**
     * Whether calls are recorded by themselves now: not while the storage is known full and the plan keeps nothing on
     * the phone ([StorageRules.recordsCalls]).
     */
    fun recordsCalls(context: Context): Boolean {
        val info = known(context) ?: return true
        return StorageRules.recordsCalls(true, info.unlimited, StorageRules.Level.of(info.level), info.fullDeviceDays)
    }

    /** What Record and the recording pill say about the storage: "Storage almost full", "Storage full", or null. */
    fun recordNote(context: Context): String? {
        val info = known(context) ?: return null
        val words = com.echoledger.mobile.notify.AppWords.resources(context)
        return when (StorageRules.recordNote(StorageRules.Level.of(info.level), info.unlimited)) {
            StorageRules.RecordNote.ALMOST_FULL -> words.getString(com.echoledger.mobile.R.string.sto_note_almost)
            StorageRules.RecordNote.FULL -> words.getString(com.echoledger.mobile.R.string.sto_note_full)
            StorageRules.RecordNote.NONE -> null
        }
    }

    private fun keep(context: Context, info: StorageInfoDto?) {
        state.value = info
        val edit = prefs(context).edit()
        if (info == null) edit.remove(LAST) else edit.putString(LAST, STORE_JSON.encodeToString(StorageInfoDto.serializer(), info))
        edit.apply()
    }

    private val STORE_JSON = kotlinx.serialization.json.Json {
        ignoreUnknownKeys = true
        encodeDefaults = true
    }

    /** Free up space: the preview of each choice, or (preview false) doing it; the answer's storage is taken. */
    suspend fun freeUp(context: Context, preview: Boolean, oldAudioDays: Int?, largeImports: Boolean, emptyTrash: Boolean): FreeUpDto {
        val api = graph(context).api() ?: throw NotPairedException()
        val answer = api.freeUp(preview, oldAudioDays, largeImports, emptyTrash)
        if (!preview) {
            answer.storage?.let { take(context, it) }
            runCatching { graph(context).library.refresh() }
        }
        return answer
    }

    /** What Restore audio did. */
    sealed interface Restored {
        data class Back(val item: LibraryItem) : Restored

        /** `409 audio_gone`: the Trash let go of it; the transcript stays. */
        data object Gone : Restored

        data object Failed : Restored
    }

    /** Brings a recording's audio back from the Trash; the library and the storage follow the answer. */
    suspend fun restoreAudio(context: Context, sessionId: String): Restored {
        val api = graph(context).api() ?: return Restored.Failed
        return try {
            val answer = api.restoreAudio(sessionId)
            answer.storage?.let { take(context, it) }
            runCatching { graph(context).library.refresh() }
            trashed.value = trashed.value - sessionId
            Restored.Back(answer.data)
        } catch (e: ApiException) {
            if (e.status == 409 && e.code == AUDIO_GONE) Restored.Gone else Restored.Failed
        } catch (e: java.io.IOException) {
            Restored.Failed
        }
    }

    const val AUDIO_GONE = "audio_gone"
    const val AUDIO_IN_TRASH = "audio_in_trash"

    private val trashed = MutableStateFlow<Set<String>>(emptySet())

    /** Recordings a Transcribe found with their audio in the Trash (`409 audio_in_trash`) before the Library said so. */
    val audioInTrash: StateFlow<Set<String>> = trashed.asStateFlow()

    fun inTrashAnswer(e: Throwable): Boolean = e is ApiException && e.status == 409 && e.code == AUDIO_IN_TRASH

    fun markAudioInTrash(sessionId: String) {
        trashed.value = trashed.value + sessionId
    }

    // ---- what the person closed or was shown, on this phone ------------------------------------------------------

    private const val PREFS = "storage_notices"
    private const val LAST = "last_storage"
    private const val REF_USED = "refused_used"
    private const val REF_TOTAL = "refused_total"
    private const val REF_AT = "refused_at"
    private const val REF_COUNT = "refused_count"
    private const val CLOSED_LEVEL = "closed_level"
    private const val CLOSED_AT = "closed_at"
    private const val SHEET_AT = "sheet_at"

    private fun prefs(context: Context) = context.getSharedPreferences(PREFS, Context.MODE_PRIVATE)

    fun closed(context: Context): StorageRules.Closed? {
        val p = prefs(context)
        val level = p.getString(CLOSED_LEVEL, null) ?: return null
        return StorageRules.Closed(StorageRules.Level.of(level), p.getLong(CLOSED_AT, 0))
    }

    fun close(context: Context, level: StorageRules.Level, nowMs: Long) {
        prefs(context).edit().putString(CLOSED_LEVEL, level.wire).putLong(CLOSED_AT, nowMs).apply()
    }

    fun sheetShownAt(context: Context): Long? = prefs(context).takeIf { it.contains(SHEET_AT) }?.getLong(SHEET_AT, 0)

    fun sheetShown(context: Context, nowMs: Long) {
        prefs(context).edit().putLong(SHEET_AT, nowMs).apply()
    }

    /** Signed out, or somebody else signs in: the storage, its refusals and the lines put away were the last person's. */
    fun forget(context: Context) {
        state.value = null
        trashed.value = emptySet()
        prefs(context).edit().clear().apply()
    }

    /** Forgets the storage read (tests). */
    @androidx.annotation.VisibleForTesting
    fun reset(context: Context? = null) {
        state.value = null
        clock = System::currentTimeMillis
        trashed.value = emptySet()
        context?.let { prefs(it).edit().clear().commit() }
    }

    /** Puts an answer in place without sending anything (screenshots and tests). */
    @androidx.annotation.VisibleForTesting
    fun show(info: StorageInfoDto?) {
        state.value = info
    }
}
