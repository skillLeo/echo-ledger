package com.echoledger.mobile.madad.keeper

import android.app.ActivityManager
import android.app.ApplicationExitInfo
import android.content.Context
import android.os.Build
import android.util.Log
import com.echoledger.mobile.BuildConfig

/**
 * Whether the library may be used. A fault in its rules is caught, but not a full stack, no memory, or a fault in the
 * packer of the sound: those end the app, and the recording with it. So a mark lies on the phone while the library works.
 *
 * Is it still there at the next call, the app ended meanwhile. Was it a native crash, that call runs without the library;
 * a second one in the same version of the app, and it stays off until the app is updated. Before Android 11 nobody tells
 * why an app ended, and most ends are harmless (Android needs memory, the phone restarts): there only two in a row count.
 *
 * One for the whole app ([of]): a call that ends and the next one that begins can use the library at the same time.
 */
internal class LibraryMark(
    private val store: Store,
    private val version: Int,
    /** Whether the app ended in a native crash since then (time of day); null when this Android can't say. */
    private val crashedSince: (Long) -> Boolean?
) {
    /** What is kept: numbers, nothing about a call. */
    interface Store {
        fun read(): Kept

        /** Written before it returns: the app may be gone a moment later. */
        fun write(kept: Kept)
    }

    /** [sinceMs]: the library works since then (time of day), 0 when it does not. */
    data class Kept(val version: Int, val sinceMs: Long = 0, val crashes: Int = 0, val ends: Int = 0)

    /** The calls that use it at this moment. */
    private var calls = 0

    /** Asked once at the beginning of each call, before the library is loaded. On the call's own thread: it writes. */
    @Synchronized
    fun mayWork(nowMs: Long): Boolean {
        // The mark that lies there is this process's own.
        val may = calls > 0 || look(nowMs)
        if (may) calls++
        return may
    }

    private fun look(nowMs: Long): Boolean {
        val kept = store.read()
        // An update brings another library: it begins without a history.
        val now = if (kept.version == version) kept else Kept(version)
        if (now.sinceMs == 0L) return (now.crashes < MOST_CRASHES).also { if (it) begin(now, nowMs) }
        val ends = now.ends + 1
        val crashed = crashedSince(now.sinceMs) ?: (ends >= ENDS_WITHOUT_REASON)
        if (!crashed) {
            begin(now.copy(ends = ends), nowMs)
            return true
        }
        store.write(Kept(version, crashes = now.crashes + 1))
        return false
    }

    private fun begin(now: Kept, nowMs: Long) = store.write(now.copy(sinceMs = nowMs))

    /** A call that may is over, and the library went well: also the ends before it were not its fault. */
    @Synchronized
    fun done() {
        if (--calls > 0) return
        calls = 0
        val kept = store.read()
        store.write(kept.copy(sinceMs = 0, ends = 0))
    }

    companion object {
        const val MOST_CRASHES = 2
        const val ENDS_WITHOUT_REASON = 2
        private const val TAG = "LibraryMark"

        private var one: LibraryMark? = null

        @Synchronized
        fun of(context: Context): LibraryMark = one ?: context.applicationContext.let { app ->
            LibraryMark(Preferences(app), BuildConfig.VERSION_CODE) { sinceMs -> crashedSince(app, sinceMs) }.also { one = it }
        }

        /** Only the reason and the time are read: what else Android keeps about a crash can hold what was in memory. */
        private fun crashedSince(context: Context, sinceMs: Long): Boolean? {
            if (Build.VERSION.SDK_INT < Build.VERSION_CODES.R) return null
            return runCatching {
                context.getSystemService(ActivityManager::class.java)
                    .getHistoricalProcessExitReasons(null, 0, 0)
                    .any {
                        it.reason == ApplicationExitInfo.REASON_CRASH_NATIVE && it.timestamp >= sinceMs &&
                            it.processName == context.packageName
                    }
            }.onFailure { Log.w(TAG, "why the app ended is not known", it) }.getOrNull()
        }
    }

    private class Preferences(context: Context) : Store {
        private val kept = context.getSharedPreferences("madad_library", Context.MODE_PRIVATE)

        override fun read() = Kept(kept.getInt("version", 0), kept.getLong("since", 0), kept.getInt("crashes", 0), kept.getInt("ends", 0))

        @Suppress("ApplySharedPref") // apply() writes later, and a crash would come first
        override fun write(kept: Kept) {
            this.kept.edit().putInt("version", kept.version).putLong("since", kept.sinceMs)
                .putInt("crashes", kept.crashes).putInt("ends", kept.ends).commit()
        }
    }
}
