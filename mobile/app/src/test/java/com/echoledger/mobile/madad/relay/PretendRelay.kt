package com.echoledger.mobile.madad.relay

import java.io.Closeable
import java.net.InetAddress
import java.net.ServerSocket
import java.net.Socket
import java.util.concurrent.CopyOnWriteArrayList
import kotlin.concurrent.thread
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import mockwebserver3.Dispatcher
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import mockwebserver3.RecordedRequest
import okhttp3.Response
import okhttp3.WebSocket
import okhttp3.WebSocketListener
import okio.ByteString

/** What came over one connection, in its order: a text's `type`, or a piece of sound as `me@1200`. */
class Connection(val ticket: String?, val path: String) {
    val came = CopyOnWriteArrayList<String>()
    val texts = CopyOnWriteArrayList<String>()

    /** The pieces of sound byte for byte. */
    val sounds = CopyOnWriteArrayList<ByteString>()

    @Volatile var socket: WebSocket? = null

    @Volatile var closed: Int? = null

    fun sound() = came.filter { '@' in it }
}

/** The relay's side of a call: it says `ready` by itself, unless a test wants to. */
class PretendRelay : Closeable {
    val server = MockWebServer()
    val connections = CopyOnWriteArrayList<Connection>()
    private val cable: Cable

    @Volatile var saysReady = true

    /** Answers before the upgrade, one for each connection, before any is let in. */
    val refusals = java.util.concurrent.LinkedBlockingQueue<Int>()

    init {
        server.dispatcher = object : Dispatcher() {
            override fun dispatch(request: RecordedRequest): MockResponse {
                refusals.poll()?.let { return MockResponse.Builder().code(it).build() }
                val one = Connection(request.headers["Authorization"], request.url.toString().substringAfter(request.url.host))
                return MockResponse.Builder().webSocketUpgrade(Side(one)).build()
            }
        }
        server.start()
        cable = Cable(server.port)
    }

    /** The address of the far end of the cable. */
    val url get() = "ws://localhost:${cable.port}/v1/call"

    /** Cables in use: a connection that has gone leaves none. */
    val open get() = cable.open

    fun cut() = cable.cut()

    /** Nothing arrives any more on the connections of now, and neither side is told. */
    fun freeze() = cable.freeze()

    /** While true, nobody gets through to the relay. */
    fun away(away: Boolean) {
        cable.away = away
        if (away) cable.cut()
    }

    private inner class Side(private val one: Connection) : WebSocketListener() {
        override fun onOpen(webSocket: WebSocket, response: Response) {
            one.socket = webSocket
            connections += one
            if (saysReady) webSocket.send(READY)
        }

        override fun onMessage(webSocket: WebSocket, text: String) {
            one.texts += text
            one.came += Json.parseToJsonElement(text).jsonObject["type"]!!.jsonPrimitive.content
        }

        override fun onMessage(webSocket: WebSocket, bytes: ByteString) {
            one.sounds += bytes
            one.came += PretendSound.name(bytes)
        }

        override fun onClosing(webSocket: WebSocket, code: Int, reason: String) {
            one.closed = code
            webSocket.close(code, null)
        }
    }

    override fun close() {
        cable.close()
        server.close()
    }

    companion object {
        const val READY = """{"type":"ready","resumed":false,"rights":["ear2"],"sound":true}"""
    }
}

/** A cable between the app and the relay that a test can cut or freeze. */
private class Cable(private val to: Int) : Closeable {
    private class Pair(val near: Socket, val far: Socket) {
        @Volatile var frozen = false

        fun close() {
            runCatching { near.close() }
            runCatching { far.close() }
        }
    }

    private val door = ServerSocket(0, 50, InetAddress.getByName("localhost")).apply { receiveBufferSize = SHORT }
    private val pairs = CopyOnWriteArrayList<Pair>()

    @Volatile var away = false

    val port get() = door.localPort
    val open get() = pairs.size

    init {
        thread(isDaemon = true, name = "cable") {
            while (true) {
                val near = runCatching { door.accept() }.getOrNull() ?: break
                if (away) {
                    near.close()
                    continue
                }
                // Said to the connection too: a Mac lets it grow again otherwise.
                near.receiveBufferSize = SHORT
                val pair = Pair(near, Socket(InetAddress.getByName("localhost"), to))
                pairs += pair
                carry(pair, near, pair.far)
                carry(pair, pair.far, near)
            }
        }
    }

    private fun carry(pair: Pair, from: Socket, into: Socket) = thread(isDaemon = true, name = "cable") {
        runCatching {
            val buffer = ByteArray(8_192)
            while (true) {
                val n = from.getInputStream().read(buffer)
                if (n < 0) break
                while (pair.frozen) Thread.sleep(5)
                into.getOutputStream().write(buffer, 0, n)
            }
        }
        pair.close()
        pairs -= pair
    }

    fun cut() = pairs.forEach { it.close() }

    fun freeze() = pairs.forEach { it.frozen = true }

    override fun close() {
        door.close()
        pairs.forEach {
            it.frozen = false
            it.close()
        }
    }

    private companion object {
        /** As on a real line: a computer that talks to itself would take seconds of sound that nobody reads. */
        const val SHORT = 16 * 1024
    }
}

/** Sound that waits as the real one does: messages of 100 ms, the last 5 seconds of each side. */
class PretendSound(private val messageBytes: Int = 300) : SoundOut {
    private val sides = List(2) { ArrayDeque<Long>() }
    private var thrown = 0L

    @Volatile var forgotten = 0

    /** A side's next 100 ms. */
    @Synchronized
    fun put(side: Int, startMs: Long) {
        sides[side].addLast(startMs)
        if (sides[side].size > 50) {
            sides[side].removeFirst()
            thrown += 100
        }
    }

    @Synchronized
    override fun take(flush: Boolean): ByteArray? {
        val side = sides.indices.filter { sides[it].isNotEmpty() }.minByOrNull { sides[it].first() } ?: return null
        val start = sides[side].removeFirst()
        return ByteArray(messageBytes).also { java.nio.ByteBuffer.wrap(it).put(side.toByte()).putLong(start) }
    }

    @Synchronized
    override fun waitingMs(): Long = sides.maxOf { it.size } * 100L

    @Synchronized
    override fun thrownMs(): Long = thrown

    @Synchronized
    override fun forget() {
        if (sides.any { it.isNotEmpty() }) forgotten++
        sides.forEach { it.clear() }
    }

    companion object {
        fun name(message: ByteString): String {
            val bytes = message.asByteBuffer()
            return "${if (bytes.get() == 0.toByte()) "me" else "them"}@${bytes.getLong()}"
        }
    }
}

/** The text beside the sound: as the real one, it says first on every connection how the call stands. */
class PretendTalk : Talk {
    val heard = CopyOnWriteArrayList<String>()
    val tickets = CopyOnWriteArrayList<String>()
    val waiting = java.util.concurrent.ConcurrentLinkedDeque<String>()

    /** The whole call for a web page: behind everything else. */
    val parts = java.util.concurrent.ConcurrentLinkedDeque<String>()

    @Volatile var readies = 0

    @Volatile var losses = 0

    /** How often our user was told that the language of the call is not open. */
    @Volatile var notOpens = 0

    /** What it answers once the relay knows on this connection that the call is recorded. */
    @Volatile var then = Sound.Goes

    @Volatile private var told = false

    @Volatile var failsOn: String? = null

    override fun sound(): Sound = if (then == Sound.Goes && !told) Sound.Waits else then

    override fun next(): Next = when {
        waiting.isEmpty() -> if (parts.isEmpty()) Next.Nothing else Next.Part
        waiting.first.contains("paused") -> Next.AfterSound
        else -> Next.Text
    }

    override fun take(): String? = waiting.poll()?.also { if (it == LIVE) told = true } ?: parts.poll()

    override fun ready(message: String) {
        waiting.addFirst(LIVE)
        readies++
    }

    override fun heard(message: String) {
        failsOn?.let { if (it in message) error(message) }
        heard += message
    }

    override fun ticket(token: String) {
        tickets += token
        waiting.addLast("""{"type":"ticket"}""")
    }

    override fun lost() {
        losses++
        told = false
        waiting.removeAll { it == LIVE }
    }

    override fun notOpen() {
        notOpens++
    }

    companion object {
        const val LIVE = """{"type":"call.state","state":"live","checks":"on"}"""
    }
}
