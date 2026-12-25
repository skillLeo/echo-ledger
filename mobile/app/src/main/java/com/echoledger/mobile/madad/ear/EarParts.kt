package com.echoledger.mobile.madad.ear

import android.util.Log
import com.echoledger.mobile.data.SttTokenResponse
import com.echoledger.mobile.data.UsageReport
import com.echoledger.mobile.net.LiveUsage
import com.echoledger.mobile.net.SttCapacity
import com.echoledger.mobile.net.SttEvent
import java.time.Instant
import java.util.concurrent.ScheduledThreadPoolExecutor
import java.util.concurrent.ThreadPoolExecutor
import java.util.concurrent.TimeUnit

/** One stream of an engine for one side of the call. */
internal interface EarStream {
    fun start()

    /** 16 kHz, 16 bit, one channel. Never waits. */
    fun send(pcm: ByteArray)

    /** The engine still says its last words, then the stream ends. */
    fun stop()

    /** It takes no more sound, and gives back what it has not sent. */
    fun handOver(): ByteArray

    /** Sound that goes before everything else it was given. */
    fun carry(pcm: ByteArray)

    /** So much of its first sound it let go because the engine did not take it in time, in ms: the engine never heard that. */
    fun lostMs(): Long

    fun opened(): Boolean

    fun streamedMs(): Long

    /** What it says, from any thread. */
    interface Listener {
        /** A message of the engine, as it came. */
        fun message(raw: String)

        /** What today's captions make of that message. */
        fun event(event: SttEvent)

        /** It ended, and nobody had stopped it. */
        fun ended(how: SttCapacity.End)
    }
}

/** The door of the call's record. Both take what comes at once and in its order (`KeptCall.heard`, `KeptCall.app`). */
internal interface EarDoor {
    fun heard(line: Long, input: String)

    fun app(input: String)
}

/** The captions of today, which hear the same streams. Called on the ear's thread. */
internal interface EarCaptions {
    /** [event] with its times on the recording's clock. */
    fun event(side: EarSide, event: SttEvent)

    /** What the captions say while nothing hears; null: they are live. */
    fun shown(what: SttCapacity.Shown?)
}

/** What the [streams] of a ticket have used until now: the longest of them took [streamedMs]. */
internal class EarUse(val streams: Int, val streamedMs: Long)

/** What the streams cost. Each ticket has one report, and until that comes the server keeps the places of its streams. */
internal interface EarUsage {
    /**
     * The streams of [token] open now. [use]: what they have used so far. What it gives is called once, when all of them
     * have ended.
     */
    fun opened(token: SttTokenResponse, use: () -> EarUse): () -> Unit

    /** Nobody opened a stream with [token]. */
    fun unused(token: SttTokenResponse)
}

/** The reports of today's captions ([LiveUsage]): they outlive a crash, and count under the ticket's own grant. */
internal class ReportedUsage(private val live: LiveUsage, private val session: () -> String?) : EarUsage {
    override fun opened(token: SttTokenResponse, use: () -> EarUse): () -> Unit {
        val run = live.start { id -> report(id, token, use()) }
        return { run.end() }
    }

    override fun unused(token: SttTokenResponse) {
        // Without a grant and without a stream the server has nothing to close.
        if (token.grantId == null && !EarTickets.usable(token)) return
        live.report(report(java.util.UUID.randomUUID().toString(), token, EarUse(token.grants.size, 0)))
    }

    private fun report(id: String, token: SttTokenResponse, use: EarUse) = UsageReport(
        reportId = id,
        useCase = "live_captions",
        provider = token.provider ?: "assemblyai",
        sessionId = session(),
        streamedMs = use.streamedMs.coerceIn(0, DAY_MS),
        channels = use.streams.coerceIn(1, 2),
        endedAt = Instant.now().toString(),
        grantId = token.grantId,
        account = token.account
    )

    private companion object {
        const val DAY_MS = 86_400_000L
    }
}

/** The ear's own thread: everything that happens to it, one after the other. */
internal interface EarThread {
    fun run(work: () -> Unit)

    /** At this time of the steady clock, or a little later. */
    fun at(steadyMs: Long, work: () -> Unit)

    fun close()
}

internal class OwnThread(private val steadyMs: () -> Long) : EarThread {
    private val threads = ScheduledThreadPoolExecutor(
        1,
        // The computer's has as much; a thread made without a size gets about 1 MB.
        { work -> Thread(null, work, "madad-ear", STACK_BYTES).apply { isDaemon = true } },
        // A stream may still say something when the ear has gone.
        ThreadPoolExecutor.DiscardPolicy()
    ).apply { executeExistingDelayedTasksAfterShutdownPolicy = false }

    override fun run(work: () -> Unit) = threads.execute { safely(work) }

    override fun at(steadyMs: Long, work: () -> Unit) {
        threads.schedule({ safely(work) }, (steadyMs - steadyMs()).coerceAtLeast(0), TimeUnit.MILLISECONDS)
    }

    override fun close() = threads.shutdown()

    /** Never the app's end. Only the kind is said: the text could hold what people said. */
    private fun safely(work: () -> Unit) = try {
        work()
    } catch (fault: Exception) {
        Log.e("FirstEar", "a step of the ear failed: ${fault.javaClass.simpleName}")
        Unit
    }

    private companion object {
        const val STACK_BYTES = 2L * 1024 * 1024
    }
}
