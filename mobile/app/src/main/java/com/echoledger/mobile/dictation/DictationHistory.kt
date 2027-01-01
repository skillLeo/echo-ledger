package com.echoledger.mobile.dictation

import android.content.Context
import com.echoledger.mobile.EchoLedgerApp
import com.echoledger.mobile.core.Owner
import com.echoledger.mobile.data.ApiJson
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.recording.UnfinishedRecordings
import java.io.File
import kotlinx.serialization.Serializable
import kotlinx.serialization.builtins.ListSerializer

/**
 * One dictation, with the account it was said in and the phone's count of sign-ins then ([AppSettings.signIns]). One kept
 * before 2.4.1 names neither: it is taken for the account's that is here, until [DictationHistory.settle] marks it as such.
 */
@Serializable
data class HistoryEntry(val at: String, val text: String, val owner: Owner? = null, val signIn: Long? = null)

/**
 * The newest [LIMIT] dictations, newest first, kept in no-backup storage on this phone only (B14). They are the person's who
 * said them, also after signing out and in again; nobody else reads one. [here]: who is signed in now. An account that nobody
 * has read yet is taken for somebody else's until it is read, but for what was said in this very sign-in.
 */
class DictationHistory(private val file: File, private val here: () -> AppSettings? = { null }) {
    private val tmp get() = File(file.parentFile, file.name + ".tmp")

    fun all(): List<HistoryEntry> = synchronized(LOCK) {
        val now = here()
        read().filter { it.isOf(now) }
    }

    /** [began]: the sign-in the dictation began in. When somebody else is here by now, nothing of it is kept. */
    fun add(at: String, text: String, began: AppSettings? = here()) {
        if (text.isBlank()) return
        val said = HistoryEntry(at, text, began?.let(UnfinishedRecordings::account), began?.signIns)
        synchronized(LOCK) { save(staying(listOf(said) + read()).take(LIMIT)) }
    }

    /** In each sign-in, before and after its key is saved, and each time the account was read: what is surely somebody else's goes. */
    fun settle() {
        synchronized(LOCK) {
            val all = read()
            val left = staying(all)
            // A phone that can write no new list keeps none, rather than somebody else's.
            if (left != all) runCatching { save(left) }.onFailure { clear() }
        }
    }

    fun clear() {
        synchronized(LOCK) {
            file.delete()
            tmp.delete()
        }
    }

    /** Whether the person who is here [now] said it. */
    private fun HistoryEntry.isOf(now: AppSettings?): Boolean = signIn == null ||
        (now != null && (Owner.samePerson(owner, UnfinishedRecordings.account(now)) || (owner?.email == null && signIn == now.signIns)))

    /** What of [all] may stay on the phone while [here] is signed in, marked with whose it is. */
    private fun staying(all: List<HistoryEntry>): List<HistoryEntry> {
        val now = here() ?: return all
        val account = UnfinishedRecordings.account(now)
        return all.mapNotNull {
            when {
                // Whose account it is may be known only now.
                it.isOf(now) -> if (it.owner?.email == null) it.copy(owner = account, signIn = now.signIns) else it

                // Nobody is signed in (the account named may be one whose sign-in failed), or nobody has read yet whose account
                // this is: it may be the same person's. Not shown meanwhile.
                !now.paired || (account?.email == null && it.owner?.email != null) -> it

                else -> null
            }
        }
    }

    private fun read(): List<HistoryEntry> = runCatching {
        ApiJson.decodeFromString(ListSerializer(HistoryEntry.serializer()), file.readText())
    }.getOrDefault(emptyList())

    private fun save(items: List<HistoryEntry>) {
        if (items.isEmpty()) return clear()
        tmp.writeText(ApiJson.encodeToString(ListSerializer(HistoryEntry.serializer()), items))
        if (!tmp.renameTo(file)) {
            file.delete()
            tmp.renameTo(file)
        }
    }

    companion object {
        const val LIMIT = 50

        /** The keyboard, the pages and a sign-in each have their own object for the one list. */
        private val LOCK = Any()

        fun of(context: Context): DictationHistory {
            val graph = (context.applicationContext as? EchoLedgerApp)?.graph
            return DictationHistory(File(context.noBackupFilesDir, "dictation_history.json")) { graph?.liveSettings?.value }
        }
    }
}
