package com.echoledger.mobile.madad.people

import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import com.echoledger.mobile.net.ApiException
import java.io.IOException
import kotlinx.coroutines.NonCancellable
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.withContext
import kotlinx.coroutines.withTimeoutOrNull

/** What the last press led to, as long as it is still true. */
internal enum class OldNote { Dearer, Stopped }

/**
 * The earlier calls of one person while the page is open, with the rules of the computer's page (useOldCalls.ts). Nothing is
 * read without a yes to the sum that stood on the button. One press sends that yes once; a dearer sum is shown and asked
 * anew, and when an answer gets lost, nothing is offered again before the page knows what is true.
 */
internal class OldCallsNow(private val source: TeachSource, private val id: String, private val onRead: () -> Unit) {
    /** Null: not known (yet), or nothing to speak of. */
    var calls: OldCalls? by mutableStateOf(null)
        private set

    var note: OldNote? by mutableStateOf(null)
        private set

    /** They were read while this page was open. */
    var followed by mutableStateOf(false)
        private set

    /** A press waits for its answer: until then no other one counts. */
    var busy by mutableStateOf(false)
        private set

    /** The answer to a press got lost, so what stands here may be paid already. */
    var unsure by mutableStateOf(false)
        private set

    /** Our user's calls are being read. The last one of a yes no longer waits: it is followed to its end, but not stopped. */
    val going: Boolean
        get() = calls?.let { it.asked || (followed && it.waiting > 0 && it.price.calls == 0) } == true

    /** Only the newest question counts: a slow look never puts back what a press has changed. */
    private var newest = 0
    private var looks = 0
    private val waits = MutableStateFlow(true)
    private val again = Channel<Unit>(Channel.CONFLATED)

    /** Looks at once, and again as long as something waits: often at first, later once a minute. Ends with the page. */
    suspend fun follow() {
        looks = 0
        while (true) {
            if (!look()) waits.value = false
            looks++
            waits.first { it }
            withTimeoutOrNull(if (looks <= OFTEN) LOOK_MS else LOOK_LATER_MS) { again.receive() }
        }
    }

    /** False: there is nothing to look for, now and the next time. */
    private suspend fun look(): Boolean {
        // The answer to a press says what is true; a look beside it would only be older.
        if (busy) return true
        val mine = ++newest
        return try {
            val next = source.oldCalls(id)
            if (next != null && newest == mine) take(next)
            next != null
        } catch (e: IOException) {
            WhyNot.of(e).passes
        }
    }

    private fun take(next: OldCalls) {
        val before = calls?.done
        calls = next
        unsure = false
        if (next.asked) followed = true
        waits.value = next.waiting > 0
        // One more is read, or one is read again.
        if (before != null && before != next.done) onRead()
    }

    /** The yes to [offer], which is the one that was drawn when it was pressed. */
    suspend fun read(offer: OldPrice) {
        press {
            try {
                source.readOldCalls(id, offer) to null
            } catch (e: ApiException) {
                if (e.code != WhyNot.PriceChanged.code) throw e
                (source.oldCalls(id) ?: throw e) to OldNote.Dearer
            }
        }
        looks = 0
        again.trySend(Unit)
    }

    suspend fun stop(): Boolean = press { source.stopOldCalls(id) to OldNote.Stopped }

    /** [voice] null: not sure, which is an answer too. */
    suspend fun iAm(asked: WhichVoice, voice: String?): Boolean = press { source.myVoice(id, asked, voice) to note }

    /** False: another press still waits for its answer, so this one did nothing. */
    private suspend fun press(work: suspend () -> Pair<OldCalls, OldNote?>): Boolean {
        if (busy) return false
        busy = true
        newest++
        try {
            // Once it is on its way it arrives, also when the page closes meanwhile.
            val (next, said) = withContext(NonCancellable) { work() }
            note = said
            take(next)
            return true
        } catch (e: IOException) {
            // It can have worked although no answer came, so the page looks what is true now.
            unsure = e !is ApiException || e.status >= SERVER_BROKE
            waits.value = true
            again.trySend(Unit)
            throw e
        } finally {
            busy = false
        }
    }

    companion object {
        const val LOOK_MS = 10_000L
        const val LOOK_LATER_MS = 60_000L
        private const val OFTEN = 30
        private const val SERVER_BROKE = 500
    }
}
