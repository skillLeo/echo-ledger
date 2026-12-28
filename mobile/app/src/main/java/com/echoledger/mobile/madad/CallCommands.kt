package com.echoledger.mobile.madad

import androidx.compose.runtime.Immutable
import com.echoledger.mobile.madad.agreed.CardNow
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.put

/**
 * What the person tells the part that records (docs/MADAD_CONTRACT.md section 7). It has no answer of its own: what changes
 * comes as a normal message.
 */
internal data class CallCommand(val name: String, val data: JsonObject = JsonObject(emptyMap())) {
    /** As it is sent. [id] is new for each tap, so one that arrives twice counts once. */
    fun message(call: String, id: String): String = buildJsonObject {
        put("v", 1)
        put("command", name)
        put("command_id", id)
        put("call", call)
        put("data", data)
    }.toString()

    companion object {
        val READ_BACK = CallCommand("agreed.read_back")
        val I_SAID_IT = CallCommand("agreed.i_said_it")
        val THEY_SAID_YES = CallCommand("agreed.they_said_yes")
        val STOP_READING = CallCommand("agreed.stop")

        fun closeCard(id: String) = about("card.close", id, key = "card_id")

        /** What our user says to a warning. Both are counted, and a check that is wrong too often goes off by itself. */
        fun notImportant(id: String) = about("card.not_important", id, key = "card_id")
        fun wrong(id: String) = about("card.wrong", id, key = "card_id")
        fun another(id: String) = about("say.another", id)
        fun closeSay(id: String) = about("say.close", id)

        /** Without words: any good answer to the other side's newest line. */
        val ASK = about("say.ask", "", key = "text")

        fun level(level: String) = about("level.set", level, key = "level")

        /** Whose file is read during the call; null: nobody's. */
        fun pickFile(id: String?) = CallCommand("file.pick", JsonObject(mapOf("file_id" to JsonPrimitive(id))))

        /** [reading]: its place in the fact's list of what was heard. */
        fun pick(why: Why, reading: Int) = CallCommand(
            "fact.pick",
            buildJsonObject {
                put("line_id", why.lineId)
                put("fact_id", why.factId)
                put("reading", reading)
            }
        )

        /** A grey value of a line that was cut has one reading, and our user says that it is right. */
        fun right(line: String, fact: String) = pick(Why(line, fact), reading = 0)

        /** The whole line: every value in it that nobody is sure of. */
        fun hearAgain(line: String) = about("line.listen_again", line, key = "line_id")

        private fun about(name: String, what: String, key: String = "id"): CallCommand =
            CallCommand(name, JsonObject(mapOf(key to JsonPrimitive(what))))
    }
}

/**
 * What a tap on a call screen does. One that is null has nothing behind it, so its button is not drawn: a button that does
 * nothing is worse than none.
 */
@Immutable
internal class CallActions(
    val send: (CallCommand) -> Unit,
    val back: (() -> Unit)? = null,
    val adjust: (() -> Unit)? = null,
    val languages: (() -> Unit)? = null,
    val mark: (() -> Unit)? = null,
    val pause: (() -> Unit)? = null,
    val resume: (() -> Unit)? = null,
    val stop: (() -> Unit)? = null,
    val openAndCall: (() -> Unit)? = null,
    /** Opens the card for the other side. The person sends it, nothing goes out by itself. */
    val sendCard: (() -> Unit)? = null,
    /** How that card stands: why it cannot go yet, and what came back from the client's page. */
    val card: CardNow? = null,
    /** Plays the moment a proof stands on, only into the person's own ear. */
    val hear: ((Proof) -> Unit)? = null,
    /** Asks who the call is with. */
    val person: (() -> Unit)? = null
) {
    /** The same, and [person] asks who the call is with. */
    fun asking(person: (() -> Unit)?) =
        CallActions(send, back, adjust, languages, mark, pause, resume, stop, openAndCall, sendCard, card, hear, person)
}
