package com.echoledger.mobile.madad.ear

import com.echoledger.mobile.data.Grant
import com.echoledger.mobile.data.SttTokenResponse
import com.echoledger.mobile.net.SttCapacity
import com.echoledger.mobile.net.SttEvent

/** The ear's thread on a clock that only a test moves. */
internal class TestThread : EarThread {
    private class Due(val ms: Long, val number: Int, val work: () -> Unit)

    var nowMs = 5_000_000L
        private set
    private val waiting = mutableListOf<Due>()
    private var number = 0
    private var busy = false
    var closed = false

    override fun run(work: () -> Unit) = at(nowMs, work)

    override fun at(steadyMs: Long, work: () -> Unit) {
        if (closed) return
        waiting += Due(maxOf(steadyMs, nowMs), number++, work)
        if (!busy) upTo(nowMs)
    }

    override fun close() {
        closed = true
        waiting.clear()
    }

    /** [ms] pass. */
    fun pass(ms: Long) = upTo(nowMs + ms)

    private fun upTo(ms: Long) {
        busy = true
        while (true) {
            val next = waiting.filter { it.ms <= ms }.minWithOrNull(compareBy({ it.ms }, { it.number })) ?: break
            waiting -= next
            nowMs = maxOf(nowMs, next.ms)
            next.work()
        }
        nowMs = ms
        busy = false
    }
}

/** A stream of an engine that a test speaks for. */
internal class TestStream(val grant: Grant, private val listener: EarStream.Listener) : EarStream {
    val side = EarSide.of(grant.channel)
    val got = mutableListOf<Byte>()
    var started = false
    var stopped = false
    var getsThrough = true

    /** The newest sound it has not sent. */
    var unsent = 0
    var threwAwayMs = 0L

    override fun start() {
        started = true
    }

    override fun send(pcm: ByteArray) {
        check(!stopped) { "sound for a stream that was stopped" }
        got += pcm.toList()
    }

    override fun stop() {
        stopped = true
    }

    override fun handOver(): ByteArray {
        val rest = got.takeLast(unsent).toByteArray()
        repeat(unsent) { got.removeAt(got.size - 1) }
        return rest
    }

    override fun carry(pcm: ByteArray) {
        got.addAll(0, pcm.toList())
    }

    override fun lostMs(): Long = threwAwayMs

    override fun opened(): Boolean = started && getsThrough

    override fun streamedMs(): Long = if (opened()) got.size / 32L else 0

    fun begins() = listener.event(SttEvent.Started)

    fun says(message: String) = listener.message(message)

    fun captions(event: SttEvent) = listener.event(event)

    fun finishes() = listener.event(SttEvent.Terminated)

    fun breaks(how: SttCapacity.End = SttCapacity.End.Dropped) = listener.ended(how)
}

/** Writes down what it was asked, and makes one line of each message. */
internal class TestRules : EarRules {
    val asked = mutableListOf<String>()
    var line = 0L
    var closed = false
    var dueMs: Long? = null

    private fun told(what: String, vararg told: Told): EarAnswer {
        asked += what
        return EarAnswer(told.toList(), dueMs)
    }

    /** What it was asked, without how loud it was. */
    fun steps(): List<String> = asked.filter { !it.startsWith("level") }

    override fun names(at: EarTime, input: String) = told("names $input")

    override fun loudspeaker(at: EarTime, on: Boolean) = told("loudspeaker $on")

    override fun level(at: EarTime, side: EarSide, rms: Float) = told("level $side")

    override fun start(at: EarTime) = told("start")

    override fun opened(at: EarTime, side: EarSide, run: Long, protocol: String) = told("opened $side $run $protocol")

    override fun heard(at: EarTime, side: EarSide, run: Long, baseMs: Long, message: String) =
        told("heard $side $run from $baseMs: $message", Told.Words(++line, "$side: $message"))

    override fun moved(at: EarTime, side: EarSide, from: Long, to: Long) = told("moved $side $from to $to")

    override fun ended(at: EarTime, side: EarSide, run: Long, lost: Boolean): EarAnswer {
        val step = "ended $side $run" + if (lost) " lost" else ""
        return if (lost) told(step, Told.App("$side is gone")) else told(step)
    }

    override fun tick(at: EarTime): EarAnswer {
        dueMs = null
        return told("tick")
    }

    override fun close() {
        closed = true
    }
}

/** Streams for a call: a ticket as the server gives it. */
internal fun ticket(
    grantId: String?,
    sides: List<String> = listOf("me", "client"),
    seconds: Long? = 900,
    protocol: String = SttCapacity.SONIOX_HEADER,
    mode: String = "cloud"
) = SttTokenResponse(
    provider = "soniox",
    mode = mode,
    grants = sides.map { Grant(channel = it, transport = "websocket", protocol = protocol, maxSessionSeconds = seconds) },
    grantId = grantId
)
