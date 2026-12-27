package com.echoledger.mobile.ui.v2.assist

import com.echoledger.mobile.R

/**
 * The plan's lines on card v2 (V23-10, as the desktop's hint codes): the relay sends codes only (`upgrade_hint`,
 * `notice`, and two `error` codes for a Go deeper the plan refuses), and the card holds the words, in English and Urdu.
 * Each shows as one plain line under the chips for [LINE_MS], never in the middle of an answer and never as a warning
 * (D9); an unknown code shows nothing. A line about the plan offers See plans.
 */
object HintCodes {
    /** How long the line stays, from when it came (the host times it, shown or not). */
    const val LINE_MS = 8_000L

    /** Saving hours (`notice`): sent with the mode change it explains. */
    const val BUDGET_LIGHT = "budget_light"

    /** The month's live minutes are used (`notice`): sent just before captions only. */
    const val LIVE_MINUTES_USED = "live_minutes_used"

    /** Errors that are the plan's answer to a Go deeper (PROTOCOL.md): a line, not a problem. */
    private val PLAN_ERRORS = setOf("deeper_used_up", "deeper_unavailable_in_grace")

    fun isPlanLine(errorCode: String): Boolean = errorCode in PLAN_ERRORS

    /** The words of [hint], or null for a code this app doesn't know (it shows nothing). */
    fun words(hint: CardHint): Int? = when (hint.code) {
        "tier_locked" -> when (hint.feature) {
            null -> if (hint.tier == "best") R.string.cv2_hint_best_locked else R.string.cv2_hint_standard_locked
            "screen_help" -> R.string.cv2_hint_screen_help_locked
            "project_folder" -> R.string.cv2_hint_project_locked
            else -> null
        }

        "deeper_used_up" -> R.string.cv2_hint_deeper_used_up

        "deeper_unavailable_in_grace" -> R.string.cv2_hint_deeper_grace

        BUDGET_LIGHT -> R.string.cv2_hint_budget_light

        LIVE_MINUTES_USED -> R.string.cv2_hint_live_minutes_used

        else -> null
    }

    /** The line is about what a bigger plan gives: it offers See plans. Saving hours and the grace need nothing. */
    fun seePlans(hint: CardHint): Boolean = hint.code in setOf("tier_locked", "deeper_used_up", LIVE_MINUTES_USED)

    /**
     * The upgrade line for Go deeper (the owner's plan CA-A10, 7.8) also offers Keep fast answers, which puts it away:
     * "Go deeper uses the Best model, which comes with Business. [See plans] [Keep fast answers]".
     */
    fun keepFast(hint: CardHint): Boolean = hint.code == "tier_locked" && hint.feature == null

    /**
     * The line says what a mode change also says (a V23-21 relay sends both): the mode's own note stays away while the
     * line is on the card. Saving hours' change is covered for good ([AssistCard]); the captions-only note comes once
     * the minutes line has gone, so the card still says why suggestions stopped.
     */
    fun coversModeChange(hint: CardHint?): Boolean = hint?.code == BUDGET_LIGHT || hint?.code == LIVE_MINUTES_USED

    /** A screen help error's line (V23-28): its words, whether it offers See plans, and whether it hides Look at screen. */
    data class ScreenLine(val words: Int, val plans: Boolean = false, val hide: Boolean = false, val hideAll: Boolean = false)

    /**
     * The card's plan line says screen help's error [code] already: the relay's `upgrade_hint` came before it
     * (PROTOCOL.md 1.10.1), screen help's for a plan without it, or one without a feature for a Go deeper on Free.
     */
    fun planLineSays(code: String?, hint: CardHint?): Boolean = hint?.code == "tier_locked" &&
        when (code) {
            "screen_help_not_in_plan" -> hint.feature == "screen_help"
            "deeper_locked" -> hint.feature == null
            else -> false
        }

    /**
     * Screen help's errors as the desktop's SCREEN_CODES say them (hintCodes.ts), plus the phone's own: no answer in
     * time. A code this app doesn't know says screen help couldn't answer.
     */
    fun screenLine(code: String): ScreenLine = when (code) {
        "screen_help_limit" -> ScreenLine(R.string.sh_code_limit, plans = true)

        "screen_help_not_in_plan", "tier_locked" -> ScreenLine(R.string.sh_code_not_in_plan, plans = true)

        "deeper_locked" -> ScreenLine(R.string.sh_code_deeper_locked, plans = true)

        "deeper_used_up" -> ScreenLine(R.string.sh_code_deeper_used_up)

        "deeper_unavailable_in_grace" -> ScreenLine(R.string.sh_code_deeper_grace)

        "frame_invalid" -> ScreenLine(R.string.sh_code_frame_invalid)

        "frame_skipped" -> ScreenLine(R.string.sh_code_frame_skipped)

        "nothing_to_answer" -> ScreenLine(R.string.sh_code_nothing)

        // No picture is taken on this token: Look at screen goes, a question alone still works.
        "screen_help_unavailable" -> ScreenLine(R.string.sh_code_unavailable, hide = true)

        "bad_message" -> ScreenLine(R.string.sh_code_unavailable, hide = true, hideAll = true)

        "screen_http_unavailable" -> ScreenLine(R.string.sh_code_http, hide = true, hideAll = true)

        "rate_limited" -> ScreenLine(R.string.sh_busy)

        "model_declined" -> ScreenLine(R.string.sh_code_declined)

        "turned_off" -> ScreenLine(R.string.sh_code_paused)

        "screen_no_answer" -> ScreenLine(R.string.sh_no_answer)

        else -> ScreenLine(R.string.sh_code_other)
    }

    /** Every screen help code the card has its own words for (the catalogue the tests check in both languages). */
    val SCREEN_CODES: List<String> = listOf(
        "screen_help_limit", "screen_help_not_in_plan", "tier_locked", "deeper_locked", "deeper_used_up", "deeper_unavailable_in_grace",
        "frame_invalid", "frame_skipped", "nothing_to_answer", "screen_help_unavailable", "bad_message", "screen_http_unavailable",
        "rate_limited", "model_declined", "turned_off", "screen_no_answer"
    )

    /** Every line the card knows, one of each (the catalogue the tests check in both languages). */
    val ALL: List<CardHint> = listOf(
        CardHint("tier_locked", tier = "standard"),
        CardHint("tier_locked", tier = "best"),
        CardHint("tier_locked", tier = "standard", feature = "screen_help"),
        CardHint("tier_locked", tier = "standard", feature = "project_folder"),
        CardHint("deeper_used_up", tier = "standard"),
        CardHint("deeper_unavailable_in_grace"),
        CardHint("budget_light"),
        CardHint("live_minutes_used")
    )
}
