package com.echoledger.mobile.ui.v2.plan

import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import com.echoledger.mobile.core.PlanAsk
import com.echoledger.mobile.core.PlanCancel
import com.echoledger.mobile.core.PlanState
import com.echoledger.mobile.data.PlanChangeDto
import com.echoledger.mobile.data.PlanNextDto
import com.echoledger.mobile.data.PlanOfferDto
import com.echoledger.mobile.data.UpgradeRequestDto
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.FlowStart
import com.echoledger.mobile.ui.MainViewModel.PlanPreview
import com.echoledger.mobile.ui.approvedNameOf
import com.echoledger.mobile.ui.nameOf
import com.echoledger.mobile.ui.v2.plan.PlanDownFixtures.STARTS
import com.echoledger.mobile.ui.v2.settings.PlanPage
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.util.FixedClockRule
import java.time.Instant
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test

/**
 * Lower plans on the phone (contract 2.0.0-ap): Plan & usage lists them under Lower plans (not for a member), the plan
 * card says when a change starts, and Change plan shows what changes before anything is asked: storage over the new
 * plan first, the server's own sentence for older recordings and the box to tick (sent as `confirm_retention`), Move to
 * Free with nothing to pay, and the server's refusals in the screen's language.
 */
class PlanChangePageTest : ScreenTest() {
    /** The plans of this test start on 1 February 2027. */
    @get:Rule
    val clock = FixedClockRule(Instant.parse("2027-01-12T09:00:00Z"))

    private var language by mutableStateOf(EchoLanguage.English)
    private val asked = mutableListOf<Pair<String, Boolean>>()
    private val paid = mutableListOf<UpgradeRequestDto>()
    private var closed = 0

    private fun page(
        offer: PlanOfferDto,
        preview: PlanPreview,
        plan: PlanState = PlanDownFixtures.business(),
        answer: (Boolean) -> PlanAsk
    ) = show {
        EchoV2Theme(darkTheme = false, language = language) {
            PlanChangePage(
                plan,
                offer,
                load = { preview },
                ask = { key, confirm ->
                    asked += key to confirm
                    answer(confirm)
                },
                onPay = { paid += it },
                onClose = { closed++ }
            )
        }
    }

    private fun shown(words: String) = compose.onAllNodesWithText(words, substring = true).fetchSemanticsNodes().isNotEmpty()

    private fun waitFor(words: String) = pumpUntil("\"$words\"") { shown(words) }

    private fun button(name: String) = compose.onNode(hasText(name) and hasClickAction())

    @Test
    fun aLowerPlanShowsTheWebsRowsAndAsksOnlyOnceTheBoxIsTicked() {
        page(PlanDownFixtures.pro, PlanPreview.Ready(PlanDownFixtures.toPro())) { PlanAsk.Asked(PlanDownFixtures.pendingPro()) }
        waitFor("What changes")
        val order = listOf(
            "Starts",
            "Storage",
            "Transcription minutes",
            "Devices",
            "Team members",
            "Keep recordings for",
            "Pro does not have"
        )
            .map { compose.onNodeWithText(it, substring = false, useUnmergedTree = true).fetchSemanticsNode().boundsInRoot.top }
        assertEquals("the web's rows in the web's order", order.sorted(), order)
        listOf(
            "Until then you keep Business.",
            "1 Feb 2027",
            "30 GB of 20 GB",
            "Nothing is deleted. New recordings wait on your devices until you free up space or get more storage.",
            "820 of 600 min",
            "Transcription pauses until the 1st of next month.",
            "Everyone stays. Nobody new can join.",
            "Keep recordings for",
            "Recordings older than 30 days will move to Trash (we tell you 3 days before). Today that is 12 recordings, 1.4 GB.",
            "Pro does not have",
            "Team workspace, Premium engines, Live Translate, AI notes, Storage add-ons (yours run until they end)",
            "30 days",
            "Rs 2,999",
            "You'll see our payment details on the next screen."
        ).forEach { assertTrue(it, shown(it)) }
        button("Request Pro").assertIsNotEnabled()
        compose.onNodeWithText("I understand that older recordings will move to Trash.").performClick()
        button("Request Pro").assertIsEnabled().performClick()
        pumpUntil("asked") { paid.isNotEmpty() }
        assertEquals(listOf("pro" to true), asked)
        assertEquals("r1", paid.single().id)
    }

    @Test
    fun freeHasNothingToPayAndIsDoneAtOnceWithoutPaymentScreens() {
        page(PlanDownFixtures.free, PlanPreview.Ready(PlanDownFixtures.toFree())) { PlanAsk.Asked(PlanDownFixtures.approvedFree()) }
        waitFor("Move to Free")
        assertTrue(shown("Nothing"))
        assertFalse("no box to tick", shown("I understand that older recordings"))
        assertFalse("no bank details", shown("bank details"))
        assertTrue(shown("Free does not have"))
        assertTrue(shown("Transcription on EchoLedger, Team workspace"))
        button("Move to Free").assertIsEnabled().performClick()
        waitFor("Your plan moves to Free on 1 February 2027.")
        assertTrue(shown("Your plan stays as it is until then. Nothing is deleted."))
        assertEquals(listOf("free" to false), asked)
        assertTrue("no payment step", paid.isEmpty())
    }

    @Test
    fun someoneWhoMayNotChangeThePlanIsToldWhyAndHasNoAskButton() {
        page(PlanDownFixtures.pro, PlanPreview.Ready(PlanDownFixtures.toPro(allowed = false))) { PlanAsk.NotAllowed }
        waitFor("Only the owner or an admin can change this workspace's plan.")
        assertFalse(shown("Request Pro"))
    }

    @Test
    fun aChangeAlreadyWaitingIsSaidAndTheButtonStaysOff() {
        page(PlanDownFixtures.pro, PlanPreview.Ready(PlanDownFixtures.toPro(waiting = true))) { PlanAsk.Waiting("free", STARTS) }
        waitFor("Your plan moves to Free on 1 February 2027. To choose another plan, cancel that change on Plan & usage first.")
        compose.onNodeWithText("I understand that older recordings will move to Trash.").performClick()
        button("Request Pro").assertIsNotEnabled()
    }

    @Test
    fun theServersRefusalsReadInUrdu() {
        language = EchoLanguage.Urdu
        page(PlanDownFixtures.free, PlanPreview.Ready(PlanDownFixtures.toFree())) { PlanAsk.Waiting("pro", STARTS) }
        waitFor("Free پر جائیں")
        button("Free پر جائیں").performClick()
        waitFor("کوئی اور پلان چننے کے لیے پہلے پلان اور استعمال میں وہ تبدیلی منسوخ کریں۔")
        assertTrue(shown("Pro ہو جائے گا"))
        assertTrue("To pay in the web's Urdu", shown("قابلِ ادائیگی"))
    }

    @Test
    fun a422AsksForTheBoxEvenWhenThePreviewDidNotSaySo() {
        page(PlanDownFixtures.free, PlanPreview.Ready(PlanDownFixtures.toFree())) { confirm ->
            if (confirm) {
                PlanAsk.Asked(
                    PlanDownFixtures.approvedFree()
                )
            } else {
                PlanAsk.NeedsConfirm("Recordings older than 30 days will move to Trash.")
            }
        }
        waitFor("Move to Free")
        button("Move to Free").performClick()
        waitFor("Tick the box to say you have read what happens to older recordings.")
        button("Move to Free").assertIsNotEnabled()
        compose.onNodeWithText("I understand that older recordings will move to Trash.").performClick()
        button("Move to Free").performClick()
        waitFor("Your plan moves to Free on 1 February 2027.")
        assertEquals(listOf("free" to false, "free" to true), asked)
    }

    @Test
    fun anOlderServerHasNoPreviewSoThePlanAndItsButtonOnly() {
        page(PlanDownFixtures.pro, PlanPreview.Unsupported) { PlanAsk.Asked(PlanDownFixtures.pendingPro()) }
        waitFor("Request Pro")
        assertFalse(shown("What changes"))
        button("Request Pro").assertIsEnabled().performClick()
        pumpUntil("asked") { paid.isNotEmpty() }
        assertEquals(listOf("pro" to false), asked)
    }

    private var cancelAnswer: PlanCancel = PlanCancel.Done(null)
    private var cancels = 0

    private fun planPage(plan: PlanState, flows: MutableList<FlowStart>) = show {
        EchoV2Theme(darkTheme = false, language = language) {
            PlanPage(
                plan,
                highlight = null,
                onBack = {},
                onOpenKey = {},
                onFlow = { flows += it },
                cancelRequest = { null },
                canPay = true,
                cancelChange = {
                    cancels++
                    cancelAnswer
                }
            )
        }
    }

    @Test
    fun aChangeWaitingToStartIsOnThePlanCardAndNothingElseCanBeAskedUntilThen() {
        planPage(PlanDownFixtures.business(next = PlanNextDto("pro", "Pro", STARTS)), mutableListOf())
        waitFor("Your plan moves to Pro on 1 Feb 2027.")
        assertFalse("the plan does not stop then", shown("Your plan stops on"))
        assertFalse("nothing else can be asked while it waits", shown("Lower plans"))
        assertFalse(shown("Higher plans"))
        assertFalse(shown("Choose Free"))
        // One date style on the card: the waiting line as "Paid until".
        assertTrue(shown("Paid until 1 Feb 2027"))
    }

    @Test
    fun aChangeWaitingOnProLeavesNoUpgradeEither() {
        planPage(PlanDownFixtures.onPro(next = PlanNextDto("free", "Free", STARTS)), mutableListOf())
        waitFor("Your plan moves to Free on 1 Feb 2027.")
        assertFalse(shown("Upgrade to Business"))
        assertFalse(shown("Higher plans"))
        assertFalse(shown("Choose Business"))
    }

    @Test
    fun cancelThisChangeAsksFirstThenSaysItIsCancelled() {
        planPage(PlanDownFixtures.business(next = PlanNextDto("pro", "Pro", STARTS)), mutableListOf())
        waitFor("Cancel this change")
        button("Cancel this change").performClick()
        waitFor("Stay on Business?")
        assertTrue(shown("The change is cancelled and nothing else changes. If you paid for it, write to us and we will refund it."))
        button("Keep the change").performClick()
        compose.waitForIdle()
        assertEquals(0, cancels)
        button("Cancel this change").performClick()
        waitFor("Stay on Business?")
        compose.onAllNodes(hasText("Cancel this change") and hasClickAction()).fetchSemanticsNodes().size.let { assertEquals(2, it) }
        compose.onAllNodes(hasText("Cancel this change") and hasClickAction())[1].performClick()
        waitFor("Change cancelled")
        assertEquals(1, cancels)
    }

    @Test
    fun aChangeThatStartedAlreadyIsSaidSo() {
        cancelAnswer = PlanCancel.Started
        planPage(PlanDownFixtures.business(next = PlanNextDto("pro", "Pro", STARTS)), mutableListOf())
        waitFor("Cancel this change")
        button("Cancel this change").performClick()
        waitFor("Stay on Business?")
        compose.onAllNodes(hasText("Cancel this change") and hasClickAction())[1].performClick()
        waitFor("This change has started already.")
    }

    @Test
    fun aMemberSeesTheWaitingChangeButNoCancel() {
        planPage(PlanDownFixtures.business(role = "member", next = PlanNextDto("pro", "Pro", STARTS)), mutableListOf())
        waitFor("Your plan moves to Pro on 1 Feb 2027.")
        assertFalse(shown("Cancel this change"))
    }

    @Test
    fun theRequestCardSaysWhenTheMoveStartsAndWhenItWasCancelled() {
        val res = com.echoledger.mobile.ui.v2.V2Testing.resources(EchoLanguage.English)
        val waiting = com.echoledger.mobile.ui.v2.settings.requestWords(res, PlanDownFixtures.waitingFree(), "Free", false)
        assertEquals("You move to Free on 1 February 2027", waiting.title)
        assertEquals("Your plan stays as it is until then. Nothing is deleted.", waiting.body)
        val mine = com.echoledger.mobile.ui.v2.settings.requestWords(res, PlanDownFixtures.cancelledPro(), "Pro", false)
        assertEquals("Your move to Pro is cancelled", mine.title)
        assertEquals("You stay on your plan. Nothing is deleted.", mine.body)
        val staff = com.echoledger.mobile.ui.v2.settings.requestWords(
            res,
            PlanDownFixtures.cancelledPro("We moved you to Pro by hand."),
            "Pro",
            false
        )
        assertEquals("We moved you to Pro by hand.", staff.body)
    }

    @Test
    fun anApprovedRequestNamesThePlanItWasApprovedForAsTheServerNamesIt() {
        val res = com.echoledger.mobile.ui.v2.V2Testing.resources(EchoLanguage.English)
        val plan = PlanDownFixtures.onPro()
        val asked = UpgradeRequestDto(id = "r9", plan = "pro", status = "approved")
        val other = asked.copy(approvedPlan = "business")
        fun title(r: UpgradeRequestDto) = com.echoledger.mobile.ui.v2.settings.requestWords(
            res,
            r,
            plan.nameOf(r.plan),
            false,
            approvedName = plan.approvedNameOf(r, plan.nameOf(r.plan))
        ).title
        assertEquals("You're on Pro", title(asked))
        assertEquals("staff approved Business", "You're on Business", title(other))
        assertEquals(
            "You're on Business",
            com.echoledger.mobile.ui.RequestCopy.card(other, "Pro", false, plan.approvedNameOf(other, "Pro")).title
        )
    }

    private fun top(words: String) = compose.onNodeWithText(words).fetchSemanticsNode().boundsInRoot.top

    @Test
    fun planAndUsageListsHigherPlansThenLowerPlans() {
        val flows = mutableListOf<FlowStart>()
        planPage(PlanDownFixtures.onPro(), flows)
        waitFor("Lower plans")
        assertTrue(shown("Higher plans"))
        assertTrue("higher first, then the lower plan", top("Choose Business") < top("Choose Free"))
        compose.onNodeWithText("Choose Free").performClick()
        assertEquals("free", flows.single().planKey)
    }

    @Test
    fun onTheTopPlanTheLowerPlansComeNearestFirst() {
        val flows = mutableListOf<FlowStart>()
        planPage(PlanDownFixtures.business(), flows)
        waitFor("Lower plans")
        assertFalse("Business is the top plan", shown("Higher plans"))
        assertTrue("the nearest lower plan first", top("Choose Pro") < top("Choose Free"))
        compose.onNodeWithText("Choose Pro").performClick()
        assertEquals("pro", flows.single().planKey)
    }

    @Test
    fun aMemberSeesNoChangePlanAtAll() {
        val flows = mutableListOf<FlowStart>()
        planPage(PlanDownFixtures.onPro(role = "member"), flows)
        waitFor("Pro plan")
        assertFalse(shown("Lower plans"))
        assertFalse(shown("Higher plans"))
        assertFalse(shown("Choose Free"))
        assertFalse(shown("Choose Business"))
    }
}
