package com.echoledger.mobile.calls

import android.content.Context
import android.net.Uri

/** A picture from a call: [timeMs] when it was taken (the wall clock), [offsetMs] from the recording's start. */
data class CallShot(val uri: Uri, val timeMs: Long, val offsetMs: Long)

/** A recording's own pictures (the pill's 📷), in time order; empty when there are none. They need no photo access. */
fun interface CallShots {
    fun forRecording(id: String): List<CallShot>
}

/**
 * Which pictures belong to a call (MOM-03): those taken while it was recorded and the moment it ended, each moment once,
 * placed at its time in the recording. Never the minute after, when a banking app or a code is on the screen.
 */
object CallScreenshots {
    /** A screenshot up to this long after the end is the one taken as the call ended: it belongs to the call. */
    const val END_GRACE_MS = 2_000L

    /** A picture picked by hand is never placed later than this after the end (the server's limit). */
    const val LATE_MS = 60_000L

    /** Two pictures this close together are one moment (our 📷 and the phone's own screenshot of the same screen). */
    private const val SAME_MOMENT_MS = 1_000L

    /** A recording's start as the phone ("…Z") or the server ("…+00:00") writes it, in milliseconds; null if unreadable. */
    fun epochMs(iso: String?): Long? = iso?.let {
        runCatching { java.time.OffsetDateTime.parse(it).toInstant().toEpochMilli() }.getOrNull()
            ?: runCatching { java.time.Instant.parse(it).toEpochMilli() }.getOrNull()
    }

    /**
     * When a call's pictures were taken: from its start to its end and [END_GRACE_MS] more, but never into the next
     * recording ([nextStartMs], a call back to back with this one), whose pictures are its own.
     */
    fun window(startMs: Long, durationMs: Long, nextStartMs: Long? = null): LongRange {
        val end = startMs + durationMs.coerceAtLeast(0) + END_GRACE_MS
        return startMs..(nextStartMs?.takeIf { it > startMs }?.let { minOf(end, it - 1) } ?: end)
    }

    /** Of [taken] (a picture and when it was taken), those of the call that began at [startMs], in time order. */
    fun during(startMs: Long, durationMs: Long, taken: List<Pair<Uri, Long>>, nextStartMs: Long? = null): List<CallShot> {
        val window = window(startMs, durationMs, nextStartMs)
        return taken.filter { it.second in window }
            .distinctBy { it.first }
            .sortedBy { it.second }
            .map { (uri, at) -> CallShot(uri, at, at - startMs) }
    }

    /**
     * [ours] (the recording's own) and the phone's [screenshots] together, in time order: a screenshot within a second of
     * one of ours is the same moment and goes; pictures already [added] (their addresses) go too.
     */
    fun merge(ours: List<CallShot>, screenshots: List<CallShot>, added: Set<String>): List<CallShot> {
        val theirs = screenshots.filter { s -> ours.none { kotlin.math.abs(it.timeMs - s.timeMs) < SAME_MOMENT_MS } }
        return (ours + theirs).filter { it.uri.toString() !in added }.distinctBy { it.uri }.sortedBy { it.timeMs }
    }

    /**
     * A picture picked by hand: at its time in the recording when it was taken during the call, else at [elseMs] (the
     * start when it has no time or was taken another day); never before the start or past the minute after the end.
     */
    fun place(startMs: Long, durationMs: Long, takenMs: Long?, elseMs: Long = 0): Long {
        val last = durationMs.coerceAtLeast(0) + LATE_MS
        val at = takenMs?.let { it - startMs }?.takeIf { it in 0..last } ?: elseMs
        return at.coerceIn(0, last)
    }
}

/**
 * Where a call's pictures come from: the recording's own (the pill's 📷 store, once it keeps them) and the phone's
 * screenshots, when the person has given photo access. Tests put fakes here.
 */
object CallPictures {
    @Volatile
    var ours: CallShots = CallShots { emptyList() }

    @Volatile
    var screenshots: (Context, LongRange) -> List<Pair<Uri, Long>> = SystemScreenshots::taken

    @Volatile
    var access: (Context) -> SystemScreenshots.Access = SystemScreenshots::access

    /** When the next recording after one that began at the given time started (this phone's and the Library's), if any. */
    @Volatile
    var nextStart: (Context, Long) -> Long? = ::nextRecordingStart

    private fun nextRecordingStart(context: Context, startMs: Long): Long? {
        val graph = (context.applicationContext as? com.echoledger.mobile.EchoLedgerApp)?.graph ?: return null
        val here = runCatching { graph.recordings.all().map { it.startedAt } }.getOrDefault(emptyList())
        val there = graph.library.items.value.map { it.startedAt }
        // The same call's own copies (here and on the server) start within a moment of it; another call starts later.
        return (here + there).mapNotNull { CallScreenshots.epochMs(it) }.filter { it > startMs + SAME_CALL_MS }.minOrNull()
    }

    /** Starts this close to a call's are that call's own copies, not the next recording. */
    private const val SAME_CALL_MS = 1_000L

    /**
     * The pictures of the call recorded as [recordingId] (the phone's own id for it; null if it was not recorded here),
     * which began at [startMs]: ours, and the phone's screenshots when it may read them; less those already [added].
     */
    fun of(context: Context, recordingId: String?, startMs: Long, durationMs: Long, added: Set<String> = emptySet()): List<CallShot> {
        val own = recordingId?.let { id -> runCatching { ours.forRecording(id) }.getOrDefault(emptyList()) }.orEmpty()
        val phone = if (access(context) == SystemScreenshots.Access.NONE) {
            emptyList()
        } else {
            val next = runCatching { nextStart(context, startMs) }.getOrNull()
            val window = CallScreenshots.window(startMs, durationMs, next)
            val taken = runCatching { screenshots(context, window) }.getOrDefault(emptyList())
            CallScreenshots.during(startMs, durationMs, taken, next)
        }
        return CallScreenshots.merge(own, phone, added)
    }
}
