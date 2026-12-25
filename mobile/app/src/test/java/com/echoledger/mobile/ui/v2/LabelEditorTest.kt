package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.layout.Box
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assert
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasImeAction
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isDialog
import androidx.compose.ui.test.isEnabled
import androidx.compose.ui.test.isNotEnabled
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onLast
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.test.performTextReplacement
import androidx.compose.ui.text.input.ImeAction
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.EchoToastHost
import com.echoledger.mobile.ui.v2.components.LabelLook
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.library.V2LibraryScreen
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.UiFlags
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.workspace.ProjectLook
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * The label editor in the v2 Library with labels_v2 on (plans/LABELS.md 3): New label sends its name, colour and icon
 * at once; a colour of one's own takes only `#rrggbb`; an older name over 30 letters is kept while unchanged, a new one is
 * refused, and only what changed is sent; Delete says how many recordings have it, and Undo brings it back. The title
 * menu shows each label's icon, one Edit label…, Add suggested labels while some are missing, and what labels are for
 * when there are none.
 */
class LabelEditorTest : ScreenTest() {
    private val icon = ProjectLook.ICONS.keys.first()
    private val older = "Clients from the old Lahore office"
    private val listsJson = """{"data":[
        {"key":"clients","name":"Clients","color":"#e15f56","position":0,"count":1},
        {"key":"lahore","name":"$older","color":"#458cde","position":1,"count":0,"icon":"$icon"}]}"""

    private fun seed(lists: String = listsJson, count: Int = 2) {
        runBlocking { app.pairLocally(server) }
        vm.updateSettings { it.copy(uiFlags = it.uiFlags + (UiFlags.LABELS_V2 to true)) }
        pumpUntil("the flag") { vm.settings.value.uiFlags[UiFlags.LABELS_V2] == true }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        server.on(
            "GET",
            "/api/library",
            FakeServer.json(
                200,
                ServerFixtures.libraryPage(
                    listOf(
                        ServerFixtures.libraryItem("01JA", title = "Bilal Traders")
                            .replace("\"updated_at\"", "\"labels\":[\"Clients\"],\"opened\":true,\"updated_at\"")
                    )
                )
            )
        )
        server.on("GET", "/api/lists", FakeServer.json(200, lists))
        runBlocking { app.graph.library.refresh() }
        show {
            EchoV2Theme(darkTheme = false) {
                val toasts = rememberEchoToastState()
                CompositionLocalProvider(LocalEchoToasts provides toasts) {
                    Box {
                        V2LibraryScreen(vm, initials = "AS", onOpen = {}, onTrash = {}, onAccount = {})
                        EchoToastHost(toasts)
                    }
                }
            }
        }
        pumpUntil("the library") { compose.onAllNodesWithText("Bilal Traders").fetchSemanticsNodes().isNotEmpty() }
        pumpUntil("the lists") { server.requestsTo("GET", "/api/lists").isNotEmpty() && vm.lists.value.size == count }
    }

    private fun menu() {
        compose.onNode(
            SemanticsMatcher.expectValue(SemanticsProperties.Role, androidx.compose.ui.semantics.Role.DropdownList) and
                SemanticsMatcher.keyIsDefined(SemanticsProperties.Heading)
        ).performClick()
        compose.waitForIdle()
    }

    private fun menuOf(name: String) {
        menu()
        compose.onNode(hasContentDescription("$name options")).performScrollTo().performClick()
        compose.waitForIdle()
    }

    private fun newLabel() {
        menu()
        compose.onAllNodes(hasContentDescription("New label…", substring = true) and hasClickAction()).onFirst().performScrollTo()
            .performClick()
        awaitText("Label name")
    }

    private fun nameField() = compose.onAllNodes(hasSetTextAction() and hasImeAction(ImeAction.Done)).onFirst()

    private fun tap(tag: String) = compose.onNode(hasTestTag(tag)).performScrollTo().performClick()

    /** The sheet's button (a bottom sheet is a dialog window too). */
    private fun button(words: String) = compose.onNode(hasText(words) and hasClickAction())

    private fun awaitText(words: String) =
        pumpUntil("\"$words\"") { compose.onAllNodesWithText(words, substring = true).fetchSemanticsNodes().isNotEmpty() }

    private fun body(method: String, path: String) = Json.parseToJsonElement(server.requestsTo(method, path).last().bodyText()).jsonObject

    @Test
    fun newLabelSendsItsNameColourAndIconAtOnce() {
        seed()
        server.on(
            "POST",
            "/api/lists",
            FakeServer.json(
                201,
                """{"data":{"key":"suppliers","name":"Suppliers","color":"#1d93b8","position":2,"count":0,"icon":"$icon"}}"""
            )
        )
        newLabel()
        compose.onNodeWithText("New label").assertExists()
        nameField().performTextInput("  Suppliers ")
        tap("label-colour-cyan")
        tap("label-icon-$icon")
        // The chip as it will look says the new name.
        compose.onNode(hasText("Suppliers") and hasAnyAncestor(hasTestTag("label-preview"))).assertExists()
        button("Create").performScrollTo().performClick()
        pumpUntil("created") { server.requestsTo("POST", "/api/lists").isNotEmpty() }
        val sent = body("POST", "/api/lists")
        assertEquals("Suppliers", sent["name"]?.jsonPrimitive?.content)
        assertEquals(LabelLook.PRESETS.getValue("cyan"), sent["color"]?.jsonPrimitive?.content)
        assertEquals(icon, sent["icon"]?.jsonPrimitive?.content)
        awaitText("Nothing in Suppliers yet")
    }

    @Test
    fun aColourOfOnesOwnTakesOnlyAHexCode() {
        seed()
        server.on(
            "POST",
            "/api/lists",
            FakeServer.json(201, """{"data":{"key":"suppliers","name":"Suppliers","color":"#12ab34","position":2,"count":0}}""")
        )
        newLabel()
        nameField().performTextInput("Suppliers")
        tap("label-colour-custom")
        awaitText("Colour code (#rrggbb)")
        val code = compose.onAllNodes(hasSetTextAction()).onLast()
        code.performTextReplacement("#12ab")
        button("Create").performScrollTo().assert(isNotEnabled())
        code.performTextReplacement("#12AB34")
        button("Create").performScrollTo().assert(isEnabled()).performClick()
        pumpUntil("created") { server.requestsTo("POST", "/api/lists").isNotEmpty() }
        assertEquals("#12ab34", body("POST", "/api/lists")["color"]?.jsonPrimitive?.content)
    }

    @Test
    fun anOlderLongNameIsKeptANewLongOneIsRefusedAndOnlyWhatChangedIsSent() {
        seed()
        server.on(
            "PATCH",
            "/api/lists/lahore",
            FakeServer.json(200, """{"data":{"key":"lahore","name":"$older","color":"#6d9b1e","position":1,"count":0}}""")
        )
        assertTrue(older.length > LabelLook.MAX_NAME)
        menuOf(older)
        compose.onNodeWithText("Edit label…").performClick()
        awaitText("Edit label")
        val save = button("Save")
        save.performScrollTo().assert(isEnabled())
        nameField().performTextReplacement("Clients from the new Karachi office")
        awaitText("A label name can have at most 30 letters.")
        save.performScrollTo().assert(isNotEnabled())
        nameField().performTextReplacement(older)
        tap("label-colour-lime")
        tap("label-icon-none")
        save.performScrollTo().assert(isEnabled()).performClick()
        pumpUntil("changed") { server.requestsTo("PATCH", "/api/lists/lahore").isNotEmpty() }
        val sent = body("PATCH", "/api/lists/lahore")
        assertFalse("an unchanged name is not sent", "name" in sent)
        assertEquals(LabelLook.PRESETS.getValue("lime"), sent["color"]?.jsonPrimitive?.content)
        assertEquals(JsonNull, sent["icon"])
        pumpUntil("its new look") { vm.lists.value.any { it.key == "lahore" && it.color == "#6d9b1e" && it.icon == null } }
    }

    @Test
    fun deleteSaysHowManyRecordingsHaveItAndUndoBringsItBack() {
        seed()
        server.on(
            "DELETE",
            "/api/lists/clients",
            FakeServer.json(200, """{"key":"clients","changed":1,"restore_until":"2026-12-25T01:30:00Z"}""")
        )
        server.on(
            "POST",
            "/api/lists/clients/restore",
            FakeServer.json(200, """{"data":{"key":"clients","name":"Clients","color":"#e15f56","position":0,"count":1},"changed":1}""")
        )
        menuOf("Clients")
        compose.onNodeWithText("Delete label…").performClick()
        awaitText("Delete Clients?")
        compose.onNodeWithText("It's on 1 recording. The recording stays; only the label is removed.").assertExists()
        compose.onNode(hasText("Delete") and hasClickAction() and hasAnyAncestor(isDialog())).performClick()
        pumpUntil("deleted") { server.requestsTo("DELETE", "/api/lists/clients").isNotEmpty() }
        awaitText("Clients deleted")
        pumpUntil("gone here") { vm.lists.value.none { it.key == "clients" } }
        compose.onAllNodes(hasText("Undo") and hasClickAction()).onFirst().performClick()
        pumpUntil("brought back") { server.requestsTo("POST", "/api/lists/clients/restore").isNotEmpty() }
        pumpUntil("back in the row") { vm.lists.value.any { it.key == "clients" } }
    }

    @Test
    fun aLabelNoRecordingHasSaysSo() {
        seed()
        menuOf(older)
        compose.onNodeWithText("Delete label…").performClick()
        awaitText("No recordings have this label.")
    }

    @Test
    fun aLabelsMenuHasOneEditLabelThatOpensTheEditor() {
        seed()
        menuOf("Clients")
        compose.onNodeWithText("Edit label…").assertExists()
        assertTrue(compose.onAllNodesWithText("Rename…").fetchSemanticsNodes().isEmpty())
        assertTrue(compose.onAllNodesWithText("Change colour…").fetchSemanticsNodes().isEmpty())
        compose.onNodeWithText("Edit label…").performClick()
        awaitText("Edit label")
        compose.onNode(hasTestTag("label-colour-red")).assert(SemanticsMatcher.expectValue(SemanticsProperties.Selected, true))
    }

    @Test
    fun addSuggestedLabelsAddsTheMissingOnesSaysHowManyAndThenGoes() {
        seed()
        val five = LabelLook.DEFAULTS.mapIndexed { i, d ->
            val hex = LabelLook.PRESETS.getValue(d.colour)
            """{"key":"${d.key}","name":"${d.english}","color":"$hex","position":${i + 2},"count":0,"icon":"${d.icon}"}"""
        }
        val all = listsJson.substringAfter("[").substringBeforeLast("]") + "," + five.joinToString(",")
        val keys = LabelLook.DEFAULTS.joinToString(",") { "\"${it.key}\"" }
        server.on(
            "POST",
            "/api/lists/defaults",
            FakeServer.json(200, """{"data":[$all],"added":[$keys]}""")
        )
        menu()
        compose.onNode(hasContentDescription("Add suggested labels") and hasClickAction()).performScrollTo().performClick()
        pumpUntil("asked") { server.requestsTo("POST", "/api/lists/defaults").isNotEmpty() }
        awaitText("5 labels added")
        pumpUntil("in the row") { vm.lists.value.size == 7 }
        menu()
        assertTrue(compose.onAllNodes(hasContentDescription("Add suggested labels")).fetchSemanticsNodes().isEmpty())
    }

    @Test
    fun withNoLabelsTheMenuSaysWhatTheyAreFor() {
        seed(lists = """{"data":[]}""", count = 0)
        menu()
        compose.onNodeWithText("Labels help you sort recordings.").performScrollTo().assertExists()
        compose.onNode(hasContentDescription("Add suggested labels") and hasClickAction()).assertExists()
    }

    @Test
    fun inUrduTheColourCodesHintKeepsItsHashInFront() {
        // After Urdu words a right-to-left line would turn "(#rrggbb)" round; a left-to-right isolate keeps it as typed.
        val ur = V2Testing.resources(com.echoledger.mobile.ui.v2.theme.EchoLanguage.Urdu)
        assertEquals("رنگ کا کوڈ \u2066(#rrggbb)\u2069", ur.getString(com.echoledger.mobile.R.string.v2_lb_code))
    }
}
