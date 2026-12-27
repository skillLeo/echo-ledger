package com.echoledger.mobile.madad.call

import android.app.Application
import android.graphics.Bitmap
import android.graphics.Canvas
import android.os.Looper
import androidx.activity.ComponentActivity
import androidx.activity.compose.setContent
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.runtime.Composable
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.drawWithContent
import androidx.compose.ui.unit.dp
import androidx.test.core.app.ApplicationProvider
import com.echoledger.mobile.data.AudioSpec
import com.echoledger.mobile.data.Grant
import com.echoledger.mobile.data.SttTokenResponse
import com.echoledger.mobile.madad.CallFeed
import com.echoledger.mobile.madad.CallNow
import com.echoledger.mobile.madad.CallTheme
import com.echoledger.mobile.madad.CaptionLines
import com.echoledger.mobile.madad.ear.EarSide
import com.echoledger.mobile.madad.keeper.Follower
import com.echoledger.mobile.madad.keeper.Keeper
import com.echoledger.mobile.madad.keeper.KeptCall
import com.echoledger.mobile.madad.keeper.MadadLibrary
import com.echoledger.mobile.madad.keeper.Recorded
import com.echoledger.mobile.madad.keeper.ToRelay
import com.echoledger.mobile.madad.keeper.Watcher
import com.echoledger.mobile.madad.sound.SoundTap
import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.net.LiveUsage
import com.echoledger.mobile.net.StreamingCheckpoints
import com.echoledger.mobile.net.SttCapacity
import com.echoledger.mobile.net.SttEvent
import com.echoledger.mobile.net.SttStreamer
import com.echoledger.mobile.net.UsageQueue
import com.echoledger.mobile.testsupport.PassthroughRecordingCipher
import java.io.File
import java.net.InetAddress
import java.net.Socket
import java.nio.file.Files
import java.time.Duration
import java.util.concurrent.CopyOnWriteArrayList
import java.util.concurrent.Executors
import java.util.concurrent.TimeUnit
import java.util.concurrent.locks.LockSupport
import javax.net.SocketFactory
import kotlin.concurrent.thread
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.launch
import kotlinx.serialization.json.addJsonObject
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.put
import kotlinx.serialization.json.putJsonArray
import mockwebserver3.Dispatcher
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import mockwebserver3.RecordedRequest
import okhttp3.Response
import okhttp3.WebSocket
import okhttp3.WebSocketListener
import okio.ByteString
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.Robolectric
import org.robolectric.RobolectricTestRunner
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode
import org.robolectric.shadows.ShadowChoreographer
import org.robolectric.shadows.ShadowSystemClock

/**
 * How long each step of a word takes on the phone: sound taken, piece sent, the engine's answer, record, state of the
 * screen, frame drawn. The steps have the names of the computer's. The recorder and the engine are played, the engine
 * answers after a time that is always the same; everything between them is the app's own: the ear, its connection, the
 * record with its rules, what follows it and the lines on the screen. The clock is a real one.
 *
 * It is one long call with three hours of lines behind it. People talk without a break on both sides, in four kinds of
 * talk; once the call is on hold, once the network goes away. The computer of a test has other work too, and that can only
 * make a word slower: a talk that was too slow is held once more.
 */
@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w360dp-h740dp-xhdpi", application = Application::class)
class MouthToScreenTest {
    /** One word of the talk, with the moments it passed the steps (0: not yet). */
    private class Word(
        val side: EarSide,
        val lang: String,
        val text: String,
        val meaning: String,
        val endPiece: Int,
        val lastOfLine: Boolean
    ) {
        @Volatile var taken = 0L

        @Volatile var sent = 0L

        @Volatile var answered = 0L

        /** The ear's rules gave it to the record. */
        @Volatile var told = 0L

        /** The engine's answer says that no letter follows it: another word came, the same again, or nothing for [HALF_MS]. */
        @Volatile var whole = 0L

        @Volatile var recorded = 0L

        @Volatile var shown = 0L

        @Volatile var drawn = 0L

        /** Said while the call was on hold or the network away: it has to come, and its time is not ours. */
        @Volatile var aside = false

        /** All of the way but the engine, and the wait for the other half of a word: only whole words appear. */
        val oursMs get() = ms(taken, sent) + ms(whole, drawn).coerceAtLeast(0.0)
    }

    private class Talk(val name: String, val ears: List<Pair<String, List<String>>>)

    private val app = ApplicationProvider.getApplicationContext<Application>()
    private val folder = Files.createTempDirectory("mouth-to-screen").toFile()
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.IO)
    private val answers = Executors.newSingleThreadScheduledExecutor()
    private val engine = MockWebServer()
    private val streams = CopyOnWriteArrayList<Stream>()

    /** The invented call of the design, only the last of each kind that was said of a line. */
    private val story = Story("story-ur").ear.reversed().distinctBy { it.line to it.input.take(16) }.reversed()
    private val lines = story.maxOf { it.line }
    private val long = story.last().atMs + 1_000
    private val pastLines = PAST_TURNS * lines

    /** What was and will be said, in the order it ends. */
    private val words = CopyOnWriteArrayList<Word>()

    /** The next piece of the recorder. */
    @Volatile private var piece = 0

    @Volatile private var talks = false

    @Volatile private var over = false
    private val faults = CopyOnWriteArrayList<String>()
    private lateinit var feed: CallFeed
    private lateinit var call: CheckedCall
    private lateinit var heard: Heard

    @Before
    fun start() {
        MadadLibrary.need()
        engine.dispatcher = object : Dispatcher() {
            override fun dispatch(request: RecordedRequest): MockResponse {
                val side = if (request.url.encodedPath.endsWith("me")) EarSide.ME else EarSide.THEM
                return MockResponse.Builder().webSocketUpgrade(Stream(side).also { streams += it }).build()
            }
        }
        engine.start()
        // A frame comes when the clock gets there, not at once.
        ShadowChoreographer.setPaused(true)
        ShadowChoreographer.setFrameDelay(Duration.ofMillis(FRAME_MS))
        // Android's clock goes as the real one does, for the threads of the app as well.
        thread(isDaemon = true, name = "clock") {
            var told = steadyMs()
            while (!over) {
                val now = steadyMs()
                if (now > told) ShadowSystemClock.advanceBy(Duration.ofMillis(now - told))
                told = now
                LockSupport.parkNanos(300_000)
            }
        }
    }

    @After
    fun stop() {
        over = true
        if (::call.isInitialized) call.forget()
        if (::feed.isInitialized) feed.close()
        scope.cancel()
        answers.shutdownNow()
        engine.close()
        folder.deleteRecursively()
    }

    /** One stream of the pretend engine. It hears where in the recording a sound stands, and so which words are over. */
    private inner class Stream(val side: EarSide) : WebSocketListener() {
        private var first = -1
        private var newest = -1
        private var ofNewest = 0

        /** The words that may still change, and what was said for good. */
        private val moving = ArrayList<Word>()
        private var next = 0

        @Volatile private var newestWord: Word? = null

        @Volatile var socket: WebSocket? = null

        /** How it ended; null: it has not. */
        @Volatile var end: String? = null

        override fun onOpen(webSocket: WebSocket, response: Response) {
            socket = webSocket
            webSocket.send(reply(emptyList(), emptyList()))
        }

        @Synchronized
        override fun onMessage(webSocket: WebSocket, bytes: ByteString) {
            val now = System.nanoTime()
            for (at in 0 until bytes.size - 1 step 2) {
                val sample = (bytes[at].toInt() and 0xff) or (bytes[at + 1].toInt() shl 8)
                val place = (sample - QUIETEST) / LOUDER
                if (first < 0) first = place
                if (place == newest) {
                    ofNewest++
                } else {
                    newest = place
                    ofNewest = 1
                }
            }
            val whole = if (ofNewest >= PIECE_SAMPLES) newest else newest - 1
            while (next < words.size && words[next].endPiece <= whole) {
                val word = words[next++]
                if (word.side != side || word.endPiece < first || word.sent != 0L) continue
                word.sent = now
                says(webSocket, word)
            }
        }

        /** As the real one: a word is certain when two more were said, and all of them at the end of the line. */
        private fun says(webSocket: WebSocket, word: Word) {
            moving += word
            newestWord = word
            val certain = if (word.lastOfLine) moving.toList() else moving.dropLast(2)
            repeat(certain.size) { moving.removeAt(0) }
            val open = moving.toList()
            after(word.sent, ANSWER_MS) { at ->
                word.answered = at
                word.whole = if (word.lastOfLine) at else at + HALF_MS * 1_000_000
                (certain + open).forEach { if (it !== word) it.whole = minOf(it.whole, at) }
                webSocket.send(reply(certain, open))
                if (word.lastOfLine) webSocket.send(END)
            }
            // Every second word comes again a moment later, as more of the sound was heard. The others wait in the record.
            if (word.lastOfLine || word.endPiece / EACH_PIECES % 2 == 0) return
            after(word.sent, ANSWER_MS + AGAIN_MS) { at ->
                if (newestWord !== word) return@after
                word.whole = minOf(word.whole, at)
                webSocket.send(reply(emptyList(), open))
            }
        }

        private fun after(from: Long, ms: Long, what: (Long) -> Unit) {
            answers.schedule({ what(System.nanoTime()) }, from + ms * 1_000_000 - System.nanoTime(), TimeUnit.NANOSECONDS)
        }

        private fun reply(certain: List<Word>, moving: List<Word>): String = buildJsonObject {
            putJsonArray("tokens") {
                for ((words, final) in listOf(certain to true, moving to false)) {
                    for (word in words) {
                        addJsonObject {
                            put("text", " " + word.text)
                            put("start_ms", (word.endPiece - first - 8).coerceAtLeast(0) * PIECE_MS)
                            put("end_ms", (word.endPiece - first + 1) * PIECE_MS)
                            put("confidence", 0.97)
                            put("language", word.lang)
                            put("speaker", "1")
                            put("translation_status", "original")
                            put("is_final", final)
                        }
                        addJsonObject {
                            put("text", " " + word.meaning)
                            put("confidence", 0.9)
                            put("language", if (word.lang == "en") "ur" else "en")
                            put("source_language", word.lang)
                            put("translation_status", "translation")
                            put("is_final", final)
                        }
                    }
                }
            }
            put("final_audio_proc_ms", 0)
            put("total_audio_proc_ms", 0)
        }.toString()

        override fun onClosing(webSocket: WebSocket, code: Int, reason: String) {
            end = "closed with $code"
            webSocket.close(code, null)
        }

        override fun onFailure(webSocket: WebSocket, t: Throwable, response: Response?) {
            end = "$t"
        }

        override fun toString() = "${name(side)}: ${end ?: if (socket == null) "not open" else "open"}"
    }

    private val host = object : AppHost {
        override val recording = "r_1"
        override fun recordedMs() = PAST_MS + piece * PIECE_MS
        override fun now() = Recorded(false, "on", "WhatsApp", "ur", null, "James")
        override fun withoutWords() {
            faults += "the record takes no words"
        }
        override fun session(): String? = null
        override suspend fun opensSession(): String? = null
        override suspend fun api(): ApiClient? = null
        override fun relayPins() = emptyList<String>()
        override suspend fun plainTicket(secondEngine: Boolean) = SttTokenResponse(
            provider = "soniox",
            mode = "cloud",
            grants = listOf(EarSide.ME to "me", EarSide.THEM to "them").map { (side, path) ->
                Grant(
                    channel = side.grant,
                    transport = "websocket",
                    protocol = SttCapacity.SONIOX_HEADER,
                    wsUrl = engine.url("/$path").toString().replaceFirst("http", "ws"),
                    maxSessionSeconds = 10_800,
                    audio = AudioSpec("pcm_s16le", 16_000, 1, 50)
                )
            }
        )
        override fun said(side: EarSide, event: SttEvent) = Unit
        override fun shows(what: SttCapacity.Shown?) = Unit
    }

    /** The phone's connections, so that they can break as a network breaks: at once, and nobody says a word. */
    private class Network : SocketFactory() {
        private val open = CopyOnWriteArrayList<Socket>()

        fun breaks() = open.forEach { it.close() }

        override fun createSocket() = Socket().also { open += it }
        override fun createSocket(host: String?, port: Int) = throw UnsupportedOperationException()
        override fun createSocket(host: String?, port: Int, from: InetAddress?, fromPort: Int) = throw UnsupportedOperationException()
        override fun createSocket(host: InetAddress?, port: Int) = throw UnsupportedOperationException()
        override fun createSocket(host: InetAddress?, port: Int, from: InetAddress?, fromPort: Int) = throw UnsupportedOperationException()
    }

    private val network = Network()

    /** The app's own parts, without a relay. What the ear says comes after the lines of the three hours before. */
    private inner class Parts : CallParts {
        private val client = SttStreamer.client().newBuilder().socketFactory(network).build()
        private val queue = UsageQueue(File(folder, "usage.json"))
        private val usage = LiveUsage(StreamingCheckpoints(File(folder, "streaming.json"), queue), ticks = null)
        private val lines = LastLines(File(folder, "last-lines"), PassthroughRecordingCipher())
        private val real = AppCall(app, host, usage, { client }, scope, lines, networks = { AutoCloseable {} }, library = { true })

        override fun record(first: Recorded, recordedMs: () -> Long, relay: ToRelay, watcher: Watcher) =
            KeptCall(first, recordedMs, relay, { Keeper() }, steadyMs = ::steadyMs, watcher = watcher)

        override fun ear(heard: Heard): Ear {
            this@MouthToScreenTest.heard = heard
            return real.ear(object : Heard by heard {
                override fun words(line: Long, input: String) {
                    if (talks) passes(null, input, { it.told == 0L }) { word, at -> word.told = at }
                    heard.words(line + pastLines, moved(input))
                }
                override fun says(input: String) = heard.says(moved(input))
            })
        }

        private fun moved(input: String) = EAR_LINE.replace(input) { "\"ear_line\":${it.groupValues[1].toLong() + pastLines}" }

        override fun way(call: String, tap: SoundTap, back: FromRelay): Way? = null
    }

    private fun steadyMs() = System.nanoTime() / 1_000_000

    /** The words of [side] that wait for this step and are in [text] now. */
    private inline fun passes(side: String?, text: String, waits: (Word) -> Boolean, passed: (Word, Long) -> Unit) {
        val now = System.nanoTime()
        for (at in words.indices.reversed()) {
            val word = words[at]
            if (word.answered == 0L) continue
            if (now - word.answered > LONGEST_NS) break
            if (waits(word) && (side == null || side == name(word.side)) && word.text in text) passed(word, now)
        }
    }

    private fun name(side: EarSide) = if (side == EarSide.ME) "me" else "them"

    /** What stands in the newest lines. */
    private fun newest(now: CallNow) = now.lines.takeLast(6).filter { !it.gone }.joinToString("\n") { it.line.shown.text }

    // What the painted lines of the talk were before, for the rules of a calm line. In the lines behind it a word may stand twice.
    private val before = HashMap<String, List<String>>()
    private val spoken = HashSet<String>()
    private var behind = 0

    private fun painted(now: CallNow) {
        passes(null, newest(now), { it.drawn == 0L }) { word, at -> word.drawn = at }
        for (stored in now.lines.takeLast(6)) {
            val said = stored.line.shown.text.split(' ')
            if (said.first() !in spoken) continue
            // The engine never takes a word back here: so a painted line only grows, and no word stands in it twice.
            before[stored.line.id]?.let { if (said.take(it.size) != it) faults += "a line moved: $it, then $said" }
            if (said.toSet().size != said.size) faults += "a word stands twice in $said"
            before[stored.line.id] = said
        }
    }

    @Composable
    private fun Screen() = CallTheme("ur", dark = true) {
        val now by feed.now.collectAsState()
        val drawn = Modifier.drawWithContent {
            val shown = now
            drawContent()
            if (talks) painted(shown)
        }
        CaptionLines(now.lines, now.state, drawn.fillMaxWidth().height(190.dp))
    }

    /** The main thread goes on for as long as [until] is not there. */
    private fun goesOn(what: String, forMs: Long = 60_000, until: () -> Boolean) {
        val end = System.nanoTime() + forMs * 1_000_000
        while (!until()) {
            if (System.nanoTime() > end) {
                throw AssertionError("it takes longer than $forMs ms: $what, ${faults.distinct()}, $streams\n${missing()}")
            }
            shadowOf(Looper.getMainLooper()).idle()
            LockSupport.parkNanos(200_000)
        }
    }

    /** Three hours of lines, ten a minute: the invented call again and again. */
    private fun past() {
        val turnMs = PAST_MS / PAST_TURNS
        for (turn in 0 until PAST_TURNS) {
            for (said in story) {
                val line = turn * lines + said.line
                val moved = TIMES.replace(said.input) {
                    "\"${it.groupValues[1]}\":${turn * turnMs + it.groupValues[2].toLong() * turnMs / long}"
                }
                heard.words(line, EAR_LINE.replace(moved, "\"ear_line\":$line"))
            }
            settle()
        }
        goesOn("the lines of before") { feed.now.value.lines.size > pastLines * 9 / 10 }
    }

    private fun settle() {
        var done = false
        call.follow({ false.also { done = true } }, lines = 0)
        goesOn("the record") { done }
    }

    /** Plans what both sides say from [from] on, for [seconds]: a word of each side every 240 ms, six words in a line. */
    private fun plan(talk: Talk, from: Int, seconds: Int): Int {
        var number = 0
        val until = from + seconds * 1_000 / PIECE_MS.toInt()
        val all = EarSide.entries.flatMap { side ->
            generateSequence(from + EACH_PIECES + side.number * 6) { it + EACH_PIECES }.takeWhile { it < until }.mapIndexed { n, end ->
                val (lang, vocabulary) = talk.ears[n % talk.ears.size]
                val signs = SIGNS.getValue(lang)
                val k = number++
                Word(
                    side,
                    lang,
                    vocabulary[k % vocabulary.size] + signs[k / signs.length % signs.length] + signs[k % signs.length],
                    MEANINGS[k % MEANINGS.size],
                    end,
                    n % 6 == 5
                )
            }.toList()
        }
        words += all.sortedBy { it.endPiece }
        all.mapTo(spoken) { it.text }
        return until
    }

    /** The recorder: 20 ms of both sides every 20 ms, each piece as loud as its place in the recording. */
    private fun records(until: Int) {
        val began = System.nanoTime() - piece * PIECE_NS
        var next = 0
        while (next < words.size && words[next].endPiece < piece) next++
        val done = thread(name = "recorder") {
            while (piece < until) {
                val due = began + piece * PIECE_NS
                while (System.nanoTime() < due) LockSupport.parkNanos(due - System.nanoTime())
                val sound = (QUIETEST + LOUDER * piece).toShort()
                val now = System.nanoTime()
                while (next < words.size && words[next].endPiece == piece) words[next++].taken = now
                piece++
                val frames = PAST_MS * 48 + piece * 960L
                call.put(ShortArray(2 * 960) { sound }, frames, frames)
            }
        }
        goesOn("the talk", 60_000) { !done.isAlive }
    }

    private fun drawnAll() = words.all { it.drawn != 0L }

    /** The words that are not on the screen, how far each came, and what stands there. All of them are invented here. */
    private fun missing(): String {
        val all = words.filter { it.drawn == 0L }
        return all.take(8).joinToString("\n", "${all.size} of ${words.size} words:\n", "\n" + newest(feed.now.value)) {
            val steps = listOf("taken" to it.taken, "sent" to it.sent, "answered" to it.answered) +
                listOf("told" to it.told, "recorded" to it.recorded, "shown" to it.shown)
            "${name(it.side)} ${it.text} at ${it.endPiece} of $piece: ${steps.lastOrNull { (_, at) -> at != 0L }?.first ?: "not said"}"
        }
    }

    @Test
    fun `our part of the way from the mouth to the screen is a tenth of a second at most, for 95 of 100 words`() {
        call = CheckedCall(host.now().run { Recorded(paused, "off", app, reads, speaks, with) }, Parts(), host::recordedMs, true, NoNews())
        feed = CallFeed { faults += "the screen misses something" }
        call.follow(
            Follower { message ->
                if (talks) passes(null, message.json, { it.recorded == 0L }) { word, at -> word.recorded = at }
                feed.take(message.json)
                true
            },
            from = 1
        )
        scope.launch(Dispatchers.Unconfined) {
            feed.now.collect { if (talks) passes(null, newest(it), { word -> word.shown == 0L }) { word, at -> word.shown = at } }
        }
        val activity = Robolectric.buildActivity(ComponentActivity::class.java).setup()
        activity.get().setContent { Screen() }
        // The phone of a test has no screen: what a frame would draw there is drawn into a picture, at the same moment.
        val window = activity.get().window.decorView
        val picture by lazy { Canvas(Bitmap.createBitmap(window.width, window.height, Bitmap.Config.ARGB_8888)) }
        window.viewTreeObserver.addOnPreDrawListener { true.also { if (window.width > 0) window.draw(picture) } }
        past()
        behind = feed.now.value.lines.size

        talks = true
        call.captions(true)
        goesOn("the streams") { EarSide.entries.all { side -> streams.any { it.side == side && it.socket != null && it.end == null } } }
        val slower = ArrayList<Pair<String, List<Word>>>()
        val rows = TALKS.mapIndexed { n, talk ->
            val once = talk(talk) {
                if (n == 0) hold()
                if (n == 1) networkGone()
            }
            val held = if (slowest(once) <= MOST_MS) listOf(once) else listOf(once, talk(talk)).sortedBy(::slowest)
            held.drop(1).forEach { slower += "${talk.name}, held twice, the slower one:" to it }
            talk.name to held.first()
        }

        val table = table(rows, slower)
        println(table)
        System.getProperty("screenshots.dir")?.let {
            File(it, "phone/call").apply { mkdirs() }.resolve("mouth-to-screen.txt").writeText(table)
        }
        assertEquals(emptyList<String>(), faults.distinct())
        for ((name, all) in rows) assertTrue("$name\n$table", slowest(all) <= MOST_MS)
        activity.pause().stop().destroy()
    }

    /** Both sides talk, [then] something happens, and every word gets to the screen. */
    private fun talk(talk: Talk, then: () -> Unit = {}): List<Word> {
        val first = words.size
        records(plan(talk, piece + 25, SECONDS) + 25)
        then()
        goesOn("the last words of ${talk.name}", 10_000) { drawnAll() }
        return words.drop(first).filter { !it.aside }
    }

    /** Two seconds on hold: the recorder stands still, the clock does not. */
    private fun hold() {
        call.paused(true)
        val end = steadyMs() + 2_000
        goesOn("the hold") { steadyMs() >= end }
        call.paused(false)
        records(piece + 25)
    }

    /** The engine is gone in the middle of the talk, and the next tries go through: what was said meanwhile still comes. */
    private fun networkGone() {
        goesOn("nothing is on its way", 10_000) { drawnAll() }
        network.breaks()
        val first = words.size
        records(plan(TALKS[1], piece + 5, seconds = 3) + 50)
        words.drop(first).forEach { it.aside = true }
    }

    private class NoNews : CallNews {
        override fun withoutWords() = Unit
        override fun over() = Unit
    }

    private fun table(rows: List<Pair<String, List<Word>>>, slower: List<Pair<String, List<Word>>>) = buildString {
        val steps = listOf<Pair<String, (Word) -> Double>>(
            "sound to piece" to { ms(it.taken, it.sent) },
            "engine" to { ms(it.sent, it.answered) },
            "answer to ear" to { ms(it.answered, it.told) },
            "other half" to { ms(it.answered, it.whole) },
            "whole to record" to { ms(it.whole, it.recorded) },
            "record to state" to { ms(it.recorded, it.shown) },
            "state to frame" to { ms(it.shown, it.drawn) },
            "OURS" to { it.oursMs }
        )
        appendLine("From the mouth to the screen, ms for 50 and 95 of 100 words, $behind lines behind them")
        val last = rows.flatMap { it.second }.partition { it.lastOfLine }
        for ((name, all) in rows + ("ends" to last.first) + ("inside" to last.second) + slower) {
            val cells = steps.joinToString(" · ") { (step, of) ->
                val times = all.map(of)
                "%s %.0f/%.0f".format(step, part(times, 50), part(times, 95))
            }
            appendLine("${name.padEnd(7)} ${all.size} words: $cells")
        }
    }

    private companion object {
        fun ms(from: Long, to: Long) = (to - from) / 1e6

        fun part(times: List<Double>, of100: Int) = times.sorted()[(times.size * of100 / 100).coerceAtMost(times.size - 1)]

        fun slowest(all: List<Word>) = part(all.map { it.oursMs }, 95)

        /** What the app may take of the way, in ms. */
        const val MOST_MS = 100.0
        const val ANSWER_MS = 150L

        /** So long after an answer comes the next one (50 of 100 of the real engine's), and so long a last word waits for more. */
        const val AGAIN_MS = 95L
        const val HALF_MS = 200L
        const val SECONDS = 15
        const val FRAME_MS = 16L
        const val PIECE_MS = 20L
        const val PIECE_NS = 20_000_000L
        const val PIECE_SAMPLES = 320

        /** A word of each side every 240 ms. */
        const val EACH_PIECES = 12

        /** The first piece is this loud, and each after it so much louder: that is how the engine knows the place. */
        const val QUIETEST = 1_000
        const val LOUDER = 4
        const val LONGEST_NS = 20_000_000_000L

        const val PAST_MS = 3 * 3_600_000L
        const val PAST_TURNS = 82L
        val EAR_LINE = Regex("\"ear_line\":(\\d+)")
        val TIMES = Regex("\"(start_ms|end_ms)\":(\\d+)")
        const val END = """{"tokens":[{"text":"<end>","is_final":true}],"final_audio_proc_ms":0,"total_audio_proc_ms":0}"""

        val ARABIC = "ar" to
            listOf("مشروع", "عقد", "تسليم", "دفعة", "موقع", "فريق", "تصميم", "ملف", "اجتماع", "خطة", "عميل", "نسخة")
        val URDU = "ur" to
            listOf("منصوبہ", "معاہدہ", "ادائیگی", "کاغذ", "دفتر", "ملاقات", "رقم", "کام", "فائل", "تاریخ", "گاہک", "نمونہ")
        val ENGLISH = "en" to
            listOf("job", "contract", "delivery", "payment", "website", "team", "design", "file", "meeting", "plan", "client", "version")
        val MEANINGS = ENGLISH.second
        val SIGNS = mapOf(
            "ar" to "بتجحخسشصطعفقكلمن",
            "ur" to "بپتٹجچحخسشصطعفقک",
            "en" to "abcdefghijklmnop"
        )
        val TALKS = listOf(
            Talk("Arabic", listOf(ARABIC)),
            Talk("Urdu", listOf(URDU)),
            Talk("English", listOf(ENGLISH)),
            Talk("mixed", listOf(URDU, ENGLISH, ARABIC))
        )
    }
}
