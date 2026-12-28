package com.echoledger.mobile.madad.ear

import android.os.SystemClock
import android.util.Log
import com.echoledger.mobile.data.Grant
import com.echoledger.mobile.data.SttTokenResponse
import com.echoledger.mobile.net.SttCapacity
import com.echoledger.mobile.net.SttEvent
import com.echoledger.mobile.net.SttStreamer
import java.io.ByteArrayOutputStream
import java.util.EnumMap
import java.util.concurrent.atomic.AtomicLong
import kotlin.math.sqrt
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.launch

/**
 * The first ear of one recorded call: one stream for each side, and what they say goes into the call's record, in its
 * order and on the recording's clock. The captions of today hear the same streams ([captions]).
 *
 * What the words mean is not decided here but in the library ([EarRules]). Here is everything around it:
 *
 * - **The ticket** ([EarTickets]): with a translation when the call has one, else as today's captions.
 * - **The hand-over.** A ticket lasts a quarter of an hour. [ASK_BEFORE_MS] before its end the next streams open beside the
 *   old ones, and each side's sound moves in a pause between two words, at the latest [MOVE_BEFORE_MS] before the end.
 *   Every piece of sound goes to exactly one stream, and the old one still says its last words.
 * - **A break of the network.** The sound of the last [KEPT_SOUND_MS] waits for the next streams, so a short break costs no
 *   word. When they start is decided as for today's captions ([SttCapacity.Plan]).
 * - **The clock.** An engine counts from the first sound it got, so each stream remembers where in the recording that was.
 *
 * It only listens: nobody who gives it something ever waits. Everything happens on one thread, in the order it came.
 */
internal class FirstEar(
    /** The call has one track with all voices: every line is `both`. */
    private val everybody: Boolean,
    /** Made on the ear's thread. Null without the library: then the captions go on, and the record gets no words. */
    makeRules: () -> EarRules?,
    private val door: EarDoor,
    private val tickets: EarTickets,
    private val open: (Grant, EarStream.Listener) -> EarStream,
    private val usage: EarUsage,
    private val captions: EarCaptions,
    /** Where the recording is, in ms. */
    private val recordedMs: () -> Long,
    /** Where the server is asked. */
    private val scope: CoroutineScope,
    private val steadyMs: () -> Long = SystemClock::elapsedRealtime,
    private val thread: EarThread = OwnThread(steadyMs),
    private val plan: SttCapacity.Plan = SttCapacity.Plan(steadyMs),
    /** No engine had room for this call's streams: its sound waits as long as the captions' does. */
    private val noRoom: () -> Boolean = { false }
) {
    /** One stream, from its opening until its last word. */
    private inner class Hearing(val run: Run, val side: EarSide, val grant: Grant) : EarStream.Listener {
        val stream = open(grant, this)

        /** Where in the recording its first sound was. */
        var baseMs: Long? = null

        /** Sound of its side that never got as far as the stream. */
        var missedMs = 0L
        var started = false

        /** The sound of its side goes to the next stream; it says its last words. */
        var movedOn = false

        /** It was stopped because the connection broke: nothing hears its side now. */
        var lost = false
        var stopped = false
        var over = false

        fun beginsMs(at: EarTime): Long = (baseMs ?: at.recMs) + stream.lostMs() + missedMs

        override fun message(raw: String) {
            val at = time()
            thread.run { if (!over) give { it.heard(at, side, run.number, beginsMs(at), raw) } }
        }

        override fun event(event: SttEvent) = thread.run { if (!over) said(this, event) }

        override fun ended(how: SttCapacity.End) = thread.run { if (!over) endedByItself(this, how) }
    }

    /** The streams of one ticket. */
    private inner class Run(val number: Long, token: SttTokenResponse) {
        val streams: Map<EarSide, Hearing> = token.grants.filter { it.protocol in SttCapacity.STREAMS }
            .associate { grant -> EarSide.of(grant.channel).let { it to Hearing(this, it, grant) } }

        /** When its first stream ends by itself; null: never, or so soon that a hand-over is not worth it. */
        val endsMs: Long? = token.grants.mapNotNull { it.maxSessionSeconds?.takeIf { limit -> limit > 0 }?.times(1_000) }.minOrNull()
            ?.takeIf { it >= SHORTEST_MS }?.plus(steadyMs())

        /** At the latest then the sound moves here. */
        var moveByMs = Long.MAX_VALUE
        val started: Boolean get() = streams.values.all { it.started }
        val over: Boolean get() = streams.values.all { it.over }
        val report = usage.opened(token) {
            // A stream that never got through costs nothing, as on the computer. With none of them the ticket ends at 0 ms.
            val opened = streams.values.map { it.stream }.filter { it.opened() }
            EarUse(if (opened.isEmpty()) streams.size else opened.size, opened.maxOfOrNull { it.streamedMs() } ?: 0)
        }
    }

    /** Sound that no stream took yet, and where in the recording it begins. */
    private class Kept(val fromMs: Long, val pcm: ByteArray)

    /**
     * The newest [KEPT_SOUND_MS] of a side (a minute once [noRoom]) while nobody hears it, piece by piece: one comes fifty
     * times a second.
     */
    private inner class Waiting {
        private val pieces = ArrayDeque<ByteArray>()
        private var fromMs = 0L
        private var bytes = 0

        fun add(new: Kept) {
            val hole = new.fromMs - (fromMs + bytes / BYTES_PER_MS)
            if (hole >= keptMs()) {
                pieces.clear()
                bytes = 0
            }
            if (pieces.isEmpty()) {
                fromMs = new.fromMs
            } else if (hole >= SLICE_MS) {
                // Silence takes its place: what was said before it stays, and what comes after it keeps its time.
                put(ByteArray(hole.toInt() * BYTES_PER_MS))
            }
            put(new.pcm)
            while (bytes > keptMs() * BYTES_PER_MS) {
                val gone = pieces.removeFirst().size
                bytes -= gone
                fromMs += gone / BYTES_PER_MS
            }
        }

        /** What a stream left behind comes as one long piece: only its oldest part gives way. */
        private fun put(pcm: ByteArray) {
            for (at in pcm.indices step SLICE_BYTES) pieces += pcm.copyOfRange(at, minOf(at + SLICE_BYTES, pcm.size))
            bytes += pcm.size
        }

        private fun keptMs() = if (noRoom()) SttStreamer.WAITING_MS else KEPT_SOUND_MS

        fun whole(): Kept {
            val all = ByteArrayOutputStream(bytes)
            pieces.forEach(all::write)
            return Kept(fromMs, all.toByteArray())
        }
    }

    // Everything from here on belongs to the ear's thread.
    private val made = lazy(LazyThreadSafetyMode.NONE) {
        try {
            makeRules()
        } catch (missing: LinkageError) {
            null
        }
    }
    private var on = false
    private var closing = false
    private var runs = 0L

    /** What was asked for before this number is wanted by nobody. */
    private var asked = 0
    private var current: Run? = null
    private var next: Run? = null

    /** The streams that have not said their last word, also of earlier runs. */
    private val alive = mutableListOf<Hearing>()

    /** Which stream gets the sound of a side. */
    private val hears = EnumMap<EarSide, Hearing>(EarSide::class.java)
    private val kept = EnumMap<EarSide, Waiting>(EarSide::class.java)

    /** Where the sound of a side has got to, and how long nobody has spoken there. */
    private val soundToMs = EnumMap<EarSide, Long>(EarSide::class.java)
    private val quietMs = EnumMap<EarSide, Long>(EarSide::class.java)

    /** How many answers of the server are on their way, and whether the ear is gone but for them. */
    private var answers = 0
    private var gone = false

    /** What waits for the last words of all streams. */
    private var afterLastWords: (() -> Unit)? = null
    private var dueMs: Long? = null
    private var tickAtMs = Long.MAX_VALUE

    @Volatile
    private var forgotten = false

    /** Sound on its way to the ear's thread, in bytes. */
    private val onItsWay = AtomicLong()

    /** Sound of each side that was let go because too much was on its way, in bytes. */
    private val letGo = EarSide.entries.associateWith { AtomicLong() }

    /** The streams start. Also again after [stop], and after the server had none to give. */
    fun start() = thread.run {
        if (on || closing) return@run
        on = true
        // The streams from before may still say their last words, and those belong to their own lines.
        afterLastWords { if (on) begin() }
    }

    /** The captions are switched off: the streams end. The ear stays, and its lines keep their numbers. */
    fun stop() = thread.run { quiet() }

    /** The recording ended. The last words still come; then the ear goes. */
    fun close() = thread.run {
        quiet()
        closing = true
        afterLastWords { gone() }
    }

    /** The recording was deleted: nothing more goes into the record. */
    fun forget() {
        forgotten = true
        close()
    }

    /** [pcm] of [side] (16 kHz, 16 bit), whose first sample stands [startMs] into the recording. */
    fun sound(side: EarSide, pcm: ByteArray, startMs: Long) {
        if (pcm.isEmpty()) return
        // A thread that hangs must not fill the phone's memory.
        if (onItsWay.get() > MOST_SOUND_BYTES) {
            letGo.getValue(side).addAndGet(pcm.size.toLong())
            return
        }
        val at = EarTime(steadyMs(), startMs)
        onItsWay.addAndGet(pcm.size.toLong())
        thread.run {
            onItsWay.addAndGet(-pcm.size.toLong())
            if (on) take(side, pcm, at)
        }
    }

    /** The names of the call (`{"in":"names","data":[…]}`), the same input the record gets. */
    fun names(input: String) = thread.run { give { it.names(time(), input) } }

    /** The call is on the phone's loudspeaker from now on, or no more: a headset came or went. */
    fun loudspeaker(on: Boolean) = thread.run { give { it.loudspeaker(time(), on) } }

    private fun time() = EarTime(steadyMs(), recordedMs())

    // ---- the streams

    /**
     * What came of asking for streams. Without a [token]: [againMs] is null when somebody said no, else when to ask again at
     * the soonest. [turnedOff]: the ones that are open have to end now ([EarTickets.turnedOff]).
     */
    private class Answer(val token: SttTokenResponse?, val againMs: Long?, val turnedOff: Boolean)

    private fun ask(then: (Answer) -> Unit) {
        val secondEngine = plan.fallback()
        val refusedBy = plan.refused()
        answers++
        scope.launch {
            val asked = runCatching { tickets.ask(everybody, secondEngine, refusedBy) }
            val answer = Answer(asked.getOrNull(), (asked.exceptionOrNull() as? EarTickets.NotNow)?.againMs, tickets.turnedOff)
            thread.run {
                answers--
                then(answer)
                if (gone && answers == 0) thread.close()
            }
        }
    }

    /** Opens the streams of [token]; null when nobody wants them or this phone can't open them. */
    private fun opened(token: SttTokenResponse?, wanted: Boolean): Run? {
        if (token == null) return null
        if (!wanted || !EarTickets.usable(token)) {
            usage.unused(token)
            return null
        }
        val run = Run(runs++, token)
        for (one in run.streams.values) {
            alive += one
            give { it.opened(time(), one.side, run.number, one.grant.protocol.orEmpty()) }
        }
        plan.granted(token.provider, token.otherEngine, token.fallsBack)
        return run
    }

    private fun begin() {
        val mine = ++asked
        ask { answer ->
            val wanted = on && mine == asked
            if (wanted && answer.token != null) give { it.start(time()) }
            val run = opened(answer.token, wanted)
            if (run != null) {
                plan.opened(run.number.toInt(), run.streams.size)
                for (one in run.streams.values) takesSound(one, kept.remove(one.side)?.whole())
                leads(run)
                run.streams.values.forEach { it.stream.start() }
            } else if (wanted) {
                withoutStreams(answer.againMs)
            }
        }
    }

    private fun withoutStreams(againMs: Long?) = if (againMs == null) nobodyHears() else later(againMs)

    /** Nobody answered, as in a network that is away for longer: asked again as after a break. The sound waits. */
    private fun later(leastMs: Long) {
        val (wait, shown) = plan.ended(SttCapacity.End.Dropped)
        captions.shown(shown)
        if (wait == null) return nobodyHears()
        val mine = ++asked
        thread.at(steadyMs() + maxOf(wait, leastMs)) { if (on && mine == asked) begin() }
    }

    /** No streams, and no more tries: until [start] is called again. */
    private fun nobodyHears() {
        on = false
        kept.clear()
    }

    private fun takesSound(one: Hearing, before: Kept?) {
        hears[one.side] = one
        if (before == null || before.pcm.isEmpty()) return
        one.baseMs = before.fromMs
        one.stream.carry(before.pcm)
    }

    /** [run] is the one that hears. Before it ends the next one is asked for. */
    private fun leads(run: Run) {
        current = run
        next = null
        val ends = run.endsMs ?: return
        thread.at(ends - ASK_BEFORE_MS) { if (on && current === run) prepare(run, ends) }
    }

    private fun prepare(old: Run, ends: Long) = ask { answer ->
        val wanted = on && current === old && next == null
        val new = opened(answer.token, wanted)
        if (new == null) {
            if (wanted && answer.turnedOff) {
                nobodyHearsNow()
                withoutStreams(answer.againMs)
                alive.toList().forEach(::lastWords)
            }
            return@ask
        }
        next = new
        new.moveByMs = ends - MOVE_BEFORE_MS
        new.streams.values.forEach { it.stream.start() }
        if (answer.turnedOff) return@ask moveAll(new)
        // Also when no sound comes: the recording is paused, or a side has none.
        thread.at(new.moveByMs) { if (next === new && new.started) moveAll(new) }
    }

    private fun moveAll(new: Run) = new.streams.values.forEach { if (hears[it.side] !== it) move(it) }

    /** The sound of a side goes to [to] from here on. */
    private fun move(to: Hearing) {
        val old = hears[to.side]
        if (old == null) {
            takesSound(to, kept.remove(to.side)?.whole())
        } else {
            takesSound(to, rest(old))
            old.movedOn = true
            give { it.moved(time(), to.side, old.run.number, to.run.number) }
            lastWords(old)
        }
        if (to.run.streams.values.all { hears[it.side] === it }) leads(to.run)
    }

    /** What [old] was given and did not send. */
    private fun rest(old: Hearing): Kept {
        val pcm = old.stream.handOver()
        return Kept((soundToMs[old.side] ?: recordedMs()) - pcm.size / BYTES_PER_MS, pcm)
    }

    private fun take(side: EarSide, pcm: ByteArray, at: EarTime) {
        val rms = rms(pcm)
        if (!everybody) give { it.level(at, side, rms) }
        next?.let { new ->
            val to = new.streams[side]
            val now = (quietMs[side] ?: 0) >= PAUSE_MS || at.steadyMs >= new.moveByMs
            if (to != null && hears[side] !== to && new.started && now) move(to)
        }
        val ms = pcm.size / BYTES_PER_MS
        quietMs[side] = if (rms >= VOICE) 0 else (quietMs[side] ?: 0) + ms
        soundToMs[side] = at.recMs + ms
        val one = hears[side]
        val missed = letGo.getValue(side).getAndSet(0) / BYTES_PER_MS
        when {
            one != null -> {
                if (one.baseMs == null) one.baseMs = at.recMs else one.missedMs += missed
                one.stream.send(pcm)
            }

            // No stream for this side, or none now.
            current == null -> kept.getOrPut(side) { Waiting() }.add(Kept(at.recMs, pcm))
        }
    }

    private fun said(one: Hearing, event: SttEvent) {
        when (event) {
            SttEvent.Started -> {
                one.started = true
                val run = one.run
                if (run === current && plan.started(run.number.toInt(), one.side.number)) captions.shown(null)
                if (run === next && run.started && steadyMs() >= run.moveByMs) moveAll(run)
                if (hears[one.side] === one) captions.event(one.side, event)
            }

            // Its unfinished words would only fight the next stream's.
            is SttEvent.Partial -> if (hears[one.side] === one) captions.event(one.side, event)

            is SttEvent.Final -> {
                val from = one.beginsMs(time())
                captions.event(one.side, SttEvent.Final(event.text, event.startMs?.plus(from), event.endMs?.plus(from)))
            }

            is SttEvent.Error -> if (hears[one.side] === one) captions.event(one.side, event)

            SttEvent.Terminated -> if (one.stopped) over(one) else endedByItself(one, SttCapacity.End.Dropped)
        }
    }

    private fun endedByItself(one: Hearing, how: SttCapacity.End) {
        val new = next
        val hearing = hears[one.side] === one
        when {
            // At its ticket's end, and the next one is ready.
            hearing && new != null && new.started && one.run !== new && new.streams[one.side] != null ->
                move(new.streams.getValue(one.side))

            hearing && on -> return broke(one, how)

            // The next streams don't start: the old ones hear on until their end.
            new != null && one.run === new && on -> {
                if (hears.values.any { it.run === new }) return broke(one, how)
                next = null
                new.streams.values.forEach { if (it !== one) lastWords(it) }
            }
        }
        over(one)
    }

    /** The connection is gone. All streams end, because the next ticket is for both sides, and their reports go first. */
    private fun broke(one: Hearing, how: SttCapacity.End) {
        hears.values.forEach { it.lost = true }
        nobodyHearsNow()
        val (wait, shown) = plan.ended(how)
        captions.shown(shown)
        Log.i(TAG, "the ear's streams ended (${how.name}): " + if (wait == null) "no more tries" else "again in $wait ms")
        if (wait == null) {
            nobodyHears()
        } else {
            val mine = ++asked
            val from = steadyMs() + wait
            afterLastWords { thread.at(from) { if (on && mine == asked) begin() } }
        }
        over(one)
        alive.toList().forEach(::lastWords)
    }

    /** From here on the sound waits for the next streams, also what the ones of now did not send. */
    private fun nobodyHearsNow() {
        for ((side, hearing) in hears) {
            rest(hearing).takeIf { it.pcm.isNotEmpty() }?.let { kept[side] = Waiting().apply { add(it) } }
        }
        hears.clear()
        current = null
        next = null
    }

    /** No stream hears any more, and none is wanted. */
    private fun quiet() {
        on = false
        asked++
        current = null
        next = null
        hears.clear()
        kept.clear()
        afterLastWords = null
        alive.toList().forEach(::lastWords)
    }

    private fun lastWords(one: Hearing) {
        if (one.stopped || one.over) return
        one.stopped = true
        one.stream.stop()
        thread.at(steadyMs() + LAST_WORDS_MS) { over(one) }
    }

    private fun over(one: Hearing) {
        if (one.over) return
        one.over = true
        alive -= one
        give { it.ended(time(), one.side, one.run.number, one.lost) }
        if (one.run.over) one.run.report()
        if (alive.isEmpty()) afterLastWords?.let(::now)
    }

    private fun afterLastWords(work: () -> Unit) {
        afterLastWords = work
        if (alive.isEmpty()) now(work)
    }

    private fun now(work: () -> Unit) {
        afterLastWords = null
        work()
    }

    private fun gone() {
        // The last translation waits for its rest, and nobody comes back for it: what is there of it is told now.
        dueMs?.let { due -> give { it.tick(EarTime(maxOf(due, steadyMs()), recordedMs())) } }
        gone = true
        if (made.isInitialized()) made.value?.close()
        // Streams that still come have to be given back, or the server keeps their places.
        if (answers == 0) thread.close()
    }

    // ---- the rules

    private fun give(ask: (EarRules) -> EarAnswer) {
        if (gone) return
        val answer = ask(made.value ?: return)
        answer.broke?.let { Log.e(TAG, "the first ear's rules broke at $it") }
        if (!forgotten) {
            for (one in answer.told) {
                when (one) {
                    is Told.Words -> door.heard(one.line, one.input)
                    is Told.App -> door.app(one.input)
                }
            }
        }
        dueMs = answer.dueMs
        answer.dueMs?.takeIf { it < tickAtMs }?.let(::tickAt)
    }

    private fun tickAt(ms: Long) {
        tickAtMs = ms
        thread.at(ms) {
            if (tickAtMs != ms) return@at
            tickAtMs = Long.MAX_VALUE
            val due = dueMs ?: return@at
            if (due <= steadyMs()) give { it.tick(time()) } else tickAt(due)
        }
    }

    companion object {
        private const val TAG = "FirstEar"

        /** 16 kHz, 16 bit, one channel. */
        const val BYTES_PER_MS = 32

        /** The next streams are asked for this long before the ticket's end: on a slow network they take some seconds. */
        const val ASK_BEFORE_MS = 20_000L

        /** The sound moves at the latest then, so that the old stream's last words come before the engine ends it. */
        const val MOVE_BEFORE_MS = 5_000L

        /** A ticket shorter than this has no hand-over: the person's minutes are nearly used up. */
        const val SHORTEST_MS = 60_000L

        /** A pause this long lies between two words. */
        const val PAUSE_MS = 200L

        /** So much sound waits for the next streams. */
        const val KEPT_SOUND_MS = 10_000L

        /** A stream that was stopped says its last words within this time. */
        const val LAST_WORDS_MS = 3_000L

        /** A minute of two sides. */
        const val MOST_SOUND_BYTES = 60_000L * 2 * BYTES_PER_MS

        private const val SLICE_MS = 100
        private const val SLICE_BYTES = SLICE_MS * BYTES_PER_MS

        /** A piece of sound at least this loud is speech, as on the computer (500 of 32,768). */
        private const val VOICE = 500f / 32_768

        /** How loud [pcm] is, 0 to 1. */
        fun rms(pcm: ByteArray): Float {
            val samples = pcm.size / 2
            if (samples == 0) return 0f
            var sum = 0.0
            for (at in 0 until samples) {
                val sample = (pcm[2 * at].toInt() and 0xff) or (pcm[2 * at + 1].toInt() shl 8)
                sum += sample.toDouble() * sample
            }
            return (sqrt(sum / samples) / 32_768).toFloat()
        }
    }
}
