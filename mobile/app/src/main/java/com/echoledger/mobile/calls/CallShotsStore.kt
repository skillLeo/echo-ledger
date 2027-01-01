package com.echoledger.mobile.calls

import android.content.Context
import com.echoledger.mobile.core.Owner

/**
 * What the phone remembers about a call's pictures (MOM-03): whether photo access was asked for (once, on a call's
 * page), the pictures already added to each recording, the line put away on a recording, and the calls whose pictures
 * the after-call notification's Add asked for (added once the recording is on the server).
 */
object CallShotsStore {
    private const val FILE = "call_shots"
    private const val ASKED = "asked"
    private const val WANTED = "wanted:"

    private fun prefs(context: Context) = context.applicationContext.getSharedPreferences(FILE, Context.MODE_PRIVATE)

    fun asked(context: Context): Boolean = prefs(context).getBoolean(ASKED, false)

    fun markAsked(context: Context) = prefs(context).edit().putBoolean(ASKED, true).apply()

    /** The addresses of the pictures already added to the recording [sessionId]. */
    fun added(context: Context, sessionId: String): Set<String> = prefs(context).getStringSet("added:$sessionId", null).orEmpty()

    fun markAdded(context: Context, sessionId: String, uris: Collection<String>) {
        if (uris.isEmpty()) return
        prefs(context).edit().putStringSet("added:$sessionId", added(context, sessionId) + uris).apply()
    }

    fun dismissed(context: Context, sessionId: String): Boolean = prefs(context).getBoolean("dismissed:$sessionId", false)

    fun dismiss(context: Context, sessionId: String) = prefs(context).edit().putBoolean("dismissed:$sessionId", true).apply()

    /**
     * A call whose pictures are to be added: its start and length, and the pictures counted when Add was tapped. Only
     * those go: a picture taken after the tap was never shown to the person. [owner]: whose they are, by the rule of the
     * recordings that wait ([com.echoledger.mobile.data.LocalRecording.owner]): null is whoever is here, until somebody else
     * signs in ([stamp]). [sessionId]: the recording on the server that they wait for, once they had to wait ([waits]).
     */
    data class Wanted(
        val startMs: Long,
        val durationMs: Long,
        val shots: List<CallShot>,
        val owner: Owner? = null,
        val sessionId: String? = null
    )

    fun want(context: Context, localId: String, startMs: Long, durationMs: Long, shots: List<CallShot>, owner: Owner? = null) =
        keep(context, localId, Wanted(startMs, durationMs, shots, owner))

    @Synchronized
    private fun keep(context: Context, localId: String, pick: Wanted) {
        // One line for the call, then one a picture: when it was taken, its place in the recording, its address.
        val owner = pick.owner
        val call = listOf(pick.startMs, pick.durationMs, pick.sessionId.orEmpty(), owner?.server.orEmpty(), owner?.email.orEmpty())
        val lines = listOf(call.joinToString(",")) + pick.shots.map { "${it.timeMs},${it.offsetMs},${it.uri}" }
        prefs(context).edit().putString("$WANTED$localId", lines.joinToString("\n")).apply()
    }

    @Synchronized
    private fun change(context: Context, localId: String, change: (Wanted) -> Wanted) {
        wanted(context, localId)?.let { keep(context, localId, change(it)) }
    }

    /** Nobody may send them now: they wait for their person, and know the recording they go to then ([sessionId]). */
    fun waits(context: Context, localId: String, sessionId: String) = change(context, localId) { it.copy(sessionId = sessionId) }

    /** [shot] is on the server. It never goes a second time, also when what was kept of its recording is forgotten meanwhile. */
    fun sent(context: Context, localId: String, shot: CallShot) = change(context, localId) { it.copy(shots = it.shots - shot) }

    /** [next] signs in: what was picked until now waits for the person before ([previous]), as their recordings do ([Owner.stamp]). */
    fun stamp(context: Context, previous: Owner?, next: Owner) {
        if (previous == null || previous.mayUploadAs(next)) return
        for (localId in picks(context).keys) change(context, localId) { it.copy(owner = it.owner ?: previous) }
    }

    /** Whether the pictures picked for the call [localId] are of [current], who is signed in. */
    private fun isOf(current: Owner?, context: Context, localId: String) = Owner.heldFor(wanted(context, localId)?.owner, current) == null

    /** Each call whose pictures are still to be added, by its id on this phone. */
    fun picks(context: Context): Map<String, Wanted> = prefs(context).all.keys.filter { it.startsWith(WANTED) }
        .map { it.removePrefix(WANTED) }.mapNotNull { id -> wanted(context, id)?.let { id to it } }.toMap()

    fun wanted(context: Context, localId: String): Wanted? {
        val lines = prefs(context).getString("$WANTED$localId", null)?.split('\n') ?: return null
        // An older version wrote the start and the length alone.
        val call = lines.first().split(',', limit = 5)
        val start = call[0].toLongOrNull() ?: return null
        val length = call.getOrNull(1)?.toLongOrNull() ?: return null
        val owner = call.getOrNull(3)?.ifEmpty { null }?.let { Owner(it, call.getOrNull(4)?.ifEmpty { null }) }
        val shots = lines.drop(1).mapNotNull { line ->
            val parts = line.split(',', limit = 3)
            val at = parts.getOrNull(0)?.toLongOrNull()
            val offset = parts.getOrNull(1)?.toLongOrNull()
            val uri = parts.getOrNull(2)?.takeIf { it.isNotEmpty() }
            if (at == null || offset == null || uri == null) null else CallShot(android.net.Uri.parse(uri), at, offset)
        }
        return Wanted(start, length, shots, owner, call.getOrNull(2)?.ifEmpty { null })
    }

    @Synchronized
    fun done(context: Context, localId: String) = prefs(context).edit().remove("$WANTED$localId").apply()

    /**
     * A call gone for good: [localId]'s Add (a call deleted on the phone), and [sessionId]'s added pictures and put-away
     * line (a recording erased from the bin). Kept while it can still come back, so a restored one is never sent twice.
     */
    fun forget(context: Context, localId: String?, sessionId: String?) {
        if (localId == null && sessionId == null) return
        val edit = prefs(context).edit()
        localId?.let { edit.remove("$WANTED$it") }
        sessionId?.let {
            edit.remove("added:$it")
            edit.remove("dismissed:$it")
        }
        edit.apply()
    }

    /**
     * Signed out: what was kept about the account's recordings goes (whether photo access was asked stays the phone's), but for
     * the pictures that are still to be added: they go once their person is back.
     */
    fun clearAccount(context: Context) {
        val stored = prefs(context)
        val edit = stored.edit()
        stored.all.keys.filter { it != ASKED && !it.startsWith(WANTED) }.forEach { edit.remove(it) }
        edit.apply()
    }

    /**
     * After a sync: what was kept for recordings no longer in the Library ([sessions], the bin's included) or no longer
     * the phone's ([localIds]: its recordings, and the Library's rows made from them) goes. The Library is the one of [current]:
     * it says nothing of somebody else's pictures.
     */
    fun prune(context: Context, sessions: Set<String>, localIds: Set<String>, current: Owner?) {
        val stored = prefs(context)
        val gone = stored.all.keys.filter { key ->
            when {
                key.startsWith("added:") -> key.removePrefix("added:") !in sessions
                key.startsWith("dismissed:") -> key.removePrefix("dismissed:") !in sessions
                key.startsWith(WANTED) -> key.removePrefix(WANTED).let { it !in localIds && isOf(current, context, it) }
                else -> false
            }
        }
        if (gone.isEmpty()) return
        val edit = stored.edit()
        gone.forEach { edit.remove(it) }
        edit.apply()
    }
}
