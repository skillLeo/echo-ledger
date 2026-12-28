package com.echoledger.mobile.madad.keeper

import android.content.Context
import android.os.SystemClock
import android.util.Log
import com.echoledger.mobile.madad.keeper.KeeperAnswer.Broke
import com.echoledger.mobile.madad.keeper.KeeperAnswer.Given
import java.time.OffsetDateTime
import java.time.format.DateTimeFormatter
import java.time.temporal.ChronoUnit
import java.util.UUID
import java.util.concurrent.LinkedBlockingQueue
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicInteger
import java.util.concurrent.atomic.AtomicLong
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.put
import kotlinx.serialization.json.putJsonObject

/** What the app records at one moment, as `call.state` says it (contract, 6.4). No `toString`: a name stands in it. */
internal class Recorded(
    val paused: Boolean,
    /** `on`, `reconnecting` or `off`. */
    val captions: String,
    /** The app of the call ("WhatsApp"). */
    val app: String?,
    /** The language our user reads. */
    val reads: String,
    /** The language the call was set to, when one was chosen. */
    val speaks: String?,
    /** Who the call is with, once that is known. */
    val with: String?,
    /** `on`, `paused` or `off`: what this recording can give the checks. */
    val checks: String = "on",
    /** [speaks] was picked for this call, not only set for all recordings: other languages are not listened for. */
    val picked: Boolean = false
)

/** A screen that follows the call. It is called on the call's thread and must not keep it. */
internal fun interface Follower {
    /** False: it is gone, and gets nothing more. */
    fun give(message: KeptMessage): Boolean
}

/** The way to the relay. It is called on the call's thread and must not keep it. */
internal fun interface ToRelay {
    /** The next thing of [call] for the relay. False: it can't be reached; the call goes on without it. */
    fun give(call: String, at: CallTime, leaves: Leaves): Boolean

    /** The whole call as it is now, which the relay asked for ([KeptCall.whole]). */
    fun whole(call: String, parts: List<KeptMessage>) = Unit
}

/** What whoever made the call has to know of its record. Each comes once, on the call's thread, and must not keep it. */
internal interface Watcher {
    /** It takes no more words although the call is still recorded: they have to be shown another way. */
    fun noWords()

    /**
     * The last record of every line stands in [snapshot], the whole call in its parts, by [contract]. Just before [over],
     * and only when the rules worked from the first word to the end: half a call must not stand for the whole one.
     */
    fun lines(contract: String, snapshot: List<String>) = Unit

    /** It has said its last, and nothing more goes to the relay. */
    fun over()
}

/**
 * The record of one recorded call, on a thread of its own. It takes everything in the order it came, sleeps until
 * something comes or something is due, and gives every screen that follows the same messages in the same order. A screen
 * that comes late first gets what it missed. The computer does the same (desktop/src-tauri/src/madad/desk.rs).
 *
 * It only listens: nobody who puts something in ever waits, and nothing here can hold up, stop or change the recording.
 *
 * **When the rules break**, this record is lost and begins again as a new call: a new id, `seq` from 1, every screen
 * starts empty. It can't go on under the old id, because which numbers were given is lost with it, and it must not stay
 * quiet, or the screens would keep lines that look alive. Every line that had begun is left out, so one line never breaks
 * it twice. After [BEGINNINGS] new beginnings the call says `captions: off` and takes no more words.
 *
 * **The end** has two steps: after the recording the last words and results still come ([ended]), then the call says
 * `ended`. [forget] is the other one: the person deleted the recording, and nothing more leaves.
 */
internal class KeptCall(
    first: Recorded,
    /** Where the recording is, in ms. */
    private val recordedMs: () -> Long,
    private val relay: ToRelay,
    /** The record with its rules, made on the call's thread; null when the library may not or can't work. */
    private val make: () -> CallRecord?,
    /** The rules have done their work: said once. */
    private val done: () -> Unit = {},
    private val steadyMs: () -> Long = SystemClock::elapsedRealtime,
    private val wall: () -> String = ::wallNow,
    private val watcher: Watcher? = null
) {
    private sealed interface Order

    private class Words(val line: Long, val input: String) : Order

    private class App(val input: String) : Order

    private class FromRelay(val call: String, val result: String) : Order

    private class RelayIs(val call: String, val now: String) : Order

    private class Whole(val call: String) : Order

    private class Now(val recorded: Recorded) : Order

    private class Ended(val recMs: Long) : Order

    private class Follow(val follower: Follower, val from: Long?, val lines: Int?) : Order

    private class Leave(val follower: Follower) : Order

    private object Close : Order

    private enum class Phase { RUNS, AFTER, OVER }

    private val orders = LinkedBlockingQueue<Order>()
    private val wordsWaiting = AtomicInteger()
    private val wordsLost = AtomicLong()

    @Volatile
    private var forgotten = false

    // From here on: the call's thread only.
    private var record: CallRecord = BareRecord()
    private var hasRules = false
    private var recorded = first
    private var phase = Phase.RUNS
    private var phaseSinceMs = 0L
    private var stoodAtMs: Long? = null
    private var id = ""
    private var told = JsonObject(emptyMap())
    private var newestState: KeptMessage? = null
    private var dueMs: Long? = null
    private var away = false
    private var breaks = 0
    private var newestLine = 0L
    private var brokeAtLine = 0L
    private val followers = mutableListOf<Follower>()
    private var saidNoWords = false
    private var saidOver = false

    /** How many orders still go before what is due: those that were here when its time came. -1 while nothing is due. */
    private var ahead = -1

    // The last of the fields, because it runs at once. A thread made without a size gets about 1 MB; the computer's has 2.
    private val thread = Thread(null, ::run, "madad-call", STACK_BYTES).apply { start() }

    /**
     * What the first ear heard: [input] as the keeper takes it (services/madad-record/README.md), [line] its own number of
     * the line. Only words are many, so only they are dropped when too much waits.
     */
    fun heard(line: Long, input: String) {
        if (wordsWaiting.get() >= MOST_WORDS) {
            wordsLost.incrementAndGet()
            return
        }
        wordsWaiting.incrementAndGet()
        orders.put(Words(line, input))
    }

    /** The first ear lost its connection, the names of the call, what the person tapped: whole inputs, as above. */
    fun app(input: String) = orders.put(App(input))

    /** A result of the relay for [call]. One for a record that is gone is for nobody. */
    fun result(call: String, result: String) = orders.put(FromRelay(call, result))

    /**
     * The relay is `on`, `away`, back without this call (`new`), has no checks left for it (`used_up`), or was not asked:
     * its `language` is not open.
     */
    fun relayIs(call: String, now: String) = orders.put(RelayIs(call, now))

    /** A web page follows the call and has nothing of it yet: the relay gets all of it ([ToRelay.whole]). */
    fun whole(call: String) = orders.put(Whole(call))

    /** Something about the recording changed: a pause, captions, who the call is with. */
    fun now(recorded: Recorded) = orders.put(Now(recorded))

    /** The recording ended at [recMs]. The last words and results still come, for at most [LAST_RESULTS_MS]. */
    fun ended(recMs: Long) = orders.put(Ended(recMs))

    /** [follower] gets every message from [from] on, or the call as it is now with its newest [lines]. */
    fun follow(follower: Follower, from: Long? = null, lines: Int? = null) = orders.put(Follow(follower, from, lines))

    fun leave(follower: Follower) = orders.put(Leave(follower))

    /** The recording was deleted: nothing more leaves, to nobody, and the record goes. */
    fun forget() {
        forgotten = true
        orders.clear()
        orders.put(Close)
    }

    /** Nobody needs this call any more. What still waits is done first. */
    fun close() = orders.put(Close)

    /** For tests. */
    internal fun join(ms: Long) = thread.join(ms)

    private fun run() {
        try {
            make()?.let {
                record = it
                hasRules = true
            } ?: noWords()
            open()
            while (true) {
                val order = next()
                if (forgotten || order === Close) break
                if (order == null) tick() else take(order)
                if (phase == Phase.OVER && steadyMs() - phaseSinceMs >= KEPT_MS && followers.isEmpty()) break
            }
            if (!forgotten) close(Phase.OVER)
        } catch (fault: Exception) {
            // Never the app's end. Only the kind: the text could hold what was said.
            Log.e(TAG, "the call's record stopped: ${fault.javaClass.simpleName}")
        } finally {
            rulesDone()
            if (!forgotten) noWords()
            over()
            record.close()
            orders.clear()
        }
    }

    /** The next thing, or null when something is due. That waits for what was already here, never for what keeps coming. */
    private fun next(): Order? {
        val due = listOfNotNull(dueMs, phaseEndsMs()).minOrNull() ?: return orders.take()
        // A wait stands still while the phone sleeps, the steady clock does not: near its time it is looked at often.
        val left = due - steadyMs()
        if (left > 0) {
            ahead = -1
            return orders.poll(if (left <= SOON_MS) minOf(left, NAP_MS) else left - SOON_MS, TimeUnit.MILLISECONDS)
        }
        if (ahead < 0) ahead = orders.size
        return if (ahead-- > 0) orders.poll() else null
    }

    private fun phaseEndsMs(): Long? = when (phase) {
        Phase.RUNS -> null

        // Without a relay nothing more can come once every line is done.
        Phase.AFTER -> phaseSinceMs + if ((away && dueMs == null) || !hasRules) LAST_WORDS_MS else LAST_RESULTS_MS

        Phase.OVER -> phaseSinceMs + KEPT_MS
    }

    private fun time() = CallTime(steadyMs(), stoodAtMs ?: recordedMs())

    private fun tick() {
        val now = steadyMs()
        if (dueMs?.let { it <= now } == true) give { record.tick(it) }
        if (phase == Phase.AFTER && phaseEndsMs()!! <= now) close(Phase.OVER)
        if (phase == Phase.OVER && now - phaseSinceMs >= KEPT_MS && followers.isNotEmpty()) phaseSinceMs = now
    }

    private fun take(order: Order) {
        when (order) {
            is Words -> {
                wordsWaiting.decrementAndGet()
                newestLine = maxOf(newestLine, order.line)
                if (breaks <= BEGINNINGS && phase != Phase.OVER && order.line > brokeAtLine) {
                    give { record.app(it, order.input) }
                } else {
                    wordsLost.incrementAndGet()
                }
            }

            is App -> give { record.app(it, order.input) }

            is FromRelay -> if (order.call == id) give { record.relay(it, order.result) }

            is RelayIs -> if (order.call == id) relayIs(order.now)

            is Whole -> if (order.call == id) whole()

            is Now -> if (phase == Phase.RUNS) {
                recorded = order.recorded
                tell()
            }

            is Ended -> if (phase == Phase.RUNS) {
                stoodAtMs = order.recMs
                close(Phase.AFTER)
            }

            is Follow -> follow(order)

            is Leave -> followers.remove(order.follower)

            Close -> Unit
        }
    }

    private fun relayIs(now: String) {
        away = now == "away" || now == "used_up" || now == "language"
        give { record.app(it, """{"in":"relay","data":"$now"}""") }
    }

    /** The next step of the end. */
    private fun close(next: Phase) {
        if (phase >= next) return
        if (stoodAtMs == null) stoodAtMs = recordedMs()
        phase = next
        phaseSinceMs = steadyMs()
        tell()
        if (next == Phase.OVER) {
            Log.i(TAG, "the record of a call ended: ${record.counts()}, words left out: ${wordsLost.get()}, broke: $breaks")
            lastLines()
            rulesDone()
            over()
        }
    }

    private fun noWords() {
        if (saidNoWords || phase != Phase.RUNS) return
        saidNoWords = true
        attempt {
            watcher?.noWords()
            true
        }
    }

    private fun lastLines() {
        if (!hasRules || breaks > 0 || watcher == null) return
        when (val whole = record.catchUp(null, null)) {
            is Given -> attempt {
                if (!forgotten) watcher.lines(CONTRACT, whole.leaves.filterIsInstance<KeptMessage>().map { it.json })
                true
            }

            is Broke -> beginAgain(whole)
        }
    }

    private fun over() {
        if (saidOver) return
        saidOver = true
        attempt {
            watcher?.over()
            true
        }
    }

    private fun rulesDone() {
        if (!hasRules) return
        hasRules = false
        done()
    }

    /** The state as the app knows it. What others change (the level, the file) is only said at the beginning. */
    private fun stateNow(): JsonObject = buildJsonObject {
        put("contract", CONTRACT)
        put(
            "state",
            when (phase) {
                Phase.RUNS -> if (recorded.paused) "paused" else "live"
                Phase.AFTER -> "after"
                Phase.OVER -> "ended"
            }
        )
        put("captions", if (breaks > BEGINNINGS || phase != Phase.RUNS) "off" else recorded.captions)
        put("checks", if (phase == Phase.OVER) "off" else recorded.checks)
        put("wall", wall())
        put("level", "needed")
        putJsonObject("sides") {
            // Without a chosen language each line says its own, and it is translated when that is not our user's.
            putJsonObject("me") { put("lang", recorded.reads) }
            putJsonObject("them") {
                put("lang", recorded.speaks ?: recorded.reads)
                recorded.with?.let { put("name", it) }
            }
        }
        recorded.app?.let { put("app", it) }
    }

    /** Begins the record, the first time or again after a fault. */
    private fun open() {
        while (true) {
            id = "c_" + UUID.randomUUID().toString().replace("-", "")
            told = stateNow()
            val before = newestState?.let { Json.parseToJsonElement(it.json).jsonObject["data"]?.jsonObject }.orEmpty()
            val state = JsonObject(told + before.filterKeys { it in FROM_OTHERS })
            when (val answer = record.open(id, time(), state.toString())) {
                is Given -> return handOn(answer)

                is Broke -> {
                    broke(answer)
                    // Even a call without a single word breaks it: the screens at least learn how the call stands.
                    if (breaks > BEGINNINGS + 1) bare()
                }
            }
        }
    }

    private fun bare() {
        rulesDone()
        record.close()
        record = BareRecord()
    }

    private fun broke(broke: Broke) {
        breaks++
        brokeAtLine = newestLine
        dueMs = null
        Log.e(TAG, "the record of a call broke at ${broke.place}, break $breaks in this recording")
        if (breaks > BEGINNINGS) noWords()
    }

    /** Tells the record what changed about the recording. */
    private fun tell() {
        val now = stateNow()
        val before = told
        told = now
        val change = buildMap {
            for (name in before.keys + now.keys) {
                val value = now[name] ?: JsonNull
                if (before[name] != value) put(name, value)
            }
            // The time of day belongs to a pause, a resume and the end. In between the record counts it itself.
            if (now["state"] == before["state"]) remove("wall")
        }
        if (change.isEmpty()) return
        val input = JsonObject(mapOf("in" to JsonPrimitive("call"), "data" to JsonObject(change))).toString()
        give { record.app(it, input) }
    }

    private fun give(ask: (CallTime) -> KeeperAnswer) {
        when (val answer = ask(time())) {
            is Given -> handOn(answer)
            is Broke -> beginAgain(answer)
        }
    }

    private fun beginAgain(broke: Broke) {
        broke(broke)
        if (phase == Phase.RUNS) return open()
        // After the recording it does not begin again: the screens keep the lines they have.
        bare()
        phase = Phase.OVER
        phaseSinceMs = steadyMs()
        over()
    }

    /** Everything goes to the relay and the messages to who follows. A relay that can't be reached is told once. */
    private fun handOn(answer: Given) {
        dueMs = answer.dueMs
        val leaves = ArrayDeque(answer.leaves)
        var fault: Broke? = null
        while (leaves.isNotEmpty() && !forgotten) {
            val one = leaves.removeFirst()
            val at = time()
            if (hasRules && !attempt { relay.give(id, at, one) } && !away) {
                away = true
                when (val told = record.app(at, AWAY)) {
                    is Given -> {
                        dueMs = told.dueMs
                        leaves += told.leaves
                    }

                    is Broke -> fault = told
                }
            }
            if (one is KeptMessage) {
                if (one.type == "call.state") newestState = one
                followers.removeAll { !attempt { it.give(one) } }
            }
        }
        fault?.let(::beginAgain)
    }

    private fun whole() {
        when (val all = record.catchUp(null, null)) {
            is Given -> attempt {
                relay.whole(id, all.leaves.filterIsInstance<KeptMessage>())
                true
            }

            is Broke -> beginAgain(all)
        }
    }

    private fun follow(order: Follow) {
        followers.remove(order.follower)
        when (val missed = record.catchUp(order.from, order.lines)) {
            // What it missed goes to this one alone, before anything new can come.
            is Given -> if (missed.leaves.all { it is KeptMessage && attempt { order.follower.give(it) } }) followers += order.follower

            is Broke -> {
                followers += order.follower
                beginAgain(missed)
            }
        }
    }

    /** A screen or a connection that fails is gone; it never takes the call with it. */
    private inline fun attempt(give: () -> Boolean): Boolean = try {
        give()
    } catch (fault: Exception) {
        Log.w(TAG, "somebody who follows a call failed: ${fault.javaClass.simpleName}")
        false
    }

    companion object {
        private const val TAG = "KeptCall"

        /** The version of docs/MADAD_CONTRACT.md the messages follow. */
        private const val CONTRACT = "1.18.0"
        private const val AWAY = """{"in":"relay","data":"away"}"""

        /** What the checks have of the file is said anew on the connection of the new record. */
        private val FROM_OTHERS = setOf("level", "file_id")

        /** How often the record of one recording begins again with words. */
        const val BEGINNINGS = 3

        /** More than a minute of two people who talk at the same time. */
        const val MOST_WORDS = 2_000

        /** After the recording the first ear's last words have this long to come. */
        const val LAST_WORDS_MS = 2_000L

        /** The last results have this long, while the relay can still send some. */
        const val LAST_RESULTS_MS = 10_000L

        /** A call that is over stays for a screen that comes late: this long, and as long as one follows. */
        const val KEPT_MS = 10 * 60_000L
        private const val SOON_MS = 10_000L
        private const val NAP_MS = 1_000L
        private const val STACK_BYTES = 2L * 1024 * 1024

        private fun wallNow(): String = OffsetDateTime.now().truncatedTo(ChronoUnit.SECONDS).format(DateTimeFormatter.ISO_OFFSET_DATE_TIME)

        /** A call in the app: with the library when it is there and may work ([LibraryMark]), else without checks. */
        fun start(
            context: Context,
            first: Recorded,
            recordedMs: () -> Long,
            relay: ToRelay,
            watcher: Watcher? = null,
            /** For tests: a record whose rules break on purpose. */
            rules: () -> CallRecord = { Keeper() }
        ): KeptCall {
            val mark = LibraryMark.of(context)
            val make = {
                when {
                    !mark.mayWork(System.currentTimeMillis()) -> null
                    Keeper.load() -> rules()
                    else -> null.also { mark.done() }
                }
            }
            return KeptCall(first, recordedMs, relay, make, mark::done, watcher = watcher)
        }
    }
}
