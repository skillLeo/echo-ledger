package com.echoledger.mobile.overlay

import android.content.res.Resources
import com.echoledger.mobile.R
import com.echoledger.mobile.core.PlanState
import com.echoledger.mobile.data.PlanOfferDto
import com.echoledger.mobile.net.CaptionTokens

/**
 * What the caption panel says in place of captions the server refused. Refused for the plan (API 2.0.0-ch), it names
 * the plan that has live captions, as the server's plans name it, and offers See plans; that line and captions only
 * unavailable for now are calm. [words] is the app's language.
 */
object CaptionRefusal {
    fun feed(feed: CaptionFeed, refused: CaptionTokens.Outcome.Refused, words: Resources, offers: List<PlanOfferDto>): CaptionFeed {
        if (refused.why != CaptionTokens.Why.NOT_IN_PLAN) {
            return feed.noticed(words.getString(CaptionTokens.words(refused.why)), calm = refused.why == CaptionTokens.Why.UNAVAILABLE)
        }
        val plan = CaptionTokens.planKey(refused.lowestPlan)
        val line = plan?.let { words.getString(R.string.v2_cap_notice_plan, planName(it, offers)) }
            ?: words.getString(R.string.v2_cap_notice_not_in_plan)
        return feed.noticed(line, calm = true, seePlans = SeePlans(plan))
    }

    /** The plan [key] as people read it: its name among the server's plans, else the key capitalised ("pro" → "Pro"). */
    fun planName(key: String, offers: List<PlanOfferDto>): String =
        offers.firstOrNull { it.key == key }?.name?.trim()?.ifBlank { null } ?: PlanState.planName(key)
}
