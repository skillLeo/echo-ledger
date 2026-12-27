package com.echoledger.mobile.ui

import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/** What a project's Files take, and the type each goes up as: the same list as the server, the website and the computer. */
class ClientFilesTest {
    private val xlsx = "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"

    @Test
    fun `a file goes up as what its name says, whatever the phone calls it`() {
        val says = mapOf(
            "Scope.PDF" to "application/pdf",
            "Brief.docx" to "application/vnd.openxmlformats-officedocument.wordprocessingml.document",
            "Prices.xlsx" to xlsx,
            "Rules.txt" to "text/plain",
            "Notes.md" to "text/markdown",
            "IMG_0412.JPG" to "image/jpeg",
            "offer.jpeg" to "image/jpeg",
            "offer.png" to "image/png",
            "offer.webp" to "image/webp"
        )
        says.forEach { (name, type) -> assertEquals(name, type, ClientFiles.mime("application/octet-stream", name)) }
    }

    @Test
    fun `a photo without an ending keeps the type the phone gives it`() {
        assertEquals("image/jpeg", ClientFiles.mime("image/jpeg", "1000012345"))
    }

    @Test
    fun `the picker offers every type that can be read, and no other`() {
        val read = listOf("a.pdf", "a.docx", "a.xlsx", "a.txt", "a.md", "a.jpg", "a.png", "a.webp").map { ClientFiles.mime("", it) }
        assertEquals(read.toSet(), ClientFiles.TYPES.toSet())
        assertTrue(ClientFiles.TYPES.none { it.startsWith("audio/") })
    }
}
