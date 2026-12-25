package com.echoledger.mobile.ui.v2

import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isDialog
import androidx.compose.ui.test.isHeading
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onLast
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performSemanticsAction
import com.echoledger.mobile.core.PlanState
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.data.FeatureDto
import com.echoledger.mobile.data.LimitDto
import com.echoledger.mobile.data.PaymentDto
import com.echoledger.mobile.data.PlanOfferDto
import com.echoledger.mobile.data.TranscriptionKeyDto
import com.echoledger.mobile.data.UpgradeRequestDto
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.FlowStart
import com.echoledger.mobile.ui.FlowStep
import com.echoledger.mobile.ui.SettingsScreen
import com.echoledger.mobile.ui.v2.settings.GamesPage
import com.echoledger.mobile.ui.v2.settings.PlanPage
import com.echoledger.mobile.ui.v2.settings.SettingsGoal
import com.echoledger.mobile.ui.v2.settings.SettingsGroupPage
import com.echoledger.mobile.ui.v2.settings.VideosPage
import com.echoledger.mobile.ui.v2.settings.planLimitWords
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import java.time.LocalDate
import java.time.ZoneOffset
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Plan & usage on the v2 components against classic's page (docs/v2/audit/parity.csv PH-SET-075 to 082): the same
 * controls on Free and on a paid plan; the current plan's card (Paid until, Ends in N days, Upgrade, Compare plans, the
 * top plan); this month's meters and the Groq key line; what the plan includes and every feature, a locked one with its
 * plan's badge opening that plan; the plans with Choose; a request's card by stage with its actions (Cancel request
 * asks); in Urdu too.
 */
class PlanPageParityTest : ScreenTest() {
    private var page by mutableIntStateOf(1)
    private var language = EchoLanguage.English
    private var plan by mutableStateOf(free())
    private val flows = mutableListOf<FlowStart>()
    private val cancelled = mutableListOf<String>()
    private var keyOpened = 0
    private var shownOnce = false
    private var canPay by mutableStateOf(true)

    /** A meter read by TalkBack as a progress bar: its limit's name, its state the words. */
    private fun meter(title: String, words: String) = compose.onAllNodes(
        hasContentDescription(title) and androidx.compose.ui.test.SemanticsMatcher.expectValue(
            androidx.compose.ui.semantics.SemanticsProperties.StateDescription,
            words
        ) and androidx.compose.ui.test.SemanticsMatcher.keyIsDefined(androidx.compose.ui.semantics.SemanticsProperties.ProgressBarRangeInfo)
    ).fetchSemanticsNodes().isNotEmpty()

    private fun offers() = listOf(
        PlanOfferDto("free", "Free"),
        PlanOfferDto(
            "pro",
            "Pro",
            features = listOf("views"),
            limits = mapOf("monthly_minutes" to 300),
            pricePkr = 2999,
            priceText = "Rs 2,999 a month"
        ),
        PlanOfferDto(
            "business",
            "Business",
            features = listOf("views", "live_translate"),
            limits = mapOf("monthly_minutes" to 900),
            pricePkr = 12499,
            priceText = "Rs 12,499 a month"
        )
    )

    private fun features() = mapOf(
        "views" to FeatureDto(false, "Roman Urdu and English views", "Read any call in Roman Urdu or English.", "paid", "pro"),
        "platform_transcription" to FeatureDto(false, "Transcription on EchoLedger", cost = "paid", lowestPlan = "pro"),
        "live_translate" to FeatureDto(false, "Live Translate", cost = "paid", lowestPlan = "business"),
        "search" to FeatureDto(true, "Search")
    )

    private fun free() = PlanState(
        name = "Free",
        key = "free",
        features = features(),
        offers = offers(),
        limits = mapOf(
            "storage_bytes" to LimitDto(5_000_000_000, 1_200_000_000),
            "devices" to LimitDto(2, 2),
            "retention_days" to LimitDto(365),
            "max_file_minutes" to LimitDto(180),
            "uploads_per_day" to LimitDto(20)
        ),
        transcriptionKey = TranscriptionKeyDto(set = false)
    )

    private fun inDays(n: Long) = LocalDate.now().plusDays(n).atTime(12, 0).toInstant(ZoneOffset.UTC).toString()

    private fun pro(expires: String? = inDays(3), used: Long = 120) = PlanState(
        name = "Pro",
        key = "pro",
        expiresAt = expires,
        features = features() + ("views" to FeatureDto(true, "Roman Urdu and English views")),
        offers = offers(),
        limits = mapOf("monthly_minutes" to LimitDto(300, used), "seats" to LimitDto(5, 2))
    )

    private fun request(stage: String) = UpgradeRequestDto(
        id = "01JF",
        plan = "business",
        amountDuePkr = 12499,
        referenceCode = "EL-7K2Q9M",
        payment = PaymentDto(stage = stage)
    )

    private fun showBoth() = show {
        if (page == 0) {
            SettingsScreen(vm, onSetup = {}, openPage = "plan")
        } else {
            EchoV2Theme(darkTheme = false, language = language) {
                PlanPage(
                    plan,
                    highlight = null,
                    onBack = {},
                    onOpenKey = { keyOpened++ },
                    onFlow = { flows += it },
                    cancelRequest = { id ->
                        cancelled += id
                        null
                    },
                    canPay = canPay
                )
            }
        }
    }

    private fun press(name: String) {
        val node = compose.onAllNodes((hasContentDescription(name) or hasText(name)) and hasClickAction()).onFirst()
        runCatching { node.performScrollTo() }
        node.performSemanticsAction(SemanticsActions.OnClick)
        compose.waitForIdle()
    }

    private fun shown(words: String) = compose.onAllNodesWithText(words, substring = true).fetchSemanticsNodes().isNotEmpty()

    private fun controlsOf(state: PlanState): Pair<Set<String>, Set<String>> {
        plan = state
        vm.updateSettings { it.copy(plan = state) }
        pumpUntil("the plan") { vm.settings.value.plan == state }
        page = 0
        if (shownOnce) compose.waitForIdle() else showBoth()
        shownOnce = true
        val today = mutableSetOf<String>()
        ParityKit.collect(compose, today)
        page = 1
        val v2 = mutableSetOf<String>()
        ParityKit.collect(compose, v2)
        return today to v2
    }

    private val reasons = mapOf("button: Search settings" to "v2 Settings searches from its first page; Back leads there")

    @Test
    fun theV2PageHasEveryControlOfTodaysPageOnFreeAndOnAPaidPlan() {
        val (today, v2) = controlsOf(free())
        val same = listOf(
            "button: Back",
            "button: Upgrade",
            "button: Compare plans",
            "button: Transcription",
            "button: See every feature",
            "button: Choose Pro",
            "button: Choose Business"
        )
        assertEquals(
            emptyList<String>(),
            ParityKit.problems(
                today.associateWith {
                    0
                },
                v2.associateWith { 0 },
                same.associateWith { it },
                reasons
            )
        )
        val (paidToday, paidV2) = controlsOf(pro())
        val paidSame = listOf("button: Back", "button: Upgrade to Business", "button: See every feature", "button: Choose Business")
        assertEquals(
            emptyList<String>(),
            ParityKit.problems(paidToday.associateWith { 0 }, paidV2.associateWith { 0 }, paidSame.associateWith { it }, reasons)
        )
    }

    @Test
    fun freeWithIncludedMinutesSaysThemWhereTheKeyLineWasOnBothPages() {
        val launch = free().copy(
            monthlyMinutes = 120,
            features = features() + ("platform_transcription" to FeatureDto(true, "Transcription on EchoLedger"))
        )
        plan = launch
        vm.updateSettings { it.copy(plan = launch) }
        pumpUntil("the plan") { vm.settings.value.plan == launch }
        page = 0
        showBoth()
        assertTrue("classic says the minutes", shown("120 transcription minutes a month, free."))
        assertTrue("classic has no key line", !shown("own free Groq key"))
        page = 1
        compose.waitForIdle()
        assertTrue("v2 says the minutes", shown("120 transcription minutes a month, free."))
        assertTrue("v2 has no key line", !shown("own free Groq key"))
    }

    @Test
    fun theCardSaysThePlanItsEndAndUpgradeOrCompareOpenThePlans() {
        showBoth()
        assertTrue(shown("Free plan"))
        assertTrue(shown("Transcripts use your own free Groq key."))
        assertTrue(!shown("trial minute"))
        plan = free().copy(trialMinutesLeft = 45)
        compose.waitForIdle()
        assertTrue(shown("45 trial minutes left"))
        plan = free().copy(trialMinutesLeft = 1)
        compose.waitForIdle()
        assertTrue(shown("1 trial minute left"))
        plan = free()
        compose.waitForIdle()
        press("Upgrade")
        assertEquals(FlowStart("pro"), flows.last())
        press("Choose Business")
        assertEquals(FlowStart("business"), flows.last())
        plan = pro(expires = inDays(3))
        compose.waitForIdle()
        assertTrue(shown("Ends in 3 days, on "))
        assertTrue(shown("Nothing is charged automatically."))
        press("Upgrade to Business")
        assertEquals(FlowStart("business"), flows.last())
        plan = pro(expires = inDays(40))
        compose.waitForIdle()
        assertTrue(shown("Paid until "))
        plan = pro(expires = null)
        compose.waitForIdle()
        assertTrue(shown("No end date"))
        // The top plan: nothing to upgrade to.
        plan = pro().copy(key = "business", name = "Business")
        compose.waitForIdle()
        assertTrue(shown("You're on our top plan."))
        assertTrue(compose.onAllNodes(hasText("Upgrade", substring = true) and hasClickAction()).fetchSemanticsNodes().isEmpty())
    }

    @Test
    fun thisMonthShowsTheMetersTheResetDayAndTheKeyLine() {
        showBoth()
        // Free: the key line opens the key page; storage and devices as meters, the full one says what to do.
        assertTrue(shown("Not added. Tap to add your key"))
        press("Transcription")
        assertEquals(1, keyOpened)
        assertTrue(meter("Storage", "1.1 GB of 4.7 GB"))
        assertTrue(shown("Sign out a device to add another."))
        // What the plan includes.
        assertTrue(shown("1 year"))
        assertTrue(shown("3 hours"))
        assertTrue(shown("Up to 20"))
        plan = pro(used = 120)
        compose.waitForIdle()
        assertTrue(meter("Transcription", "180 of 300 min left"))
        assertTrue(shown("Resets "))
        assertTrue(shown("Minutes reset on the 1st of each month."))
        assertTrue(shown("Team members"))
        plan = pro(used = 255)
        compose.waitForIdle()
        assertTrue(shown("You've used 85% of your minutes."))
        plan = pro(used = 300)
        compose.waitForIdle()
        assertTrue(shown("Transcription is paused until "))
        // The Free plan whose minutes are used up goes on with the person's own key (2.0.0-cw).
        plan = pro(used = 300).copy(
            features = features() + ("platform_transcription" to FeatureDto(true, "Transcription on EchoLedger")),
            monthlyMinutes = 300,
            ownKeyAfterMinutes = true,
            transcriptionKey = TranscriptionKeyDto(set = true, last4 = "7c2e")
        )
        compose.waitForIdle()
        assertTrue(shown("Your own Groq key is used until "))
        assertFalse(shown("Transcription is paused until "))
    }

    @Test
    fun everyFeatureShowsALockedOnesPlanAndOpensIt() {
        showBoth()
        press("See every feature")
        pumpUntil("the list") { shown("Live Translate") }
        assertTrue(compose.onAllNodesWithText("Business").fetchSemanticsNodes().isNotEmpty())
        assertTrue(compose.onAllNodes(hasContentDescription("Included")).fetchSemanticsNodes().isNotEmpty())
        press("Live Translate")
        assertEquals(FlowStart("business", "Live Translate"), flows.last())
    }

    @Test
    fun aLockedLivePageShowsItsPlansBadgeBesideItsTitle() {
        val locked = AppSettings(plan = free())
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                androidx.compose.runtime.CompositionLocalProvider(
                    com.echoledger.mobile.ui.v2.shell.LocalEchoToasts provides
                        com.echoledger.mobile.ui.v2.components.rememberEchoToastState()
                ) {
                    SettingsGroupPage(SettingsGoal.Live, listOf("games", "videos"), null, {}) { id ->
                        if (id == "games") GamesPage(locked, {}, null, {}) else VideosPage(locked, {}, null, {})
                    }
                }
            }
        }
        val badge = free().lockFor("live_translate")!!.badge
        assertEquals("Business", badge)
        for (title in listOf("Games", "Videos")) {
            compose.onNode(isHeading() and hasText(title) and hasText(badge)).assertExists()
        }
    }

    @Test
    fun aRequestsCardSaysWhereItStandsAndItsActionsOpenTheFlowOrAsk() {
        plan = free().copy(upgrade = request("awaiting_payment"))
        showBoth()
        assertTrue(shown("Business requested"))
        assertTrue(shown("Waiting for payment"))
        assertTrue(shown("Send Rs 12,499 to the account shown in Payment details (bank transfer or JazzCash)"))
        assertTrue(shown("Reference EL-7K2Q9M."))
        press("Payment details")
        assertEquals(FlowStart("business", step = FlowStep.Pay), flows.last())
        // While a request is open nothing offers another plan.
        assertTrue(compose.onAllNodes(hasText("Choose Business") and hasClickAction()).fetchSemanticsNodes().isEmpty())
        // Cancel request asks; Keep request keeps it.
        press("Cancel request")
        compose.onAllNodes(hasText("Keep request") and hasClickAction() and hasAnyAncestor(isDialog())).onLast()
            .performSemanticsAction(SemanticsActions.OnClick)
        compose.waitForIdle()
        assertTrue(cancelled.isEmpty())
        press("Cancel request")
        compose.onAllNodes(hasText("Cancel request") and hasClickAction() and hasAnyAncestor(isDialog())).onLast()
            .performSemanticsAction(SemanticsActions.OnClick)
        pumpUntil("cancelled") { cancelled == listOf("01JF") }
        plan = free().copy(upgrade = request("in_review"))
        compose.waitForIdle()
        assertTrue(shown("Checking your payment"))
        press("View request")
        assertEquals(FlowStart("business", step = FlowStep.Status), flows.last())
        plan = free().copy(upgrade = request("needs_receipt"))
        compose.waitForIdle()
        assertTrue(shown("We need another receipt"))
        press("Add receipt")
        assertEquals(FlowStart("business", step = FlowStep.Receipt), flows.last())
        plan = free().copy(upgrade = request("declined").copy(status = "declined", decidedAt = inDays(0)))
        compose.waitForIdle()
        assertTrue(shown("Not approved"))
        press("Request again")
        assertEquals(FlowStart("business", step = FlowStep.Choose), flows.last())
        press("Dismiss")
        assertTrue(!shown("We couldn't confirm your payment"))
    }

    @Test
    fun inUrduThePageSpeaksUrdu() {
        language = EchoLanguage.Urdu
        plan = pro(used = 120)
        showBoth()
        val words = listOf("Pro پلان", "اس مہینے", "ٹرانسکرپشن", "پلانز", "ہر فیچر دیکھیں")
        runCatching { pumpUntil("Urdu") { words.all(::shown) } }.onFailure { throw AssertionError("missing: " + words.filterNot(::shown)) }
        assertTrue(meter("ٹرانسکرپشن", "300 میں سے 180 منٹ باقی"))
    }

    /** Nothing on the page sells or prices a plan: no price, no Upgrade, no Compare, no Choose, no bank transfer. */
    private fun nothingForSale() {
        for (words in listOf("Rs ", "Payments are by bank transfer or JazzCash.")) assertTrue(words, !shown(words))
        for (words in listOf("Upgrade", "Compare plans", "Choose ")) {
            assertTrue(words, compose.onAllNodes(hasText(words, substring = true) and hasClickAction()).fetchSemanticsNodes().isEmpty())
        }
    }

    @Test
    fun theMinutesMeterSaysWhatIsLeftNeverBelowZeroInTheWebsitesWords() {
        val en = V2Testing.resources(EchoLanguage.English)
        assertEquals("370 of 600 min left", planLimitWords(en, "monthly_minutes", 230, 600))
        assertEquals("1,770 of 3,000 min left", planLimitWords(en, "monthly_minutes", 1_230, 3_000))
        assertEquals("0 of 600 min left", planLimitWords(en, "monthly_minutes", 820, 600))
        assertEquals("what a plan includes", "600 min", planLimitWords(en, "monthly_minutes", null, 600))
        val ur = V2Testing.resources(EchoLanguage.Urdu)
        assertEquals("600 میں سے 370 منٹ باقی", planLimitWords(ur, "monthly_minutes", 230, 600))
    }

    @Test
    fun theGooglePlayBuildShowsThePlanAndItsUseButNoPricesAndNothingToBuy() {
        canPay = false
        plan = pro(expires = inDays(40)).copy(upgrade = request("awaiting_payment"))
        showBoth()
        assertTrue(shown("Pro plan"))
        assertTrue(shown("Paid until "))
        assertTrue(meter("Transcription", "180 of 300 min left"))
        nothingForSale()
        // No request card and no every-feature list to buy from.
        assertTrue(!shown("Waiting for payment"))
        assertTrue(compose.onAllNodes(hasText("See every feature") and hasClickAction()).fetchSemanticsNodes().isEmpty())
        // And on Free: the key line still leads to the key page.
        plan = free()
        compose.waitForIdle()
        nothingForSale()
        press("Transcription")
        assertEquals(1, keyOpened)
        assertTrue(flows.isEmpty())
    }

    @Test
    fun aTeamMemberSeesWhoManagesThePlanAndNothingToBuy() {
        plan = pro(expires = inDays(40)).copy(role = "member", workspace = "Bilal Traders")
        showBoth()
        assertTrue(shown("Bilal Traders is on Pro. Its owner manages the plan."))
        nothingForSale()
        // Where plans are sold, the paid plan's own price shows for its owner.
        plan = pro(expires = inDays(40))
        compose.waitForIdle()
        assertTrue(shown("Rs 2,999 a month"))
        plan = pro(expires = inDays(40)).copy(role = "viewer")
        compose.waitForIdle()
        nothingForSale()
        assertTrue(flows.isEmpty())
    }

    @Test
    fun inSettingsChooseOpensTheUpgradeFlowInTheNewDesignAndBackReturnsToThePlan() {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", com.echoledger.mobile.testsupport.FakeServer.json(404, """{"code":"not_found"}"""))
        vm.updateSettings { it.copy(plan = free()) }
        pumpUntil("the plan") { vm.settings.value.plan.key == "free" }
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                androidx.compose.runtime.CompositionLocalProvider(
                    com.echoledger.mobile.ui.v2.shell.LocalEchoToasts provides
                        com.echoledger.mobile.ui.v2.components.rememberEchoToastState()
                ) {
                    com.echoledger.mobile.ui.v2.settings.V2SettingsScreen(
                        vm,
                        com.echoledger.mobile.ui.v2.shell.UiFlags.Off,
                        {},
                        {},
                        { p, _ -> androidx.compose.material3.Text("classic $p") },
                        { _, _ -> },
                        {},
                        initialPage = "plan"
                    )
                }
            }
        }
        pumpUntil("Plan & usage") { shown("Free plan") }
        press("Choose Business")
        // The v2 flow, drawn in place of the page (classic's is a dialog), with the plans' prices and the promo code.
        pumpUntil("the flow") { shown("Rs 12,499 a month") && !shown("Free plan") }
        assertTrue(compose.onAllNodes(hasAnyAncestor(isDialog())).fetchSemanticsNodes().isEmpty())
        assertTrue(compose.onAllNodes(hasText("Promo code") and hasClickAction()).fetchSemanticsNodes().isNotEmpty())
        assertTrue(!shown("classic "))
        press("Back")
        pumpUntil("back on the plan") { shown("Free plan") }
    }
}
