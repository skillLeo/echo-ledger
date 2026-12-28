package com.echoledger.mobile.madad.after

import com.echoledger.mobile.madad.people.Trouble
import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.net.ApiException
import com.echoledger.mobile.net.NotPairedException
import java.io.File
import java.io.IOException
import kotlinx.serialization.KSerializer
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.put

/** Where the page after a call is read and what is pressed on it. A press gives the page as it stands after it. */
interface AfterSource {
    suspend fun call(session: String): CallPage

    /** Our user wants the page; [voice] says which voice of the recording is theirs. */
    suspend fun want(session: String, voice: String? = null): CallPage

    suspend fun change(session: String, press: JsonObject): CallPage

    /** "Check" is done: the page [seen] is made, for our user alone. */
    suspend fun next(session: String, seen: String): SendPage

    suspend fun toSend(page: String): SendPage

    /** Gives what the phone opens; the message goes out when our user presses Send there. */
    suspend fun send(page: String, order: JsonObject): Sent

    /** Our user says that they pressed Send in WhatsApp. */
    suspend fun pressed(page: String, to: String): SendPage

    suspend fun answer(page: String): AnswerPage

    /** A fair text to what was chosen. Saves nothing. */
    suspend fun look(page: String, reply: JsonObject): Fair

    suspend fun reply(page: String, reply: JsonObject): AnswerPage

    suspend fun paper(page: String, into: File): File
}

/** The server, in the app's [language]. Every answer is asked for new and kept nowhere. */
class ServerAfter(private val language: String, private val api: suspend () -> ApiClient?) : AfterSource {
    override suspend fun call(session: String) = ask(listOf("calls", session, "page"), CallPage.serializer())

    override suspend fun want(session: String, voice: String?) =
        ask(listOf("calls", session, "page", "want"), CallPage.serializer(), buildJsonObject { voice?.let { put("voice", it) } })

    override suspend fun change(session: String, press: JsonObject) =
        ask(listOf("calls", session, "page", "change"), CallPage.serializer(), press)

    override suspend fun next(session: String, seen: String) =
        ask(listOf("calls", session, "page", "next"), SendPage.serializer(), buildJsonObject { put("seen", seen) })

    override suspend fun toSend(page: String) = ask(listOf("pages", page, "send"), SendPage.serializer())

    override suspend fun send(page: String, order: JsonObject) = ask(listOf("pages", page, "send"), Sent.serializer(), order)

    override suspend fun pressed(page: String, to: String) =
        ask(listOf("pages", page, "pressed"), SendPage.serializer(), buildJsonObject { put("to", to) })

    override suspend fun answer(page: String) = ask(listOf("pages", page, "answer"), AnswerPage.serializer())

    override suspend fun look(page: String, reply: JsonObject) = ask(listOf("pages", page, "answer"), Fair.serializer(), reply)

    override suspend fun reply(page: String, reply: JsonObject) = ask(listOf("pages", page, "answer"), AnswerPage.serializer(), reply)

    override suspend fun paper(page: String, into: File) = client().pageAfterCallPdf(page, language, into)

    private suspend fun <T> ask(path: List<String>, answer: KSerializer<T>, press: JsonObject? = null): T =
        client().pageAfterCall(path, language, answer, press)

    private suspend fun client() = api() ?: throw NotPairedException()
}

/** Why a press changed nothing. [text] is the server's own sentence, in the app's language, where it has one for it. */
internal class Refusal(val trouble: Trouble, val text: String?, val code: String?, private val body: JsonObject?) {
    /** The rules of our user that it breaks, and what is sent back when they want it anyway. */
    val rules: List<String> = (body?.get("rules") as? JsonArray).orEmpty()
        .mapNotNull { (it as? JsonPrimitive)?.contentOrNull }
    val sure: String = word("sure")
    val sureText: String = word("sure_text")

    /** The change of the other person that it is about. */
    val change: String = word("change")

    private fun word(name: String): String = (body?.get(name) as? JsonPrimitive)?.contentOrNull.orEmpty()

    companion object {
        /** A sentence without a code is not one of these pages', so it is not shown. */
        fun of(e: IOException): Refusal {
            val said = (e as? ApiException)?.takeIf { it.code != null && it.status in OURS }
            return Refusal(Trouble.of(e), said?.message, said?.code, said?.body)
        }

        private val OURS = setOf(409, 422)
    }
}
