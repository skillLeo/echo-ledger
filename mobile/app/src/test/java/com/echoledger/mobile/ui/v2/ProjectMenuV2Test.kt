package com.echoledger.mobile.ui.v2

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onLast
import androidx.compose.ui.test.performSemanticsAction
import androidx.compose.ui.test.performTextInput
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.UiFlags
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.workspace.V2WorkspacesScreen
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.jsonObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * A project card's menu with projects_v2 (plans/PROJECTS_REDESIGN.md §1, PD4, contract 2.0.0-cd): a long-press opens the
 * row menu with Open, Pin, Rename…, Change icon…, Request files and Delete project…; Change icon picks an icon, a
 * colour and a description and saves all three with PATCH; without the flag the Projects list is as before.
 */
class ProjectMenuV2Test : ScreenTest() {
    private val requested = mutableListOf<String>()

    private fun open(flag: Boolean) {
        WorkspaceFixtures.serve(server, vm, app)
        server.on(
            "PATCH",
            "/api/clients/${WorkspaceFixtures.PROJECT}",
            FakeServer.json(200, """{"data":{"id":"${WorkspaceFixtures.PROJECT}","name":"Qureshi Textiles","icon":"rocket"}}""")
        )
        vm.updateSettings { it.copy(uiFlags = it.uiFlags + (UiFlags.PROJECTS_V2 to flag)) }
        pumpUntil("the flag") { vm.settings.value.uiFlags[UiFlags.PROJECTS_V2] == flag }
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    V2WorkspacesScreen(
                        vm,
                        onOpen = {},
                        onFolder = {},
                        onRequests = {},
                        onBack = null,
                        onRequestFor = { requested += it }
                    )
                }
            }
        }
        pumpUntil("the project") { has("Qureshi Textiles") }
    }

    private fun has(text: String) = compose.onAllNodesWithText(text, substring = true).fetchSemanticsNodes().isNotEmpty()

    private fun tap(text: String) {
        compose.onAllNodes(hasText(text) and hasClickAction()).onFirst().performSemanticsAction(SemanticsActions.OnClick)
        compose.waitForIdle()
    }

    private fun tag(tag: String) {
        compose.onAllNodes(hasTestTag(tag)).onFirst().performSemanticsAction(SemanticsActions.OnClick)
        compose.waitForIdle()
    }

    private fun patchBody() =
        Json.parseToJsonElement(server.requestsTo("PATCH", "/api/clients/${WorkspaceFixtures.PROJECT}").single().bodyText()).jsonObject

    private fun longPressCard() {
        compose.onAllNodes(hasTestTag("project-card-${WorkspaceFixtures.PROJECT}")).onFirst()
            .performSemanticsAction(SemanticsActions.OnLongClick)
        compose.waitForIdle()
    }

    @Test
    fun aLongPressOpensTheMenuAndChangeIconSavesTheLook() {
        open(flag = true)
        longPressCard()
        listOf("Open", "Pin", "Rename", "Change icon…", "Request files", "Delete project").forEach { assertTrue(it, has(it)) }
        tap("Change icon…")
        // The colours' first swatch, "Automatic" to TalkBack (a swatch has no words of its own on screen).
        pumpUntil("the sheet") { compose.onAllNodes(hasTestTag("look-colour-auto")).fetchSemanticsNodes().isNotEmpty() }
        tag("look-icon-rocket")
        tag("look-colour-amber")
        // The sheet's field (the page's search box is the first one).
        compose.onAllNodes(hasSetTextAction()).onLast().performTextInput("Fabric orders\nfrom Faisalabad")
        tap("Save")
        pumpUntil("saved") { server.requestsTo("PATCH", "/api/clients/${WorkspaceFixtures.PROJECT}").isNotEmpty() }
        val body = patchBody()
        assertEquals(JsonPrimitive("rocket"), body["icon"])
        assertEquals(JsonPrimitive("amber"), body["color_token"])
        // One line: a pasted line break is a space.
        assertEquals(JsonPrimitive("Fabric orders from Faisalabad"), body["description"])
    }

    @Test
    fun automaticKeepsTheNamesColourAndRequestFilesGoesToThatProject() {
        open(flag = true)
        longPressCard()
        tap("Change icon…")
        // The colours' first swatch, "Automatic" to TalkBack (a swatch has no words of its own on screen).
        pumpUntil("the sheet") { compose.onAllNodes(hasTestTag("look-colour-auto")).fetchSemanticsNodes().isNotEmpty() }
        tap("Save")
        pumpUntil("saved") { server.requestsTo("PATCH", "/api/clients/${WorkspaceFixtures.PROJECT}").isNotEmpty() }
        val body = patchBody()
        // Nothing picked: the initials and the name's own colour, not a chosen one.
        assertEquals(JsonNull, body["icon"])
        assertEquals(JsonNull, body["color_token"])
        assertEquals(JsonNull, body["description"])
        longPressCard()
        // The menu's line (the page's own Request files button is first).
        compose.onAllNodes(hasText("Request files") and hasClickAction()).onLast().performSemanticsAction(SemanticsActions.OnClick)
        compose.waitForIdle()
        assertEquals(listOf(WorkspaceFixtures.PROJECT), requested)
    }

    @Test
    fun withoutTheFlagTheListIsAsBefore() {
        open(flag = false)
        assertFalse(has("Your projects"))
        assertTrue(has("All projects"))
    }
}
