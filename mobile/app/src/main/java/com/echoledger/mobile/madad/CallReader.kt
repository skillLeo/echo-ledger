package com.echoledger.mobile.madad

import kotlinx.serialization.DeserializationStrategy
import kotlinx.serialization.SerializationException
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.booleanOrNull
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.intOrNull
import kotlinx.serialization.json.jsonObject

/** A call as it stands: what the screens paint. Never changed in place; a line that did not change is the same object. */
data class CallNow(
    /** Null before the first message. */
    val state: CallState? = null,
    /** The one open card. */
    val card: CallCard? = null,
    /** A card is open that this version cannot show. */
    val unknownCard: Boolean = false,
    val say: Say? = null,
    val agreed: Agreed = Agreed(),
    /** Both sides in the order they spoke. */
    val lines: List<StoredLine> = emptyList()
)

/** A line as the screens keep it: its record and, beside it, what only the painting needs. Never changed in place. */
data class StoredLine(
    val line: CallLine,
    /** Taken back. It keeps its place, unpainted, until the next new line comes, so nothing moves twice. */
    val gone: Boolean = false,
    /**
     * Only a part of what was said. The first tap takes `cut` out of the record, but every other value in the line still needs its
     * own (docs/MADAD_CONTRACT.md section 5), so it is remembered here. A screen that opens later knows only what the record says.
     */
    val wasCut: Boolean = false,
    /** By fact: the colour of the open card or of the deal. */
    val marks: Map<String, CallMark> = emptyMap(),
    val moments: List<Moment> = emptyList()
)

/** Marks that are not about hearing: different from the deal (amber), a hint (teal), both said yes (green). */
enum class CallMark { DIFF, HINT, AGREED }

/** What is seen only for a moment. Two of the same kind are two moments, so none of these is a data class. */
sealed class Moment(val ms: Long) {
    /** A red fact is clear now. [changed]: with another value than the one that was written first. */
    class Cleared(val factId: String, val changed: Boolean) : Moment(1_500)
    class Corrected(val factId: String) : Moment(1_200)

    /** Places in the shown text that got better words when the line settled. */
    class Soft(val at: List<IntRange>) : Moment(150)
}

/**
 * Follows one call message by message (docs/MADAD_CONTRACT.md sections 3 and 8), as the window on the computer does
 * (desktop/src/madad/store). It decides nothing about words: a record replaces the one before it.
 *
 * A repeat changes nothing. When something is missing it asks once, drops what comes until the answer is there, and asks
 * again after [ASK_AGAIN_MS]. A message it does not know or cannot read is skipped and counts as received: it never stops
 * the call. It keeps lines, not messages, so its memory stays flat.
 *
 * Everything here runs on one thread. [clock] is a monotonic millisecond clock and [later] runs a task on that thread
 * after so many milliseconds; [needs] asks the part that records for every message from a number on, or with null for a
 * snapshot; [ended] says that a short moment is over, so a screen has something to paint without a message.
 */
class CallReader(
    private val clock: () -> Long,
    private val later: (delayMs: Long, task: () -> Unit) -> Unit,
    private val needs: (from: Int?) -> Unit,
    private val ended: () -> Unit = {}
) {
    private var call: String? = null

    /** The number of the newest message taken. */
    var last = 0
        private set

    /** The recording's clock at the newest message taken. */
    private var newestMs = 0L

    /** Messages, and lines of a snapshot, that could not be read. A count is all that may be said about them. */
    var skipped = 0
        private set

    /** What the wait for something missing is known by; null while nothing is missing. */
    private var missing: Any? = null

    /** A snapshot under way: its number, the part that comes next, and the lines the call has. */
    private class Parts(val seq: Int) {
        var next = 1
        val seen = HashSet<String>()
    }

    private var parts: Parts? = null

    /** A line's place is where its first record put it. */
    private class Kept(var stored: StoredLine) {
        val startMs = stored.line.startMs
        val side = stored.line.side
        val n = stored.line.n
    }

    private val byId = HashMap<String, Kept>()
    private val inOrder = ArrayList<Kept>()
    private var state: CallState? = null
    private var card: CallCard? = null

    /** The id of an open card that this version does not know; empty for one that could not be read. */
    private var unknown: String? = null
    private var say: Say? = null
    private var agreed = Agreed()
    private var marked: Map<String, Map<String, CallMark>> = emptyMap()

    /** Each moment with its line, its message's time, and when it was first painted. */
    private class Run(val lineId: String, val atMs: Long, var since: Long? = null)

    private val running = LinkedHashMap<Moment, Run>()

    /** The call as it stands. For the paint itself, not for every message: a moment's time starts when it is first seen. */
    fun now(): CallNow {
        fade()
        return CallNow(state, card, unknown != null, say, agreed, inOrder.map { it.stored })
    }

    /** What to ask for after the connection was lost: messages from this number on, or null for a snapshot. */
    fun askFrom(): Int? = if (parts != null) null else last + 1

    /** Takes a message as it comes. True when what a screen paints may have changed. A message of another call starts empty. */
    fun take(text: String): Boolean {
        val message = read { CallJson.decodeFromString<CallMessage>(text) } ?: return lost(text)
        val another = message.call != call
        if (another) startEmpty(message.call)
        return when {
            message.type == SNAPSHOT -> read { part(message) } ?: false

            // Dropped: the answer brings it again.
            message.seq > last + 1 -> {
                if (missing == null) ask()
                false
            }

            message.seq <= last -> false

            else -> {
                last = message.seq
                newestMs = message.atMs
                if (parts == null) missing = null
                // Anything an old reader would misread has another first number.
                if (message.v == VERSION) read { apply(message) } ?: false else skip()
            }
        } || another
    }

    /** A message whose head cannot be read is skipped as well. Its number counts as received, or it would be asked for again for ever. */
    private fun lost(text: String): Boolean {
        val head = try {
            CallJson.parseToJsonElement(text) as? JsonObject
        } catch (_: SerializationException) {
            null
        }
        fun field(name: String) = head?.get(name) as? JsonPrimitive
        val next = call != null && field("call")?.contentOrNull == call && field("seq")?.intOrNull == last + 1
        if (next && field("type")?.contentOrNull != SNAPSHOT) {
            last++
            if (parts == null) missing = null
        }
        return false
    }

    private fun skip(): Boolean {
        skipped++
        return false
    }

    /** Null when it cannot be read: skipped and counted. */
    private fun <T : Any> read(how: () -> T): T? = try {
        how()
    } catch (_: SerializationException) {
        null.also { skip() }
    } catch (_: IllegalArgumentException) {
        // Another shape than the contract's: a list where an object should be.
        null.also { skip() }
    }

    private fun apply(message: CallMessage): Boolean {
        val data = message.data.jsonObject
        when (message.type) {
            in LINE_TYPES -> {
                val line = data.part("line", CallLine.serializer())
                if (!put(line, momentsOf(message.type, data, line))) return false
            }

            "line.gone" -> {
                val kept = byId[data.text("line_id")] ?: return false
                kept.stored = kept.stored.copy(gone = true)
            }

            "check.card" -> {
                val next = read { data.part("card", CallCard.serializer()) }
                unknown = if (next == null) "" else next.id.takeIf { !next.known }
                // One that cannot be read takes nothing away: the one before goes with its own message.
                if (next != null) card = next.takeIf { it.known }
                mark()
            }

            "check.gone" -> {
                val id = data.text("card_id")
                if (card?.id != id && unknown != id && unknown != "") return false
                unknown = null
                if (card?.id == id) card = null
                mark()
            }

            "say.text" -> say = CallJson.decodeFromJsonElement(Say.serializer(), data)

            "say.gone" -> if (say?.id == data.text("id")) say = null else return false

            "agreed.changed" -> {
                agreed = CallJson.decodeFromJsonElement(Agreed.serializer(), data)
                mark()
            }

            "call.state" -> state = CallJson.decodeFromJsonElement(CallState.serializer(), data)

            else -> return skip()
        }
        return true
    }

    /** The record replaces mine when its rev is higher; a line taken back does not come again. True when it was taken. */
    private fun put(line: CallLine, moments: List<Moment> = emptyList(), older: Boolean = false): Boolean {
        parts?.seen?.add(line.id)
        val mine = byId[line.id]
        if (mine != null && (mine.stored.gone || line.rev <= mine.stored.line.rev)) return false
        for (moment in moments) running[moment] = Run(line.id, newestMs)
        // A moment goes on in the next record, but a place belongs to one exact text.
        val before = mine?.stored
        val still = before?.moments.orEmpty().filter { it !is Moment.Soft || line.shown.text == before?.line?.shown?.text }
        val wasCut = line.cut || before?.wasCut == true
        val stored = StoredLine(line, wasCut = wasCut, marks = marked[line.id].orEmpty(), moments = still + moments)
        if (mine != null) {
            mine.stored = stored
            return true
        }
        if (!older) forget { it.stored.gone }
        val kept = Kept(stored)
        byId[line.id] = kept
        // New lines come near the end, so their place is looked for from there.
        var at = inOrder.size
        while (at > 0 && ORDER.compare(inOrder[at - 1], kept) > 0) at--
        inOrder.add(at, kept)
        return true
    }

    /** What is seen for a moment because of this message, next to the line as it was before. */
    private fun momentsOf(type: String, data: JsonObject, line: CallLine): List<Moment> {
        val before = byId[line.id]?.stored?.line
        val changed = (data["changed"] as? JsonPrimitive)?.booleanOrNull == true
        if (type == "line.settled" && changed && before != null) {
            val at = newWords(before.shown.text, line.shown.text)
            return if (at.isEmpty()) emptyList() else listOf(Moment.Soft(at))
        }
        if (type != "fact.clear") return emptyList()
        // Without its fact there is no moment to show; the line itself is whole all the same.
        val factId = (data["fact_id"] as? JsonPrimitive)?.contentOrNull ?: return emptyList()
        val wasRed = before?.facts.orEmpty().any { it.id == factId && it.look.red }
        return listOfNotNull(
            if (changed) Moment.Corrected(factId) else null,
            if (wasRed) Moment.Cleared(factId, changed) else null
        )
    }

    /**
     * Ends the moments that were seen long enough. One that was over before it could be painted is never seen: a screen
     * that catches up shows no old "Clear".
     */
    private fun fade() {
        val now = clock()
        var next = Long.MAX_VALUE
        val runs = running.entries.iterator()
        while (runs.hasNext()) {
            val (moment, run) = runs.next()
            val kept = byId[run.lineId]
            val seen = kept?.stored?.moments.orEmpty().any { it === moment }
            val since = run.since ?: if (newestMs - run.atMs < moment.ms) now.also { run.since = it } else null
            val left = if (since == null) 0 else since + moment.ms - now
            if (seen && left > 0) {
                next = minOf(next, left)
                continue
            }
            runs.remove()
            if (kept != null && seen) kept.stored = kept.stored.copy(moments = kept.stored.moments.filter { it !== moment })
        }
        if (next < Long.MAX_VALUE) later(next, ended)
    }

    /** The proof of the deal is green, and the fact the open card is about wears the card's colour. */
    private fun mark() {
        val next = HashMap<String, Map<String, CallMark>>()
        fun give(mark: CallMark?, lineId: String?, factId: String?) {
            if (mark != null && lineId != null && factId != null) next[lineId] = next[lineId].orEmpty() + (factId to mark)
        }
        for (item in agreed.items) {
            for (proof in item.deal?.proof.orEmpty()) if (proof.kind == "this_call") give(CallMark.AGREED, proof.lineId, proof.factId)
        }
        card?.let { give(MARKS[it.level], it.why?.lineId, it.why?.factId) }
        for (id in marked.keys + next.keys) {
            val kept = byId[id] ?: continue
            val marks = next[id].orEmpty()
            if (kept.stored.marks != marks) kept.stored = kept.stored.copy(marks = marks)
        }
        marked = next
    }

    private fun forget(which: (Kept) -> Boolean) {
        inOrder.removeAll { kept -> which(kept).also { if (it) byId.remove(kept.stored.line.id) } }
    }

    /** One part of the whole call. The lines I have stay until the last part has said which ones there are. */
    private fun part(message: CallMessage): Boolean {
        val data = message.data.jsonObject
        val number = data.number("part")
        val lines = data["lines"] as? JsonArray ?: throw SerializationException("no lines")
        if (number == 1) {
            // Read before anything is replaced: a first part that cannot be read changes nothing.
            val nowState = data.part("call", CallState.serializer())
            val nowAgreed = data.part("agreed", Agreed.serializer())
            // A card or a sentence that cannot be read is lost alone. The computer writes null for none.
            val hasCard = data["card"].let { it != null && it != JsonNull }
            val nowCard = if (hasCard) read { data.part("card", CallCard.serializer()) } else null
            val nowSay = data["say"]?.takeIf { it != JsonNull }?.let { read { CallJson.decodeFromJsonElement(Say.serializer(), it) } }
            last = message.seq
            newestMs = message.atMs
            parts = Parts(message.seq)
            state = nowState
            agreed = nowAgreed
            card = nowCard?.takeIf { it.known }
            unknown = if (hasCard && card == null) nowCard?.id.orEmpty() else null
            say = nowSay
            mark()
        }
        val open = parts
        // Not the part that is missing, or one of another snapshot, whose first parts were lost.
        if (open == null || number != open.next || message.seq != open.seq) {
            if (missing == null) ask()
            return false
        }
        open.next++
        for (one in lines) {
            // One line that cannot be read is lost alone; the call still has it, so a copy I have stays.
            ((one as? JsonObject)?.get("id") as? JsonPrimitive)?.let { open.seen += it.content }
            read { put(CallJson.decodeFromJsonElement(CallLine.serializer(), one), older = true) }
        }
        if ((data["last"] as? JsonPrimitive)?.booleanOrNull != true) {
            expectMore()
        } else {
            parts = null
            missing = null
            if ((data["older"] as? JsonPrimitive)?.intOrNull == 0) forget { it.stored.line.id !in open.seen }
        }
        return true
    }

    private fun expectMore() {
        val mine = Any()
        missing = mine
        later(ASK_AGAIN_MS) { if (missing === mine) ask() }
    }

    private fun ask() {
        expectMore()
        needs(askFrom())
    }

    private fun startEmpty(newCall: String) {
        call = newCall
        last = 0
        newestMs = 0
        skipped = 0
        missing = null
        parts = null
        byId.clear()
        inOrder.clear()
        running.clear()
        marked = emptyMap()
        state = null
        card = null
        unknown = null
        say = null
        agreed = Agreed()
    }

    private fun <T> JsonObject.part(name: String, of: DeserializationStrategy<T>): T =
        CallJson.decodeFromJsonElement(of, get(name) ?: throw SerializationException("no $name"))

    private fun JsonObject.text(name: String): String = primitive(get(name), name).content

    private fun JsonObject.number(name: String): Int = primitive(get(name), name).intOrNull ?: throw SerializationException("no $name")

    private fun primitive(value: JsonElement?, name: String): JsonPrimitive =
        value as? JsonPrimitive ?: throw SerializationException("no $name")

    companion object {
        /** What is still missing after this long is asked for again. */
        const val ASK_AGAIN_MS = 2_000L

        private const val VERSION = 1
        private const val SNAPSHOT = "call.snapshot"

        /** The messages that carry a whole line. */
        private val LINE_TYPES = setOf(
            "line.words",
            "line.final",
            "line.settled",
            "line.translation",
            "fact.checking",
            "fact.clear",
            "fact.ask",
            "fact.unsure",
            "fact.not_checked"
        )

        /** The colour of a card on the fact it is about. Red is the fact's own look, not a mark. */
        private val MARKS = mapOf("amber" to CallMark.DIFF, "teal" to CallMark.HINT, "green" to CallMark.AGREED)

        /** Two lines that start together stand in the order of their side and number. */
        private val ORDER = compareBy<Kept>({ it.startMs }, { it.side }, { it.n })
    }
}
