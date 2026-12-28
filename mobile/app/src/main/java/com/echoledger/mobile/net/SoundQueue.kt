package com.echoledger.mobile.net

/**
 * Sound that waits to leave, the oldest first. A piece goes in and a frame comes out without a look at the rest: after a
 * long wait a minute of it stands here while the recording's own thread adds to it. Not safe for two threads at once.
 */
internal class SoundQueue {
    private val pieces = ArrayDeque<ByteArray>()

    /** So much of the oldest piece has left already. */
    private var gone = 0

    /** The bytes that wait. */
    var size = 0
        private set

    /** [pcm] is kept as it is: nobody may change it afterwards. */
    fun add(pcm: ByteArray) {
        if (pcm.isEmpty()) return
        pieces.addLast(pcm)
        size += pcm.size
    }

    /** [pcm] was said before all that waits. */
    fun addBefore(pcm: ByteArray) {
        if (pcm.isEmpty()) return
        if (gone > 0) {
            val oldest = pieces.removeFirst()
            pieces.addFirst(oldest.copyOfRange(gone, oldest.size))
            gone = 0
        }
        pieces.addFirst(pcm)
        size += pcm.size
    }

    /** The oldest [bytes], or all there is; they stay until [drop]. */
    fun oldest(bytes: Int): ByteArray {
        val out = ByteArray(minOf(bytes, size))
        var at = 0
        var from = gone
        for (piece in pieces) {
            if (at == out.size) break
            val part = minOf(out.size - at, piece.size - from)
            piece.copyInto(out, at, from, from + part)
            at += part
            from = 0
        }
        return out
    }

    /** The oldest [bytes] go. */
    fun drop(bytes: Int) {
        var left = minOf(bytes, size)
        size -= left
        while (left > 0) {
            val part = minOf(left, pieces.first().size - gone)
            gone += part
            left -= part
            if (gone == pieces.first().size) {
                pieces.removeFirst()
                gone = 0
            }
        }
    }

    /** All of it, in one piece; nothing waits after that. */
    fun takeAll(): ByteArray = oldest(size).also { drop(size) }
}
