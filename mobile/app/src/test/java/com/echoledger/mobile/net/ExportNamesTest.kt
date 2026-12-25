package com.echoledger.mobile.net

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

/** A saved file's name from the server's Content-Disposition: the same rules as the desktop app's and the web's ZIP names. */
class ExportNamesTest {
    @Test
    fun `dots and spaces go from both ends in any mix`() {
        // ". .x" is "x", never the hidden ".x"; cleaned again it stays the same.
        val cases = mapOf(
            ". .x" to "x",
            " . .. notes . . " to "notes",
            "Budget. .docx. ." to "Budget. .docx",
            "..\u00A0notes.txt" to "notes.txt",
            "a  b.txt" to "a b.txt"
        )
        for ((name, safe) in cases) {
            assertEquals(name, safe, ExportNames.clean(name))
            assertEquals("$name again", safe, ExportNames.clean(safe))
        }
        for (empty in listOf("", ".", "..", "...", ". ..", " . . ", "\u00A0.\u00A0")) {
            assertNull(empty, ExportNames.clean(empty))
        }
    }

    @Test
    fun `nothing Windows refuses is kept`() {
        assertEquals("Invoice March finalv2.txt", ExportNames.clean("Invoice: \"March\" <final>|v2?*.txt. . "))
        val devices = mapOf(
            "con" to "_con",
            "CON.txt" to "_CON.txt",
            "nul. " to "_nul",
            "Com1.docx" to "_Com1.docx",
            "lpt9" to "_lpt9",
            "aux.tar.gz" to "_aux.tar.gz",
            "prn" to "_prn"
        )
        for ((name, safe) in devices) assertEquals(name, safe, ExportNames.clean(name))
        for (name in listOf("console", "com10", "conference.txt", "auxiliary", "nully", "lpt")) {
            assertEquals(name, name, ExportNames.clean(name))
        }
    }

    @Test
    fun `a header's name is cleaned the same way`() {
        assertEquals("x.txt", ExportNames.fromDisposition("attachment; filename=\". .x.txt\""))
        assertEquals("_con.docx", ExportNames.fromDisposition("attachment; filename=\"x.docx\"; filename*=utf-8''con.docx"))
        assertNull(ExportNames.fromDisposition("attachment; filename=\". .. .\""))
    }
}
