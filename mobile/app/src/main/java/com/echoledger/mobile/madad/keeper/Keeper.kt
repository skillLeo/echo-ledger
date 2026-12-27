package com.echoledger.mobile.madad.keeper

import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import kotlinx.serialization.json.put

/** Where a call is: the steady clock, which also goes on while the phone sleeps, and the place in the recording. */
data class CallTime(val steadyMs: Long, val recMs: Long)

/** What leaves the keeper, in its order. */
internal sealed interface Leaves

/** A message with its number: for every screen that follows and for the relay. */
internal class KeptMessage(val seq: Long, val type: String, val json: String) : Leaves

/** A job for the relay alone. */
internal class KeptJob(val json: String) : Leaves

/** Whose [file] our user picked for the call, as a state of it says; null: nobody's. */
internal class Picks(val file: String?) {
    companion object {
        /** Null when [leaves] is no state of the call. */
        fun of(leaves: Leaves): Picks? {
            val state = (leaves as? KeptMessage)?.takeIf { it.type == "call.state" } ?: return null
            val data = runCatching { Json.parseToJsonElement(state.json).jsonObject["data"]?.jsonObject }.getOrNull() ?: return null
            return Picks((data["file_id"] as? JsonPrimitive)?.contentOrNull)
        }
    }
}

/** One answer of the keeper. */
internal sealed interface KeeperAnswer {
    /** [dueMs]: when it wants to be asked again, on the steady clock; null when nothing is due. */
    class Given(val leaves: List<Leaves>, val dueMs: Long?) : KeeperAnswer

    /** The rules broke at [place] in the code. This record is gone; [Keeper.open] begins a new one. */
    class Broke(val place: String) : KeeperAnswer

    companion object {
        /** Reads the lines of services/madad-phone/src/call.rs. */
        fun read(answer: ByteArray?): KeeperAnswer {
            // No memory for the answer: what it said is lost, and with it the numbers. Only a new record is right again.
            val lines = answer?.decodeToString()?.split('\n') ?: return Broke("no memory")
            val leaves = ArrayList<Leaves>(lines.size)
            var due: Long? = null
            for (line in lines) {
                when (line.firstOrNull()) {
                    'n' -> due = line.substring(1).toLong().takeIf { it >= 0 }

                    'm' -> {
                        val seqEnd = line.indexOf(' ')
                        val typeEnd = line.indexOf(' ', seqEnd + 1)
                        leaves +=
                            KeptMessage(
                                line.substring(1, seqEnd).toLong(),
                                line.substring(seqEnd + 1, typeEnd),
                                line.substring(typeEnd + 1)
                            )
                    }

                    'j' -> leaves += KeptJob(line.substring(1))

                    'b' -> return Broke(line.substring(1))
                }
            }
            return Given(leaves, due)
        }
    }
}

/** What holds the record of a call. One thread uses it, from its making to [close]. */
internal interface CallRecord : AutoCloseable {
    /** Begins [call], an id that was never used, with the whole first [state] (`call.state`, contract 6.4). */
    fun open(call: String, at: CallTime, state: String): KeeperAnswer

    /** From the app: the words of the first ear, the call, the names, what the person taps. */
    fun app(at: CallTime, input: String): KeeperAnswer

    /** From the relay: results only, everything else is dropped in there. */
    fun relay(at: CallTime, result: String): KeeperAnswer

    /** Time has passed: at [KeeperAnswer.Given.dueMs]. */
    fun tick(at: CallTime): KeeperAnswer

    /** What a screen gets that comes late: from message [from] on, or the whole call with its newest [lines]. */
    fun catchUp(from: Long?, lines: Int?): KeeperAnswer

    /** Numbers for the log, never a word. */
    fun counts(): String
}

/** The record with all its rules, in the library. A fault in them comes back as [KeeperAnswer.Broke], not as an exception. */
internal class Keeper(
    /** Whether the second ear hears every line of our user. In a call the server's setting decides, and the app asks for nothing more. */
    private val hearAllOfMe: Boolean = false
) : CallRecord {
    /** The record in the library. Read by tests only. */
    internal var handle = KeeperLibrary.create()
        private set

    override fun open(call: String, at: CallTime, state: String): KeeperAnswer = KeeperAnswer.read(
        KeeperLibrary.open(handle, call.encodeToByteArray(), at.steadyMs, at.recMs, state.encodeToByteArray(), hearAllOfMe)
    )

    override fun app(at: CallTime, input: String): KeeperAnswer =
        KeeperAnswer.read(KeeperLibrary.app(handle, at.steadyMs, at.recMs, input.encodeToByteArray()))

    override fun relay(at: CallTime, result: String): KeeperAnswer =
        KeeperAnswer.read(KeeperLibrary.relay(handle, at.steadyMs, at.recMs, result.encodeToByteArray()))

    override fun tick(at: CallTime): KeeperAnswer = KeeperAnswer.read(KeeperLibrary.tick(handle, at.steadyMs, at.recMs))

    override fun catchUp(from: Long?, lines: Int?): KeeperAnswer =
        KeeperAnswer.read(KeeperLibrary.catchUp(handle, from ?: -1, lines?.toLong() ?: -1))

    override fun counts(): String = KeeperLibrary.counts(handle)?.decodeToString().orEmpty()

    override fun close() {
        KeeperLibrary.close(handle)
        handle = 0
    }

    companion object {
        /** How the library comes in. Only tests on a computer say otherwise: theirs lies in a folder of its own. */
        @androidx.annotation.VisibleForTesting
        @Volatile
        internal var library: () -> Unit = { System.loadLibrary("madad_phone") }

        /** Loads the library. False when this app has none for this processor: a missing library is an Error, not an Exception. */
        fun load(): Boolean = try {
            library()
            true
        } catch (missing: LinkageError) {
            false
        }
    }
}

/**
 * A call without the library: every screen that follows still reads how the call stands, and that its checks are paused
 * ("This call has no checks. Captions continue."). It knows no lines and has nothing for the relay.
 */
internal class BareRecord : CallRecord {
    private var call = ""
    private var state = JsonObject(emptyMap())
    private var newest: KeptMessage? = null

    override fun open(call: String, at: CallTime, state: String): KeeperAnswer {
        this.call = call
        this.state = JsonObject(Json.parseToJsonElement(state).jsonObject + ("checks" to JsonPrimitive("paused")))
        newest = null
        return say(at)
    }

    override fun app(at: CallTime, input: String): KeeperAnswer {
        val said = Json.parseToJsonElement(input).jsonObject
        if (said["in"]?.jsonPrimitive?.content != "call") return NOTHING
        val change = said.getValue("data").jsonObject.filterKeys { it != "checks" }
        state = JsonObject((state + change).filterValues { it != JsonNull })
        if (change["state"] == JsonPrimitive("ended")) state = JsonObject(state + ("checks" to JsonPrimitive("off")))
        return say(at)
    }

    private fun say(at: CallTime): KeeperAnswer {
        val seq = (newest?.seq ?: 0) + 1
        val json = buildJsonObject {
            put("v", 1)
            put("seq", seq)
            put("type", TYPE)
            put("call", call)
            put("at_ms", at.recMs)
            put("data", state)
        }
        val message = KeptMessage(seq, TYPE, json.toString())
        newest = message
        return KeeperAnswer.Given(listOf(message), null)
    }

    override fun relay(at: CallTime, result: String): KeeperAnswer = NOTHING

    override fun tick(at: CallTime): KeeperAnswer = NOTHING

    /** Its newest message says everything there is. */
    override fun catchUp(from: Long?, lines: Int?): KeeperAnswer =
        KeeperAnswer.Given(listOfNotNull(newest?.takeIf { from == null || from <= it.seq || from > it.seq + 1 }), null)

    override fun counts(): String = "no library"

    override fun close() = Unit

    private companion object {
        const val TYPE = "call.state"
        val NOTHING = KeeperAnswer.Given(emptyList(), null)
    }
}
