package com.echoledger.mobile.core

import org.junit.Assert.assertEquals
import org.junit.Test

/** A search snippet's found words, as the desktop marks them: `[start, length]` in characters, never a broken snippet. */
class SnippetPartsTest {
    @Test
    fun `the found words are marked and the parts join back into the snippet`() {
        assertEquals(
            listOf("the " to false, "invoice" to true, " for " to false, "June" to true),
            SnippetParts.of("the invoice for June", listOf(listOf(16, 4), listOf(4, 7)))
        )
        assertEquals(listOf("no highlights" to false), SnippetParts.of("no highlights", emptyList()))
    }

    @Test
    fun `characters are counted as the server counts them, an emoji or an Urdu letter being one`() {
        val snippet = "👍 ادائیگی کب ہوگی"
        val parts = SnippetParts.of(snippet, listOf(listOf(2, 7)))
        assertEquals(listOf("👍 " to false, "ادائیگی" to true, " کب ہوگی" to false), parts)
        assertEquals(snippet, parts.joinToString("") { it.first })
    }

    @Test
    fun `overlapping, out-of-range and malformed highlights are skipped or cut, never thrown`() {
        val snippet = "payment terms"
        val bad = listOf(
            listOf(listOf(0, 7), listOf(3, 2)),
            listOf(listOf(40, 2)),
            listOf(listOf(8, 99)),
            listOf(listOf(1)),
            listOf(listOf(2, 0))
        )
        for (highlights in bad) {
            assertEquals(highlights.toString(), snippet, SnippetParts.of(snippet, highlights).joinToString("") { it.first })
        }
        assertEquals(listOf("payment " to false, "terms" to true), SnippetParts.of(snippet, listOf(listOf(8, 99))))
    }
}
