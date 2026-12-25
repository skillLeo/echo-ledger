package com.echoledger.mobile.recording

import kotlin.math.PI
import kotlin.math.abs
import kotlin.math.sin
import kotlin.random.Random
import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class ConnectGateTest {
    private val rate = Pcm.CAPTURE_RATE

    private fun samplesFor(ms: Long) = (rate * ms / 1000).toInt()

    private fun tone(ms: Long, vararg hz: Double, amp: Double = 0.2): ShortArray = ShortArray(samplesFor(ms)) { i ->
        (hz.sumOf { sin(2 * PI * it * i / rate) } / hz.size * amp * 32767).toInt().toShort()
    }

    /** "mm": one held pitch with its overtones, each weaker than the one before. */
    private fun hum(ms: Long, pitch: Double): ShortArray = ShortArray(samplesFor(ms)) { i ->
        val edge = minOf(1.0, minOf(i, samplesFor(ms) - i) / (rate / 50.0))
        val sum = (1..12).sumOf { h -> sin(2 * PI * pitch * h * i / rate) / (h * h) }
        (sum * edge * 0.2 * 32767).toInt().toShort()
    }

    private fun quiet(ms: Long): ShortArray = ShortArray(samplesFor(ms))

    /** Voiced speech stand-in: many harmonics of a gliding pitch, syllable-like loudness and a little noise. */
    private fun speech(ms: Long, seed: Int = 1): ShortArray {
        val random = Random(seed)
        var phase = 0.0
        return ShortArray(samplesFor(ms)) { i ->
            val t = i.toDouble() / rate
            val f0 = 130 + 40 * sin(2 * PI * 1.7 * t)
            phase += 2 * PI * f0 / rate
            var v = 0.0
            for (h in 1..24) v += sin(phase * h) / 24
            val syllable = 0.6 + 0.4 * abs(sin(2 * PI * 3 * t))
            ((v * syllable * 0.5 + random.nextDouble(-0.02, 0.02)) * 32767).toInt().toShort()
        }
    }

    /**
     * A voice as people have one: a buzz whose pitch glides ([pitch] Hz), shaped by the resonances of a vowel that changes
     * every 90 to 220 ms, consonants between most of them, and short breaks between the words. Most of a vowel's energy
     * sits in two or three neighbouring harmonics, so a single 20 ms of it often looks like a tone. Measured like 40
     * recordings of people (Arabic, Urdu, English), whose frames are rich in 6 to 27 of 100 and pure in about half.
     */
    private fun voice(ms: Long, pitch: Double, seed: Int): ShortArray {
        val random = Random(seed)
        val vowels = listOf(700.0 to 1200.0, 300.0 to 2200.0, 320.0 to 800.0, 500.0 to 1900.0, 480.0 to 900.0, 620.0 to 1500.0)
        val out = ShortArray(samplesFor(ms))
        var phase = 0.0
        var at = 0
        var from = vowels[0]
        while (at < out.size) {
            val to = vowels[random.nextInt(vowels.size)]
            val length = samplesFor(random.nextLong(90, 220))
            val rise = random.nextDouble(-0.18, 0.18)
            val loud = random.nextDouble(0.5, 1.0)
            for (i in 0 until minOf(length, out.size - at)) {
                val part = i.toDouble() / length
                phase += pitch * (1 + rise * part + 0.08 * sin(2 * PI * 1.3 * (at + i) / rate)) / rate
                val f1 = from.first + (to.first - from.first) * part
                val f2 = from.second + (to.second - from.second) * part
                var v = 0.0
                var h = 1
                while (h * pitch < 3_400) {
                    val hz = h * pitch
                    val shape = 1 / (1 + ((hz - f1) / 70).let { it * it }) + 0.35 / (1 + ((hz - f2) / 100).let { it * it }) + 0.01
                    v += shape * sin(2 * PI * phase * h)
                    h++
                }
                val edge = minOf(1.0, minOf(part, 1 - part) * 8)
                val sample = v * loud * edge * 0.12 + random.nextDouble(-0.002, 0.002)
                out[at + i] = (sample * 32767).toInt().coerceIn(-32767, 32767).toShort()
            }
            at += length
            if (random.nextInt(3) > 0) {
                val hiss = samplesFor(random.nextLong(30, 80))
                var before = 0.0
                for (i in 0 until minOf(hiss, out.size - at)) {
                    val noise = random.nextDouble(-1.0, 1.0)
                    out[at + i] = ((noise - before / 2) * 0.05 * sin(PI * i / hiss) * 32767).toInt().toShort()
                    before = noise
                }
                at += hiss
            }
            if (random.nextInt(4) == 0) at += samplesFor(random.nextLong(60, 200))
            from = to
        }
        return out
    }

    private fun join(vararg parts: ShortArray): ShortArray = ShortArray(parts.sumOf { it.size }).also { out ->
        var at = 0
        for (p in parts) {
            p.copyInto(out, at)
            at += p.size
        }
    }

    private fun stereo(near: ShortArray, far: ShortArray): ShortArray =
        ShortArray(minOf(near.size, far.size) * 2) { i -> if (i % 2 == 0) near[i / 2] else far[i / 2] }

    /** Feeds [pcm] in 20 ms blocks; returns everything the gate let through, in order. */
    private fun feed(gate: ConnectGate, pcm: ShortArray, channels: Int = 2): ByteArray {
        val out = java.io.ByteArrayOutputStream()
        val block = rate / 50 * channels
        var i = 0
        while (i < pcm.size) {
            val bytes = Pcm.toLittleEndianBytes(pcm.copyOfRange(i, minOf(pcm.size, i + block)))
            gate.accept(bytes, bytes.size)?.let { out.write(it) }
            i += block
        }
        return out.toByteArray()
    }

    @Test
    fun `ringback tones are tones and voiced speech is speech`() {
        val signal = CallSignal()
        assertEquals(CallSignal.Kind.TONE, signal.classify(tone(20, 425.0)))
        assertEquals(CallSignal.Kind.TONE, signal.classify(tone(20, 440.0, 480.0)))
        assertEquals(CallSignal.Kind.TONE, signal.classify(tone(20, 400.0, 450.0)))
        assertEquals(CallSignal.Kind.QUIET, signal.classify(quiet(20)))
        val frames = speech(2_000).toList().chunked(rate / 50).map { signal.classify(it.toShortArray()) }
        assertTrue("speech frames: $frames", frames.count { it == CallSignal.Kind.SPEECH } >= frames.size * 0.8)
    }

    @Test
    fun `an outgoing call is kept from the end of the ringback once the other side speaks`() {
        val far = join(tone(1_000, 425.0), quiet(3_000), tone(1_000, 425.0), quiet(2_000), speech(4_000))
        val pcm = stereo(quiet(11_000), far)
        val gate = ConnectGate(channels = 2)
        val out = feed(gate, pcm)

        assertEquals("the other side spoke", gate.openedBy)
        val answered = gate.answeredAtMs!!
        assertTrue("answered at $answered", answered in 6_960..7_100)
        // Three seconds before the answer would reach back into the ringback, which ends at 5 s.
        assertEquals(5_000L, gate.keptFromMs)
        val expected = Pcm.toLittleEndianBytes(pcm.copyOfRange(samplesFor(5_000) * 2, pcm.size))
        assertArrayEquals(expected, out)
    }

    @Test
    fun `the first words of any voice are an answer, and none of them is cut`() {
        val ring = join(tone(400, 400.0, 450.0), quiet(200), tone(400, 400.0, 450.0), quiet(1_000))
        for ((seed, pitch) in listOf(95.0, 110.0, 125.0, 140.0, 165.0, 190.0, 210.0, 235.0).withIndex()) {
            for ((name, before) in listOf("at once" to ShortArray(0), "after ringing" to ring)) {
                val far = join(before, voice(8_000, pitch, seed + 1))
                val gate = ConnectGate(channels = 2)
                feed(gate, stereo(quiet(20_000), far))
                val spoke = before.size * 1_000L / rate
                val who = "$pitch Hz, $name"
                assertEquals(who, "the other side spoke", gate.openedBy)
                assertTrue("$who: answered at ${gate.answeredAtMs}, spoke at $spoke", gate.answeredAtMs!! in spoke - 60..spoke + 2_500)
                assertTrue("$who: kept from ${gate.keptFromMs}, spoke at $spoke", gate.keptFromMs!! <= spoke)
            }
        }
    }

    @Test
    fun `your own first words are an answer when the other side says nothing`() {
        for ((seed, pitch) in listOf(110.0, 140.0, 210.0).withIndex()) {
            val gate = ConnectGate(channels = 2)
            feed(gate, stereo(join(quiet(7_000), voice(6_000, pitch, seed + 11)), quiet(13_000)))
            assertEquals("$pitch Hz", "you spoke and no ringback was heard", gate.openedBy)
            assertTrue("$pitch Hz: kept from ${gate.keptFromMs}", gate.keptFromMs!! <= 7_000)
        }
    }

    @Test
    fun `no network's ringing, busy tone or two-note ring is taken for a voice`() {
        fun pattern(vararg parts: ShortArray): ShortArray = join(*Array(4) { join(*parts) })
        val rings = mapOf(
            "Europe, the Gulf" to pattern(tone(1_000, 425.0), quiet(3_000)),
            "Saudi Arabia" to pattern(tone(1_200, 425.0), quiet(2_800)),
            "North America" to pattern(tone(2_000, 440.0, 480.0), quiet(2_000)),
            "Britain" to pattern(tone(400, 400.0, 450.0), quiet(200), tone(400, 400.0, 450.0), quiet(2_000)),
            "India" to pattern(tone(400, 375.0, 400.0, 425.0), quiet(200), tone(400, 375.0, 400.0, 425.0), quiet(2_000)),
            "busy" to pattern(tone(500, 425.0), quiet(500)),
            "no such number" to pattern(tone(330, 950.0), tone(330, 1_400.0), tone(330, 1_800.0), quiet(1_000)),
            "a call app's two notes" to pattern(tone(400, 660.0), quiet(50), tone(400, 880.0), quiet(1_500)),
            "a call app's short notes" to pattern(tone(120, 660.0), tone(120, 880.0), tone(120, 990.0), tone(120, 740.0), tone(120, 880.0))
        )
        for ((name, far) in rings) {
            val hiss = Random(5)
            val noisy = ShortArray(far.size) { (far[it] + hiss.nextInt(-60, 60)).toShort() }
            for (ring in listOf(far, noisy)) {
                val gate = ConnectGate(channels = 2)
                feed(gate, stereo(quiet(20_000), ring))
                assertTrue("$name opened the gate: ${gate.openedBy}", gate.waiting)
            }
        }
    }

    @Test
    fun `a call that only rang keeps everything for the skipped list and says it was never answered`() {
        val far = join(tone(1_000, 440.0, 480.0), quiet(3_000), tone(1_000, 440.0, 480.0), quiet(3_000))
        val pcm = stereo(quiet(8_000), far)
        val gate = ConnectGate(channels = 2)
        assertEquals(0, feed(gate, pcm).size)
        assertTrue(gate.waiting)

        val rest = gate.finish()
        assertEquals("never answered", gate.openedBy)
        assertNull(gate.answeredAtMs)
        assertEquals(0L, gate.keptFromMs)
        assertArrayEquals(Pcm.toLittleEndianBytes(pcm), rest)
    }

    @Test
    fun `the call notification's timer opens the gate at the answer`() {
        val gate = ConnectGate(channels = 2)
        val first = feed(gate, stereo(quiet(2_000), join(tone(1_000, 425.0), quiet(1_000))))
        assertEquals(0, first.size)
        gate.openAt(4_500, "call notification timer")
        // Not yet: the audio has not reached the answer.
        assertEquals(0, feed(gate, stereo(quiet(2_000), quiet(2_000))).size)
        val after = feed(gate, stereo(quiet(1_000), quiet(1_000)))
        assertEquals("call notification timer", gate.openedBy)
        assertEquals(4_500L, gate.answeredAtMs)
        assertEquals(1_500L, gate.keptFromMs)
        // From 1.5 s to 5 s: three and a half seconds of stereo frames.
        assertEquals(samplesFor(3_500) * 2 * 2, after.size)
    }

    @Test
    fun `a SIM call's talk time places the answer when the audio never showed it`() {
        val gate = ConnectGate(channels = 2)
        feed(gate, stereo(quiet(10_000), join(tone(1_000, 425.0), quiet(9_000))))
        val rest = gate.finish(answeredAtMs = 7_000)
        assertEquals("call log talk time", gate.openedBy)
        assertEquals(4_000L, gate.keptFromMs)
        assertEquals(samplesFor(6_000) * 2 * 2, rest.size)
    }

    @Test
    fun `this side speaking opens the gate only when no ringback was heard for a while`() {
        val gate = ConnectGate(channels = 2)
        val near = join(quiet(7_000), speech(2_000))
        feed(gate, stereo(near, quiet(9_000)))
        assertEquals("you spoke and no ringback was heard", gate.openedBy)
        assertTrue("answered at ${gate.answeredAtMs}", gate.answeredAtMs!! in 6_980..7_100)

        val ringing = ConnectGate(channels = 2)
        val far = join(tone(1_000, 425.0), quiet(2_000), tone(1_000, 425.0), quiet(5_000))
        feed(ringing, stereo(join(quiet(4_500), speech(2_000), quiet(2_500)), far))
        assertTrue("speaking over the ringback is not an answer", ringing.waiting)
    }

    @Test
    fun `talking beside the phone is no answer while a ring of short notes goes on, and afterwards no word is cut`() {
        val notes = join(tone(200, 660.0), tone(200, 880.0), tone(200, 990.0), quiet(2_400))
        val ring = join(*Array(5) { notes })
        val aside = join(quiet(6_500), voice(6_000, 140.0, 21))
        val ringing = ConnectGate(channels = 2)
        feed(ringing, stereo(join(aside, quiet(2_500)), ring))
        assertTrue("it still rang: ${ringing.openedBy}", ringing.waiting)

        // Taken with the last note, and nobody speaks on the other side: from the first "hello?" on, 1.5 s after it.
        val spoke = (12_600 + 1_500).toLong()
        val gate = ConnectGate(channels = 2)
        val near = join(aside, quiet(spoke - 12_500), voice(2_000, 140.0, 22), quiet(6_000))
        feed(gate, stereo(near, join(ring, quiet(8_000))))
        assertEquals("you spoke and no ringback was heard", gate.openedBy)
        assertTrue("answered at ${gate.answeredAtMs}, spoke at $spoke", gate.answeredAtMs!! in spoke - 60..spoke + 700)
        assertTrue("kept from ${gate.keptFromMs}", gate.keptFromMs!! <= spoke)
    }

    @Test
    fun `a short mm of the other side now and then cuts nothing of what this side says`() {
        // Two rings of 425 Hz, answered at 6 s; this side talks from 7.5 s on, the other side only hums a yes.
        val rings = join(tone(1_000, 425.0), quiet(3_000), tone(1_000, 425.0), quiet(1_800))
        val hums = listOf(110.0, 150.0, 210.0).flatMap { pitch -> listOf(150L to pitch, 250L to pitch) }
        for ((ms, pitch) in hums) {
            val mm = join(hum(ms, pitch), quiet(4_000 - ms))
            val gate = ConnectGate(channels = 2)
            feed(gate, stereo(join(quiet(7_500), voice(18_000, 140.0, 21)), join(rings, *Array(5) { mm })))
            assertEquals("$ms ms at $pitch Hz", "you spoke and no ringback was heard", gate.openedBy)
            assertTrue("$ms ms at $pitch Hz: kept from ${gate.keptFromMs}", gate.keptFromMs!! <= 7_500 + 1_500)
        }
    }

    @Test
    fun `past the longest ring everything is kept from the start`() {
        val gate = ConnectGate(channels = 1, maxWaitMs = 5_000)
        val pcm = join(tone(1_000, 425.0), quiet(4_200))
        val out = feed(gate, pcm, channels = 1)
        assertNotNull(gate.openedBy)
        assertNull(gate.answeredAtMs)
        assertEquals(0L, gate.keptFromMs)
        assertArrayEquals(Pcm.toLittleEndianBytes(pcm), out)
    }

    @Test
    fun `once open the gate lets every byte through unchanged`() {
        val gate = ConnectGate(channels = 2)
        gate.openAt(0, "incoming call")
        val pcm = stereo(speech(1_000), speech(1_000, seed = 2))
        assertArrayEquals(Pcm.toLittleEndianBytes(pcm), feed(gate, pcm))
        assertEquals(0L, gate.keptFromMs)
    }
}
