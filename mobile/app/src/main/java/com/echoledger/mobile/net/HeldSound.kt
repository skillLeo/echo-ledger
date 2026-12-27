package com.echoledger.mobile.net

/**
 * What is said while no speech engine has room for a first stream (16 kHz s16le, one channel): it waits here, in memory
 * only and the newest [keepMs] of it, and goes to the first engine that has room before anything newer.
 */
class HeldSound(keepMs: Long = SttStreamer.WAITING_MS) {
    private val keep = (keepMs * BYTES_PER_MS).toInt()
    private val pieces = ArrayDeque<ByteArray>()
    private var bytes = 0
    private var over = false

    /** False once it was taken or let go: the sound is for the stream that took it. */
    @Synchronized
    fun add(pcm: ByteArray): Boolean {
        if (over) return false
        pieces.addLast(pcm)
        bytes += pcm.size
        while (bytes > keep && pieces.size > 1) bytes -= pieces.removeFirst().size
        return true
    }

    /** All of it, once. */
    @Synchronized
    fun take(): ByteArray {
        over = true
        val all = ByteArray(bytes)
        var at = 0
        for (piece in pieces) {
            piece.copyInto(all, at)
            at += piece.size
        }
        pieces.clear()
        bytes = 0
        return all
    }

    companion object {
        const val BYTES_PER_MS = 32
    }
}
