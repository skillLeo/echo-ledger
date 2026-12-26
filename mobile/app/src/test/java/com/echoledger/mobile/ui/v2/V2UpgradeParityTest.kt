package com.echoledger.mobile.ui.v2

import android.content.ClipboardManager
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performSemanticsAction
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.text.TextLayoutResult
import com.echoledger.mobile.core.PlanState
import com.echoledger.mobile.data.ApiJson
import com.echoledger.mobile.data.FeatureDto
import com.echoledger.mobile.data.PaymentAccountDto
import com.echoledger.mobile.data.PaymentDto
import com.echoledger.mobile.data.PlanOfferDto
import com.echoledger.mobile.data.ProofDto
import com.echoledger.mobile.data.TimelineStepDto
import com.echoledger.mobile.data.UpgradeRequestDto
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.FlowStep
import com.echoledger.mobile.ui.v2.components.EchoToastHost
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.plan.V2UpgradeFlow
import com.echoledger.mobile.ui.v2.plan.payShareText
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import java.util.Locale
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.annotation.GraphicsMode

/**
 * Upgrading in the new design does what classic's flow does (parity.csv PH-OTH-041): the plans above yours with their
 * prices and lines, a promo code (and one for another plan), the request; payment details each copyable; the receipt
 * with its transaction ID; the status with its timeline; Cancel request after asking; a 100 % code; and Urdu.
 */
class V2UpgradeParityTest : ScreenTest() {
    private val free = PlanState(
        name = "Free",
        key = "free",
        features = mapOf(
            "views" to FeatureDto(false, "Roman Urdu and English views", cost = "paid", lowestPlan = "pro"),
            "live_translate" to FeatureDto(false, "Live Translate", cost = "paid", lowestPlan = "business")
        ),
        offers = listOf(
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
                limits = mapOf("monthly_minutes" to 900, "seats" to 10),
                pricePkr = 12499,
                priceText = "Rs 12,499 a month"
            )
        )
    )

    /** The bank account as a server from before 2.0.0-bw sends it (no `method`). */
    private val bank =
        PaymentAccountDto("Example Bank", "Main Branch (0001)", "EXAMPLE PRIVATE LIMITED", "0123456789", "PK00XXXX0000000123456789")
    private val jazzCash = PaymentAccountDto("JazzCash", null, "EXAMPLE PRIVATE LIMITED", "03001234567", null, PaymentAccountDto.JAZZCASH)

    private fun request(
        stage: String,
        proofs: List<ProofDto> = emptyList(),
        paidAt: String? = null,
        accounts: List<PaymentAccountDto> = listOf(bank)
    ) = UpgradeRequestDto(
        id = "01JREQ",
        plan = "pro",
        status = if (stage == "approved") "approved" else "pending",
        amountDue = "Rs 2,999",
        amountDuePkr = 2999,
        referenceCode = "EL-7K2Q9M",
        createdAt = "2026-11-09T10:10:00Z",
        payment = PaymentDto(
            stage = stage,
            accounts = accounts,
            reviewHours = "We check receipts every day.",
            paidAt = paidAt,
            reference = paidAt?.let { "FT26313ABC7781" },
            proofs = proofs
        ),
        timeline = listOfNotNull(TimelineStepDto("requested", "2026-11-09T10:10:00Z"), paidAt?.let { TimelineStepDto("receipt_sent", it) })
    )

    private fun json(r: UpgradeRequestDto) = ApiJson.encodeToString(UpgradeRequestDto.serializer(), r)

    private var dismissed = 0

    private fun open(
        latest: UpgradeRequestDto? = null,
        startAt: FlowStep? = null,
        language: EchoLanguage = EchoLanguage.English,
        role: String? = null,
        canPay: Boolean = true
    ) {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        server.on(
            "GET",
            "/api/upgrade-requests/latest",
            latest?.let { FakeServer.json(200, json(it)) } ?: FakeServer.json(404, """{"code":"not_found"}""")
        )
        vm.updateSettings { it.copy(plan = free.copy(upgrade = latest, role = role, workspace = "Bilal Traders")) }
        pumpUntil("the plan") { runBlocking { app.graph.settings.current().plan.key == "free" } }
        show {
            EchoV2Theme(darkTheme = false, language = language) {
                val toasts = rememberEchoToastState()
                CompositionLocalProvider(LocalEchoToasts provides toasts) {
                    androidx.compose.foundation.layout.Box {
                        V2UpgradeFlow(
                            vm,
                            "pro",
                            "Roman Urdu and English views",
                            startAt,
                            given = free.copy(role = role, workspace = "Bilal Traders"),
                            canPay = canPay
                        ) { dismissed++ }
                        EchoToastHost(toasts)
                    }
                }
            }
        }
    }

    private fun seen(words: String) = compose.onAllNodesWithText(words, substring = true).fetchSemanticsNodes().isNotEmpty()

    private fun await(words: String) = pumpUntil("\"$words\"") { seen(words) }

    private fun press(words: String) {
        val node = compose.onAllNodes((hasText(words) or hasContentDescription(words)) and hasClickAction()).onFirst()
        runCatching { node.performScrollTo() }
        node.performClick()
        compose.waitForIdle()
    }

    private fun clipboard() = app.getSystemService(ClipboardManager::class.java).primaryClip?.getItemAt(0)?.text?.toString()

    @Test
    fun thePlansAboveYoursAPromoCodeAndTheRequestGoToTheServer() {
        open()
        await("Roman Urdu and English views is in Pro. You're on Free.")
        assertTrue(seen("Rs 2,999 a month") && seen("Rs 12,499 a month"))
        assertTrue(seen("Everything in Pro, plus:"))
        assertTrue(seen("900 transcription minutes a month") && seen("A team of up to 10 people") && seen("Live Translate"))
        server.on(
            "POST",
            "/api/promo-codes/check",
            FakeServer.json(
                200,
                """{"code":"SAVE50","plan":"pro","plan_name":"Pro","percent":50,"final_price":"Rs 1,500 / month","free":false,"months":1}"""
            )
        )
        server.on("POST", "/api/upgrade-requests", FakeServer.json(201, json(request("awaiting_payment"))))
        press("Promo code")
        compose.onAllNodes(hasText("Promo code") and hasSetTextAction()).onFirst().performTextInput("save50")
        press("Apply")
        await("SAVE50: 50% off Pro for 1 month")
        assertTrue(seen("Rs 1,500"))
        press("Request Pro")
        pumpUntil("requested") { server.requestsTo("POST", "/api/upgrade-requests").isNotEmpty() }
        val body = Json.parseToJsonElement(server.requestsTo("POST", "/api/upgrade-requests").last().bodyText()).jsonObject
        assertEquals("pro", body["plan"]!!.jsonPrimitive.content)
        assertEquals("SAVE50", body["promo_code"]!!.jsonPrimitive.content)
        // The next step is paying.
        await("EXAMPLE PRIVATE LIMITED")
    }

    @Test
    fun aCodeForAnotherPlanMovesTheChoiceToThatPlan() {
        open()
        server.on("POST", "/api/promo-codes/check") { req ->
            if (req.bodyText().contains("\"plan\":\"business\"")) {
                FakeServer.json(
                    200,
                    """{"code":"TEAM20","plan":"business","plan_name":"Business","percent":20,"final_price":"Rs 9,999 / month","months":3}"""
                )
            } else {
                FakeServer.json(422, """{"message":"This code is for Business.","code":"promo_other_plan","plan":"business"}""")
            }
        }
        press("Promo code")
        compose.onAllNodes(hasText("Promo code") and hasSetTextAction()).onFirst().performTextInput("TEAM20")
        press("Apply")
        await("TEAM20: 20% off Business for 3 months")
        assertTrue(seen("Request Business"))
    }

    @Test
    fun aHundredPercentCodeSwitchesThePlanOnAtOnce() {
        open()
        server.on(
            "POST",
            "/api/promo-codes/check",
            FakeServer.json(
                200,
                """{"code":"GIFT100","plan":"pro","plan_name":"Pro","percent":100,"final_price":"Rs 0 / month","free":true,"months":1}"""
            )
        )
        server.on(
            "POST",
            "/api/upgrade-requests",
            FakeServer.json(
                201,
                """{"id":"01JG","plan":"pro","status":"approved","approved_plan":"pro","approved_until":"2026-12-09T00:00:00Z","created_at":"2026-11-09T10:00:00Z"}"""
            )
        )
        press("Promo code")
        compose.onAllNodes(hasText("Promo code") and hasSetTextAction()).onFirst().performTextInput("GIFT100")
        press("Apply")
        await("Switch on Pro")
        press("Switch on Pro")
        await("You're on Pro")
        press("Done")
        assertEquals(1, dismissed)
    }

    @Test
    fun everyPaymentDetailCopiesAndTheNextStepIsTheReceipt() {
        open(request("awaiting_payment"), FlowStep.Pay)
        await("EXAMPLE PRIVATE LIMITED")
        assertTrue(seen("PK00 XXXX 0000 0001 2345 6789"))
        press("Copy IBAN")
        assertEquals("PK00XXXX0000000123456789", clipboard())
        await("IBAN copied")
        press("Copy Amount")
        assertEquals("2999", clipboard())
        press("Copy Reference")
        assertEquals("EL-7K2Q9M", clipboard())
        press("Add payment receipt")
        await("A screenshot or PDF of your receipt.")
    }

    @Test
    fun aJazzCashAccountAloneIsItsNameAndNumberWithItsOwnLines() {
        open(request("awaiting_payment", accounts = listOf(jazzCash.copy(title = "AYESHA KHAN"))), FlowStep.Pay)
        await("0300 1234567")
        assertTrue(seen("Pay to") && seen("Account name") && seen("JazzCash number"))
        listOf("Pay by JazzCash", "IBAN", "Account title", "Account number", "Pay from any bank app", "Your bank app").forEach {
            assertFalse(it, seen(it))
        }
        assertTrue(seen("Send to this JazzCash number from JazzCash or any app that sends to JazzCash."))
        val nameCheck = "Your app shows the account name before you confirm. It should say AYESHA KHAN. If it doesn't, stop and contact us."
        assertTrue(seen(nameCheck))
        press("Copy JazzCash number")
        assertEquals("03001234567", clipboard())
        press("Copy Account name")
        assertEquals("AYESHA KHAN", clipboard())
    }

    @Test
    fun aBankAndJazzCashEachSayHowTheyArePaid() {
        open(request("awaiting_payment", accounts = listOf(bank.copy(method = PaymentAccountDto.BANK), jazzCash)), FlowStep.Pay)
        await("Pay by bank transfer")
        assertTrue(seen("Pay by JazzCash") && !seen("Pay to"))
        assertTrue(seen("PK00 XXXX 0000 0001 2345 6789") && seen("0300 1234567"))
        assertTrue(seen("Pay from any bank app, JazzCash, Easypaisa, NayaPay or SadaPay."))
        assertTrue(seen("Your bank app shows the account title before you confirm. It should say EXAMPLE PRIVATE LIMITED."))
        // The same name on both is checked once.
        assertFalse(seen("Your app shows the account name"))
        press("Copy JazzCash number")
        assertEquals("03001234567", clipboard())
        press("Copy IBAN")
        assertEquals("PK00XXXX0000000123456789", clipboard())
    }

    @Test
    fun shareDetailsListsEveryAccountWithItsOwnLabels() {
        val both = request("awaiting_payment", accounts = listOf(bank, jazzCash))
        assertEquals(
            """
            Pay for EchoLedger Pro
            Amount: Rs 2,999
            Pay by bank transfer
            Account title: EXAMPLE PRIVATE LIMITED
            IBAN: PK00XXXX0000000123456789
            Account number: 0123456789
            Bank: Example Bank
            Pay by JazzCash
            Account name: EXAMPLE PRIVATE LIMITED
            JazzCash number: 03001234567
            Reference: EL-7K2Q9M
            """.trimIndent(),
            payShareText(app.resources, both, "Pro")
        )
        // The bank alone, as an older server sends it: as before.
        assertEquals(
            """
            Pay for EchoLedger Pro
            Amount: Rs 2,999
            Account title: EXAMPLE PRIVATE LIMITED
            IBAN: PK00XXXX0000000123456789
            Account number: 0123456789
            Bank: Example Bank
            Reference: EL-7K2Q9M
            """.trimIndent(),
            payShareText(app.resources, request("awaiting_payment"), "Pro")
        )
        assertEquals(
            """
            Pay for EchoLedger Pro
            Amount: Rs 2,999
            Account name: EXAMPLE PRIVATE LIMITED
            JazzCash number: 03001234567
            Reference: EL-7K2Q9M
            """.trimIndent(),
            payShareText(app.resources, request("awaiting_payment", accounts = listOf(jazzCash)), "Pro")
        )
    }

    @Test
    fun inUrduBothAccountsSayHowTheyArePaid() {
        open(request("awaiting_payment", accounts = listOf(bank, jazzCash)), FlowStep.Pay, EchoLanguage.Urdu)
        await("بینک ٹرانسفر سے ادائیگی")
        assertTrue(seen("JazzCash سے ادائیگی"))
        assertTrue(seen("اکاؤنٹ کا نام") && seen("JazzCash نمبر"))
    }

    /** Where [part] of the first text holding [whole] starts, as drawn (its left edge). */
    private fun leftOf(whole: String, part: String): Float {
        val layouts = mutableListOf<TextLayoutResult>()
        compose.onAllNodesWithText(whole, substring = true, useUnmergedTree = true).onFirst()
            .performSemanticsAction(SemanticsActions.GetTextLayoutResult) { it(layouts) }
        val layout = layouts.single()
        return layout.getBoundingBox(layout.layoutInput.text.text.indexOf(part)).left
    }

    /**
     * BW-77: a number on its own has no letter to set its direction, so a phone set to Urdu would draw its groups the
     * other way round ("1234567 0300"); on the Urdu screens they stay in order.
     */
    @Test
    @GraphicsMode(GraphicsMode.Mode.NATIVE)
    fun inUrduANumberKeepsItsGroupsInOrder() {
        val was = Locale.getDefault()
        Locale.setDefault(Locale.forLanguageTag("ur-PK"))
        try {
            val spaced = bank.copy(accountNumber = "0123 4567 8901", method = PaymentAccountDto.BANK)
            open(request("awaiting_payment", accounts = listOf(spaced, jazzCash)), FlowStep.Pay, EchoLanguage.Urdu)
            await("0300 1234567")
            assertTrue("0300 before 1234567", leftOf("0300 1234567", "0300") < leftOf("0300 1234567", "1234567"))
            assertTrue("0123 before 8901", leftOf("0123 4567 8901", "0123") < leftOf("0123 4567 8901", "8901"))
            assertTrue("PK00 before 6789", leftOf("PK00 XXXX", "PK00") < leftOf("PK00 XXXX", "6789"))
            // What Copy copies has no marks.
            press("\u200FJazzCash نمبر کاپی کریں")
            assertEquals("03001234567", clipboard())
        } finally {
            Locale.setDefault(was)
        }
    }

    @Test
    fun theReceiptGoesWithItsTransactionId() {
        val r = request("awaiting_payment", proofs = listOf(ProofDto("01JP1", "image", "image/webp", "Screenshot", 182_000)))
        open(r, FlowStep.Receipt)
        server.on(
            "POST",
            "/api/upgrade-requests/01JREQ/paid",
            FakeServer.json(200, json(request("in_review", paidAt = "2026-11-09T11:42:00Z")))
        )
        await("Transaction ID (optional)")
        compose.onAllNodes(hasText("Transaction ID (optional)") and hasSetTextAction()).onFirst().performTextInput("FT26313ABC7781")
        assertTrue(compose.onAllNodes(hasContentDescription("Remove receipt 1") and hasClickAction()).fetchSemanticsNodes().isNotEmpty())
        compose.onAllNodes(hasText("Send receipt") and hasClickAction()).onFirst().performClick()
        pumpUntil("sent") { server.requestsTo("POST", "/api/upgrade-requests/01JREQ/paid").isNotEmpty() }
        assertTrue(server.requestsTo("POST", "/api/upgrade-requests/01JREQ/paid").first().bodyText().contains("FT26313ABC7781"))
        await("Checking your payment")
    }

    @Test
    fun theStatusShowsItsTimelineAndCancelAsksFirst() {
        val r = request("in_review", proofs = listOf(ProofDto("01JP1", "image", locked = true)), paidAt = "2026-11-09T11:42:00Z")
        open(r, FlowStep.Status)
        server.on(
            "POST",
            "/api/upgrade-requests/01JREQ/cancel",
            FakeServer.json(200, json(r.copy(status = "cancelled", payment = r.payment!!.copy(stage = "cancelled"))))
        )
        await("Checking your payment")
        assertTrue(seen("In review") && seen("We check receipts every day."))
        assertTrue(compose.onAllNodes(hasContentDescription("Receipt sent, done", substring = true)).fetchSemanticsNodes().isNotEmpty())
        assertTrue(compose.onAllNodes(hasContentDescription("Checked by our team, current")).fetchSemanticsNodes().isNotEmpty())
        assertTrue(seen("FT26313ABC7781"))
        press("Cancel request")
        await("Cancel this request?")
        assertTrue(server.requestsTo("POST", "/api/upgrade-requests/01JREQ/cancel").isEmpty())
        compose.onAllNodes(hasText("Cancel request") and hasClickAction())[1].performClick()
        pumpUntil("cancelled") { server.requestsTo("POST", "/api/upgrade-requests/01JREQ/cancel").isNotEmpty() }
        await("Request cancelled")
        assertTrue(seen("Request again"))
    }

    @Test
    fun inUrduTheFlowIsInUrdu() {
        open(request("awaiting_payment"), FlowStep.Status, EchoLanguage.Urdu)
        await("ادائیگی کا انتظار")
        assertTrue(seen("درخواست منسوخ کریں"))
        assertTrue(seen("ادائیگی کی تفصیلات"))
    }

    /** Plans without a price or anything to buy, and nothing asked of the server's payments. */
    private fun nothingToBuy() {
        await("Pro")
        assertTrue(seen("Business") && seen("900 transcription minutes a month"))
        listOf("Rs 2,999", "Rs 12,499", "Request Pro", "Promo code").forEach { assertTrue(it, !seen(it)) }
        assertTrue(server.requestsTo("GET", "/api/upgrade-requests/latest").isEmpty())
    }

    @Test
    fun theGooglePlayBuildShowsThePlansWithoutPrices() {
        open(canPay = false)
        await("Your plan is managed outside this app.")
        nothingToBuy()
    }

    @Test
    fun aTeamMemberSeesThePlansWithoutPricesAndWhoManagesThem() {
        open(role = "member")
        await("Bilal Traders is on Free. Its owner manages the plan.")
        nothingToBuy()
    }

    @Test
    fun aViewerSeesThePlansWithoutPricesToo() {
        open(role = "viewer")
        await("Bilal Traders is on Free. Its owner manages the plan.")
        nothingToBuy()
    }
}
