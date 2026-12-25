package com.echoledger.mobile.madad.call

import com.echoledger.mobile.madad.Added
import com.echoledger.mobile.madad.CallPerson
import com.echoledger.mobile.net.ApiException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Job
import kotlinx.coroutines.async
import kotlinx.coroutines.coroutineScope
import kotlinx.coroutines.ensureActive
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import kotlinx.coroutines.withTimeoutOrNull
import kotlinx.serialization.Serializable

/** What the question who a call is with needs of the app. Each may throw what the server said, or that nobody answered. */
internal interface PeopleHost {
    /** The app lock is open for this, or there is none. Names of other people's files never stand over another app before. */
    suspend fun unlocked(): Boolean

    /** Our user's own files. */
    suspend fun everybody(): List<CallPerson>

    /** The server's suggestions for the call that runs. They are a question: nothing of a file is asked for because of them. */
    suspend fun maybe(): WhoAnswer

    suspend fun add(name: String): CallPerson
}

/** `POST /api/madad/calls/who` (docs/MADAD_API.md, MM-16b): who may be on the call. */
@Serializable
class WhoAnswer(val files: List<File> = emptyList()) {
    @Serializable
    class File(val id: String, val name: String, val kind: String? = null, val why: String = "")
}

/** The list behind "Who is this call with?": read each time it is opened, and kept nowhere. */
internal class CallPeople(private val host: PeopleHost, private val scope: CoroutineScope) {
    /** [people] null: on their way, or they did not come ([failed]). [names]: by id, of everybody who was in a list so far. */
    class Now(
        val open: Boolean = false,
        val people: List<CallPerson>? = null,
        val failed: Boolean = false,
        val names: Map<String, String> = emptyMap()
    )

    private val state = MutableStateFlow(Now())
    val now: StateFlow<Now> = state.asStateFlow()

    private var reads: Job? = null

    fun open() {
        reads?.cancel()
        reads = scope.launch {
            if (!host.unlocked()) return@launch
            ensureActive()
            read()
        }
    }

    /** The list did not come: once more. */
    fun again() {
        reads?.cancel()
        reads = scope.launch { read() }
    }

    fun close() {
        reads?.cancel()
        state.update { Now(names = it.names) }
    }

    /** Somebody new, who is picked with it. */
    suspend fun add(name: String, pick: (String) -> Unit): Added = try {
        val made = host.add(name)
        // In the list before they are picked, so the head of the call knows the name.
        state.update { Now(it.open, it.people?.plus(made), it.failed, it.names + (made.id to made.name)) }
        pick(made.id)
        Added.DONE
    } catch (e: java.io.IOException) {
        if ((e as? ApiException)?.code == "validation_failed") Added.TAKEN else Added.FAILED
    }

    private suspend fun read() = coroutineScope {
        state.update { Now(open = true, names = it.names) }
        // Outside of this one: an answer that is late must not hold the list up.
        val asked = scope.async { runCatching { host.maybe() }.getOrDefault(WhoAnswer()) }
        val maybe = async { withTimeoutOrNull(WHO_MS) { asked.await() } ?: WhoAnswer() }
        val all = try {
            host.everybody()
        } catch (e: java.io.IOException) {
            null
        }
        val people = all?.let { inOrder(it, maybe.await()) }
        ensureActive()
        state.update { Now(true, people, people == null, it.names + people.orEmpty().associate { one -> one.id to one.name }) }
    }

    companion object {
        /** The list waits this long for the suggestions: a name that comes later would move the others under the finger. */
        const val WHO_MS = 1_500L

        private val WHY = listOf("number", "email", "name", "title", "last").associateWith { "pick.why.$it" }

        /** The ones it may be stand first, at most two, each with the reason. Everybody is there once. */
        fun inOrder(all: List<CallPerson>, who: WhoAnswer): List<CallPerson> {
            val first = who.files.take(2).map { CallPerson(it.id, it.name, it.kind == TEAM, WHY[it.why]) }.distinctBy { it.id }
            return first + all.filter { one -> first.none { it.id == one.id } }.distinctBy { it.id }
        }

        const val TEAM = "team"
    }
}
