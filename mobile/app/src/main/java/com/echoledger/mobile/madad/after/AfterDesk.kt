package com.echoledger.mobile.madad.after

import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateMapOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import com.echoledger.mobile.madad.people.Load
import com.echoledger.mobile.madad.people.Trouble
import java.io.IOException
import java.util.UUID
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.launch
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.put

/** A page of the server while it is open: read again, or given by a press. */
internal class Paper<T : Any>(private val read: suspend () -> T) {
    var now: Load<T> by mutableStateOf(Load.Waits)
        private set

    val answer: T? get() = (now as? Load.Here<T>)?.answer

    /** Counts the presses, so what was read before one never stands over what it gave. */
    private var turn = 0

    fun put(answer: T) {
        turn++
        now = Load.Here(answer)
    }

    suspend fun again() {
        val mine = turn
        val got = try {
            Load.Here(read())
        } catch (e: IOException) {
            val why = Trouble.of(e)
            val had = now as? Load.Here<T>
            if (had == null || why == Trouble.Gone || why == Trouble.ReadOnly) Load.Broken(why) else Load.Here(had.answer, why)
        }
        if (mine == turn) now = got
    }
}

/** One press at a time: a second one while the first is under way does nothing. */
internal abstract class Desk(private val scope: CoroutineScope) {
    /** What stands in the fields of this page, and where it was scrolled to. */
    val fields = Kept()

    /** The press that is under way, by its name. */
    var busy by mutableStateOf<String?>(null)
        private set

    /** Why the last press changed nothing. */
    var refusal by mutableStateOf<Refusal?>(null)

    /** No app could open. */
    var nothingOpened by mutableStateOf(false)

    protected fun press(name: String, work: suspend () -> Unit) {
        if (busy != null) return
        busy = name
        refusal = null
        nothingOpened = false
        scope.launch {
            try {
                work()
            } catch (e: IOException) {
                refused(Refusal.of(e))
            } finally {
                busy = null
            }
        }
    }

    protected open suspend fun refused(why: Refusal) {
        refusal = why
    }
}

/** How the page goes out. */
internal enum class How { WhatsApp, Link, Paper }

/** The message beside the link, as our user leaves it. */
internal class Letter {
    /** What was typed; null: as it was written for them. */
    var typed by mutableStateOf<String?>(null)

    /** Our user took every word out. The one that was written for them would go instead, so nothing goes. */
    val isEmpty: Boolean get() = typed?.isBlank() == true
    var locks by mutableStateOf(true)

    /** The server asks for the digits of one person's phone. They go out for that person alone, and are gone after it. */
    var asked by mutableStateOf<Digits?>(null)
}

/** The last digits of the phone of [who], asked for in the words [asks]. */
internal class Digits(val who: String?, val asks: String) {
    var typed by mutableStateOf("")
}

/** "Send": each press opens WhatsApp or the share sheet once, with the message in it. */
internal class SendDesk(
    val page: String,
    private val source: AfterSource,
    private val door: AfterDoor,
    scope: CoroutineScope,
    val letter: Letter = Letter()
) : Desk(scope) {
    val paper = Paper { source.toSend(page) }

    /** The same press twice, as after a line that broke, is one link. */
    private var stamp = newStamp()

    fun send(how: How, to: String? = null, again: Boolean = false, reminder: Boolean = false) {
        val now = paper.answer ?: return
        if (letter.isEmpty && how != How.Paper && !reminder) return
        press(how.name + to.orEmpty()) { deliver(how, now, to, again, reminder) }
    }

    /** "Yes, I did." */
    fun pressed(to: String) = press("pressed$to") { paper.put(source.pressed(page, to)) }

    suspend fun deliver(how: How, now: SendPage, to: String? = null, again: Boolean = false, reminder: Boolean = false) {
        if (how == How.Paper) {
            nothingOpened = !door.paper(source.paper(page, door.folder()))
            return
        }
        val sent = try {
            source.send(page, order(how, now, to, again, reminder))
        } catch (e: com.echoledger.mobile.net.ApiException) {
            if (e.code == NEEDS_DIGITS) letter.asked = Digits(to, e.message.orEmpty())
            throw e
        }
        stamp = newStamp()
        letter.asked = null
        nothingOpened = !(if (how == How.WhatsApp) door.whatsApp(sent.open, sent.text) else door.share(sent.text))
        paper.again()
    }

    private fun order(how: How, now: SendPage, to: String?, again: Boolean, reminder: Boolean): JsonObject = buildJsonObject {
        put("how", if (how == How.WhatsApp) "whatsapp" else "link")
        to?.let { put("to", it) }
        put("seen", now.seen)
        put("press", stamp)
        // Never left out: a link that is sent once more keeps no older choice.
        put("locks", letter.locks)
        letter.asked?.takeIf { letter.locks && it.who == to && it.typed.isNotBlank() }?.let { put("last4", it.typed) }
        if (!reminder) {
            letter.typed?.let {
                put("message", it)
                put("language", now.language)
            }
        }
        if (reminder) put("reminder", true)
        if (again) put("again", true)
    }

    private companion object {
        const val NEEDS_DIGITS = "last4_needed"

        fun newStamp(): String = UUID.randomUUID().toString()
    }
}

/** A call after it ended: "What now?", then "Check" with "Send" under it. */
internal class CallDesk(
    private val session: String,
    private val source: AfterSource,
    private val door: AfterDoor,
    private val scope: CoroutineScope
) : Desk(scope) {
    val paper = Paper { source.call(session) }

    /** "Check" is open. */
    var checking by mutableStateOf(false)

    /** "Check and send" was pressed before there was a page: it opens as soon as it is made. */
    var going by mutableStateOf(false)
        private set

    /** Only a copy goes out: nobody is asked for an answer. */
    var copy by mutableStateOf(false)
        private set

    val letter = Letter()

    /** The page went out, or its message is read once more before it does. */
    var send by mutableStateOf<SendDesk?>(null)

    /** Kept after a line that broke: the same press again is then the same link. */
    private var made: SendDesk? = null

    fun check(onlyCopy: Boolean = false) {
        val page = paper.answer ?: return
        copy = onlyCopy
        when {
            page.check != null -> checking = true

            page.canWant -> {
                going = true
                press("want") { take(source.want(session)) }
            }

            else -> going = page.state == "waiting"
        }
    }

    /** "This is me", beside one of the voices. */
    fun mine(voice: String) {
        going = true
        press("voice$voice") { take(source.want(session, voice)) }
    }

    /** A button of the page, with what our user typed for it. */
    fun change(button: Press, typed: Map<String, JsonElement> = emptyMap(), done: () -> Unit = {}) = press(nameOf(button)) {
        val body = JsonObject(button.with + typed + mapOf("do" to JsonPrimitive(button.`do`), "id" to JsonPrimitive(button.id)))
        take(source.change(session, body))
        done()
    }

    fun nameOf(button: Press): String = "${button.`do`} ${button.id} ${button.text}"

    fun send(how: How) {
        val sheet = paper.answer?.check ?: return
        val seen = sheet.seen ?: return
        if (letter.isEmpty && how != How.Paper) return
        press(how.name) {
            val next = source.next(session, seen)
            val desk = made?.takeIf { it.page == next.page } ?: SendDesk(next.page, source, door, scope, letter)
            made = desk
            desk.paper.put(next)
            // Another message than the one they read never goes out unread, nor one to several people at once.
            val isRead = letter.typed != null || next.message == sheet.send?.message
            if (how == How.Paper || (isRead && next.people.size <= 1)) {
                desk.deliver(how, next)
                nothingOpened = desk.nothingOpened
                desk.nothingOpened = false
            }
            if (how != How.Paper) send = desk
        }
    }

    private fun take(page: CallPage) {
        paper.put(page)
        arrived()
    }

    /** What was read last may be what "Check and send" waited for. */
    fun arrived() {
        val page = paper.answer ?: return
        if (going && page.check != null) checking = true
        if (page.check != null || page.state == "failed" || page.state == "none") going = false
        if (page.check == null) checking = false
    }

    override suspend fun refused(why: Refusal) {
        super.refused(why)
        going = false
        // Somebody changed it meanwhile: the new one is read before the next press.
        if (why.trouble == Trouble.Changed || why.code == "changed") paper.again()
    }
}

/** The answer of the other person: one change after the other, then our user's answer to all of them. */
internal class AnswerDesk(
    private val page: String,
    private val source: AfterSource,
    private val door: AfterDoor,
    private val scope: CoroutineScope
) : Desk(scope) {
    val paper = Paper { source.answer(page) }

    /** The change that is on the screen. */
    var at by mutableIntStateOf(0)
        private set

    /** All of them are answered, and the answer is read once more before it goes out. */
    var last by mutableStateOf(false)
        private set

    /** Something else is offered for the change on the screen. */
    var offering by mutableStateOf(false)

    /** A short message about the page is written. */
    var telling by mutableStateOf<SendDesk?>(null)
        private set

    fun tell() {
        telling = SendDesk(page, source, door, scope)
    }

    fun told() {
        telling = null
    }

    val chosen = mutableStateMapOf<String, String>()
    val typed = mutableStateMapOf<String, Map<String, String>>()
    var fair by mutableStateOf<Fair?>(null)
        private set
    var note by mutableStateOf("")

    private var mark: String? = null

    val now: AnswerPage.Change? get() = paper.answer?.changes?.getOrNull(at)

    /** Accepting this one sends the answer: everything is accepted as it was asked. */
    val endsIt: Boolean
        get() {
            val answer = paper.answer ?: return false
            return answer.atOnce && at == answer.changes.lastIndex && answer.changes.dropLast(1).all { chosen[it.id] == ACCEPT }
        }

    fun choose(how: String, offer: Map<String, String> = emptyMap()) {
        val answer = paper.answer ?: return
        val change = now ?: return
        if (busy != null) return
        chosen[change.id] = how
        if (how == OFFER) typed[change.id] = offer else typed.remove(change.id)
        offering = false
        fields.drop(offerOf(change.id))
        refusal = null
        when {
            at < answer.changes.lastIndex -> at++

            answer.atOnce && answer.changes.all { chosen[it.id] == ACCEPT } -> reply()

            else -> press("look") {
                fair = if (answer.fair) source.look(page, body("look")) else null
                note = fair?.note.orEmpty()
                last = true
            }
        }
    }

    /** [sure]: it breaks a rule of our user, and they want it anyway. */
    fun reply(sure: String = "") = press("reply") { paper.put(source.reply(page, body("reply", sure))) }

    fun end(takeBack: Boolean) = press("end") { paper.put(source.reply(page, body(if (takeBack) "take_back" else "close"))) }

    fun share() = press("paper") { nothingOpened = !door.paper(source.paper(page, door.folder())) }

    /** One step back. False: this was the first, so the page is left. */
    fun back(): Boolean {
        refusal = null
        when {
            offering -> offering = false
            last -> last = false
            at > 0 -> at--
            else -> return false
        }
        return true
    }

    /** Another version is on the page: what was chosen for the one before says nothing about it. */
    fun settle() {
        val answer = paper.answer ?: return
        val stands = "${answer.version} ${answer.seen} ${answer.screen}"
        if (mark != null && mark != stands) {
            at = 0
            last = false
            offering = false
            for (id in chosen.keys + answer.changes.map { it.id }) fields.drop(offerOf(id))
            chosen.clear()
            typed.clear()
            fair = null
            note = ""
        }
        mark = stands
    }

    override suspend fun refused(why: Refusal) {
        super.refused(why)
        // It is about one of the changes: that one is on the screen again.
        val about = paper.answer?.changes?.indexOfFirst { it.id == why.change } ?: -1
        if (about >= 0) {
            at = about
            last = false
        }
        if (why.trouble == Trouble.Changed || why.code == "changed" || why.code == "over") paper.again()
    }

    private fun body(what: String, sure: String = ""): JsonObject = buildJsonObject {
        val answer = paper.answer ?: return@buildJsonObject
        put("do", what)
        put("a", JsonObject(chosen.mapValues { JsonPrimitive(it.value) }))
        put("o", JsonObject(typed.mapValues { one -> JsonObject(one.value.mapValues { JsonPrimitive(it.value) }) }))
        put("seen", answer.seen)
        put("version", answer.version)
        put("note", note)
        put("sure", sure)
    }

    companion object {
        const val ACCEPT = "accept"
        const val KEEP = "keep"
        const val OFFER = "offer"

        /** The name under which a typed offer is kept until it is taken. */
        fun offerOf(change: String) = "offer $change"
    }
}
