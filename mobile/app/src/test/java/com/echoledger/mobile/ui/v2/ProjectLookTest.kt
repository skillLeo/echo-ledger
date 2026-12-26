package com.echoledger.mobile.ui.v2

import androidx.compose.ui.graphics.Color
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.ui.v2.workspace.ProjectLook
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * A project's look on the phone (contract 2.0.0-cd, flag projects_v2): the server's default colour from the name, the
 * initials as the contract spells them (whole letters, Urdu too), the 30 icons by name, and tiles that read at AA.
 */
class ProjectLookTest {
    @Test
    fun theDefaultColourIsTheServersFromTheName() {
        // CRC-32 (IEEE) of the trimmed lower-case name, modulo 8, worked out apart from the phone (zlib).
        assertEquals("indigo", ProjectLook.defaultColour("Acme Holdings"))
        assertEquals("purple", ProjectLook.defaultColour("  Bilal Traders "))
        assertEquals("indigo", ProjectLook.defaultColour("علی رضا"))
        assertEquals("green", ProjectLook.defaultColour("Karachi Cargo"))
    }

    @Test
    fun aChosenColourWinsAndAnUnknownOneFallsBackToTheName() {
        assertEquals("amber", ProjectLook.colourOf(ClientDto("p1", "Acme Holdings", colorToken = "amber", colorTokenChosen = true)))
        assertEquals("indigo", ProjectLook.colourOf(ClientDto("p1", "Acme Holdings", colorToken = "chartreuse")))
        // An older server sends none.
        assertEquals("green", ProjectLook.colourOf(ClientDto("p1", "Karachi Cargo")))
    }

    @Test
    fun theInitialsAreWholeLettersOfTheFirstTwoWords() {
        assertEquals("AH", ProjectLook.initials("Acme Holdings"))
        assertEquals("AC", ProjectLook.initials("Acme"))
        assertEquals("BT", ProjectLook.initials("  bilal   traders  ltd "))
        assertEquals("ZX", ProjectLook.initials("Acme Holdings", avatar = "ZX"))
        assertEquals("عر", ProjectLook.initials("علی رضا"))
        // A letter with its combining mark stays whole.
        assertEquals("E\u0301Z", ProjectLook.initials("e\u0301mile zola"))
        assertEquals("", ProjectLook.initials("   "))
        // A sign between two words is no letter; a name of signs alone keeps them.
        assertEquals("AS", ProjectLook.initials("Ali & Sons"))
        assertEquals("JH", ProjectLook.initials("James · Harbor Foods"))
        assertEquals("QA", ProjectLook.initials("(Q3) Audit"))
        assertEquals("🦊", ProjectLook.initials("🦊"))
    }

    @Test
    fun theThirtyIconsAreKnownByNameAndAnUnknownOneDrawsTheInitials() {
        assertEquals(30, ProjectLook.ICONS.size)
        assertEquals(listOf("briefcase", "building", "building-store"), ProjectLook.ICONS.keys.take(3))
        assertTrue(ProjectLook.iconOf(ClientDto("p1", "Acme", icon = "rocket")) != null)
        assertNull(ProjectLook.iconOf(ClientDto("p1", "Acme", icon = "unicorn")))
        assertNull(ProjectLook.iconOf(ClientDto("p1", "Acme")))
    }

    @Test
    fun everyTileReadsAtAaInBothThemes() {
        val light = Color(0xFFFFFFFF)
        val dark = Color(0xFF1C1C1E)
        ProjectLook.COLOURS.forEach { colour ->
            listOf(false to light, true to dark).forEach { (isDark, page) ->
                val tile = ProjectLook.tile(colour, isDark, page)
                val ratio = ProjectLook.contrast(tile.content, tile.fill)
                assertTrue("$colour dark=$isDark: $ratio", ratio >= 4.5f)
            }
        }
    }
}
