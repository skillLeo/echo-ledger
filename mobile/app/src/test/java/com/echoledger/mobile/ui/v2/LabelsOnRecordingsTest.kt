package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.layout.Box
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.state.ToggleableState
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assert
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.longClick
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onLast
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performSemanticsAction
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.test.performTextReplacement
import androidx.compose.ui.test.performTouchInput
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.EchoToastHost
import com.echoledger.mobile.ui.v2.components.LabelLook
import com.echoledger.mobile.ui.v2.components.ROW_LABEL_ICON_TAG
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.library.V2LibraryScreen
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.UiFlags
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.workspace.ProjectLook
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Labels on recordings with labels_v2 on (plans/LABELS.md 5, plans/ROW_MENU.md 6): a row's marks (row_menu_v2) show a
 * label's icon in place of its dot; the selection bar's Labels and the row menu's Labels open one sheet with each label's
 * icon, a tick for those the recordings have, a search, and Create label "…" for a new name.
 */
class LabelsOnRecordingsTest : ScreenTest() {
    private val icon = ProjectLook.ICONS.keys.first()
    private val older = "Clients from the old Lahore office"
    private val listsJson = """{"data":[
        {"key":"clients","name":"Clients","color":"#e15f56","position":0,"count":2,"icon":"$icon"},
        {"key":"lahore","name":"$older","color":"#458cde","position":1,"count":1}]}"""
    private val many = listOf("Clients", "Home", "Family", "Karachi", older)

    private fun seed(labels: Boolean = true, rowMenu: Boolean = false, lists: String = listsJson) {
        runBlocking { app.pairLocally(server) }
        vm.updateSettings { it.copy(uiFlags = it.uiFlags + (UiFlags.LABELS_V2 to labels) + (UiFlags.ROW_MENU_V2 to rowMenu)) }
        pumpUntil("the flags") {
            vm.settings.value.uiFlags[UiFlags.LABELS_V2] == labels && vm.settings.value.uiFlags[UiFlags.ROW_MENU_V2] == rowMenu
        }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        val manyJson = many.joinToString(",") { "\"$it\"" }
        server.on(
            "GET",
            "/api/library",
            FakeServer.json(
                200,
                ServerFixtures.libraryPage(
                    listOf(
                        ServerFixtures.libraryItem("01JA", title = "Bilal Traders")
                            .replace("\"updated_at\"", "\"labels\":[\"Clients\"],\"opened\":true,\"updated_at\""),
                        ServerFixtures.libraryItem("01JB", title = "Rehman Textiles")
                            .replace("\"updated_at\"", "\"labels\":[$manyJson],\"opened\":true,\"updated_at\"")
                    )
                )
            )
        )
        server.on("GET", "/api/lists", FakeServer.json(200, lists))
        server.on("POST", "/api/sessions/bulk", FakeServer.json(200, """{"changed": 1}"""))
        runBlocking { app.graph.library.refresh() }
        show {
            EchoV2Theme(darkTheme = false) {
                val toasts = rememberEchoToastState()
                CompositionLocalProvider(LocalEchoToasts provides toasts) {
                    Box {
                        V2LibraryScreen(vm, initials = "AS", onOpen = {}, onTrash = {}, onAccount = {}, onOpenAt = { _, _ -> })
                        EchoToastHost(toasts)
                    }
                }
            }
        }
        pumpUntil("the library") { compose.onAllNodesWithText("Bilal Traders").fetchSemanticsNodes().isNotEmpty() }
        pumpUntil("the lists") { vm.lists.value.size == 2 }
    }

    private fun has(text: String) = compose.onAllNodesWithText(text, substring = true).fetchSemanticsNodes().isNotEmpty()

    private fun bulk() = server.requestsTo("POST", "/api/sessions/bulk").map { Json.parseToJsonElement(it.bodyText()).jsonObject }

    /** A label's line in the sheet, by its name. */
    private fun line(name: String) = compose.onAllNodes(hasText(name) and hasClickAction()).onLast()

    private fun searchField() = compose.onAllNodes(hasSetTextAction()).onLast()

    private fun rowIcons() = compose.onAllNodes(hasTestTag(ROW_LABEL_ICON_TAG), useUnmergedTree = true).fetchSemanticsNodes().size

    @Test
    fun aRowsMarksShowALabelsIconInPlaceOfItsDot() {
        seed(rowMenu = true)
        // Clients has an icon (on both rows, among Rehman's first three); the others keep their dots.
        pumpUntil("the icons") { rowIcons() == 2 }
    }

    @Test
    fun aRowsMarksShowAnyIconOfTheSharedListNotOnlyTheProjectsThirty() {
        // Urgent's flame is not one a project may take (all a label could show before the shared list).
        assertFalse("flame" in ProjectLook.ICONS)
        val urgent = listsJson.replace("\"icon\":\"$icon\"", "\"icon\":\"flame\"")
        assertTrue(urgent.contains("\"icon\":\"flame\"") && !urgent.contains(icon))
        seed(rowMenu = true, lists = urgent)
        pumpUntil("the icons") { rowIcons() == 2 }
    }

    @Test
    fun withTheFlagOffTheMarksKeepTheirDots() {
        seed(labels = false, rowMenu = true)
        compose.waitForIdle()
        assertEquals(0, rowIcons())
    }

    @Test
    fun theBarsLabelsFindsTicksAndCreatesALabel() {
        seed()
        server.on(
            "POST",
            "/api/lists",
            FakeServer.json(201, """{"data":{"key":"suppliers","name":"Suppliers","color":"#8e8a80","position":2,"count":0}}""")
        )
        compose.onNodeWithText("Bilal Traders").performTouchInput { longClick() }
        pumpUntil("choosing") { has("1 selected") }
        compose.onAllNodes(hasContentDescription("Labels") and hasClickAction()).onFirst().performClick()
        pumpUntil("the sheet") { has("Find or create a label") }
        // Bilal is in Clients: it is ticked, the other is not.
        line("Clients").assert(SemanticsMatcher.expectValue(SemanticsProperties.ToggleableState, ToggleableState.On))
        line(older).assert(SemanticsMatcher.expectValue(SemanticsProperties.ToggleableState, ToggleableState.Off))
        line(older).performClick()
        pumpUntil("labelled") { bulk().any { it["label"]?.jsonPrimitive?.content == older } }
        assertEquals(listOf("01JA"), bulk().last()["ids"]!!.jsonArray.map { it.jsonPrimitive.content })
        // A name a label has offers no Create; a search shows only the labels with those letters.
        searchField().performTextInput("clients")
        compose.waitForIdle()
        assertTrue(compose.onAllNodesWithText("Create label", substring = true).fetchSemanticsNodes().isEmpty())
        searchField().performTextReplacement("lahore")
        pumpUntil("found") { compose.onAllNodes(hasText("Clients") and hasClickAction()).fetchSemanticsNodes().isEmpty() }
        line(older).assertExists()
        // A new name: Create label makes it in the colour used least, with no icon, and puts it on the recording.
        searchField().performTextReplacement("Suppliers")
        compose.onNodeWithText("Create label “Suppliers”").performScrollTo().performClick()
        pumpUntil("created") { server.requestsTo("POST", "/api/lists").isNotEmpty() }
        val made = Json.parseToJsonElement(server.requestsTo("POST", "/api/lists").last().bodyText()).jsonObject
        assertEquals("Suppliers", made["name"]?.jsonPrimitive?.content)
        assertEquals(LabelLook.PRESETS.getValue("grey"), made["color"]?.jsonPrimitive?.content)
        assertTrue(made["icon"] == null || made["icon"] == JsonNull)
        pumpUntil("on the recording") { bulk().any { it["label"]?.jsonPrimitive?.content == "Suppliers" } }
    }

    @Test
    fun theRowMenusLabelsOpensTheSameSheet() {
        seed(rowMenu = true)
        compose.onNodeWithText("Bilal Traders").performTouchInput { longClick() }
        pumpUntil("the menu") { compose.onAllNodes(hasText("Labels") and hasClickAction()).fetchSemanticsNodes().isNotEmpty() }
        compose.onAllNodes(hasText("Labels") and hasClickAction()).onFirst().performSemanticsAction(SemanticsActions.OnClick)
        pumpUntil("the sheet") { has("Find or create a label") }
        line("Clients").assert(SemanticsMatcher.expectValue(SemanticsProperties.ToggleableState, ToggleableState.On))
    }
}
