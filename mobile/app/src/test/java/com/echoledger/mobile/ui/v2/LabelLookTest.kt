package com.echoledger.mobile.ui.v2

import androidx.compose.ui.graphics.Color
import com.echoledger.mobile.data.ListDto
import com.echoledger.mobile.ui.v2.components.LabelLook
import com.echoledger.mobile.ui.v2.workspace.ProjectLook
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Labels v2's colours and defaults (contract 2.0.0-ce "Icons and colours" and "Labels v2", plans/LABELS.md): the presets
 * as the contract lists them, shades that read in both themes for presets and custom colours, and the defaults a person
 * lacks, by their English or Urdu name.
 */
class LabelLookTest {
    private val light = Color(0xFFFFFFFF)
    private val dark = Color(0xFF1C1C1E)

    @Test
    fun thePresetsAreTheContractsInThePickersOrder() {
        assertEquals(
            listOf("red", "orange", "amber", "yellow", "lime", "green", "teal", "cyan", "blue", "indigo", "purple", "pink", "grey"),
            LabelLook.PRESETS.keys.toList()
        )
        assertEquals("#e15f56", LabelLook.PRESETS["red"])
        assertEquals("#c9a00c", LabelLook.PRESETS["yellow"])
        assertEquals("#1d93b8", LabelLook.PRESETS["cyan"])
        assertEquals("#8e8a80", LabelLook.PRESETS["grey"])
        // Projects' colours are among them, so a project and a label of the same colour look alike.
        assertTrue(LabelLook.PRESETS.keys.containsAll(ProjectLook.COLOURS))
        assertEquals("red", LabelLook.presetOf("#E15F56"))
        assertNull(LabelLook.presetOf("#123456"))
        assertNull(LabelLook.presetOf(null))
    }

    @Test
    fun everyPresetAndACustomColourReadInBothThemes() {
        (LabelLook.PRESETS.values + listOf("#ffee00", "#101010", "#FAFAFA")).forEach { stored ->
            listOf(false to light, true to dark).forEach { (isDark, page) ->
                val look = LabelLook.look(stored, isDark, page)!!
                val text = ProjectLook.contrast(look.text, look.fill)
                assertTrue("$stored dark=$isDark text: $text", text >= 4.5f)
                val dot = ProjectLook.contrast(look.dot, page)
                assertTrue("$stored dark=$isDark dot: $dot", dot >= 3f)
            }
        }
        assertNull(LabelLook.look(null, false, light))
        assertNull(LabelLook.look("red", false, light))
        assertNull(LabelLook.look("#12345", false, light))
    }

    @Test
    fun aDefaultIsThereByItsEnglishOrUrduNameWhateverTheCapitalsAndSpaces() {
        fun list(name: String) = ListDto(name.lowercase(), name)
        assertEquals(listOf("urgent", "pending", "in progress", "follow up", "done"), LabelLook.missingDefaults(emptyList()).map { it.key })
        val have = listOf(list("URGENT"), list("زیر التوا"), list(" Follow  up "), list("Clients"))
        assertEquals(listOf("in progress", "done"), LabelLook.missingDefaults(have).map { it.key })
        assertEquals("flame", LabelLook.DEFAULTS.first().icon)
        assertTrue(LabelLook.DEFAULTS.all { it.colour in LabelLook.PRESETS })
    }
}
