package com.echoledger.mobile.ui.v2.assist

import com.echoledger.mobile.R

/**
 * The plan's lines on card v2 (V23-10, as the desktop's hint codes): the relay sends codes only (`upgrade_hint`,
 * `notice`, and two `error` codes for a Go deeper the plan refuses), and the card holds the words, in English and Urdu.
 * Each shows as one plain line under the chips for [LINE_MS], never in the middle of an answer and never as a warning
 * (D9); an unknown code shows nothing. A line about the plan offers See plans.
 */
object HintCodes {
    /** How long the line stays. */
    const val LINE_MS = 8_000L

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

        "budget_light" -> R.string.cv2_hint_budget_light

        "live_minutes_used" -> R.string.cv2_hint_live_minutes_used

        else -> null
    }

    /** The line is about what a bigger plan gives: it offers See plans. Saving hours and the grace need nothing. */
    fun seePlans(hint: CardHint): Boolean = hint.code in setOf("tier_locked", "deeper_used_up", "live_minutes_used")

    /** The line says what a mode change also says (a V23-21 relay sends both): the mode's own note stays away. */
    fun coversModeChange(hint: CardHint?): Boolean = hint?.code == "budget_light" || hint?.code == "live_minutes_used"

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
