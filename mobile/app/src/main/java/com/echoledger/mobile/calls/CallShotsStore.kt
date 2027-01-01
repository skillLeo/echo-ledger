package com.echoledger.mobile.calls

import android.content.Context

/**
 * What the phone remembers about a call's pictures (MOM-03): whether photo access was asked for (once, on a call's
 * page), the pictures already added to each recording, the line put away on a recording, and the calls whose pictures
 * the after-call notification's Add asked for (added once the recording is on the server).
 */
object CallShotsStore {
    private const val FILE = "call_shots"
    private const val ASKED = "asked"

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
     * those go: a picture taken after the tap was never shown to the person.
     */
    data class Wanted(val startMs: Long, val durationMs: Long, val shots: List<CallShot>)

    fun want(context: Context, localId: String, startMs: Long, durationMs: Long, shots: List<CallShot>) {
        // One line for the call, then one a picture: when it was taken, its place in the recording, its address.
        val lines = listOf("$startMs,$durationMs") + shots.map { "${it.timeMs},${it.offsetMs},${it.uri}" }
        prefs(context).edit().putString("wanted:$localId", lines.joinToString("\n")).apply()
    }

    fun wanted(context: Context, localId: String): Wanted? {
        val lines = prefs(context).getString("wanted:$localId", null)?.split('\n') ?: return null
        val (start, length) = lines.first().split(',').mapNotNull { it.toLongOrNull() }.takeIf { it.size == 2 } ?: return null
        val shots = lines.drop(1).mapNotNull { line ->
            val parts = line.split(',', limit = 3)
            val at = parts.getOrNull(0)?.toLongOrNull()
            val offset = parts.getOrNull(1)?.toLongOrNull()
            val uri = parts.getOrNull(2)?.takeIf { it.isNotEmpty() }
            if (at == null || offset == null || uri == null) null else CallShot(android.net.Uri.parse(uri), at, offset)
        }
        return Wanted(start, length, shots)
    }

    fun done(context: Context, localId: String) = prefs(context).edit().remove("wanted:$localId").apply()

    /**
     * A call gone for good: [localId]'s Add (a call deleted on the phone), and [sessionId]'s added pictures and put-away
     * line (a recording erased from the bin). Kept while it can still come back, so a restored one is never sent twice.
     */
    fun forget(context: Context, localId: String?, sessionId: String?) {
        if (localId == null && sessionId == null) return
        val edit = prefs(context).edit()
        localId?.let { edit.remove("wanted:$it") }
        sessionId?.let {
            edit.remove("added:$it")
            edit.remove("dismissed:$it")
        }
        edit.apply()
    }

    /**
     * Signed out: what was kept about the account's recordings goes (whether photo access was asked stays the phone's), but for
     * the pictures picked for a recording that still waits on this phone ([waiting]): they go up with it, once its person is
     * back.
     */
    fun clearAccount(context: Context, waiting: Set<String>) {
        val stored = prefs(context)
        val edit = stored.edit()
        stored.all.keys.filter { it != ASKED && it.removePrefix("wanted:") !in waiting }.forEach { edit.remove(it) }
        edit.apply()
    }

    /**
     * After a sync: what was kept for recordings no longer in the Library ([sessions], the bin's included) or no longer
     * the phone's ([localIds]: its recordings, and the Library's rows made from them) goes.
     */
    fun prune(context: Context, sessions: Set<String>, localIds: Set<String>) {
        val stored = prefs(context)
        val gone = stored.all.keys.filter { key ->
            when {
                key.startsWith("added:") -> key.removePrefix("added:") !in sessions
                key.startsWith("dismissed:") -> key.removePrefix("dismissed:") !in sessions
                key.startsWith("wanted:") -> key.removePrefix("wanted:") !in localIds
                else -> false
            }
        }
        if (gone.isEmpty()) return
        val edit = stored.edit()
        gone.forEach { edit.remove(it) }
        edit.apply()
    }
}
