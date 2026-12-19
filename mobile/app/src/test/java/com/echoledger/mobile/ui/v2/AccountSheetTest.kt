package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.layout.Column
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isDialog
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.unit.dp
import com.echoledger.mobile.core.PlanState
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.home.HomeActions
import com.echoledger.mobile.ui.v2.home.V2HomeScreen
import com.echoledger.mobile.ui.v2.shell.ACCOUNT_AVATAR_TAG
import com.echoledger.mobile.ui.v2.shell.AccountSheetActions
import com.echoledger.mobile.ui.v2.shell.AccountSheetHost
import com.echoledger.mobile.ui.v2.shell.AccountSheetPerson
import com.echoledger.mobile.ui.v2.shell.AccountSheetRoutes
import com.echoledger.mobile.ui.v2.shell.ClassicScreens
import com.echoledger.mobile.ui.v2.shell.EchoV2Shell
import com.echoledger.mobile.ui.v2.shell.LocalAccountEntry
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.UiFlags
import com.echoledger.mobile.ui.v2.shell.V2AccountSheetBody
import com.echoledger.mobile.ui.v2.shell.accountPlanLine
import com.echoledger.mobile.ui.v2.shell.rememberAccountSheet
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.annotation.Config

/**
 * DES-08 / UX-18 on the phone: the header avatar ("Account, <name>", 48 dp) opens the account sheet from the bottom
 * instead of jumping to Settings. The sheet shows the person (40 dp avatar, name, email, "Free · 12 of 30 min used this
 * month") and, in this order, Add photo (only without a picture) or Edit profile, Theme (Light, Dark, System, in place),
 * Plan & usage (the page's own name), Settings, Help and Sign out (with its question), each row 48 dp or taller.
 */
@Config(sdk = [34], qualifiers = "w412dp-h891dp-xxhdpi")
class AccountSheetTest : ScreenTest() {
    private val classic = ClassicScreens(
        home = { Text("Classic activity") },
        library = { Text("Classic library") },
        live = { Text("Classic live") },
        ask = { Text("Classic projects") },
        settings = { Text("Classic settings") },
        upgrade = {}
    )

    private val v2 = UiFlags(
        mapOf("ui_v2.shell" to true, "ui_v2.library" to true, "ui_v2.live" to true, "ui_v2.ask" to true, "ui_v2.settings" to true)
    )

    private val plan = PlanState(name = "Free", usedMinutes = 12, monthlyMinutes = 30)
    private val went = mutableListOf<String>()

    private fun actions() = AccountSheetActions(
        onProfile = { went += "profile" },
        onTheme = { went += "theme $it" },
        onPlan = { went += "plan" },
        onSettings = { went += "settings" },
        onHelp = { went += "help" },
        onSignOut = { went += "sign out" }
    )

    private fun body(
        person: AccountSheetPerson = AccountSheetPerson("Saif Hassam", "saif@example.com"),
        signedIn: Boolean = true,
        language: EchoLanguage = EchoLanguage.English
    ) = show {
        EchoV2Theme(darkTheme = false, language = language) {
            Column { V2AccountSheetBody(person, plan, signedIn, "system", actions()) { went += "closed" } }
        }
    }

    /** Where each label's row starts on the screen (the rows are listed top to bottom). */
    private fun top(label: String): Float = compose.onNodeWithText(label).fetchSemanticsNode().boundsInRoot.top

    private fun seed(account: String = """{"name": "Saif Hassam", "email": "saif@example.com"}""") {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        server.on(
            "GET",
            "/api/library",
            FakeServer.json(200, ServerFixtures.libraryPage(listOf(ServerFixtures.libraryItem("01K001", title = "Caller 001"))))
        )
        server.on("GET", "/api/activity", FakeServer.json(200, """{"data": [], "unread_count": 0}"""))
        server.on("GET", "/api/account", FakeServer.json(200, account))
        runBlocking { app.graph.library.refresh() }
        vm.updateSettings { it.copy(plan = plan, setupCardHidden = true) }
        pumpUntil("the plan") { vm.settings.value.plan.usedMinutes == 12L }
    }

    private fun shell() {
        show { EchoV2Shell(vm, v2, darkTheme = false, classic = classic, onSwitchToClassic = {}, language = EchoLanguage.English) }
        pumpUntil("the list") { compose.onAllNodesWithText("Caller 001").fetchSemanticsNodes().isNotEmpty() }
        named()
    }

    /** Waits for the avatar to carry the account's name, read from the server. */
    private fun named() = pumpUntil("the name") {
        compose.onAllNodes(hasContentDescription("Account, Saif Hassam")).fetchSemanticsNodes().isNotEmpty()
    }

    private fun openSheet() {
        compose.onNode(hasContentDescription("Account, Saif Hassam") and hasClickAction()).performClick()
        pumpUntil("the sheet") { sheetOpen() }
    }

    /** The sheet is there: TalkBack names it "Account, <name>", like the avatar. */
    private fun sheetOpen() = compose.onAllNodes(hasPaneTitle("Account, Saif Hassam")).fetchSemanticsNodes().isNotEmpty()

    private fun hasPaneTitle(title: String) = SemanticsMatcher.expectValue(SemanticsProperties.PaneTitle, title)

    // The avatar.

    /** Today's avatar jumps to Settings: it opens the sheet now, and Settings is one of its rows. */
    @Test
    fun theLibraryAvatarOpensTheAccountSheetInsteadOfSettings() {
        seed()
        shell()
        openSheet()
        compose.onNodeWithText("Theme").assertExists()
        compose.onNodeWithText("Free · 12 of 30 min used this month").assertExists()
        compose.onNodeWithText("saif@example.com").assertExists()
        // Still on the Library, under the sheet.
        compose.onNodeWithText("Caller 001").assertExists()
        assertTrue("not on Settings", compose.onAllNodesWithText("Switch back to classic").fetchSemanticsNodes().isEmpty())
    }

    @Test
    fun theAvatarIsNamedForTheAccountAndHas48dpToTouch() {
        seed()
        shell()
        val node = compose.onNode(hasContentDescription("Account, Saif Hassam") and hasClickAction()).fetchSemanticsNode()
        val min = with(compose.density) { EchoTokens.Layout.controlTouchMin.toPx() }
        assertTrue("touch area ${node.touchBoundsInRoot}", node.touchBoundsInRoot.height >= min - 0.5f)
        assertTrue("touch area ${node.touchBoundsInRoot}", node.touchBoundsInRoot.width >= min - 0.5f)
    }

    @Test
    fun theHeadersAvatarIs32dpInsideIts48dpTarget() {
        seed()
        shell()
        val circle = compose.onAllNodes(
            hasTestTag(ACCOUNT_AVATAR_TAG) and hasAnyAncestor(hasContentDescription("Account, Saif Hassam")),
            useUnmergedTree = true
        ).fetchSemanticsNodes().first()
        val want = with(compose.density) { 32.dp.toPx() }
        assertEquals(want, circle.boundsInRoot.width, 0.5f)
        assertEquals(want, circle.boundsInRoot.height, 0.5f)
    }

    /** With no name the email stands in: its first letter in the header's circle and the sheet's, and its words. */
    @Test
    fun withNoNameTheInitialIsTheEmailsFirstLetter() {
        seed("""{"name": null, "email": "saif@example.com"}""")
        show { EchoV2Shell(vm, v2, darkTheme = false, classic = classic, onSwitchToClassic = {}, language = EchoLanguage.English) }
        val avatar = hasContentDescription("Account, saif@example.com") and hasClickAction()
        pumpUntil("the email") { compose.onAllNodes(avatar).fetchSemanticsNodes().isNotEmpty() }
        compose.onNode(hasText("S") and hasAnyAncestor(avatar), useUnmergedTree = true).assertExists()
        compose.onNode(avatar).performClick()
        pumpUntil("the sheet") { compose.onAllNodes(hasPaneTitle("Account, saif@example.com")).fetchSemanticsNodes().isNotEmpty() }
        pumpUntil("both circles") { compose.onAllNodes(hasText("S"), useUnmergedTree = true).fetchSemanticsNodes().size == 2 }
    }

    @Test
    fun theLiveTabsAvatarOpensTheSheetToo() {
        seed()
        shell()
        compose.onNodeWithText("Assistant").performClick()
        openSheet()
        compose.onNodeWithText("Theme").assertExists()
    }

    @Test
    fun homesAvatarOpensTheSheet() {
        seed()
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) { HomeWithSheet() }
        }
        named()
        openSheet()
        compose.onNodeWithText("Settings").assertExists()
        assertTrue("the sheet, not Home's own account action", went.isEmpty())
    }

    @Composable
    private fun HomeWithSheet() {
        val sheet = rememberAccountSheet(vm)
        val routes = AccountSheetRoutes({ went += "profile" }, { went += "plan" }, { went += "settings" }, { went += "help" })
        val toasts = rememberEchoToastState()
        CompositionLocalProvider(LocalEchoToasts provides toasts, LocalAccountEntry provides sheet.entry(null)) {
            V2HomeScreen(
                vm,
                "SH",
                HomeActions(
                    onSetup = {},
                    onAllow = {},
                    onRecord = {},
                    onChooseLanguage = {},
                    onOpenRecording = {},
                    onOpenUntranscribed = {},
                    onSeeAll = {},
                    onPlan = {},
                    onAccount = { went += "home account" }
                )
            )
            AccountSheetHost(sheet, vm, routes)
        }
    }

    // The sheet's rows.

    @Test
    fun theRowsComeInOrderWithAddPhotoWhileThereIsNoPicture() {
        body()
        val rows = listOf("Add photo", "Theme", "Plan & usage", "Settings", "Help", "Sign out")
        val tops = rows.map(::top)
        assertEquals("in order: $rows at $tops", tops.sorted(), tops)
        compose.onNodeWithText("Edit profile").assertDoesNotExist()
        // The header: the name, the email and the plan above the rows.
        assertTrue(top("Saif Hassam") < top("Add photo"))
        compose.onNodeWithText("saif@example.com").assertExists()
        compose.onNodeWithText("Free · 12 of 30 min used this month").assertExists()
    }

    @Test
    fun withAPictureTheFirstRowIsEditProfile() {
        body(AccountSheetPerson("Saif Hassam", "saif@example.com", "https://example.com/api/avatars/7/3", avatarVersion = 3))
        compose.onNodeWithText("Edit profile").assertExists()
        compose.onNodeWithText("Add photo").assertDoesNotExist()
        compose.onNodeWithText("Edit profile").performClick()
        assertEquals(listOf("closed", "profile"), went)
    }

    @Test
    fun eachRowClosesTheSheetAndOpensItsPage() {
        body()
        val pages = listOf("Add photo" to "profile", "Plan & usage" to "plan", "Settings" to "settings", "Help" to "help")
        (pages + ("Sign out" to "sign out")).forEach { (row, page) ->
            went.clear()
            compose.onNodeWithText(row).performClick()
            assertEquals(row, listOf("closed", page), went)
        }
    }

    @Test
    fun themeChangesInPlaceAndTheSheetStays() {
        body()
        compose.onNodeWithText("Dark").performClick()
        compose.onNodeWithText("Light").performClick()
        assertEquals(listOf("theme dark", "theme light"), went)
    }

    @Test
    fun everyRowIs48dpOrTaller() {
        body()
        val min = with(compose.density) { EchoTokens.Layout.controlTouchMin.toPx() }
        listOf("Add photo", "Light", "Dark", "System", "Plan & usage", "Settings", "Help", "Sign out").forEach {
            val height = compose.onNodeWithText(it).fetchSemanticsNode().touchBoundsInRoot.height
            assertTrue("$it is $height px", height >= min - 0.5f)
        }
    }

    @Test
    fun signedOutTheSheetHasOnlyThemeSettingsAndHelp() {
        body(AccountSheetPerson(null, null), signedIn = false)
        compose.onNodeWithText("Not signed in").assertExists()
        listOf("Theme", "Settings", "Help").forEach { compose.onNodeWithText(it).assertExists() }
        listOf("Add photo", "Edit profile", "Plan & usage", "Sign out").forEach { compose.onNodeWithText(it).assertDoesNotExist() }
    }

    @Test
    fun inUrduTheRowsAndThePlanAreUrdu() {
        body(language = EchoLanguage.Urdu)
        val ur = V2Testing.resources(EchoLanguage.Urdu)
        listOf(
            com.echoledger.mobile.R.string.v2_acct_sheet_add_photo,
            com.echoledger.mobile.R.string.v2_set_theme,
            com.echoledger.mobile.R.string.v2_set_page_plan,
            com.echoledger.mobile.R.string.v2_settings,
            com.echoledger.mobile.R.string.v2_set_page_help,
            com.echoledger.mobile.R.string.v2_set_sign_out
        ).forEach { compose.onNodeWithText(ur.getString(it)).assertExists() }
        // The plan's name and the email read left to right inside the Urdu lines.
        compose.onNodeWithText("\u2066Free\u2069 · اس مہینے 30 میں سے 12 منٹ استعمال ہوئے").assertExists()
        compose.onNodeWithText("\u2066saif@example.com\u2069").assertExists()
        compose.onNodeWithText("پروفائل میں ترمیم کریں").assertDoesNotExist()
    }

    @Test
    fun inUrduEditProfileSaysWhatTheDesktopAndTheWebSay() {
        body(AccountSheetPerson("Saif Hassam", "saif@example.com", avatarVersion = 3), language = EchoLanguage.Urdu)
        compose.onNodeWithText("پروفائل میں ترمیم کریں").assertExists()
    }

    @Test
    fun thePlanLineSaysTheMinutesOnlyWhenThePlanCountsThem() {
        val res = app.resources
        assertEquals("Free · 12 of 30 min used this month", accountPlanLine(res, plan))
        // Without a limit, the desktop's words: "12 minutes used this month".
        assertEquals("Pro · 12 minutes used this month", accountPlanLine(res, PlanState(name = "Pro", usedMinutes = 12)))
        assertEquals("Pro · 1 minute used this month", accountPlanLine(res, PlanState(name = "Pro", usedMinutes = 1)))
        assertEquals("Free", accountPlanLine(res, PlanState(name = "Free")))
    }

    // Each row in the app.

    @Test
    fun settingsOpensTheFullSettingsPage() {
        seed()
        shell()
        openSheet()
        compose.onNodeWithText("Settings").performClick()
        pumpUntil("Settings") { compose.onAllNodesWithText("Recording").fetchSemanticsNodes().isNotEmpty() }
        assertTrue("the sheet closed", !sheetOpen())
    }

    @Test
    fun planAndUsageOpensThePageOfTheSameName() {
        seed()
        shell()
        openSheet()
        compose.onNodeWithText("Plan & usage").performClick()
        pumpUntil("the plan page") { !sheetOpen() && compose.onAllNodesWithText("Plan & usage").fetchSemanticsNodes().isNotEmpty() }
    }

    @Test
    fun addPhotoOpensTheProfilePage() {
        seed()
        shell()
        openSheet()
        compose.onNodeWithText("Add photo").performClick()
        pumpUntil("the profile page") { compose.onAllNodesWithText("Profile").fetchSemanticsNodes().isNotEmpty() }
        compose.onNodeWithText("Caller 001").assertDoesNotExist()
    }

    @Test
    fun withAPictureTheSheetOffersEditProfile() {
        val picture = """"avatar_url": "${server.baseUrl}/api/avatars/7/3", "avatar_version": 3"""
        seed("""{"name": "Saif Hassam", "email": "saif@example.com", $picture}""")
        shell()
        openSheet()
        compose.onNodeWithText("Edit profile").assertExists()
        compose.onNodeWithText("Add photo").assertDoesNotExist()
    }

    @Test
    fun themeIsChosenInPlace() {
        seed()
        shell()
        openSheet()
        compose.onNodeWithText("Dark").performClick()
        pumpUntil("dark") { vm.settings.value.themeMode == "dark" }
        compose.onNodeWithText("Theme").assertExists()
    }

    @Test
    fun signOutAsksFirst() {
        seed()
        shell()
        openSheet()
        compose.onNodeWithText("Sign out").performClick()
        compose.onNodeWithText("Sign out of this phone?").assertExists()
        assertTrue("still signed in", vm.settings.value.paired)
        compose.onNode(hasText("Sign out") and hasClickAction() and hasAnyAncestor(isDialog())).performClick()
        pumpUntil("signed out") { !vm.settings.value.paired }
    }
}
