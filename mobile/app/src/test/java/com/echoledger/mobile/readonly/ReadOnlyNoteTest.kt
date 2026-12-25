package com.echoledger.mobile.readonly

import com.echoledger.mobile.data.UsageAccount
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.rules.TemporaryFolder

class ReadOnlyNoteTest {
    @get:Rule
    val folder = TemporaryFolder()

    private val here = UsageAccount("https://one.example", "device-1")
    private val other = UsageAccount("https://one.example", "device-2")

    @Test
    fun `a call left open by a crash is ended at the next start, and only by its own pairing`() {
        val file = folder.root.resolve("read-only.json")
        ReadOnlyNote(file).apply {
            note("c1", here)
            note("c1", here)
            note("c2", other)
            note("c3", null)
            note(" ", here)
        }
        val next = ReadOnlyNote(file)
        assertEquals(listOf("c1", "c3"), next.mine(here))
        assertEquals(listOf("c2", "c3"), next.mine(other))
        assertEquals("signed out: nobody can end one", emptyList<String>(), next.mine(null))
        listOf("c1", "c3", "c3", "never").forEach(next::gone)
        assertEquals(emptyList<String>(), next.mine(here))
        assertTrue(file.exists())
        next.gone("c2")
        assertFalse("nothing open leaves no file", file.exists())
    }

    @Test
    fun `it holds the id and the pairing and nothing else, and a broken file is an empty one`() {
        val file = folder.root.resolve("read-only.json")
        ReadOnlyNote(file).note("c1", here)
        assertEquals("""[{"call":"c1","account":{"server":"https://one.example","device":"device-1"}}]""", file.readText())
        file.writeText("[{")
        assertEquals(emptyList<String>(), ReadOnlyNote(file).mine(here))
        ReadOnlyNote(file).note("c2", here)
        assertEquals(listOf("c2"), ReadOnlyNote(file).mine(here))
    }
}
