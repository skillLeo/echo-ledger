package com.echoledger.mobile.madad.sound

import android.content.Context
import android.content.Intent
import android.os.ParcelFileDescriptor
import com.echoledger.mobile.capture.ICallListener
import com.echoledger.mobile.capture.ICaptureHelper
import com.echoledger.mobile.madad.keeper.MadadLibrary
import com.echoledger.mobile.madad.relay.CallNews
import com.echoledger.mobile.madad.relay.CallPolicy
import com.echoledger.mobile.madad.relay.CallRelay
import com.echoledger.mobile.madad.relay.CallTicket
import com.echoledger.mobile.madad.relay.PretendRelay
import com.echoledger.mobile.madad.relay.PretendTalk
import com.echoledger.mobile.madad.relay.TicketAnswer
import com.echoledger.mobile.recording.CallEar
import com.echoledger.mobile.recording.CallJournal
import com.echoledger.mobile.recording.Pcm
import com.echoledger.mobile.recording.RecordingService
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.pumpUntil
import java.io.File
import java.nio.ByteBuffer
import java.nio.file.Files
import java.util.Base64
import java.util.concurrent.ConcurrentHashMap
import java.util.concurrent.CopyOnWriteArrayList
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicInteger
import java.util.concurrent.atomic.AtomicLong
import kotlin.concurrent.thread
import kotlin.math.abs
import kotlin.math.sin
import kotlin.random.Random
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Assume.assumeTrue
import org.junit.Test
import org.robolectric.android.controller.ServiceController
import org.robolectric.shadows.ShadowLog

/**
 * The recorder and a call's sound for its checks (MA-15c): the recording is the same with it and without it, nothing goes
 * of a call that nobody answered, and no sound is ever written to a file of the app beside the recording (D-17).
 */
class RecordingEarTest : AppTest() {
    private val rate = Pcm.CAPTURE_RATE

    /** Both sides as from a phone, all of it at once (Robolectric's pipe is a file). */
    private class Helper : ICaptureHelper.Stub() {
        var pcm = ShortArray(0)
        var channels = 2

        /** So many frames of [counted] sound come after [pcm]. */
        var more = 0

        fun sent(at: Long): Short = if (at < pcm.size) pcm[at.toInt()] else counted(at)

        @Volatile var listener: ICallListener? = null

        @Volatile private var sink: ParcelFileDescriptor? = null

        override fun version() = 1
        override fun uid() = 2000
        override fun capabilities() = ""
        override fun startCapture(sink: ParcelFileDescriptor?, sampleRate: Int, micSource: Int): Boolean {
            val mine = sink!!.dup()
            this.sink = mine
            val pipe = java.io.FileOutputStream(mine.fileDescriptor)
            pipe.write(Pcm.toLittleEndianBytes(pcm))
            for (from in 0 until more step sampleRate) {
                pipe.write(Pcm.toLittleEndianBytes(ShortArray(2 * sampleRate) { sent(pcm.size + 2L * from + it) }))
            }
            return true
        }
        override fun startPhoneCapture(sink: ParcelFileDescriptor?, sampleRate: Int, micSource: Int) =
            startCapture(sink, sampleRate, micSource)
        override fun arm(on: Boolean): String = if (on) "armed" else "disarmed"
        override fun setCallApps(packages: Array<out String>?) = Unit
        override fun selfTest(): String = "ok"
        override fun captureChannels(): Int = channels
        override fun players(): String = "[]"
        override fun armApps(uids: IntArray?, voiceChat: Boolean): String = "armed"
        override fun startAppCapture(sink: ParcelFileDescriptor?, uid: Int, usage: Int, voiceChat: Boolean): Boolean = false
        override fun stopAppCapture() = Unit
        override fun stopCapture() {
            runCatching { sink?.close() }
        }
        override fun setCallListener(listener: ICallListener?) {
            this.listener = listener
        }
        override fun destroy() = Unit
    }

    /** Somebody talks: many harmonics of a gliding pitch, as loud and quiet as syllables; another voice for each [seed]. */
    private fun voice(ms: Int, seed: Int): ShortArray {
        val random = Random(seed)
        var phase = 0.0
        return ShortArray(rate / 1_000 * ms) { i ->
            val t = i.toDouble() / rate
            phase += 2 * Math.PI * (110 + 25 * seed + 40 * sin(2 * Math.PI * 1.7 * t)) / rate
            val sum = (1..20).sumOf { sin(phase * it) } / 20
            ((sum * (0.6 + 0.4 * abs(sin(2 * Math.PI * 3 * t))) * 0.5 + random.nextDouble(-0.02, 0.02)) * 32_767).toInt().toShort()
        }
    }

    private fun ring(ms: Int) = ShortArray(rate / 1_000 * ms) { (sin(2 * Math.PI * 425 * it / rate) * 6_500).toInt().toShort() }

    private fun join(vararg parts: ShortArray) = parts.fold(ShortArray(0)) { a, b -> a + b }

    private fun stereo(me: ShortArray, them: ShortArray) = ShortArray(2 * them.size) { if (it % 2 == 0) me[it / 2] else them[it / 2] }

    private val helper = Helper()
    private lateinit var service: ServiceController<RecordingService>

    private fun arm() {
        app.graph.helper.attach(helper, source = "adb")
        val arm = Intent(app, RecordingService::class.java).setAction(RecordingService.ACTION_ARM)
        service = buildService(RecordingService::class.java, arm).create()
        service.startCommand(0, 1)
        pumpUntil("armed") { runBlocking { app.graph.settings.current() }.autoRecordArmed && helper.listener != null }
    }

    private fun press(action: String) = service.get().onStartCommand(Intent(app, RecordingService::class.java).setAction(action), 0, 2)

    /**
     * A WhatsApp call of [pcm] through the service, whose sound [ear] takes; [during] runs while it goes on, [end] ends it.
     * What is kept of it: how long it is and its sum, or null.
     */
    private fun call(
        pcm: ShortArray,
        ear: CallEar?,
        during: () -> Unit = { Thread.sleep(3_200) }, // a call shorter than 3 s is a missed or rejected one
        end: () -> Unit = { helper.listener!!.onCallEnded() }
    ): Pair<Long, String>? {
        helper.pcm = pcm
        asked = 0
        service.get().callEar = {
            asked++
            ear
        }
        val before = CallJournal.book(app).calls.map { it.id }
        helper.listener!!.onCallStarted("com.whatsapp")
        pumpUntil("the call to start") { RecordingService.isRecording && CallJournal.book(app).calls.any { it.id !in before } }
        val id = CallJournal.book(app).calls.first { it.id !in before }.id
        during()
        end()
        pumpUntil("the call to be finished") {
            !RecordingService.isRecording && !RecordingService.isSaving && CallJournal.book(app).calls.first { it.id == id }.finished
        }
        return app.graph.recordings.get(id)?.let { it.plainSize to it.sha256 }
    }

    /** How often somebody was asked for in the last call. */
    @Volatile private var asked = 0

    /** Hears what it gets, and is as slow as [holdMs] for each 20 ms. */
    private open class Ear(private val holdMs: Long = 0) : CallEar {
        class Got(val stereo: ShortArray, val recorded: Long, val piped: Long) {
            val frames get() = stereo.size / 2
        }

        val got = CopyOnWriteArrayList<Got>()
        val over = AtomicInteger()

        override fun put(stereo: ShortArray, recordedFrames: Long, pipedFrames: Long) {
            got += Got(stereo.copyOf(), recordedFrames, pipedFrames)
            if (holdMs > 0) Thread.sleep(holdMs)
        }

        override fun over() {
            over.incrementAndGet()
        }

        /** Where sound was left out: the helper sent more than came here. */
        fun jumps() = got.zipWithNext().filter { (a, b) -> b.piped - a.piped != b.frames.toLong() }
    }

    /** Every piece is what the helper sent at the place it is said to be, and the recording has no hole. */
    private fun assertInPlace(ear: Ear) {
        assertEquals("the first piece begins the recording", ear.got[0].frames.toLong(), ear.got[0].recorded)
        for ((before, piece) in ear.got.zipWithNext()) assertEquals(before.recorded + piece.frames, piece.recorded)
        for (piece in ear.got) {
            val from = 2 * (piece.piped - piece.frames)
            val sent = ShortArray(piece.stereo.size) { helper.sent(from + it) }
            assertTrue("at ${piece.piped}", piece.stereo.contentEquals(sent))
        }
    }

    @Test
    fun `the recording is the same with the checks, without them, with nobody there and with a fault`() {
        arm()
        val pcm = stereo(voice(6_000, 1), voice(6_000, 2))
        val without = call(pcm, null)!!
        assertEquals("asked once, for nobody", 1, asked)
        assertTrue("all six seconds are kept: $without", without.first > pcm.size)

        val tap = SoundTap().apply { want() }
        val nobodyFetches = object : CallEar {
            override fun put(stereo: ShortArray, recordedFrames: Long, pipedFrames: Long) = tap.put(stereo, recordedFrames, pipedFrames)
            override fun over() = tap.forget()
        }
        assertEquals(without, call(pcm, nobodyFetches))
        assertTrue("and nothing of it stays", tap.blank)

        val broken = object : Ear() {
            override fun put(stereo: ShortArray, recordedFrames: Long, pipedFrames: Long): Unit = error("the library is gone")
        }
        assertEquals(without, call(pcm, broken))
        assertEquals(1, broken.over.get())
    }

    @Test
    fun `the sound begins at the answer, and a pause is not in it`() {
        arm()
        // Two rings, then both talk, for ten minutes more: a pause reads this pipe as fast as it can.
        val rang = join(ring(1_000), ShortArray(rate * 3), ring(1_000), ShortArray(rate))
        helper.more = 600 * rate
        val ear = Ear(holdMs = 8)
        val talk = stereo(join(ShortArray(rang.size), voice(4_000, 1)), join(rang, voice(4_000, 2)))
        call(talk, ear, during = {
            pumpUntil("some talk") { ear.got.size > 60 }
            // A pause that began and ended within one piece left nothing out: then once more.
            var presses = 0
            do {
                press(RecordingService.ACTION_PAUSE)
                Thread.sleep(10)
                press(RecordingService.ACTION_RESUME)
                val before = ear.got.size
                pumpUntil("talk after the pause") { ear.got.size > before + 5 }
            } while (ear.jumps().isEmpty() && ++presses < 50)
            Thread.sleep(3_200)
        })
        assertInPlace(ear)
        val first = ear.got[0]
        val began = (first.piped - first.frames) / 48
        assertTrue("begins at $began ms: after the last ring, with the first word", began in 5_000..6_000)
        assertEquals("one pause", 1, ear.jumps().size)
        assertEquals(1 to 1, asked to ear.over.get())
    }

    @Test
    fun `a call that nobody answered and one on one track give nobody their sound`() {
        arm()
        val rang = join(*Array(4) { join(ring(1_000), ShortArray(rate * 3)) })
        val ear = Ear()
        call(stereo(ShortArray(rang.size), rang), ear)
        assertEquals("rang only", 0 to 0, asked to ear.got.size)

        helper.channels = 1
        call(stereo(voice(6_000, 1), ShortArray(6 * rate)), ear)
        assertEquals("one track", 0 to 0, asked to ear.got.size)
        assertEquals("nobody was asked, so nobody is told", 0, ear.over.get())
    }

    /** A call's whole way to a pretend relay, closed as the app has to close it. */
    private inner class Way(val relay: PretendRelay) : CallEar {
        val tap = SoundTap()
        private val steady = { System.nanoTime() / 1_000_000 }
        private val sound = CallSound(tap, steadyMs = steady)
        val closed = CountDownLatch(1)
        val overAt = AtomicLong()
        private val before = relay.connections.size
        private val call = CallRelay(
            tickets = { TicketAnswer.Here(CallTicket(relay.url, "t", 900_000, emptyList())) },
            talk = PretendTalk(),
            sound = sound,
            networks = { AutoCloseable {} },
            policy = CallPolicy(backoffMs = listOf(10, 20, 40), ticketRetryMs = 50, notYetMs = 10, pingMs = 500),
            clock = steady,
            awake = steady
        ) {
            if (it is CallNews.Ended) {
                sound.close()
                closed.countDown()
            }
        }

        init {
            call.start()
        }

        private var pieces = 0

        override fun put(stereo: ShortArray, recordedFrames: Long, pipedFrames: Long) {
            tap.put(stereo, recordedFrames, pipedFrames)
            call.wake()
            // Eight times as fast as a call, with two breaks in it.
            Thread.sleep(2)
            if (++pieces in listOf(150, 300)) relay.cut()
        }

        override fun over() {
            overAt.set(steady())
            call.stop()
        }

        fun messages() = relay.connections.drop(before).flatMap { it.sounds }.map { it.toByteArray() }
        fun breaks() = relay.connections.size - before - 1
    }

    @Test
    fun `no sound of a call is ever in a file, however the call ends`() {
        // A library belongs to the class loader that loads it first, and this test runs in one of its own.
        if (System.getenv("CI") != null) assertTrue("no library in ${MadadLibrary.folder}", library)
        assumeTrue("no library here: services/madad-phone/build.sh --here makes it", library)
        arm()
        val pcm = stereo(voice(24_000, 1), voice(24_000, 2))
        val traces = Traces().apply { addSound(pcm) }
        class End(val name: String, val afterMs: Long, val act: () -> Unit)
        val ends = listOf(
            End("the call ends", 3_200) { helper.listener!!.onCallEnded() },
            End("stopped by hand", 3_200) { press(RecordingService.ACTION_STOP) },
            End("too short, thrown away", 2_000) { helper.listener!!.onCallEnded() },
            End("the service is closed", 3_200) { service.destroy() }
        )
        PretendRelay().use { relay ->
            FileWatch(app).use { watch ->
                for (end in ends) {
                    val name = end.name
                    val way = Way(relay)
                    call(pcm, way, during = { Thread.sleep(end.afterMs) }, end = end.act)
                    assertTrue("$name: it was told", way.overAt.get() > 0)
                    assertTrue("$name: the connection ended", way.closed.await(1, TimeUnit.SECONDS))
                    assertTrue("$name: nothing stays in memory", way.tap.blank)
                    val messages = way.messages()
                    assertTrue("$name: only ${messages.size} messages arrived", messages.size > 100)
                    assertTrue("$name: ${way.breaks()} breaks", way.breaks() >= 1)
                    messages.forEach(traces::addMessage)
                    if (name == "stopped by hand") helper.listener!!.onCallEnded()
                }
                // What a late thread would still write.
                Thread.sleep(1_000)
                watch.look()
                val (recording, others) = watch.files().partition { it.name.matches(RECORDING) }
                assertTrue("the search knows the sound: the recording has it", recording.any { traces.inside(it.bytes) })
                assertEquals("sound in a file", emptyList<String>(), others.filter { traces.inside(it.bytes) }.map { it.name })
                val lines = ShadowLog.getLogs().filter { traces.inside("${it.msg} ${it.throwable}") }
                assertEquals("sound in the log", emptyList<String>(), lines.map { it.tag })

                // The same search finds what was there for a moment only, and what was written as text.
                val packet = traces.anyMessage()
                val moment = File(app.cacheDir, "upload.tmp").apply { writeBytes(ByteArray(33) + packet + ByteArray(5)) }
                watch.look()
                moment.delete()
                assertTrue(watch.files().any { it.name == "upload.tmp" && traces.inside(it.bytes) })
                assertTrue(traces.inside("sent " + Base64.getEncoder().encodeToString(packet)))
                assertTrue(traces.inside("sent " + packet.joinToString("") { "%02x".format(it) }))
                assertFalse(traces.inside("sent ${packet.size} bytes"))
            }
        }
    }

    /** What a call's sound looks like in a file: as it came, at 16 kHz, and packed; and packed sound written as text. */
    private class Traces {
        private val eights = HashSet<Long>()
        private val texts = HashSet<String>()
        private var message = ByteArray(0)

        fun addSound(stereo: ShortArray) {
            val (me, them) = Pcm.deinterleave(stereo)
            val forms = listOf(stereo, me, them, Pcm.downsample48To16(me), Pcm.downsample48To16(them))
            for (form in forms) add(Pcm.toLittleEndianBytes(form), step = 64)
        }

        fun addMessage(bytes: ByteArray) {
            message = bytes
            add(bytes.copyOfRange(HEAD, bytes.size), step = 4)
            // Written as text from its first byte on, or from any packet in it.
            for (from in 12..14) texts += Base64.getEncoder().encodeToString(bytes.copyOfRange(from, from + 24))
            texts += bytes.copyOfRange(12, 24).joinToString("") { "%02x".format(it) }
        }

        fun anyMessage() = message

        /** Eight bytes of it at a time; not where it is as good as silent, that is in every file. */
        private fun add(bytes: ByteArray, step: Int) {
            for (at in 0..bytes.size - 8 step step) {
                if ((at until at + 8).map { bytes[it] }.toSet().size >= 6) eights += ByteBuffer.wrap(bytes, at, 8).getLong()
            }
        }

        fun inside(bytes: ByteArray): Boolean {
            if (bytes.size < 8) return false
            val file = ByteBuffer.wrap(bytes)
            return (0..bytes.size - 8).any { file.getLong(it) in eights } || inside(String(bytes, Charsets.ISO_8859_1))
        }

        fun inside(text: String): Boolean = text.length > 24 && texts.any { it in text }
    }

    /** Everything that is in the app's folders at any time while it runs, also what is deleted again. */
    private class FileWatch(app: Context) : AutoCloseable {
        class Seen(val name: String, val bytes: ByteArray)

        private val own = listOf(app.dataDir, app.cacheDir, app.codeCacheDir, app.filesDir, app.noBackupFilesDir)
        private val roots = own + listOfNotNull(app.externalCacheDir, app.getExternalFilesDir(null))
        private val seen = ConcurrentHashMap<String, Seen>()

        @Volatile private var on = true
        private val eyes = thread(name = "file-watch", isDaemon = true) {
            while (on) {
                look()
                Thread.sleep(2)
            }
        }

        fun look() {
            for (file in roots.asSequence().flatMap { it.walkTopDown() }.filter { it.isFile }) {
                val key = "${file.path} ${file.length()} ${file.lastModified()}"
                // The recording's own file grows all the time: a few looks at it are enough.
                if (seen.containsKey(key) || (file.name.matches(RECORDING) && seen.values.count { it.name == file.name } > 3)) continue
                runCatching { file.readBytes() }.getOrNull()?.let { seen[key] = Seen(file.name, it) }
            }
        }

        fun files() = seen.values.toList()

        override fun close() {
            on = false
            eyes.join(5_000)
        }
    }

    private companion object {
        /** A sound that says where it is: the [at]th sample of both sides in turn. */
        fun counted(at: Long): Short = if (at % 2 == 0L) (at / 2 % 30_011).toShort() else (-(at / 2) % 29_989).toShort()

        /** A copy of the library for this test's own class loader: the file itself may belong to another one already. */
        val library: Boolean by lazy {
            val name = System.mapLibraryName("madad_phone")
            val copy = File(Files.createTempDirectory("madad").toFile().apply { deleteOnExit() }, name).apply { deleteOnExit() }
            runCatching { System.load(File(MadadLibrary.folder, name).copyTo(copy).absolutePath) }.isSuccess
        }

        /**
         * The recording itself: what the recorder writes, and what the store keeps of it. Both are plain sound only in a
         * test: Robolectric's encoder hands it on as it is, and these stores have no key (the real one: TinkCiphersTest).
         */
        val RECORDING = Regex("""rec-.*\.ogg|.*\.elr""")

        /** Of a message: its kind, side and place (services/madad-sound/src/frame.rs). */
        const val HEAD = 10
    }
}
