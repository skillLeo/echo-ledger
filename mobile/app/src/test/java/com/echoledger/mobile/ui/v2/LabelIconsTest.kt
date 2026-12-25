package com.echoledger.mobile.ui.v2

import android.app.Application
import androidx.compose.foundation.layout.Column
import androidx.compose.ui.graphics.StrokeCap
import androidx.compose.ui.graphics.StrokeJoin
import androidx.compose.ui.graphics.vector.PathNode
import androidx.compose.ui.graphics.vector.VectorPath
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.junit4.createComposeRule
import androidx.test.core.app.ApplicationProvider
import com.echoledger.mobile.ui.v2.components.LABEL_MARK_ICON_TAG
import com.echoledger.mobile.ui.v2.components.LabelIcons
import com.echoledger.mobile.ui.v2.components.LabelMark
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.workspace.ProjectLook
import java.io.File
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertSame
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/**
 * The shared label icons on the phone (contract 2.0.0-ce "Icons and colours"): the phone's copy is tokens/icons/labels.json
 * as it is; every icon draws from its path data on the 24-unit grid, outlines with the phone's stroke and round ends, dots
 * filled, and mirrors in right to left only when it points along the reading direction; the search finds an icon by its
 * name or its English or Urdu words; and a label's mark draws any of the 201 (a name the list doesn't have keeps its dot).
 */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34], application = Application::class)
class LabelIconsTest {
    @get:Rule
    val compose = createComposeRule()

    /** Tests run in mobile/app: the repository is two folders up. */
    private val shared = File("../../tokens/icons/labels.json")
    private val copy = File("src/main/assets/${LabelIcons.ASSET}")

    /** As the app reads it: from its assets. */
    private val list by lazy { LabelIcons.of(ApplicationProvider.getApplicationContext<Application>()) }

    @Test
    fun thePhonesCopyIsTheSharedFileAsItIs() {
        assertTrue("the shared file, from ${File(".").absolutePath}", shared.isFile)
        assertTrue("the phone's copy", copy.isFile)
        assertEquals("the copy differs from tokens/icons/labels.json: run npm run build in tokens/", shared.readText(), copy.readText())
        // The tokens build writes it, so the drift check there (npm run check in tokens/) covers it too.
        assertTrue(File("../../tokens/build.mjs").readText().contains("'mobile/app/src/main/assets/${LabelIcons.ASSET}'"))
    }

    @Test
    fun everyIconDrawsFromItsPathDataAndOnlyTheDirectionalOnesMirror() {
        val groups = Json.parseToJsonElement(copy.readText()).jsonObject.getValue("groups").jsonArray
        val inFile = groups.flatMap { it.jsonObject.getValue("icons").jsonArray }
        assertEquals(201, inFile.size)
        assertEquals(inFile.size, list.icons.size)
        assertEquals(
            listOf("Status", "Work", "People", "Calls & chat", "Money", "Time", "Places", "Files", "Tech", "Health", "Symbols"),
            list.groups.map { it.name }
        )
        for (icon in list.icons) {
            val vector = list.vector(icon.name)
            assertNotNull(icon.name, vector)
            vector!!
            assertEquals(icon.name, 24f, vector.viewportWidth)
            assertEquals(icon.name, 24f, vector.viewportHeight)
            assertEquals(icon.name, icon.directional, vector.autoMirror)
            val paths = vector.root.filterIsInstance<VectorPath>()
            assertEquals(icon.name, icon.paths.size + icon.fills.size, paths.size)
            paths.forEachIndexed { i, path ->
                val first = path.pathData.firstOrNull()
                assertTrue("${icon.name} $i starts with a move", first is PathNode.MoveTo || first is PathNode.RelativeMoveTo)
                if (i < icon.paths.size) {
                    // An outline: the stroke, round ends and corners, nothing filled.
                    assertNotNull(icon.name, path.stroke)
                    assertNull(icon.name, path.fill)
                    assertEquals(icon.name, 2f, path.strokeLineWidth)
                    assertEquals(icon.name, StrokeCap.Round, path.strokeLineCap)
                    assertEquals(icon.name, StrokeJoin.Round, path.strokeLineJoin)
                } else {
                    // A dot: filled, no stroke.
                    assertNotNull(icon.name, path.fill)
                    assertNull(icon.name, path.stroke)
                }
            }
            assertSame("${icon.name} is drawn once", vector, list.vector(icon.name))
        }
        val mirrored = listOf(
            "arrow-back-up", "send", "phone-incoming", "phone-outgoing", "message", "messages", "message-circle", "notes", "file-text",
            "file-description", "clipboard-list", "checklist", "chart-line", "run", "question-mark", "user-question"
        )
        assertEquals(mirrored.sorted(), list.icons.filter { list.vector(it.name)!!.autoMirror }.map { it.name }.sorted())
        assertEquals(listOf("discount"), list.icons.filter { it.fills.isNotEmpty() }.map { it.name })
        assertNull(list.vector(null))
        assertNull(list.vector("no-such-icon"))
    }

    @Test
    fun theSearchFindsAnIconByItsNameOrItsEnglishOrUrduWords() {
        val flame = list.entry("flame")!!
        val clock = list.entry("clock-hour-4")!!
        assertTrue("English, any capitals", LabelIcons.matches(flame, "URGENT"))
        assertTrue(LabelIcons.matches(flame, "  fire "))
        assertTrue("Urdu", LabelIcons.matches(flame, "فوری"))
        assertTrue("its name, hyphens or spaces", LabelIcons.matches(clock, "Clock-Hour"))
        assertTrue(LabelIcons.matches(clock, "clock hour 4"))
        assertTrue("a word's start", LabelIcons.matches(list.entry("brand-whatsapp")!!, "whats"))
        assertFalse("every word typed", LabelIcons.matches(flame, "urgent money"))
        assertFalse(LabelIcons.matches(flame, "clock"))
        assertTrue("nothing typed", LabelIcons.matches(flame, "  "))
        assertEquals(listOf("flame"), list.icons.filter { LabelIcons.matches(it, "urgent") }.map { it.name })
        // TalkBack's name for it: its first word in the screen's language.
        assertEquals("urgent", LabelIcons.words(flame, urdu = false))
        assertEquals("فوری", LabelIcons.words(flame, urdu = true))
    }

    @Test
    fun aLabelsMarkDrawsAnyIconOfTheListAndKeepsItsDotForANameItDoesntHave() {
        // Neither is one of the 30 a project may take, which were all a label could show before.
        assertFalse("flame" in ProjectLook.ICONS || "brand-whatsapp" in ProjectLook.ICONS)
        compose.setContent {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                Column {
                    LabelMark("#e15f56", "flame")
                    LabelMark("#2d9a63", "brand-whatsapp")
                    LabelMark("#458cde", "briefcase")
                    LabelMark("#458cde", "no-such-icon")
                    LabelMark("#458cde", null)
                }
            }
        }
        assertEquals(3, compose.onAllNodes(hasTestTag(LABEL_MARK_ICON_TAG), useUnmergedTree = true).fetchSemanticsNodes().size)
    }
}
