package com.echoledger.mobile.madad.after

import com.echoledger.mobile.data.ApiJson
import java.io.File
import java.io.IOException
import java.time.Instant
import java.time.ZoneId
import kotlinx.serialization.KSerializer
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.contentOrNull

/** Answers of the server for invented people, as it gave them: src/test/resources/madad/after. */
internal object AfterSample {
    val NOW: Instant = Instant.parse("2027-01-05T10:00:00Z")
    val ZONE: ZoneId = ZoneId.of("Asia/Riyadh")

    fun json(name: String, language: String = "en"): String =
        checkNotNull(javaClass.getResource("/madad/after/$name-$language.json")) { "$name-$language" }.readText()

    fun call(name: String, language: String = "en"): CallPage = read(CallPage.serializer(), name, language)

    fun send(name: String, language: String = "en"): SendPage = read(SendPage.serializer(), name, language)

    fun answer(name: String, language: String = "en"): AnswerPage = read(AnswerPage.serializer(), name, language)

    fun fair(language: String = "en"): Fair = read(Fair.serializer(), "fair", language)

    /** James wants something else on two lines. */
    fun two(language: String = "en"): AnswerPage = answer("change", language).let { one ->
        val first = one.changes.single()
        val second = first.copy(id = "c-second", old = "14 January", new = "18 January", call = emptyList())
        one.copy(atOnce = false, changes = listOf(first, second))
    }

    private fun <T> read(kind: KSerializer<T>, name: String, language: String): T = ApiJson.decodeFromString(kind, json(name, language))
}

/** The server of the page after a call, with what was asked of it. */
internal class FakeAfter(
    var call: CallPage = AfterSample.call("ready"),
    var send: SendPage = AfterSample.send("next"),
    var answer: AnswerPage = AfterSample.answer("change")
) : AfterSource {
    /** What was pressed, in its order: the name of the door and what went with it. */
    val pressed = mutableListOf<Pair<String, JsonObject>>()
    var reads = 0

    /** Thrown by the next press of that name, once. */
    val fails = mutableMapOf<String, IOException>()

    /** Every answer is this, as for a page that is gone. */
    var broken: IOException? = null
    var afterChange: (JsonObject) -> CallPage = { call }
    var afterReply: AnswerPage = AfterSample.answer("agreed")
    var fair: Fair = AfterSample.fair()

    private fun press(name: String, with: JsonObject = JsonObject(emptyMap())) {
        broken?.let { throw it }
        pressed += name to with
        fails.remove(name)?.let { throw it }
    }

    private fun <T> read(answer: () -> T): T {
        reads++
        broken?.let { throw it }
        return answer()
    }

    fun last(name: String): JsonObject = pressed.last { it.first == name }.second

    fun count(name: String): Int = pressed.count { it.first == name }

    override suspend fun call(session: String): CallPage = read { call }

    override suspend fun want(session: String, voice: String?): CallPage {
        press("want", JsonObject(mapOf("voice" to JsonPrimitive(voice))))
        return call
    }

    override suspend fun change(session: String, press: JsonObject): CallPage {
        press("change", press)
        call = afterChange(press)
        return call
    }

    override suspend fun next(session: String, seen: String): SendPage {
        press("next", JsonObject(mapOf("seen" to JsonPrimitive(seen))))
        return send
    }

    override suspend fun toSend(page: String): SendPage = read { send }

    override suspend fun send(page: String, order: JsonObject): Sent {
        press("send", order)
        return Sent("https://wa.me/966500004711?text=hello", "hello https://example.test/m/a/x", order.text("to").ifEmpty { "them" })
    }

    override suspend fun pressed(page: String, to: String): SendPage {
        press("pressed", JsonObject(mapOf("to" to JsonPrimitive(to))))
        return send
    }

    override suspend fun answer(page: String): AnswerPage = read { answer }

    override suspend fun look(page: String, reply: JsonObject): Fair {
        press("look", reply)
        return fair
    }

    override suspend fun reply(page: String, reply: JsonObject): AnswerPage {
        press("reply", reply)
        answer = afterReply
        return answer
    }

    override suspend fun paper(page: String, into: File): File {
        press("paper")
        return File(into, "page.pdf").apply { writeText("%PDF") }
    }
}

/** What would leave the app. */
internal class FakeDoor(override var hasWhatsApp: Boolean = true) : AfterDoor {
    val opened = mutableListOf<String>()
    var opens = true

    override fun whatsApp(chat: String?, text: String): Boolean = open("whatsapp $chat")

    override fun share(text: String): Boolean = open("share $text")

    override fun folder(): File = File(System.getProperty("java.io.tmpdir"), "after-${System.nanoTime()}").apply {
        mkdirs()
        deleteOnExit()
    }

    override fun paper(file: File): Boolean = open("paper ${file.name}")

    private fun open(what: String): Boolean {
        opened += what
        return opens
    }
}

internal class FakeAsks(override var asks: Asks = Asks.WithPrice) : AskChoice

internal fun JsonObject.text(name: String): String = (this[name] as? JsonPrimitive)?.contentOrNull.orEmpty()
