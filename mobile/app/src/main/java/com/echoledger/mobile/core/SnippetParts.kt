package com.echoledger.mobile.core

/**
 * A search snippet cut into its parts, each found or not (the desktop's snippetParts): the server's highlights are
 * `[start, length]` pairs counted in characters (code points, so an emoji is one). Overlapping, out-of-range and
 * malformed pairs are skipped; the parts always join back into the snippet.
 */
object SnippetParts {
    fun of(snippet: String, highlights: List<List<Int>>): List<Pair<String, Boolean>> {
        val chars = snippet.codePointCount(0, snippet.length)
        fun at(point: Int) = snippet.offsetByCodePoints(0, point.coerceIn(0, chars))
        val parts = mutableListOf<Pair<String, Boolean>>()
        var pos = 0
        for (pair in highlights.filter { it.size == 2 && it[1] > 0 }.sortedBy { it[0] }) {
            val (start, length) = pair
            if (start < pos || start >= chars) continue
            if (start > pos) parts += snippet.substring(at(pos), at(start)) to false
            val end = minOf(start + length, chars)
            parts += snippet.substring(at(start), at(end)) to true
            pos = end
        }
        if (pos < chars) parts += snippet.substring(at(pos)) to false
        return parts
    }
}
