package com.echoledger.mobile.captions

import java.util.Locale
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * A fast speaker against the calm rules: 6 words a second, about 12 engine messages a second, 10,000 words. The pretend
 * engine keeps a guess for every word it has heard:
 *
 * - a new word is often heard wrong first (a look-alike word): it is still being said;
 * - in every message it looks again at every word that is not final yet, and fixes a wrong one with a chance that grows
 *   with how much it has heard after the word;
 * - new doubts (a right word turning into a look-alike) come only in the last 1 to 4 words;
 * - sometimes a word further back shows a look-alike for one message;
 * - sometimes an extra word is guessed at the end, and is gone in the next message;
 * - sometimes it sends an already final word with another text (a broken engine; the line must not follow);
 * - a word becomes final 8 words after it was heard, the whole line at its end.
 *
 * The rate measures this engine as much as the rules. The engine, its seeds and its random numbers are the Rust test's
 * (stress.rs), so the counts must be the same too.
 */
class CalmLineStressTest {
    /** Small seeded random numbers: a 64-bit LCG with Knuth's MMIX constants, the top 32 bits out. */
    private class Lcg(private var state: Long) {
        private fun next(): Long {
            state = state * 6_364_136_223_846_793_005 + 1_442_695_040_888_963_407
            return state ushr 32
        }

        /** A number from [lo] to [hi], both included. */
        fun between(lo: Int, hi: Int): Int = lo + (next() % (hi - lo + 1)).toInt()

        /** True with chance [p]. */
        fun chance(p: Double): Boolean = next() < p * 4_294_967_296.0
    }

    /** What was counted, over all lines of one run. */
    private data class Tally(
        val words: Int = 0,
        val lines: Int = 0,
        val messages: Int = 0,
        val behind: Int = 0,
        val atEnd: Int = 0,
        val without: Int = 0
    ) {
        fun per100(n: Int): String = String.format(Locale.ROOT, "%.2f", 100.0 * n / words)
    }

    /** One line and what must stay true on it while messages arrive. */
    private class Watched {
        val line = CaptionLine()
        val messages = mutableListOf<Message>()
        private var longest = 0

        /** The text each word had when it became final. */
        private val fixed = mutableMapOf<Int, String>()

        fun send(m: Message) {
            messages += m
            val before = line.words
            val behindBefore = line.changesBehind
            val ops = line.update(m.final, m.moving, m.done)
            if (!line.closed) {
                assertTrue("the line got shorter while speaking", line.words.size >= longest)
                assertTrue("a word was removed while speaking", ops.none { it is Op.Remove })
                longest = line.words.size
            }
            line.words.forEachIndexed { i, w -> if (w.final) assertEquals("final word $i changed", fixed.getOrPut(i) { w.text }, w.text) }
            // The counter agrees with the changes sent: behind is before the last two words of the line as it was.
            val behind = ops.count { it is Op.Change && it.i < before.size - 2 }
            assertEquals("the counter does not match the changes", behind, line.changesBehind - behindBefore)
        }
    }

    private fun speak(seed: Long, words: Int): Tally {
        val rng = Lcg(seed)
        var tally = Tally()
        while (tally.words < words) {
            val n = rng.between(4, 24)
            val truth = List(n) { "w${rng.between(0, 399)}" }

            fun lookAlike(p: Int) = truth[p] + if (rng.chance(0.5)) "a" else "b"
            val guess = mutableListOf<String>()
            var finals = 0
            val watched = Watched()
            for (heard in 0 until n) {
                guess += if (rng.chance(NEW_WRONG)) lookAlike(heard) else truth[heard]
                repeat(rng.between(1, 3)) {
                    val k = rng.between(1, 4)
                    for (p in finals until guess.size) {
                        val age = guess.lastIndex - p
                        if (guess[p] != truth[p]) {
                            if (rng.chance(FIX[minOf(age, 3)])) guess[p] = truth[p]
                        } else if (age < k && rng.chance(SLIP[minOf(age, 3)])) {
                            guess[p] = lookAlike(p)
                        }
                    }
                    val finalsBefore = finals
                    finals = maxOf(finals, guess.size - FINAL_AFTER)
                    val sent = guess.toMutableList()
                    if (guess.size >= finals + 5 && rng.chance(BACK)) {
                        val p = rng.between(finals, guess.size - 5)
                        sent[p] = lookAlike(p)
                    }
                    if (rng.chance(PHANTOM)) sent += "x${rng.between(0, 99)}"
                    if (finalsBefore > 0 && rng.chance(BAD_FINAL)) sent[rng.between(0, finalsBefore - 1)] = "broken"
                    watched.send(Message(sent.take(finals), sent.drop(finals)))
                }
            }
            watched.send(Message(guess.toList(), emptyList(), done = true))
            val line = watched.line
            assertTrue(line.closed)
            assertEquals("the end of the line is not the engine's final words", guess.joinToString(" "), line.text())
            tally = Tally(
                words = tally.words + n,
                lines = tally.lines + 1,
                messages = tally.messages + watched.messages.size,
                behind = tally.behind + line.changesBehind,
                atEnd = tally.atEnd + line.changesAtEnd,
                without = tally.without + withoutRules(watched.messages)
            )
        }
        return tally
    }

    @Test
    fun `a fast speaker for 10,000 words moves fewer than 1 word in 100 behind the last two`() {
        for ((seed, rust) in RUST) {
            val t = speak(seed, WORDS)
            println(
                "seed $seed: ${t.words} words in ${t.lines} lines, ${t.messages} messages; changes behind the last two words: " +
                    "${t.behind} with the rules = ${t.per100(t.behind)} per 100 words, " +
                    "${t.without} without them = ${t.per100(t.without)}; among the last two (allowed): ${t.per100(t.atEnd)} per 100"
            )
            assertTrue("seed $seed: ${t.per100(t.behind)} changes behind per 100 words, the goal is fewer than 1", t.behind * 100 < t.words)
            assertEquals("seed $seed: not the Rust test's counts", rust, t.copy(atEnd = 0))
        }
    }

    private companion object {
        const val WORDS = 10_000

        /** A new word is first heard as a look-alike. */
        const val NEW_WRONG = 0.35

        /** In one message a wrong guess becomes right, by age (0: the newest word, 3: three or more words back). */
        val FIX = listOf(0.40, 0.90, 0.95, 0.95)

        /** In one message a right guess turns into a look-alike, by age; only in the last words. */
        val SLIP = listOf(0.10, 0.02, 0.005, 0.002)

        /** One word 4 or more back shows a look-alike, in this message only. */
        const val BACK = 0.02

        /** An extra guessed word at the end, in this message only. */
        const val PHANTOM = 0.03

        /** An already final word is sent with another text. */
        const val BAD_FINAL = 0.01

        /** A word becomes final this many words after it was heard. */
        const val FINAL_AFTER = 8

        /** What the Rust test counted, by seed. It prints its changes at the end only as a rate, so they are left out. */
        val RUST = mapOf(
            1L to Tally(words = 10_003, lines = 718, messages = 20_785, behind = 52, without = 802),
            2L to Tally(words = 10_007, lines = 697, messages = 20_815, behind = 46, without = 828),
            3L to Tally(words = 10_002, lines = 701, messages = 20_772, behind = 62, without = 890)
        )
    }
}
