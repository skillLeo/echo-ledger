package com.echoledger.mobile.madad.relay

import android.os.SystemClock
import android.util.Log
import com.echoledger.mobile.madad.keeper.CallTime
import com.echoledger.mobile.madad.keeper.KeptCall
import com.echoledger.mobile.madad.keeper.KeptJob
import com.echoledger.mobile.madad.keeper.KeptMessage
import com.echoledger.mobile.madad.keeper.Leaves

/**
 * The text beside the sound of one record, with the rules of the library. The record's thread puts in ([give]), the
 * connection's thread takes out ([Talk]), and what the relay says goes back to the record. Both only hold the lock for
 * one step of the rules, and nobody waits for the network behind it.
 *
 * A record that begins again after a fault has another name: it gets a talk and a connection of its own.
 */
internal class RelayTalk(
    private val call: String,
    private val toRecord: ToRecord,
    private val steadyMs: () -> Long = SystemClock::elapsedRealtime
) : Talk,
    AutoCloseable {
    /** The ways into the record of the call: [KeptCall.result], [KeptCall.relayIs] and [KeptCall.whole]. */
    interface ToRecord {
        fun result(call: String, result: String)

        fun relayIs(call: String, now: String)

        /** Somebody follows the call on a web page and has nothing of it yet: [RelayTalk.whole] takes the answer. */
        fun whole(call: String)
    }

    /** [CallRelay.wake], once there is a connection: there is something new to send. */
    @Volatile var wake: () -> Unit = {}

    /** 0 after [close]: the library takes that for a relay that is away. */
    private var handle = TalkLibrary.create(call.encodeToByteArray(), steadyMs())

    /** The record's thread: what it gives out. False: the relay is away. */
    fun give(at: CallTime, leaves: Leaves): Boolean {
        val there = locked {
            when (leaves) {
                is KeptMessage -> {
                    val (type, json) = leaves.type.encodeToByteArray() to leaves.json.encodeToByteArray()
                    TalkLibrary.message(it, at.steadyMs, at.recMs, leaves.seq, type, json)
                }

                is KeptJob -> TalkLibrary.job(it, at.steadyMs, at.recMs, leaves.json.encodeToByteArray())
            }
        }
        if (there) wake()
        return there
    }

    /** The names of this call, the likeliest first: a list as the contract has it. From any thread. */
    fun names(json: String) {
        locked { TalkLibrary.names(it, steadyMs(), json.encodeToByteArray()) }
        wake()
    }

    /** The record's thread: the whole call as it is now. It takes the place of an older one that still waits. */
    fun whole(parts: List<KeptMessage>) {
        // The record writes each message as one line.
        locked { TalkLibrary.whole(it, parts.joinToString("\n") { part -> part.json }.encodeToByteArray()) }
        wake()
    }

    override fun sound(): Sound = when (locked { TalkLibrary.sound(it) }) {
        0 -> Sound.Goes
        1 -> Sound.Waits
        else -> Sound.Unwanted
    }

    override fun next(): Next = when (locked { TalkLibrary.next(it, steadyMs()) }) {
        1 -> Next.Text
        2 -> Next.AfterSound
        3 -> Next.Part
        else -> Next.Nothing
    }

    override fun take(): String? = locked { TalkLibrary.take(it) }?.decodeToString()

    override fun ready(message: String) {
        tell(locked { TalkLibrary.ready(it, steadyMs(), message.encodeToByteArray()) })
        // Whether anybody can write a sentence, and what the checks have of the file, stand in the same message.
        heard(message)
    }

    override fun heard(message: String) = tell(locked { TalkLibrary.heard(it, message.encodeToByteArray()) })

    override fun ticket(token: String) = locked { TalkLibrary.ticket(it, steadyMs(), token.encodeToByteArray()) }

    override fun lost() = tell(locked { TalkLibrary.lost(it) })

    override fun notOpen() = toRecord.relayIs(call, "language")

    /** After the end of the connection. The record may still give: it hears that the relay is away. */
    override fun close() = locked {
        Log.i(TAG, "the talk of a call ended: ${TalkLibrary.counts(it)?.decodeToString()}")
        TalkLibrary.close(it)
        handle = 0
    }

    /** Only puts it into the record's queue. */
    private fun tell(says: ByteArray?) = says?.decodeToString().orEmpty().split('\n').forEach { text ->
        when {
            text.startsWith("is ") -> toRecord.relayIs(call, text.substring(3))
            text == "whole" -> toRecord.whole(call)
            text.startsWith("r") -> toRecord.result(call, text.substring(1))
        }
    }

    private fun <T> locked(ask: (Long) -> T): T = synchronized(this) {
        val answer = ask(handle)
        TalkLibrary.fault(handle)?.let { Log.e(TAG, "the talk of a call broke at ${it.decodeToString()}: it goes on without checks") }
        answer
    }

    private companion object {
        const val TAG = "RelayTalk"
    }
}
