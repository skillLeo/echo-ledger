package com.echoledger.mobile.madad.people

import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.setValue
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import java.io.IOException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.NonCancellable
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext

/** What our user does with a fact; without [answer], a viewer's page, they only read. */
internal class FactActions(val answer: Answer?, val heard: Heard?, val open: (Fact, Step) -> Unit)

/** Our user's answers to the facts of one page, a person's or Teach: one at a time, and then the page is read [again]. */
internal class FactDesk(
    private val source: PeopleSource,
    private val scope: CoroutineScope,
    private val again: suspend () -> Unit,
    private val say: suspend (Trouble?) -> Unit
) {
    var busy by mutableStateOf(false)
        private set

    /** The sheet that is open. */
    var sheet by mutableStateOf<Sheet?>(null)

    fun actions(viewer: Boolean) =
        FactActions(if (viewer) null else ::answer, if (viewer) null else ::heard) { fact, step -> sheet = Sheet(fact, step) }

    private fun answer(fact: Fact, verdict: Verdict, text: String?) = send(fact.id, verdict, text)

    private fun heard(two: TwoWays, which: Verdict) = send(two.id, which, null)

    private fun send(id: String, verdict: Verdict, text: String?) {
        if (busy) return
        busy = true
        scope.launch {
            val trouble = try {
                // Once it is on its way it arrives, also when the page closes meanwhile.
                withContext(NonCancellable) { source.answer(id, verdict, text) }
                null
            } catch (e: IOException) {
                Trouble.of(e)
            }
            // Taken, or the page is not the newest: it is read again, and the sheet of the old fact goes.
            val renew = trouble == null || trouble == Trouble.Changed || trouble == Trouble.Gone
            if (renew) again()
            busy = false
            val shown = sheet
            if (renew || shown == null) {
                sheet = null
                say(trouble)
            } else {
                sheet = shown.copy(trouble = trouble)
            }
        }
    }
}

@Composable
internal fun rememberFactDesk(source: PeopleSource, again: suspend () -> Unit): FactDesk {
    val words by rememberUpdatedState(LocalPeopleWords.current)
    val toasts = LocalEchoToasts.current
    val scope = rememberCoroutineScope()
    return remember { FactDesk(source, scope, again) { toasts.show(words.of(it.line())) } }
}
