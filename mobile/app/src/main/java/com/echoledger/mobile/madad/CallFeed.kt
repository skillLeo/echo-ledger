package com.echoledger.mobile.madad

import android.os.Handler
import android.os.HandlerThread
import android.os.SystemClock
import com.echoledger.mobile.captions.PaintLimit
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow

/**
 * The messages of a call on their way to the screen. They are read on a thread of their own, in the order they come, and
 * the screen gets the call as it stands at most twelve times a second (captions/PaintLimit). It only listens: nothing
 * here can hold up, stop or change a recording.
 *
 * [needs] asks the part that records for every message from a number on, or with null for the whole call; it is called on
 * that thread too.
 */
internal class CallFeed(needs: (from: Int?) -> Unit) {
    private val thread = HandlerThread("call-screen").apply { start() }
    private val handler = Handler(thread.looper)
    private val shown = MutableStateFlow(CallNow())

    /** The call as it stands, for the screen. */
    val now: StateFlow<CallNow> = shown.asStateFlow()

    private val limit = PaintLimit(SystemClock::uptimeMillis, ::later) { shown.value = reader.now() }
    private val reader: CallReader = CallReader(SystemClock::uptimeMillis, ::later, needs, limit::changed)

    private fun later(delayMs: Long, task: () -> Unit) {
        handler.postDelayed(task, delayMs)
    }

    /** One message as it came. From any thread. */
    fun take(message: String) {
        handler.post { if (reader.take(message)) limit.changed() }
    }

    /** The connection is back: asks for what was missed. */
    fun again(ask: (from: Int?) -> Unit) {
        handler.post { ask(reader.askFrom()) }
    }

    /** Nothing comes after this. */
    fun close() {
        thread.quit()
    }
}
