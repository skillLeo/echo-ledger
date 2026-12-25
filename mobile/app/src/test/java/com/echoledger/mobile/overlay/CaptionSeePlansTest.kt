package com.echoledger.mobile.overlay

import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.unit.dp
import com.echoledger.mobile.R
import com.echoledger.mobile.data.CaptionStyle
import com.echoledger.mobile.data.PlanOfferDto
import com.echoledger.mobile.net.CaptionTokens
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.ui.v2.V2Testing
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Live captions refused for the plan (API 2.0.0-ch): the caption panel names the plan that has them and offers See
 * plans, which opens nothing until it is tapped; any other line drops it.
 */
class CaptionSeePlansTest : ScreenTest() {
    private val en = V2Testing.resources(EchoLanguage.English)
    private val ur = V2Testing.resources(EchoLanguage.Urdu)
    private val offers = listOf(PlanOfferDto("free", "Free"), PlanOfferDto("pro", "Pro Plus"))

    private fun refused(why: CaptionTokens.Why, plan: String? = null) = CaptionTokens.Outcome.Refused(why, "01JSESSION", plan)

    @Test
    fun `a refusal for the plan names the plan that has live captions and offers it, calmly, in English and Urdu`() {
        val feed = CaptionRefusal.feed(CaptionFeed(), refused(CaptionTokens.Why.NOT_IN_PLAN, "pro"), en, offers)
        assertEquals("Live captions are in the Pro Plus plan.", feed.notice)
        assertTrue(feed.calm)
        assertEquals(SeePlans("pro"), feed.seePlans)
        // A plan the server's list doesn't have is its key as a name.
        val business = CaptionRefusal.feed(CaptionFeed(), refused(CaptionTokens.Why.NOT_IN_PLAN, "business"), en, offers)
        assertEquals("Live captions are in the Business plan.", business.notice)
        val urdu = CaptionRefusal.feed(CaptionFeed(), refused(CaptionTokens.Why.NOT_IN_PLAN, "pro"), ur, offers)
        assertEquals("لائیو کیپشنز Pro Plus پلان میں شامل ہیں۔", urdu.notice)
        // No plan named: says so, and See plans opens Plan itself.
        val none = CaptionRefusal.feed(CaptionFeed(), refused(CaptionTokens.Why.NOT_IN_PLAN), en, offers)
        assertEquals("Live captions aren't in your plan.", none.notice)
        assertEquals(SeePlans(null), none.seePlans)
        val urduNone = CaptionRefusal.feed(CaptionFeed(), refused(CaptionTokens.Why.NOT_IN_PLAN), ur, offers)
        assertEquals("لائیو کیپشنز آپ کے پلان میں شامل نہیں ہیں۔", urduNone.notice)
        assertEquals("پلان دیکھیں", ur.getString(R.string.v2_cap_see_plans))
    }

    @Test
    fun `other refusals and any later line never offer a plan`() {
        val offered = CaptionRefusal.feed(CaptionFeed(), refused(CaptionTokens.Why.NOT_IN_PLAN, "pro"), en, offers)
        val budget = CaptionRefusal.feed(offered, refused(CaptionTokens.Why.BUDGET), en, offers)
        assertEquals(en.getString(R.string.v2_cap_notice_budget), budget.notice)
        assertNull(budget.seePlans)
        val unavailable = CaptionRefusal.feed(offered, refused(CaptionTokens.Why.UNAVAILABLE), en, offers)
        assertTrue(unavailable.calm)
        assertNull(unavailable.seePlans)
        assertNull(offered.noticed(en.getString(R.string.v2_cap_notice_starting), calm = true).seePlans)
        assertNull(offered.noticed(null, calm = false).seePlans)
    }

    @Test
    fun `See plans shows beside the refusal and opens the plan only when tapped`() {
        val asked = mutableListOf<String?>()
        val first = CaptionRefusal.feed(CaptionFeed(), refused(CaptionTokens.Why.NOT_IN_PLAN, "pro"), en, offers)
        var feed by mutableStateOf(first)
        show { CaptionPanelBody(feed, "EN", CaptionStyle(), 300.dp, false, { _, _ -> }, {}, {}, onSeePlans = { asked += it }) }
        compose.onNodeWithText("Live captions are in the Pro Plus plan.").assertExists()
        assertTrue("nothing opens by itself", asked.isEmpty())
        compose.onNodeWithText("See plans").performClick()
        compose.waitForIdle()
        assertEquals(listOf<String?>("pro"), asked)
        // The next line (captions reconnecting, or live again) has no See plans.
        feed = feed.noticed(en.getString(R.string.v2_cap_notice_connecting), calm = true)
        compose.waitForIdle()
        compose.onAllNodesWithText("See plans").assertCountEquals(0)
    }
}
