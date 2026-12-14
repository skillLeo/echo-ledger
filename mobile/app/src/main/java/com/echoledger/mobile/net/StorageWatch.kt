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

    private val state = MutableStateFlow<StorageInfoDto?>(null)
    val info: StateFlow<StorageInfoDto?> = state.asStateFlow()

    private fun graph(context: Context) = (context.applicationContext as EchoLedgerApp).graph

    /**
     * Reads the storage again; null (and nothing shown) signed out, offline, or from a server without it. [resume] false
     * (just after a refusal for storage) sends nothing: the server counted uploads still under way, so the next read does.
     */
    suspend fun refresh(context: Context, resume: Boolean = true): StorageInfoDto? {
        val api = graph(context).api() ?: return null
        val answer = try {
            api.storageInfo()
        } catch (e: NotPairedException) {
            state.value = null
            return null
        } catch (e: java.io.IOException) {
            // Offline or a passing error: what was read last stays.
            return state.value
        }
        when {
            answer == null -> state.value = null
            resume -> take(context, answer)
            else -> state.value = answer
        }
        return answer
    }

    /** A fresh answer (GET, free-up, restore): kept, and the held recordings that now fit go again. */
    fun take(context: Context, info: StorageInfoDto) {
        state.value = info
        resumeHeld(context, info)
    }

    /** An upload was refused for storage: the storage is full until the server says otherwise. */
    fun markFull(fullDeviceDays: Int?) {
        val now = state.value ?: return
        state.value = now.copy(level = StorageRules.Level.FULL.wire, fullDeviceDays = fullDeviceDays ?: now.fullDeviceDays)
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
        return sent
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

    /** Forgets the storage read (tests; a sign-out reads it again). */
    @androidx.annotation.VisibleForTesting
    fun reset(context: Context? = null) {
        state.value = null
        trashed.value = emptySet()
        context?.let { prefs(it).edit().clear().commit() }
    }

    /** Puts an answer in place without sending anything (screenshots and tests). */
    @androidx.annotation.VisibleForTesting
    fun show(info: StorageInfoDto?) {
        state.value = info
    }
}
