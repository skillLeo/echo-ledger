package com.echoledger.mobile.ui.v2

import androidx.compose.material3.Text
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsFocused
import androidx.compose.ui.test.hasAnyDescendant
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isHeading
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performTextInput
import com.echoledger.mobile.core.PlanState
import com.echoledger.mobile.data.LimitDto
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.settings.Highlighted
import com.echoledger.mobile.ui.v2.settings.V2SettingsScreen
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.UiFlags
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import java.io.File
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.robolectric.annotation.Config

/**
 * UX-11 and UX-16 part 2, after review, the whole Settings screen against a scripted server on a small phone: Account &
 * plan as on the computer (Profile without App language, the plan without a second minutes meter, Sign-in & security
 * without Email and Sessions rows, Sign out everywhere, the devices counted against the plan); Your data in Privacy &
 * data; Back returning to the row that opened a page with nothing read again, and out of Settings from a page asked
 * for elsewhere; a search keeping its setting in view (and focused) while the page loads above it; Profile searchable.
 */
@Config(sdk = [34], qualifiers = "w360dp-h640dp-mdpi")
class SettingsTwoLevelsFlowTest : ScreenTest() {
    private val lit = SemanticsMatcher.expectValue(Highlighted, true)
    private var left = 0

    private fun sample(name: String) = File("../../docs/api-samples/$name.json").readText()

    private val account = sample("account").replace("\"language\": \"en\"", "\"language\": null")

    @Before
    fun seed() {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        server.on("GET", "/api/account", FakeServer.json(200, account))
        server.on("GET", "/api/account/security", FakeServer.json(200, sample("account_security")))
        val storage = """{"recordings_bytes": 1500000000, "recordings_count": 12, "retention_days": 30}"""
        server.on("GET", "/api/storage", FakeServer.json(200, storage))
        // The plan with real limits: this month's minutes, the storage and the devices (3 of the sample's devices of 5).
        val limits = mapOf(
            "monthly_minutes" to LimitDto(300, 120),
            "storage_bytes" to LimitDto(5_000_000_000, 1_500_000_000),
            "devices" to LimitDto(5, 3)
        )
        vm.updateSettings { it.copy(plan = PlanState(name = "Pro", key = "pro", usedMinutes = 120, monthlyMinutes = 300, limits = limits)) }
        pumpUntil("the plan") { vm.settings.value.plan.usedMinutes == 120L }
    }

    private fun showSettings(initialPage: String? = null) = show {
        EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
            CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                V2SettingsScreen(
                    vm,
                    UiFlags.Off,
                    {},
                    {},
                    { p, _ -> Text("classic $p") },
                    // Setup & health's own page, with its Back.
                    { _, back -> androidx.compose.material3.TextButton(onClick = back) { Text("Back") } },
                    { left++ },
                    initialPage = initialPage
                )
            }
        }
    }

    private fun press(words: String) {
        val node = compose.onAllNodes((hasText(words) or hasContentDescription(words)) and hasClickAction()).onFirst()
        runCatching { node.performScrollTo() }
        node.performClick()
        compose.waitForIdle()
    }

    private fun count(words: String) = compose.onAllNodes(hasText(words)).fetchSemanticsNodes().size

    private fun waitFor(words: String) = pumpUntil("\"$words\"") { count(words) > 0 }

    private fun search(words: String, result: String) {
        compose.onNode(hasSetTextAction()).performTextInput(words)
        compose.waitForIdle()
        press(result)
    }

    @Test
    fun accountAndPlanIsTheComputersWithNothingTwice() {
        showSettings()
        press("Account & plan")
        waitFor("Sign-in & security")
        // App language is Appearance's alone.
        assertEquals(0, count("App language"))
        // Sign-in & security: no Email row (Profile has the address) and no Browsers and devices (Devices below).
        assertTrue(compose.onAllNodes(hasText("Email") and hasClickAction()).fetchSemanticsNodes().isEmpty())
        assertEquals(0, count("Browsers and devices"))
        compose.onNode(hasText("Password", substring = true) and hasClickAction()).assertExists()
        compose.onNode(hasText("Sign out everywhere…") and hasClickAction()).assertExists()
        // This month's minutes once, as the bar; the plan's own meters keep the storage only.
        assertEquals(1, count("180 of 300 minutes left"))
        assertEquals(0, count("Transcription"))
        assertEquals(1, count("This month"))
        // Devices: the section's title, then the count against the plan, no row repeating it.
        waitFor("3 of 5 devices")
        assertEquals(1, count("Devices"))
        press("Back")
        press("Appearance")
        waitFor("App language")
    }

    @Test
    fun yourDataIsInPrivacyAndDataAndASearchForItLightsAndFocusesIt() {
        showSettings()
        compose.onNode(hasSetTextAction()).performTextInput("export")
        compose.waitForIdle()
        // Its home is Privacy & data now.
        compose.onNode(hasText("Export my data", substring = true) and hasText("Privacy & data")).assertExists()
        press("Export my data")
        pumpUntil("lit") { compose.onAllNodes(lit, useUnmergedTree = true).fetchSemanticsNodes().isNotEmpty() }
        val export = compose.onNode(lit and hasAnyDescendant(hasText("Export my data")), useUnmergedTree = true)
        export.assertIsDisplayed()
        export.assertIsFocused()
        // Delete my account beside it; Sign out everywhere is Sign-in & security's.
        compose.onNode(hasText("Delete my account…") and hasClickAction()).assertExists()
        assertEquals(0, count("Sign out everywhere…"))
    }

    @Test
    fun backFromAPageUnderAccountAndPlanReturnsToItsRowWithNothingReadAgainThenToSettingsThenOut() {
        showSettings()
        press("Account & plan")
        waitFor("Sign-in & security")
        val reads = server.requestsTo("GET", "/api/account").size
        press("Two-step sign-in")
        pumpUntil("the two-step page") { count("Sign-in & security") == 0 }
        press("Back")
        pumpUntil("back on Account & plan") { count("Sign-in & security") > 0 }
        val row = compose.onNode(hasText("Two-step sign-in", substring = true) and hasClickAction())
        row.assertIsDisplayed()
        row.assertIsFocused()
        assertEquals(reads, server.requestsTo("GET", "/api/account").size)
        // Back from the group's page: Settings; from Settings: out.
        press("Back")
        waitFor("Search settings")
        assertEquals(0, left)
    }

    @Test
    fun helpIsOneRowOfAboutAndHelpAndBackFromItReturnsThere() {
        showSettings()
        press("About & help")
        waitFor("About")
        // No "Help" heading over it, as on the computer: one row saying what is inside.
        assertTrue(compose.onAllNodes(hasText("Help") and isHeading()).fetchSemanticsNodes().isEmpty())
        val row = hasText("Help") and hasText("Guides, what's new, contact support and the phone check") and hasClickAction()
        compose.onNode(row).performClick()
        compose.waitForIdle()
        pumpUntil("Help's page") { compose.onAllNodes(row).fetchSemanticsNodes().isEmpty() }
        // A page → its group's page → Settings → out.
        press("Back")
        pumpUntil("About & help again") { compose.onAllNodes(row).fetchSemanticsNodes().isNotEmpty() }
        press("Back")
        waitFor("Search settings")
        assertEquals(0, left)
    }

    @Test
    fun theMinutesBarOnAccountAndPlanIsPlainAsTheMinutesAreAlreadyThere() {
        showSettings()
        press("Account & plan")
        waitFor("180 of 300 minutes left")
        // Plan & usage is this page: a tap on the bar would only come back here.
        assertTrue(compose.onAllNodes(hasText("This month") and hasClickAction()).fetchSemanticsNodes().isEmpty())
    }

    @Test
    fun aLinkFromAPageAskedForFromElsewhereComesBackToItThenOutOfSettings() {
        showSettings(initialPage = "calls")
        val calls = hasText("Calls & meetings") and isHeading()
        pumpUntil("Calls & meetings") { compose.onAllNodes(calls).fetchSemanticsNodes().isNotEmpty() }
        // Calls & meetings links to Setup & health while call capture is off.
        press("Setup & health")
        pumpUntil("Setup & health's page") { compose.onAllNodes(calls).fetchSemanticsNodes().isEmpty() }
        press("Back")
        pumpUntil("back on Calls & meetings") { compose.onAllNodes(calls).fetchSemanticsNodes().isNotEmpty() }
        assertEquals(0, left)
        press("Back")
        assertEquals(1, left)
    }

    @Test
    fun aPageAskedForFromElsewhereGoesBackOutOfSettings() {
        showSettings(initialPage = "key")
        compose.onAllNodes(hasText("Transcription key") and isHeading()).onFirst().assertExists()
        press("Back")
        assertEquals(1, left)
    }

    @Test
    fun aSearchKeepsItsSettingInViewWhileTheAccountLoadsAboveIt() {
        val gate = server.hold()
        server.on("GET", "/api/account") {
            gate.await()
            FakeServer.json(200, account)
        }
        showSettings()
        search("upgrade", "Upgrade")
        // The plan is drawn at once, lit; Profile then loads above it and pushes it down.
        pumpUntil("lit") { compose.onAllNodes(lit, useUnmergedTree = true).fetchSemanticsNodes().isNotEmpty() }
        Thread.sleep(300)
        gate.open()
        pumpUntil("the account") { count("Choose a photo") > 0 }
        compose.waitForIdle()
        compose.onNode(lit, useUnmergedTree = true).assertIsDisplayed()
    }

    @Test
    fun profilesNameAndPictureAreSearchableAndLit() {
        showSettings()
        compose.onNode(hasSetTextAction()).performTextInput("photo")
        compose.waitForIdle()
        compose.onNode(hasText("Profile picture") and hasText("Account & plan › Profile")).assertExists()
        press("Profile picture")
        pumpUntil("lit") { compose.onAllNodes(lit, useUnmergedTree = true).fetchSemanticsNodes().isNotEmpty() }
        compose.onNode(lit and hasAnyDescendant(hasText("Choose a photo")), useUnmergedTree = true).assertIsDisplayed()
    }
}
