package com.echoledger.mobile.recording

import android.content.Context
import android.media.AudioManager
import android.provider.Settings
import com.echoledger.mobile.core.SourceApp

/**
 * The call whose recording the person stopped or deleted while it went on (BW-165). Until that call has ended nothing
 * that starts by itself records it again: not the backup start, and no second report of the same call (another call that
 * rings in between, a capture helper or an app that was started again). A new call is recorded as always.
 *
 * Kept on the phone (the call's app only, no name or number), so it also holds when Android closed the app meanwhile.
 */
object StoppedCall {
    /** [app]: the call's app ([SourceApp.wire]); [quietSinceMs]: since when the phone has been in no call at all. */
    data class Mark(val app: String, val quietSinceMs: Long? = null)

    /** A phone without a call for less than this is still in the same one: calls drop out of the audio mode for a moment. */
    const val SAME_CALL_MS = 2_000L

    /**
     * [mark] after a look at the phone's audio [mode]; null once its call has ended. A phone that only rings has not ended
     * it: a second call that comes in takes the audio mode from the one going on, and gives it back.
     */
    fun look(mark: Mark, mode: Int, nowMs: Long): Mark? {
        val quiet = mark.quietSinceMs
        return when {
            quiet != null && nowMs - quiet >= SAME_CALL_MS -> null
            mode != AudioManager.MODE_NORMAL -> mark.copy(quietSinceMs = null)
            else -> mark.copy(quietSinceMs = quiet ?: nowMs)
        }
    }

    /** Whether a call in [app] is the one of [mark]: the same app, its twin, or an app nobody can name. */
    fun same(mark: Mark, app: SourceApp): Boolean {
        val stopped = SourceApp.from(mark.app)
        return stopped == app || (stopped in TWINS && app in TWINS) || stopped == SourceApp.OTHER || app == SourceApp.OTHER
    }

    /** One call can be reported as either of them (CallNotices.twinOf). */
    private val TWINS = setOf(SourceApp.WHATSAPP, SourceApp.WHATSAPP_BUSINESS)

    // ---- on the phone -----------------------------------------------------------------------------------------------

    private const val PREFS = "stopped_call"
    private const val APP = "app"
    private const val BOOT = "boot"
    private const val AT = "at"

    /**
     * How long the mark outlives the app's process. Nobody saw that call's end while the app was closed, so after this a
     * call is taken for a new one: one that is lost without a word is worse than the rest of a very long one recorded.
     */
    const val KEPT_MS = 4 * 60 * 60_000L

    private fun prefs(context: Context) = context.applicationContext.getSharedPreferences(PREFS, Context.MODE_PRIVATE)

    /** Counts the phone's starts: no call goes on over one. */
    private fun boot(context: Context): Int = Settings.Global.getInt(context.contentResolver, Settings.Global.BOOT_COUNT, 0)

    fun keep(context: Context, app: String, nowMs: Long = System.currentTimeMillis()) {
        prefs(context).edit().putString(APP, app).putInt(BOOT, boot(context)).putLong(AT, nowMs).apply()
    }

    /** What the last process knew, for the one after it. */
    fun kept(context: Context, nowMs: Long = System.currentTimeMillis()): Mark? {
        val app = prefs(context).getString(APP, null) ?: return null
        val recent = nowMs - prefs(context).getLong(AT, 0) in 0 until KEPT_MS
        return Mark(app).takeIf { recent && prefs(context).getInt(BOOT, -1) == boot(context) }
    }

    fun over(context: Context) {
        prefs(context).edit().clear().apply()
    }
}
