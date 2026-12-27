package com.echoledger.mobile

import android.content.Context
import android.content.res.Configuration
import androidx.compose.foundation.layout.Column
import androidx.compose.material3.Text
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.semantics.SemanticsNode
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.assert
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.isRoot
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.ClientWorkspaceScreen
import com.echoledger.mobile.ui.LocalPeopleNames
import com.echoledger.mobile.ui.PlaceNames
import com.echoledger.mobile.ui.PlaceNames.Line
import com.echoledger.mobile.ui.ProjectsScreen
import com.echoledger.mobile.ui.placeText
import com.echoledger.mobile.ui.v2.components.EchoBottomBar
import com.echoledger.mobile.ui.v2.shell.V2Tab
import com.echoledger.mobile.ui.v2.shell.barDestination
import com.echoledger.mobile.ui.v2.shell.barLabels
import com.echoledger.mobile.ui.v2.shell.barWords
import java.io.File
import java.time.LocalDate
import java.util.Locale
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * The name of the place that holds the projects ([PlaceNames]): "Projects" while `md_people` is off, "People & projects"
 * while it is on. The words in both languages, the screens as drawn, and a search for a screen that says the name itself.
 */
class PlaceNamesTest : ScreenTest() {
    private val on = mapOf(PlaceNames.FLAG to true)
    private val acme = ClientDto("01JCLIENT0000000000000000", "Acme")

    /** The old name in a text a person reads: the place "Projects" (never "projects" in a sentence), or a "client file". */
    private val oldName = Regex("""\bProjects\b|\b[Cc]lient files?\b""")

    /** The new page's own words for the projects that stand beside its people. They name a kind, not the place. */
    private val beside = listOf("md_pe_rest", "md_pe_labels_project")

    /** The old name in Urdu. */
    private val oldNameUrdu = "پروجیکٹس"

    private fun words(language: String): Context =
        app.createConfigurationContext(Configuration(app.resources.configuration).apply { setLocale(Locale.forLanguageTag(language)) })

    // The words

    @Test
    fun `off, every line is the one the phone says today`() {
        for (flags in listOf(emptyMap(), mapOf(PlaceNames.FLAG to false), mapOf("projects_v2" to true))) {
            assertFalse(PlaceNames.isNew(flags))
            for (line in Line.entries) assertEquals(line.name, line.off, PlaceNames.text(line, flags))
            assertEquals("Projects", PlaceNames.classic(flags))
            assertEquals("Projects", PlaceNames.classicBar(flags))
        }
        val names = listOf(Line.Nav, Line.Bar, Line.Title, Line.Heading)
        for (line in names) assertEquals(line.name, "Projects", words("en").getString(line.off))
    }

    @Test
    fun `on, every line has the new name and never the old one, in English and in Urdu`() {
        assertEquals("People & projects", PlaceNames.classic(on))
        assertEquals("People", PlaceNames.classicBar(on))
        for (line in Line.entries) {
            val english = words("en").getString(PlaceNames.text(line, on), "Acme")
            val urdu = words("ur").getString(PlaceNames.text(line, on), "Acme")
            // What is archived goes to a place of its own, so that line names neither; the bar has room for the short name.
            if (line == Line.Bar) {
                assertEquals("People" to "لوگ", english to urdu)
            } else if (line != Line.ArchivedEmpty) {
                assertTrue("${line.name}: $english", english.contains("People & projects"))
                assertTrue("${line.name}: $urdu", urdu.contains("لوگ اور پروجیکٹ"))
            }
            assertFalse("${line.name}: $english", oldName.containsMatchIn(english))
            assertFalse("${line.name}: $urdu", urdu.contains(oldNameUrdu))
            assertTrue("${line.name} is not translated", english != urdu)
            // The project's name stands in the new line where it stands in today's.
            for (language in listOf("en", "ur")) {
                assertEquals(
                    "${line.name} in $language",
                    words(language).getString(line.off, "Acme").contains("Acme"),
                    words(language).getString(line.on, "Acme").contains("Acme")
                )
            }
        }
    }

    // The screens

    /** Everything the drawn screen says: its texts and the names a screen reader reads. */
    private fun said(): List<String> {
        fun all(node: SemanticsNode): List<SemanticsNode> = listOf(node) + node.children.flatMap(::all)
        return compose.onAllNodes(isRoot(), useUnmergedTree = true).fetchSemanticsNodes().flatMap(::all).flatMap { node ->
            node.config.getOrNull(SemanticsProperties.Text).orEmpty().map { it.text } +
                node.config.getOrNull(SemanticsProperties.ContentDescription).orEmpty()
        }
    }

    private fun flags(flags: Map<String, Boolean>) = runBlocking { app.graph.settings.update { it.copy(uiFlags = flags) } }

    private fun present(text: String) = compose.onAllNodesWithText(text).fetchSemanticsNodes().isNotEmpty()

    private fun showProjects() {
        show { ProjectsScreen(vm, onOpenItem = {}) }
        pumpUntil("the page") { present("No projects yet") }
    }

    private fun showProjectInAFolder() {
        runBlocking { app.pairLocally(server) }
        server.on("GET", "/api/clients/${acme.id}/workspace", FakeServer.json(404, "{}"))
        show {
            ClientWorkspaceScreen(vm, acme, emptyList(), LocalDate.parse("2026-12-25"), onOpenItem = {}, onOpenAt = { _, _ -> }, onBack = {
            }, path = listOf(acme))
        }
        pumpUntil("the way back") { present(" › ") }
    }

    @Test
    fun `off, the page and the way back to it say Projects`() {
        showProjects()
        assertEquals("the title and the heading over the list", 2, said().count { it == "Projects" })
        assertFalse(said().any { it.contains("People") })
    }

    @Test
    fun `on, the page says the new name and never the old one`() {
        flags(on)
        showProjects()
        pumpUntil("the new name") { present("People & projects") }
        assertEquals("the title and the heading over the list", 2, said().count { it == "People & projects" })
        assertEquals(emptyList<String>(), said().filter(oldName::containsMatchIn))
        // A project is still a project.
        assertTrue(said().toString(), said().contains("New project"))
    }

    @Test
    fun `a line inside the shell says the name the shell set, with its values`() {
        show {
            Column {
                Text(placeText(Line.Pinned, "Acme"))
                CompositionLocalProvider(LocalPeopleNames provides true) { Text(placeText(Line.Pinned, "Acme")) }
            }
        }
        val pinned = listOf("“Acme” is pinned at the top of Projects.", "“Acme” is pinned at the top of People & projects.")
        assertEquals(pinned, said())
    }

    /** Every name on the bar has the same size, so a long one would make them all small. */
    @Test
    fun `the bar says People and is read whole, off it says Projects`() {
        var new by mutableStateOf(true)
        show {
            CompositionLocalProvider(LocalPeopleNames provides new) {
                val tabs = V2Tab.entries.map { barDestination(it, barLabels(), barWords()) }
                EchoBottomBar(tabs, selectedKey = V2Tab.Library.name, onSelect = {})
            }
        }
        compose.onNodeWithContentDescription("People & projects").assertIsDisplayed().assert(hasClickAction())
        compose.onAllNodesWithText("People", useUnmergedTree = true).assertCountEquals(1)
        assertFalse(said().any { it == "Projects" })

        new = false
        compose.waitForIdle()
        compose.onNodeWithText("Projects").assertIsDisplayed().assert(hasClickAction())
        assertFalse(said().any { it.contains("People") })
    }

    @Test
    fun `off, a project's way back says Projects`() {
        showProjectInAFolder()
        assertEquals(1, said().count { it == "Projects" })
    }

    @Test
    fun `on, a project's way back says the new name and never the old one`() {
        flags(on)
        showProjectInAFolder()
        pumpUntil("the new name") { present("People & projects") }
        assertEquals(emptyList<String>(), said().filter(oldName::containsMatchIn))
    }

    // The source

    @Test
    fun `no other screen says the name itself`() {
        val texts = File("src/main/res/values").listFiles { f -> f.name.startsWith("strings") }!!.flatMap { f ->
            Regex("""<string name="([^"]+)"[^>]*>(.*?)</string>""").findAll(f.readText())
                .filter { oldName.containsMatchIn(it.groupValues[2]) }.map { it.groupValues[1] }
        }
        val ours = Line.entries.map { app.resources.getResourceEntryName(it.off) }
        assertEquals("a text says the old name and has no new one", emptyList<String>(), texts - ours.toSet() - beside.toSet())

        val root = File("src/main/java/com/echoledger/mobile")
        val used = Regex("""R\.string\.(${ours.joinToString("|")})\b""")
        val written = Regex(""""(?:[^"\\\n]|\\.)*"""")
        val sayIt = root.walkTopDown().filter { it.extension == "kt" && it.name != "PlaceNames.kt" }.filter { f ->
            f.readLines().filterNot { it.trimStart().startsWith("*") || it.trimStart().startsWith("//") }.any { line ->
                used.containsMatchIn(line) || written.findAll(line.substringBefore(" // ")).any { oldName.containsMatchIn(it.value) }
            }
        }.map { it.relativeTo(root).path }.toSet()
        assertEquals("these files say the place's name themselves", emptySet<String>(), sayIt)

        val kinds = Regex("""R\.string\.(${beside.joinToString("|")})\b""")
        val where = root.walkTopDown().filter { it.extension == "kt" && kinds.containsMatchIn(it.readText()) }
            .map { it.parentFile.relativeTo(root).path }.toSet()
        assertEquals("only the new page names the kinds beside its people", setOf("madad/people"), where)
    }
}
