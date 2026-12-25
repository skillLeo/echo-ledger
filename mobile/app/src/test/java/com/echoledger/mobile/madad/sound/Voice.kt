package com.echoledger.mobile.madad.sound

import com.echoledger.mobile.recording.Pcm
import kotlin.math.abs
import kotlin.math.sin
import kotlin.random.Random

/**
 * [ms] in which somebody talks, at the recorder's rate: many harmonics of a gliding pitch, as loud and quiet as syllables;
 * another voice for each [seed]. An even tone is a phone that rings, and the recorder waits until somebody speaks.
 */
internal fun voice(ms: Int, seed: Int): ShortArray {
    val random = Random(seed)
    var phase = 0.0
    return ShortArray(Pcm.CAPTURE_RATE / 1_000 * ms) { i ->
        val t = i.toDouble() / Pcm.CAPTURE_RATE
        phase += 2 * Math.PI * (110 + 25 * seed + 40 * sin(2 * Math.PI * 1.7 * t)) / Pcm.CAPTURE_RATE
        val sum = (1..20).sumOf { sin(phase * it) } / 20
        ((sum * (0.6 + 0.4 * abs(sin(2 * Math.PI * 3 * t))) * 0.5 + random.nextDouble(-0.02, 0.02)) * 32_767).toInt().toShort()
    }
}
