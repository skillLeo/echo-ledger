package com.echoledger.mobile.calls

import android.content.Context

/**
 * Recordings the Library says one more line about, by the phone's own id for them, which the server knows them by too
 * once they are sent (the newest [LIMIT] only). Each kind has its own small file, [name].
 */
abstract class RecordingMarks(private val name: String) {
    private fun prefs(context: Context) = context.applicationContext.getSharedPreferences(name, Context.MODE_PRIVATE)

    private fun ids(context: Context): List<String> = prefs(context).getString(IDS, null)?.split(',')?.filter { it.isNotBlank() }.orEmpty()

    @Synchronized
    fun mark(context: Context, id: String) {
        val now = (ids(context) - id + id).takeLast(LIMIT)
        prefs(context).edit().putString(IDS, now.joinToString(",")).apply()
    }

    /** Whether the recording with any of [ids] (its local or server id) is marked. */
    fun has(context: Context, vararg ids: String?): Boolean {
        val saved = ids(context).toSet()
        return ids.any { it != null && it in saved }
    }

    @Synchronized
    fun clear(context: Context) {
        prefs(context).edit().clear().apply()
    }

    private companion object {
        const val IDS = "ids"
        const val LIMIT = 200
    }
}

/**
 * The calls kept as audio only because quiet hours or Do Not Disturb were on when they ended (the call-choice plan,
 * 2.0.5): no card was shown, so the Library says "Saved as audio during quiet hours" on them.
 */
object QuietSaved : RecordingMarks("quiet_saved")

/**
 * The recordings EchoLedger was closed in (a crash, Android, an empty battery): what was recorded until then was saved at
 * its next start ([com.echoledger.mobile.recording.UnfinishedRecordings]), and they say so.
 */
object SavedAfterClose : RecordingMarks("saved_after_close")
