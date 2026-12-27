package com.echoledger.mobile.madad.ear

/** Where a call is: the steady clock, which also goes on while the phone sleeps, and the place in the recording. */
internal data class EarTime(val steadyMs: Long, val recMs: Long)

/** A side of the call. */
internal enum class EarSide(
    /** Its number in the library. */
    val number: Int,
    /** Its name in a request for streams and in a grant. */
    val grant: String
) {
    /** Our user; with one track everybody. */
    ME(0, "me"),
    THEM(1, "client");

    companion object {
        /** As captions read it: a grant that names no side is the microphone's. */
        fun of(grant: String): EarSide = if (grant == THEM.grant) THEM else ME
    }
}

/** What goes into the record of the call: [input] as the keeper takes it (services/madad-record/README.md). */
internal sealed interface Told {
    val input: String

    /** Words of the ear's own [line]. */
    class Words(val line: Long, override val input: String) : Told

    /** Something else about the call: a side lost its connection. */
    class App(override val input: String) : Told
}

/** One answer of the ear's rules. No `toString`: what people said stands in it. */
internal class EarAnswer(
    /** In the order in which it has to go into the record. */
    val told: List<Told>,
    /** When the rules want to be asked again, on the steady clock; null when nothing is due. */
    val dueMs: Long?,
    /** The rules broke at this place in the code. The ear goes on by itself; this is for the log. */
    val broke: String? = null
) {
    companion object {
        /** Reads the lines of services/madad-phone/src/ear.rs. */
        fun read(answer: ByteArray?): EarAnswer {
            // No memory for the answer: what it said is lost. The record ends the lines that began by itself.
            val lines = answer?.decodeToString()?.split('\n') ?: return EarAnswer(emptyList(), null, "no memory")
            val told = ArrayList<Told>(lines.size)
            var due: Long? = null
            var broke: String? = null
            for (line in lines) {
                when (line.firstOrNull()) {
                    'n' -> due = line.substring(1).toLong().takeIf { it >= 0 }

                    'w' -> {
                        val end = line.indexOf(' ')
                        told += Told.Words(line.substring(1, end).toLong(), line.substring(end + 1))
                    }

                    'a' -> told += Told.App(line.substring(1))

                    'b' -> broke = line.substring(1)
                }
            }
            return EarAnswer(told, due, broke)
        }
    }
}

/**
 * What the engines' messages mean: which words belong to which line, where a long line is cut, whose translation it is, and
 * which line is only the echo of the other side. One thread uses it, from its making to [close].
 */
internal interface EarRules : AutoCloseable {
    /** The names of the call, as the record takes them. A line is never cut inside one. */
    fun names(at: EarTime, input: String): EarAnswer

    /** The call is on the loudspeaker from now on, or no more. */
    fun loudspeaker(at: EarTime, on: Boolean): EarAnswer

    /** How loud [side] was just now (0 to 1). */
    fun level(at: EarTime, side: EarSide, rms: Float): EarAnswer

    /** The streams start, or start again after a break. */
    fun start(at: EarTime): EarAnswer

    /** The stream [run] of [side] was opened. [protocol]: how its grant names the engine. */
    fun opened(at: EarTime, side: EarSide, run: Long, protocol: String): EarAnswer

    /** The stream [run] sent [message]; its sound began [baseMs] into the recording. */
    fun heard(at: EarTime, side: EarSide, run: Long, baseMs: Long, message: String): EarAnswer

    /** From here on the sound of [side] goes to the stream [to] and no more to [from]. */
    fun moved(at: EarTime, side: EarSide, from: Long, to: Long): EarAnswer

    /** The stream [run] is over. [lost]: nothing hears this side until the next [start]. */
    fun ended(at: EarTime, side: EarSide, run: Long, lost: Boolean): EarAnswer

    /** Time has passed: at [EarAnswer.dueMs]. */
    fun tick(at: EarTime): EarAnswer
}

/** The rules in the library, the same ones the computer has. The library is loaded by the call's record. */
internal class LibraryEar(everybody: Boolean) : EarRules {
    private var handle = EarLibrary.create(everybody)

    override fun names(at: EarTime, input: String): EarAnswer =
        EarAnswer.read(EarLibrary.names(handle, at.steadyMs, at.recMs, input.encodeToByteArray()))

    override fun loudspeaker(at: EarTime, on: Boolean): EarAnswer =
        EarAnswer.read(EarLibrary.loudspeaker(handle, at.steadyMs, at.recMs, on))

    override fun level(at: EarTime, side: EarSide, rms: Float): EarAnswer =
        EarAnswer.read(EarLibrary.level(handle, at.steadyMs, at.recMs, side.number, rms))

    override fun start(at: EarTime): EarAnswer = EarAnswer.read(EarLibrary.start(handle, at.steadyMs, at.recMs))

    override fun opened(at: EarTime, side: EarSide, run: Long, protocol: String): EarAnswer =
        EarAnswer.read(EarLibrary.opened(handle, at.steadyMs, at.recMs, side.number, run, protocol.encodeToByteArray()))

    override fun heard(at: EarTime, side: EarSide, run: Long, baseMs: Long, message: String): EarAnswer =
        EarAnswer.read(EarLibrary.heard(handle, at.steadyMs, at.recMs, side.number, run, baseMs, message.encodeToByteArray()))

    override fun moved(at: EarTime, side: EarSide, from: Long, to: Long): EarAnswer =
        EarAnswer.read(EarLibrary.moved(handle, at.steadyMs, at.recMs, side.number, from, to))

    override fun ended(at: EarTime, side: EarSide, run: Long, lost: Boolean): EarAnswer =
        EarAnswer.read(EarLibrary.ended(handle, at.steadyMs, at.recMs, side.number, run, lost))

    override fun tick(at: EarTime): EarAnswer = EarAnswer.read(EarLibrary.tick(handle, at.steadyMs, at.recMs))

    override fun close() {
        EarLibrary.close(handle)
        handle = 0
    }
}
