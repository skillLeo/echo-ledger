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
import com.echoledger.mobile.core.PlanState
import com.echoledger.mobile.data.PlanChangeDto
import com.echoledger.mobile.data.PlanNextDto
import com.echoledger.mobile.data.PlanOfferDto
import com.echoledger.mobile.data.UpgradeRequestDto
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.FlowStart
import com.echoledger.mobile.ui.MainViewModel.PlanPreview
import com.echoledger.mobile.ui.v2.plan.PlanDownFixtures.STARTS
import com.echoledger.mobile.ui.v2.settings.PlanPage
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Lower plans on the phone (contract 2.0.0-ap): Plan & usage lists them under Lower plans (not for a member), the plan
 * card says when a change starts, and Change plan shows what changes before anything is asked: storage over the new
 * plan first, the server's own sentence for older recordings and the box to tick (sent as `confirm_retention`), Move to
 * Free with nothing to pay, and the server's refusals in the screen's language.
 */
class PlanChangePageTest : ScreenTest() {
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
    fun aLowerPlanSaysStorageFirstThenWhatChangesAndAsksOnlyOnceTheBoxIsTicked() {
        page(PlanDownFixtures.pro, PlanPreview.Ready(PlanDownFixtures.toPro())) { PlanAsk.Asked(PlanDownFixtures.pendingPro()) }
        waitFor("Your recordings use 30 GB. Pro has 20 GB. Nothing is deleted.")
        val storage = compose.onNodeWithText("Your recordings use 30 GB", substring = true).fetchSemanticsNode().boundsInRoot.top
        val starts = compose.onNodeWithText("Starts").fetchSemanticsNode().boundsInRoot.top
        assertTrue("the storage sentence comes before What changes", storage < starts)
        listOf(
            "Until then you keep Business.",
            "1 Feb 2027",
            "820 of 600 min",
            "Transcription pauses until the 1st of next month.",
            "Everyone stays. Nobody new can join.",
            "Keep recordings for",
            "Recordings older than 30 days will move to Trash (we tell you 3 days before). Today that is 12 recordings, 1.4 GB.",
            "Pro does not have",
            "Team workspace, Premium engines, Live Translate, AI notes",
            "Rs 2,999",
            "You'll see our bank details on the next screen."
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
        waitFor("Your plan moves to Free on 1 Feb 2027.")
        assertTrue(shown("Your plan stays as it is until then. Nothing is deleted."))
        assertEquals(listOf("free" to false), asked)
        assertTrue("no payment step", paid.isEmpty())
    }

    @Test
    fun someoneWhoMayNotChangeThePlanIsToldWhyAndCannotAsk() {
        page(PlanDownFixtures.pro, PlanPreview.Ready(PlanDownFixtures.toPro(allowed = false))) { PlanAsk.NotAllowed }
        waitFor("Only the workspace's owner or an admin can change its plan.")
        compose.onNodeWithText("I understand that older recordings will move to Trash.").performClick()
        button("Request Pro").assertIsNotEnabled()
    }

    @Test
    fun aChangeAlreadyWaitingIsSaidAndTheButtonStaysOff() {
        page(PlanDownFixtures.pro, PlanPreview.Ready(PlanDownFixtures.toPro(waiting = true))) { PlanAsk.Waiting("free", STARTS) }
        waitFor("Your plan moves to Free on 1 Feb 2027. To change that, write to us.")
        compose.onNodeWithText("I understand that older recordings will move to Trash.").performClick()
        button("Request Pro").assertIsNotEnabled()
    }

    @Test
    fun theServersRefusalsReadInUrdu() {
        language = EchoLanguage.Urdu
        page(PlanDownFixtures.free, PlanPreview.Ready(PlanDownFixtures.toFree())) { PlanAsk.Waiting("pro", STARTS) }
        waitFor("Free پر جائیں")
        button("Free پر جائیں").performClick()
        waitFor("اسے بدلنے کے لیے ہمیں لکھیں۔")
        assertTrue(shown("Pro ہو جائے گا"))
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
        waitFor("Your plan moves to Free on 1 Feb 2027.")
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

    private fun planPage(plan: PlanState, flows: MutableList<FlowStart>) = show {
        EchoV2Theme(darkTheme = false, language = language) {
            PlanPage(plan, highlight = null, onBack = {}, onOpenKey = {}, onFlow = { flows += it }, cancelRequest = { null }, canPay = true)
        }
    }

    @Test
    fun aChangeWaitingToStartIsOnThePlanCardAndNothingElseCanBeAskedUntilThen() {
        planPage(PlanDownFixtures.business(next = PlanNextDto("pro", "Pro", STARTS)), mutableListOf())
        waitFor("Your plan moves to Pro on 1 Feb 2027.")
        assertTrue(shown("To change that, write to us."))
        assertFalse("the plan does not stop then", shown("Your plan stops on"))
        assertFalse(shown("Upgrade to Ultra"))
        assertFalse(shown("Choose Free"))
    }

    @Test
    fun planAndUsageListsHigherPlansThenLowerPlans() {
        val flows = mutableListOf<FlowStart>()
        planPage(PlanDownFixtures.business(), flows)
        waitFor("Lower plans")
        assertTrue(shown("Higher plans"))
        val higher = compose.onNodeWithText("Choose Ultra").fetchSemanticsNode().boundsInRoot.top
        val lowerPro = compose.onNodeWithText("Choose Pro").fetchSemanticsNode().boundsInRoot.top
        val lowerFree = compose.onNodeWithText("Choose Free").fetchSemanticsNode().boundsInRoot.top
        assertTrue("higher first, then the nearest lower plan", higher < lowerPro && lowerPro < lowerFree)
        compose.onNodeWithText("Choose Free").performClick()
        assertEquals("free", flows.single().planKey)
    }

    @Test
    fun aMemberSeesNoChangePlanAtAll() {
        val flows = mutableListOf<FlowStart>()
        planPage(PlanDownFixtures.business(role = "member"), flows)
        waitFor("Business plan")
        assertFalse(shown("Lower plans"))
        assertFalse(shown("Choose Free"))
        assertFalse(shown("Choose Ultra"))
    }
}
