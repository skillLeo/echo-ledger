package com.echoledger.mobile.core

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class HintWordsTest {
    @Test
    fun `says what is listened for, as the web and the desktop do`() {
        // The same rows as HintLineTest.php and hintWords.test.ts: the name, nothing (empty), or no line at all (null).
        val rows = listOf(
            "Studio 54" to "Studio",
            "Omar 0500000000" to "Omar",
            "Khalid (2)" to "Khalid",
            "Al Noor ٥" to "Al Noor",
            "10Pearls" to "",
            "5,000" to "",
            "٥٠٠٠" to "",
            "Farah Khan" to null,
            "Khalid Three" to null
        )
        for ((typed, heard) in rows) assertEquals(typed, heard, HintWords.heard(typed))
    }

    @Test
    fun `takes the number out with the signs that touch it, as the server does`() {
        val rows = listOf(
            "INV-2041" to "INV",
            "Omar 0500, Ali" to "Omar Ali",
            "24/7 Fitness" to "Fitness",
            "\$500" to "",
            "Rate 15%" to "Rate",
            "Café ½ Société" to "Café Société",
            "A 5" to ""
        )
        for ((typed, left) in rows) assertEquals(typed, left, HintWords.withoutNumbers(typed))
    }

    @Test
    fun `says nothing about an empty field or a name no engine takes with or without its number`() {
        for (typed in listOf("", "   ", "Farah", "Al Noor Al Sharqi Real Estate 7", "a".repeat(60) + " 7")) {
            assertNull(typed, HintWords.heard(typed))
        }
    }
}
