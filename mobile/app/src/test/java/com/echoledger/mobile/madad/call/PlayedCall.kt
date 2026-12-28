package com.echoledger.mobile.madad.call

import com.echoledger.mobile.madad.CallNow
import com.echoledger.mobile.madad.CallReader
import com.echoledger.mobile.madad.keeper.CallRecord
import com.echoledger.mobile.madad.keeper.CallTime
import com.echoledger.mobile.madad.keeper.Follower
import com.echoledger.mobile.madad.keeper.Keeper
import com.echoledger.mobile.madad.keeper.KeptCall
import com.echoledger.mobile.madad.keeper.KeptJob
import com.echoledger.mobile.madad.keeper.KeptMessage
import com.echoledger.mobile.madad.keeper.Leaves
import com.echoledger.mobile.madad.keeper.Recorded
import com.echoledger.mobile.madad.keeper.ToRelay
import com.echoledger.mobile.madad.keeper.Watcher
import com.echoledger.mobile.madad.sound.SoundTap
import java.util.concurrent.CopyOnWriteArrayList
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicLong
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.int
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import kotlinx.serialization.json.put
import org.junit.Assert.assertTrue

/**
 * A [Story] played through the app's own [CheckedCall], with the real rules. Only what is outside the app is played: the
 * first ear, the relay and the clocks. Everything that happened is in [log], in its order.
 */
internal class PlayedCall(
    private val story: Story = Story(),
    separate: Boolean = true,
    first: Recorded = Recorded(false, "on", "Google Meet", "en", "ur", null),
    private val rules: () -> CallRecord? = { Keeper() }
) : CallParts,
    CallNews {
    private val steady = AtomicLong(5_000_000)
    private val recorded = AtomicLong(0)
    val log = CopyOnWriteArrayList<String>()

    /** What a screen of the call has. */
    val messages = CopyOnWriteArrayList<KeptMessage>()
    private val reader = CallReader(steady::get, { _, _ -> }, { log += "screen: something is missing" })
    private val screen = Follower { message ->
        messages += message
        synchronized(reader) { reader.take(message.json) }
        true
    }

    val ears = CopyOnWriteArrayList<PlayedEar>()
    val ways = CopyOnWriteArrayList<PlayedWay>()

    /** What it gave of its lines at its end: the whole record in parts. */
    val lastLines = CopyOnWriteArrayList<List<String>>()

    /** What was asked about how the two are spoken to, and where the answer goes. */
    val spokenTo = CopyOnWriteArrayList<Pair<String?, (String) -> Unit>>()

    /** False: the relay can't be reached. */
    @Volatile
    var relayThere = true
        private set

    /** The ear fails with the next sound. */
    @Volatile
    var earFails = false
    private var earAt = 0

    val call = CheckedCall(first, this, recorded::get, separate, this)

    init {
        call.follow(screen, from = 1)
        settle()
    }

    val now: CallNow get() = synchronized(reader) { reader.now() }

    fun line(id: String) = now.lines.single { it.line.id == id }.line

    /** The call goes on until the recording is at [ms]: what the ear and the relay said by then came in its order. */
    fun until(ms: Long) {
        while (true) {
            val ear = story.ear.getOrNull(earAt)?.takeIf { it.atMs <= ms }
            val way = ways.lastOrNull()?.next()?.takeIf { it.atMs <= ms }
            val next = listOfNotNull(ear?.atMs, way?.atMs).minOrNull() ?: ms
            // What the rules do by themselves happens in between, not all at once at the end.
            while (next - recorded.get() > STEP_MS) passes(STEP_MS)
            passes((next - recorded.get()).coerceAtLeast(0))
            when {
                way != null && way.atMs == next -> ways.last().says(way)

                ear != null -> {
                    ears.last().heard.words(ear.line, ear.input)
                    earAt++
                }

                else -> return
            }
            settle()
        }
    }

    private fun passes(ms: Long) {
        recorded.addAndGet(ms)
        waits(ms)
    }

    /** Time passes and the recording stands still. */
    fun waits(ms: Long) {
        steady.addAndGet(ms)
        // Something the rules do not know: they only look at the clock.
        ears.lastOrNull()?.heard?.says("""{"in":"nothing"}""")
        settle()
    }

    /** Everything that was given to the call so far is done. */
    fun settle() {
        val done = CountDownLatch(1)
        call.follow(
            {
                done.countDown()
                false
            },
            lines = 0
        )
        assertTrue("the call does not answer", done.await(20, TimeUnit.SECONDS))
    }

    fun relay(there: Boolean) {
        relayThere = there
        if (!there) ways.last().loses()
        ways.last().back.relayIs(if (there) "on" else "away")
        settle()
    }

    /** 20 ms of a recording that has [ms] with them. */
    fun sound(ms: Long = recorded.get()) = call.put(ShortArray(2 * 960) { 1_000 }, ms * 48, ms * 48)

    fun atEnd() {
        sound()
        call.over()
    }

    // The parts

    override fun record(first: Recorded, recordedMs: () -> Long, relay: ToRelay, watcher: Watcher) =
        KeptCall(first, recordedMs, relay, rules, { log += "rules: done" }, steady::get, { WALL }, watcher)

    override fun ear(heard: Heard): Ear = PlayedEar(heard).also {
        ears += it
        log += "ear: begins"
    }

    override fun way(call: String, tap: SoundTap, back: FromRelay): Way = PlayedWay(tap, back).also {
        ways += it
        log += "way: begins"
    }

    override fun lines(contract: String, snapshot: List<String>) {
        lastLines += snapshot
    }

    override fun spokenTo(file: String?, take: (String) -> Unit) {
        spokenTo += file to take
    }

    override fun withoutWords() {
        log += "news: without words"
    }

    override fun over() {
        log += "news: over"
    }

    inner class PlayedEar(val heard: Heard) : Ear {
        val frames = CopyOnWriteArrayList<Long>()

        @Volatile
        var loudspeaker = false

        @Volatile
        var muted = false

        @Volatile
        var on = false

        /** How often it was told to begin. */
        @Volatile
        var asked = 0

        override fun captions(on: Boolean) {
            this.on = on
            if (on) asked++
        }

        override fun language() {
            log += "ear: another language"
        }

        override fun put(stereo: ShortArray, recordedFrames: Long) {
            if (earFails) error("no sound today")
            frames += recordedFrames
        }

        override fun pause(on: Boolean) {
            log += "ear: pause $on"
        }

        override fun mute(on: Boolean) {
            muted = on
        }

        override fun loudspeaker(on: Boolean) {
            loudspeaker = on
        }

        override fun names(input: String) {
            log += "ear: $input"
        }

        /** Whose file it was told, each time it changed. */
        val with = CopyOnWriteArrayList<String?>()

        override fun isWith(file: String?) {
            if (with.isEmpty() || with.last() != file) with += file
        }

        override fun finish() {
            log += "ear: finish"
        }

        override fun leave() {
            log += "ear: leave"
        }
    }

    /** What the relay says and when, on the recording's clock. */
    class Answer(val atMs: Long, val input: () -> String?)

    /** The relay of the story: it answers a job as the story did, at the story's time. What the story never had it can't do. */
    inner class PlayedWay(val tap: SoundTap, val back: FromRelay) : Way {
        val got = CopyOnWriteArrayList<Leaves>()
        val told = CopyOnWriteArrayList<String>()
        private val answers = mutableListOf<Answer>()

        /** The lines as this relay knows them. */
        private val lines = mutableMapOf<String, JsonObject>()

        fun next(): Answer? = synchronized(answers) { answers.minByOrNull { it.atMs } }

        fun says(answer: Answer) {
            synchronized(answers) { answers -= answer }
            answer.input()?.let(back::result)
        }

        /** What was on its way when the connection went is lost. */
        fun loses() = synchronized(answers) { answers.clear() }

        override fun give(at: CallTime, leaves: Leaves): Boolean {
            if (!relayThere) return false
            got += leaves
            when (leaves) {
                is KeptMessage -> Json.parseToJsonElement(leaves.json).jsonObject.at("data", "line")?.jsonObject?.let {
                    synchronized(lines) { lines[it.text("id")!!] = it }
                }

                is KeptJob -> does(Json.parseToJsonElement(leaves.json).jsonObject)
            }
            return true
        }

        /** What a web page that follows the call got. */
        val whole = CopyOnWriteArrayList<List<KeptMessage>>()

        override fun whole(parts: List<KeptMessage>) {
            whole += parts
        }

        override fun wake() = Unit

        override fun hole(word: String) {
            told += word
        }

        override fun names(json: String) {
            told += json
        }

        /** Whose file it was told, each time it changed. */
        val with = CopyOnWriteArrayList<String?>()

        override fun isWith(file: String?) {
            if (with.isEmpty() || with.last() != file) with += file
        }

        override fun language() {
            log += "way: another language"
        }

        override fun stop() {
            log += "way: stop"
        }

        override fun leave() {
            log += "way: leave"
        }

        private fun does(job: JsonObject) {
            val id = job.text("data", "line_id") ?: return
            when (job.text("do")) {
                "second_ear" -> secondEar(id, job.text("data", "heard")!!)
                "translate" -> translate(id, job.text("data", "text")!!)
            }
        }

        private fun answer(atMs: Long, input: () -> String?) = synchronized(answers) {
            answers += Answer(maxOf(atMs, recorded.get() + 1), input)
        }

        private fun secondEar(id: String, heard: String) {
            val row = story.secondEar(heard) ?: return answer(0) {
                Story.input("not_heard_again") {
                    put("line_id", id)
                    put("why", "not_here")
                }
            }
            answer(row.atMs) {
                val line = row.line!!
                Story.input("settled") {
                    put("line_id", id)
                    put("made_from", heard)
                    for (name in listOf("shown", "ears", "ear2")) put(name, line.getValue(name))
                    put("facts", JsonArray(line.list("facts").map { known(id, it.jsonObject) }))
                }
            }
            for (news in story.facts(row.line!!.text("id")!!)) answer(news.atMs) { fact(id, news) }
        }

        /** [fact] with the id and the place it has in the app; without an id when the app never found it. */
        private fun known(id: String, fact: JsonObject): JsonObject {
            val here = synchronized(lines) { lines[id] }?.list("facts").orEmpty().map { it.jsonObject }
            val same = here.firstOrNull { it.text("kind") == fact.text("kind") && it["in_heard"] == fact["in_heard"] }
            return JsonObject(fact - "id" + same.orEmpty().filterKeys { it == "id" || it == "in_shown" })
        }

        private fun fact(id: String, news: Story.Row): String {
            val fact = news.line!!.list("facts").map { it.jsonObject }.single { it.text("id") == news.data.text("fact_id") }
            return Story.input("fact") {
                put("line_id", id)
                put("made_from", synchronized(lines) { lines.getValue(id) }.text("shown", "text"))
                put("round", 1)
                put("by", news.data["by"] ?: JsonPrimitive("ears"))
                if (news.type == "fact.clear") {
                    val (from, to) = fact.getValue("in_shown").jsonArray.map { it.jsonPrimitive.int }
                    put("words", news.shown!!.substring(from, to))
                }
                put("fact", known(id, fact))
            }
        }

        private fun translate(id: String, text: String) {
            val done = story.translation(text)
            answer(recorded.get() + TRANSLATES_MS) {
                if (done == null) {
                    Story.input("not_translated") { put("line_id", id) }
                } else {
                    Story.input("translation") {
                        put("line_id", id)
                        put("made_from", text)
                        put("text", JsonPrimitive(done))
                    }
                }
            }
        }
    }

    companion object {
        private const val STEP_MS = 250L
        private const val TRANSLATES_MS = 700L
        private const val WALL = "2026-12-22T11:00:00+03:00"
    }
}
