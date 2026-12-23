package com.echoledger.mobile.testsupport

import java.util.concurrent.atomic.AtomicInteger
import okhttp3.Response
import okhttp3.WebSocket
import okhttp3.WebSocketListener
import okio.ByteString

/**
 * A provider's AssemblyAI stream for a hand-over test (API 2.0.0-by): Begin [beginAfterMs] after its open; [firstWords] as
 * a final turn once it heard [firstWordsAfterFrames] frames; at the app's Terminate, [lastWords] after [lastWordsAfterMs]
 * and then its end. It notes when it began, when its first frame came, when it was told to finish, and any frame after.
 */
class HandOverStream(
    private val firstWords: String? = null,
    private val firstWordsAfterFrames: Int = 2,
    private val lastWords: String? = null,
    private val lastWordsAfterMs: Long = 0,
    private val beginAfterMs: Long = 0
) : WebSocketListener() {
    val frames = AtomicInteger()

    @Volatile var beganAt = 0L

    @Volatile var firstFrameAt = 0L

    @Volatile var terminatedAt = 0L

    @Volatile var framesAfterTerminate = 0

    override fun onOpen(webSocket: WebSocket, response: Response) {
        Thread {
            Thread.sleep(beginAfterMs)
            beganAt = System.nanoTime()
            webSocket.send("""{"type":"Begin","id":"s"}""")
        }.start()
    }

    override fun onMessage(webSocket: WebSocket, bytes: ByteString) {
        if (firstFrameAt == 0L) firstFrameAt = System.nanoTime()
        if (terminatedAt != 0L) framesAfterTerminate++
        if (frames.incrementAndGet() == firstWordsAfterFrames) firstWords?.let { webSocket.send(turn(it)) }
    }

    override fun onMessage(webSocket: WebSocket, text: String) {
        if (!text.contains("\"Terminate\"")) return
        terminatedAt = System.nanoTime()
        Thread {
            Thread.sleep(lastWordsAfterMs)
            lastWords?.let { webSocket.send(turn(it)) }
            webSocket.send("""{"type":"Termination"}""")
        }.start()
    }

    override fun onClosing(webSocket: WebSocket, code: Int, reason: String) {
        webSocket.close(code, null)
    }

    /** A formatted final turn of [text], its words timed from 0 to 400 ms of the stream's audio. */
    private fun turn(text: String) = """{"type":"Turn","transcript":"$text","end_of_turn":true,"turn_is_formatted":true,""" +
        """"words":[{"text":"$text","start":0,"end":400}]}"""
}
