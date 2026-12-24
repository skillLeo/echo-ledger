package com.echoledger.mobile.net

import android.content.Context
import com.echoledger.mobile.EchoLedgerApp
import com.echoledger.mobile.data.UsageReport
import java.util.UUID
import java.util.concurrent.Executors
import java.util.concurrent.ScheduledExecutorService
import java.util.concurrent.ScheduledFuture
import java.util.concurrent.TimeUnit

/**
 * The usage of the live streams running now (API 2.0.0-bx). Every token request says the phone reports every grant it
 * is given (`reports_all`): a 0 ms report for one it never used, and a run a crash cut short once the app starts again.
 * The server charges a grant with no report at most 10 minutes, so a run is never left unreported:
 *
 * - a stream's report id is set when it starts ([start]), and its report as it would be sent now is saved at once and
 *   about every [EVERY_MS] while it runs ([StreamingCheckpoints]);
 * - its end queues the final report under that id and drops the checkpoint in one step ([Run.end]); a report no stream
 *   ran for (0 ms for a token never used) is queued the same way ([report]);
 * - the app's next start moves what is left into the queue ([recover]): a run a crash or a kill ended costs what it
 *   streamed up to its last checkpoint, and is never sent twice under two report ids.
 *
 * [queued] runs after each report reached the queue (the phone's: the usage worker starts). [ticks] runs the
 * checkpoints; null for a test, which saves them with [Run.checkpoint].
 */
class LiveUsage(
    private val store: StreamingCheckpoints,
    private val queued: () -> Unit = {},
    private val ticks: ScheduledExecutorService? = TICKS,
    private val everyMs: Long = EVERY_MS
) {
    /** The streams of this process not ended yet, by report id; under [UsageQueue.LOCK]. */
    private val running = HashMap<String, Run>()

    /**
     * One stream's usage while it runs: [current] makes its report as it would be sent now, under the report id it is
     * given. It is called away from the usage files' lock, so it may take its stream's own.
     */
    inner class Run internal constructor(val reportId: String, private val current: (String) -> UsageReport) {
        @Volatile internal var tick: ScheduledFuture<*>? = null

        /** Set once, under [UsageQueue.LOCK]: its final report is queued, and no checkpoint is saved after it. */
        @Volatile var ended = false
            private set

        /** Its report as it would be sent now. */
        fun now(): UsageReport = current(reportId).copy(reportId = reportId)

        /** Saves [now] as its checkpoint (also every [EVERY_MS] while it runs); nothing once it ended. */
        fun checkpoint() {
            val report = now()
            synchronized(UsageQueue.LOCK) { if (!ended) store.save(report) }
        }

        /**
         * The stream ended: [report] (its report as it is now, unless given) is queued under its report id and its
         * checkpoint dropped, in one step. Once: false when it had ended already.
         */
        fun end(report: UsageReport? = null): Boolean {
            val final = (report ?: now()).copy(reportId = reportId)
            synchronized(UsageQueue.LOCK) {
                if (ended) return false
                ended = true
                running.remove(reportId)
                store.finish(final)
            }
            tick?.cancel(false)
            queued()
            return true
        }
    }

    /** A stream starts: its first checkpoint is saved now, the next ones every [everyMs] until [Run.end]. */
    fun start(reportId: String = UUID.randomUUID().toString(), current: (String) -> UsageReport): Run {
        val run = Run(reportId, current)
        val first = run.now()
        synchronized(UsageQueue.LOCK) {
            running[reportId] = run
            runCatching { store.save(first) }
        }
        val tick = ticks?.scheduleWithFixedDelay({ runCatching { run.checkpoint() } }, everyMs, everyMs, TimeUnit.MILLISECONDS)
        run.tick = tick
        // Ended while its ticks were being set up: they stop here.
        if (run.ended) tick?.cancel(false)
        return run
    }

    /** A report no stream is running for (0 ms for a token no stream opened): queued at once, as a final report is. */
    fun report(report: UsageReport) {
        store.finish(report)
        queued()
    }

    /**
     * The app started: every checkpoint left (from a run a crash or a kill ended) goes into the queue as it was last
     * saved; a stream of this process that started meanwhile keeps its own. Returns the reports queued.
     */
    fun recover(): List<UsageReport> {
        val moved = synchronized(UsageQueue.LOCK) { store.recover(running.keys.toSet()) }
        if (moved.isNotEmpty()) queued()
        return moved
    }

    /** The report ids of the streams of this process not ended yet. */
    fun running(): Set<String> = synchronized(UsageQueue.LOCK) { running.keys.toSet() }

    companion object {
        /** How often a running stream's checkpoint is saved: a crash loses at most this much of its time. */
        const val EVERY_MS = 30_000L

        /** One thread for every checkpoint of the process, never keeping it alive. */
        internal val TICKS: ScheduledExecutorService by lazy {
            Executors.newSingleThreadScheduledExecutor { work -> Thread(work, "el-usage-checkpoints").apply { isDaemon = true } }
        }

        /** The phone's own, one for the app ([com.echoledger.mobile.AppGraph.liveUsage]). */
        fun of(context: Context): LiveUsage = (context.applicationContext as EchoLedgerApp).graph.liveUsage
    }
}
