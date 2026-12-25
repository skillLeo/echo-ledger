package com.echoledger.mobile.ui.v2

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isDialog
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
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
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.jsonObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * New project with projects_v2 (plans/PROJECTS_REDESIGN.md §4): the name, an icon and a colour (prefilled: the initials on
 * the name's colour), one line and a contact whose calls file into it; Create project always looks ready and says when
 * the name is missing. Without the flag New project is as before.
 */
class NewProjectV2Test : ScreenTest() {
    private val made = "01JCLIENT0000000000000000N"
    private val opened = mutableListOf<String>()

    private fun open(flag: Boolean) {
        WorkspaceFixtures.serve(server, vm, app)
        server.on("POST", "/api/clients", FakeServer.json(201, """{"data":{"id":"$made","name":"Mirza Traders"}}"""))
        val rule = """{"data":{"id":9,"kind":"contact","value":"+923001234567"}}"""
        server.on("POST", "/api/clients/$made/rules", FakeServer.json(201, rule))
        vm.updateSettings { it.copy(uiFlags = it.uiFlags + (UiFlags.PROJECTS_V2 to flag)) }
        pumpUntil("the flag") { vm.settings.value.uiFlags[UiFlags.PROJECTS_V2] == flag }
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    V2WorkspacesScreen(vm, onOpen = { opened += it }, onFolder = {}, onRequests = {}, onBack = null)
                }
            }
        }
        pumpUntil("the project") { has("Qureshi Textiles") }
        tap("New project")
    }

    private fun has(text: String) = compose.onAllNodesWithText(text, substring = true).fetchSemanticsNodes().isNotEmpty()

    /** A button by its words, shown ([hasText]) or spoken only (an icon button's [hasContentDescription]). */
    private fun tap(text: String) {
        val words = hasText(text) or hasContentDescription(text)
        compose.onAllNodes(words and hasClickAction()).onFirst().performSemanticsAction(SemanticsActions.OnClick)
        compose.waitForIdle()
    }

    private fun tag(tag: String) {
        compose.onAllNodes(hasTestTag(tag)).onFirst().performSemanticsAction(SemanticsActions.OnClick)
        compose.waitForIdle()
    }

    /** The sheet's [index]th field: the name, the line, the contact. */
    private fun type(index: Int, text: String) {
        compose.onAllNodes(hasSetTextAction() and hasAnyAncestor(isDialog()))[index].performTextInput(text)
        compose.waitForIdle()
    }

    private fun created(): JsonObject = Json.parseToJsonElement(server.requestsTo("POST", "/api/clients").single().bodyText()).jsonObject

    @Test
    fun theRedesignedNewProjectMakesItWithItsLookLineAndFilingRule() {
        open(flag = true)
        // Create project looks ready; with no name it says so under the field and sends nothing.
        tap("Create project")
        assertTrue(has("Give the project a name."))
        assertTrue(server.requestsTo("POST", "/api/clients").isEmpty())
        type(0, "Mirza Traders")
        assertFalse(has("Give the project a name."))
        tag("look-icon-rocket")
        tag("look-colour-blue")
        type(1, "Spare parts for the Lahore shop")
        type(2, "+923001234567")
        tap("Create project")
        pumpUntil("the project") { server.requestsTo("POST", "/api/clients").isNotEmpty() }
        val body = created()
        assertEquals(JsonPrimitive("Mirza Traders"), body["name"])
        assertEquals(JsonPrimitive("rocket"), body["icon"])
        assertEquals(JsonPrimitive("blue"), body["color_token"])
        assertEquals(JsonPrimitive("Spare parts for the Lahore shop"), body["description"])
        pumpUntil("the rule") { server.requestsTo("POST", "/api/clients/$made/rules").isNotEmpty() }
        val rule = server.requestsTo("POST", "/api/clients/$made/rules").single().bodyText()
        assertTrue(rule, rule.contains("\"kind\":\"contact\"") && rule.contains("+923001234567"))
        pumpUntil("its page") { opened == listOf(made) }
    }

    @Test
    fun aNameAloneMakesTheProjectWithTheDefaultLookAndNoRule() {
        open(flag = true)
        // The tile follows the name: its initials on the name's own colour, until one is picked.
        compose.onNode(hasTestTag("look-colour-auto") and hasAnyAncestor(isDialog())).assertIsSelected()
        compose.onNode(hasTestTag("look-icon-initials") and hasAnyAncestor(isDialog())).assertIsSelected()
        type(0, "Mirza Traders")
        tap("Create project")
        pumpUntil("the project") { server.requestsTo("POST", "/api/clients").isNotEmpty() }
        assertEquals(setOf("name"), created().keys)
        pumpUntil("its page") { opened == listOf(made) }
        assertTrue(server.requestsTo("POST", "/api/clients/$made/rules").isEmpty())
    }

    @Test
    fun withoutTheFlagNewProjectIsAsBefore() {
        open(flag = false)
        assertTrue(has("Create"))
        assertFalse(has("Create project"))
        assertTrue(compose.onAllNodes(hasTestTag("look-icon-rocket")).fetchSemanticsNodes().isEmpty())
    }
}
