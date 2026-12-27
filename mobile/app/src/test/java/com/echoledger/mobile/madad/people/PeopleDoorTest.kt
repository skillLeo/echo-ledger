package com.echoledger.mobile.madad.people

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.performClick
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.LocalPeopleNames
import com.echoledger.mobile.ui.v2.components.EchoToastState
import com.echoledger.mobile.ui.v2.shell.AccountEntry
import com.echoledger.mobile.ui.v2.shell.LocalAccountEntry
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.workspace.V2WorkspacesScreen
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/** The place of the projects: today's page with md_people off, and with it on People & projects in front of that page. */
class PeopleDoorTest : ScreenTest() {
    private var on by mutableStateOf(false)
    private var left = 0

    private val about = says("Everyone you talk with, in one place.")

    private fun there() = compose.onAllNodes(about).fetchSemanticsNodes().isNotEmpty()

    private fun open(back: (() -> Unit)?) = show {
        EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
            CompositionLocalProvider(
                LocalEchoToasts provides EchoToastState(),
                LocalAccountEntry provides AccountEntry("AK") {},
                LocalPeopleNames provides on
            ) { V2WorkspacesScreen(vm, onOpen = {}, onFolder = {}, onRequests = {}, onBack = back) }
        }
    }

    @Test
    fun `with the flag off nothing of it is there`() {
        open(back = null)
        compose.waitForIdle()
        assertTrue(!there())
        on = true
        pumpUntil("the new page") { there() }
        on = false
        pumpUntil("today's page again") { !there() }
    }

    @Test
    fun `today's page is one row away, and Back comes from it to the people`() {
        on = true
        open(back = { left++ })
        pumpUntil("the new page") { there() }
        compose.onNode(says("Projects, folders and archive") and hasClickAction()).performClick()
        pumpUntil("today's page") { !there() }
        compose.onNode(says("Back", whole = true) and hasClickAction()).performClick()
        pumpUntil("the people again") { there() }
        assertEquals("nobody left the place", 0, left)
        compose.onNode(says("Back", whole = true) and hasClickAction()).performClick()
        assertEquals(1, left)
    }
}
