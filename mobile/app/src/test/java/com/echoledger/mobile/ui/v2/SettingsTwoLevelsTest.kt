package com.echoledger.mobile.ui.v2

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasScrollToIndexAction
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isHeading
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.test.performTextClearance
import androidx.compose.ui.test.performTextInput
import com.echoledger.mobile.R
import com.echoledger.mobile.core.PlanState
import com.echoledger.mobile.core.SettingsIndex
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.GROUP_CARD_TAG
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.settings.AccountPlanSection
import com.echoledger.mobile.ui.v2.settings.CaptionsPage
import com.echoledger.mobile.ui.v2.settings.GamesPage
import com.echoledger.mobile.ui.v2.settings.Highlighted
import com.echoledger.mobile.ui.v2.settings.NotificationsPage
import com.echoledger.mobile.ui.v2.settings.SettingsGoal
import com.echoledger.mobile.ui.v2.settings.SettingsGroupPage
import com.echoledger.mobile.ui.v2.settings.SettingsRoute
import com.echoledger.mobile.ui.v2.settings.SettingsSearch
import com.echoledger.mobile.ui.v2.settings.SettingsTree
import com.echoledger.mobile.ui.v2.settings.UsageMeterIcon
import com.echoledger.mobile.ui.v2.settings.V2SettingsRoot
import com.echoledger.mobile.ui.v2.settings.VideosPage
import com.echoledger.mobile.ui.v2.settings.VoicePage
import com.echoledger.mobile.ui.v2.settings.routeFor
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.Profile
import com.echoledger.mobile.ui.v2.shell.ProfileState
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import java.io.File
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.annotation.Config

/**
 * UX-11 (and UX-16 part 2) on the phone: Settings in two levels. The root lists the nine goals (one row each, with what
 * is inside), a goal's page has its pages as titled sections with their rows in rounded groups, a page asked for from
 * elsewhere opens its group's page at it, and a search result opens the group lit and scrolled to the setting.
 */
@Config(sdk = [34], qualifiers = "w360dp-h640dp-mdpi")
class SettingsTwoLevelsTest : ScreenTest() {
    private val en = V2Testing.resources(EchoLanguage.English)

    private fun themed(content: @androidx.compose.runtime.Composable () -> Unit) = show {
        EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
            CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) { content() }
        }
    }

    private fun list() = compose.onNode(hasScrollToIndexAction())

    /**
     * What each root row says with the settings as they come: where the goal stands, else what is inside (Account too, while
     * no plan is named yet: never a guessed plan).
     */
    private fun firstLine(goal: SettingsGoal): String = when (goal) {
        SettingsGoal.Recording -> "Auto-record off"
        SettingsGoal.Transcription -> en.getString(R.string.v2_tr_lang_auto)
        SettingsGoal.Live -> "Captions on"
        SettingsGoal.Privacy -> "App lock off"
        SettingsGoal.Notifications -> "On"
        SettingsGoal.Appearance -> "System theme · English"
        SettingsGoal.Account -> en.getString(goal.description)
        SettingsGoal.About -> "EchoLedger " + com.echoledger.mobile.BuildConfig.VERSION_NAME
        else -> en.getString(goal.description)
    }

    @Test
    fun theRootHasOneRowForEachGoalWithWhereItStandsAndNoPageOfItsOwn() {
        var opened: SettingsGoal? = null
        themed {
            V2SettingsRoot(AppSettings(), ProfileState.Loading, true, {}, {}, { _, _ -> }, {}, {}, onOpenGroup = { opened = it })
        }
        assertEquals("nine goals and Storage on its own", 10, SettingsTree.goals.size)
        for ((goal, _) in SettingsTree.goals) {
            val title = en.getString(goal.title)
            val row = hasClickAction() and hasText(title) and hasText(firstLine(goal))
            list().performScrollToNode(row)
            compose.onNode(row and hasAnyAncestor(hasTestTag(GROUP_CARD_TAG))).performClick()
            assertEquals(goal, opened)
        }
        // The pages are inside their goals now: Calls & meetings is Recording's, not a row of its own here.
        val calls = en.getString(R.string.v2_set_page_calls)
        assertTrue(compose.onAllNodesWithText(calls).fetchSemanticsNodes().isEmpty())
    }

    /** WhatsApp's and Instagram's way: each row says where it stands, in one short line, as the settings change. */
    @Test
    fun theRootRowsSayTheirValues() {
        val settings = AppSettings(
            autoRecordArmed = true,
            captionsEnabled = false,
            appLockEnabled = true,
            quietHours = true,
            themeMode = "dark",
            transcriptionLanguage = "ur",
            plan = com.echoledger.mobile.core.PlanState(
                name = "Pro",
                limits = mapOf("devices" to com.echoledger.mobile.data.LimitDto(limit = 5, used = 2))
            )
        )
        var signedIn by androidx.compose.runtime.mutableStateOf(true)
        themed { V2SettingsRoot(settings, ProfileState.Loading, signedIn, {}, {}, { _, _ -> }, {}, {}) }
        val lines = mapOf(
            SettingsGoal.Recording to "Auto-record on",
            SettingsGoal.Transcription to en.getString(R.string.v2_tr_lang_ur),
            SettingsGoal.Live to "Captions off",
            SettingsGoal.Privacy to "App lock on",
            SettingsGoal.Notifications to "Quiet 22:00–07:00",
            SettingsGoal.Appearance to "Dark theme · English",
            SettingsGoal.Account to "Pro plan"
        )
        for ((goal, line) in lines) {
            val row = hasClickAction() and hasText(en.getString(goal.title)) and hasText(line)
            list().performScrollToNode(row)
            compose.onNode(row).assertExists()
        }
        signedIn = false
        val account = hasClickAction() and hasText(en.getString(SettingsGoal.Account.title)) and hasText("Not signed in")
        list().performScrollToNode(account)
        compose.onNode(account).assertExists()
    }

    /** Account & plan names the plan as the profile card does, no plan while none is named; Appearance the language spoken. */
    @Test
    fun theAccountRowNamesThePlanAndAppearanceTheLanguageSpoken() {
        var settings by androidx.compose.runtime.mutableStateOf(
            AppSettings(plan = com.echoledger.mobile.core.PlanState(key = "free", badge = "Free"), appLanguage = "ur")
        )
        themed { V2SettingsRoot(settings, ProfileState.Loading, true, {}, {}, { _, _ -> }, {}, {}) }
        fun row(goal: SettingsGoal, line: String) = (hasClickAction() and hasText(en.getString(goal.title)) and hasText(line)).also {
            list().performScrollToNode(it)
            compose.onNode(it).assertExists()
        }
        row(SettingsGoal.Account, "Free plan")
        // Not named yet (the plan still loading): no guessed "Free plan".
        settings = settings.copy(plan = com.echoledger.mobile.core.PlanState())
        row(SettingsGoal.Account, en.getString(SettingsGoal.Account.description))
        compose.onAllNodesWithText("Free plan").assertCountEquals(0)
        // The server's name, never its badge's capitals.
        settings = settings.copy(plan = com.echoledger.mobile.core.PlanState(name = "Business", key = "business", badge = "BUSINESS"))
        row(SettingsGoal.Account, "Business plan")
        // Signed in, the account's language is the one spoken, whatever this phone chose before.
        settings = settings.copy(serverUrl = "https://echoledger.test", deviceId = "d1", accountLanguage = "en")
        row(SettingsGoal.Appearance, "System theme · English")
    }

    @Test
    fun aPageAskedForFromElsewhereOpensItsGroupAtItAndASearchResultLightsItsSetting() {
        assertEquals(SettingsRoute.Group(SettingsGoal.Transcription, target = "key"), routeFor("key"))
        assertEquals(SettingsRoute.Group(SettingsGoal.Account, target = "profile"), routeFor("profile"))
        assertEquals(SettingsRoute.Group(SettingsGoal.Live, target = "games"), routeFor("games"))
        assertEquals(SettingsRoute.Page("help"), routeFor("help"))
        assertEquals(
            SettingsRoute.Group(SettingsGoal.Notifications, "notifications.quiet", target = "notifications"),
            routeFor("notifications", "notifications.quiet")
        )
        assertEquals(SettingsRoute.Group(SettingsGoal.Account, "plan.usage"), routeFor("plan", "plan.usage"))
        // Every setting search reaches opens its goal's page at its page's section with the setting lit (Help's opens
        // Help); on Account & plan, whose sections load in turn, only the setting scrolls.
        for (item in SettingsSearch.items()) {
            val route = routeFor(item.page, item.id)
            if (item.page == "help") {
                assertEquals(item.id, SettingsRoute.Page("help", item.id), route)
            } else {
                val goal = SettingsTree.goalOf(item.page)!!
                assertEquals(item.id, SettingsRoute.Group(goal, item.id, item.page.takeIf { goal != SettingsGoal.Account }), route)
            }
        }
        assertTrue(SettingsIndex.pages.isNotEmpty())
    }

    @Test
    fun aGroupsPagesAreTitledSectionsWithTheirRowsInRoundedGroups() {
        val s = AppSettings()
        themed {
            SettingsGroupPage(SettingsGoal.Live, listOf("captions", "games", "videos"), target = null, onBack = {}) { id ->
                when (id) {
                    "captions" -> CaptionsPage(s, {}, null, {})
                    "games" -> GamesPage(s, {}, null, {})
                    else -> VideosPage(s, {}, null, {})
                }
            }
        }
        // The group's name once, in the bar, with the one Back; each page a heading over its own part.
        compose.onNode(hasText(en.getString(SettingsGoal.Live.title))).assertExists()
        assertEquals(1, compose.onAllNodes(hasContentDescription(en.getString(R.string.v2_back))).fetchSemanticsNodes().size)
        for (page in listOf("captions", "games", "videos")) {
            val title = SettingsSearch.pageTitle(en, page)
            compose.onNode(hasText(title) and isHeading()).performScrollTo().assertIsDisplayed()
        }
        // A switch row sits in a rounded group.
        val grip = en.getString(R.string.v2_gm_grip)
        compose.onNode(hasText(grip, substring = true) and hasAnyAncestor(hasTestTag(GROUP_CARD_TAG))).performScrollTo().assertIsDisplayed()
    }

    @Test
    fun aGroupOfOnePageHasNoSectionTitleOfItsOwn() {
        themed {
            SettingsGroupPage(SettingsGoal.Notifications, listOf("notifications"), target = null, onBack = {}) {
                NotificationsPage(AppSettings(), {}, null, {})
            }
        }
        val name = en.getString(SettingsGoal.Notifications.title)
        assertEquals(1, compose.onAllNodesWithText(name).fetchSemanticsNodes().size)
    }

    @Test
    fun aSearchResultOpensTheGroupScrolledToItsSettingAndAPageOpensItsSection() {
        val s = AppSettings()
        val pages = listOf("captions", "games", "videos")
        var highlight by mutableStateOf<String?>("videos.srt")
        var target by mutableStateOf<String?>(null)
        themed {
            androidx.compose.runtime.key(highlight, target) {
                SettingsGroupPage(SettingsGoal.Live, pages, target = target, onBack = {}) { id ->
                    when (id) {
                        "captions" -> CaptionsPage(s, {}, highlight, {})
                        "games" -> GamesPage(s, {}, highlight, {})
                        else -> VideosPage(s, {}, highlight, {})
                    }
                }
            }
        }
        // The last page's last setting, far below on a small phone: lit and on screen.
        compose.waitForIdle()
        compose.onNode(SemanticsMatcher.expectValue(Highlighted, true), useUnmergedTree = true).assertIsDisplayed()
        // Opened at a page (Games from Live Translate's settings): its section's title is on screen.
        highlight = null
        target = "videos"
        compose.waitForIdle()
        compose.onNode(hasText(SettingsSearch.pageTitle(en, "videos")) and isHeading()).assertIsDisplayed()
    }

    @Test
    fun accountAndPlanHasThisMonthsMinutesFirstAsAPlainBar() {
        themed {
            androidx.compose.foundation.layout.Column {
                AccountPlanSection(AppSettings(plan = PlanState(usedMinutes = 120, monthlyMinutes = 300)), target = null) {
                    androidx.compose.material3.Text("the plan")
                }
            }
        }
        compose.onNodeWithText("120 of 300 minutes used").assertExists()
        // Above the plan's page, and plain: this page is where the minutes are.
        val bar = compose.onNodeWithText("120 of 300 minutes used").fetchSemanticsNode().boundsInRoot
        assertTrue(bar.bottom <= compose.onNodeWithText("the plan").fetchSemanticsNode().boundsInRoot.top)
        val title = hasText(en.getString(R.string.v2_set_usage_title), substring = true)
        assertTrue(compose.onAllNodes(title and hasClickAction()).fetchSemanticsNodes().isEmpty())
    }

    @Test
    fun signInsRowsHaveIconsOfTheirOwnOnAccountAndPlan() {
        val icons = listOf(
            EchoIcons.SignInPassword,
            EchoIcons.SignInTwoStep,
            EchoIcons.SignInMethods,
            UsageMeterIcon
        ) + SettingsTree.goals.map { it.first.icon } + SettingsTree.pageIcons.getValue("profile") + EchoIcons.SignOut
        val shared = icons.groupBy { it.name }.filterValues { it.size > 1 }.keys
        assertTrue("shared icons: $shared", shared.isEmpty())
    }

    @Test
    fun theProfileCardOpensProfile() {
        var opened: Pair<String, String?>? = null
        val profile = Profile("Ayesha Siddiqui", "ayesha@bilaltraders.pk", "Free", 42, 120, 2_254_857_830, 31)
        themed {
            V2SettingsRoot(AppSettings(), ProfileState.Ready(profile), true, {}, {}, { p, h -> opened = p to h }, {}, {})
        }
        compose.onNode(hasText("Ayesha Siddiqui", substring = true) and hasClickAction()).performClick()
        assertEquals("profile" to null, opened)
        // Search still opens the setting it found.
        compose.onNodeWithText("Search settings").performTextInput("quiet")
        compose.onNodeWithText("Quiet hours").performClick()
        assertEquals("notifications" to "notifications.quiet", opened)
    }

    @Test
    fun signedOutASearchFindsNoNameOrPictureAsThereIsNoProfile() {
        themed { V2SettingsRoot(AppSettings(), ProfileState.Loading, false, {}, {}, { _, _ -> }, {}, {}) }
        compose.onNodeWithText("Search settings").performTextInput("photo")
        compose.waitForIdle()
        assertTrue(compose.onAllNodes(hasText("Profile picture")).fetchSemanticsNodes().isEmpty())
        compose.onNode(hasSetTextAction()).performTextClearance()
        compose.onNode(hasSetTextAction()).performTextInput("name")
        compose.waitForIdle()
        assertTrue(compose.onAllNodes(hasText("Account & plan › Profile")).fetchSemanticsNodes().isEmpty())
    }

    @Test
    fun accountAndPlansLineNamesSignInAndSecurityAsItsSectionIsNamed() {
        for (language in listOf(EchoLanguage.English, EchoLanguage.Urdu)) {
            val res = V2Testing.resources(language)
            val line = res.getString(R.string.v2_set_desc_account)
            val section = res.getString(R.string.v2_set_page_account)
            assertTrue("$language: $line", line.contains(section, ignoreCase = true))
        }
    }

    @Test
    fun theVoicePageSaysWhetherTheVoiceKeyboardIsOnNeverAnInstruction() {
        val history = com.echoledger.mobile.dictation.DictationHistory.of(app)
        themed { VoicePage(AppSettings(), {}, history, null, {}) }
        val name = en.getString(R.string.v2_vc_keyboard)
        compose.onNode(hasText(name, substring = true) and hasText("Keyboard off", substring = true)).assertExists()
    }

    @Test
    fun groupAndSectionNamesInUrduAreTheComputersAndTheWebsites() {
        val ur = V2Testing.resources(EchoLanguage.Urdu)
        val elsewhere = listOf("../../desktop/src/i18n/ur.json", "../../web/lang/ur.json").map {
            Json.parseToJsonElement(File(it).readText()).jsonObject
        }
        val strings = R.string::class.java.fields.map { it.getInt(null) }
        for (english in listOf("Privacy & data", "Setup & health", "Sign-in & security", "Account & security")) {
            val ids = strings.filter { en.getString(it) == english }
            assertTrue("no phone words for $english", ids.isNotEmpty())
            for (other in elsewhere) {
                val urdu = other.getValue(english).jsonPrimitive.content
                ids.forEach { assertEquals("${en.getResourceEntryName(it)} ($english)", urdu, ur.getString(it)) }
            }
        }
    }

    private fun androidx.compose.ui.test.SemanticsNodeInteractionsProvider.onNodeWithText(text: String) = onNode(hasText(text))
}
