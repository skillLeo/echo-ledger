package com.echoledger.mobile.ui.v2.settings

import android.content.res.Resources
import androidx.annotation.StringRes
import com.echoledger.mobile.R
import com.echoledger.mobile.core.SettingsIndex

/**
 * A Help answer search finds beside the settings (the computer's help articles): its words and the setting it opens
 * (paying and receipts open Plan & usage, where Upgrade and Add receipt are).
 */
data class HelpAnswer(val id: String, @StringRes val question: Int, @StringRes val answer: Int, val opens: String, val keywords: String)

/** One Help result: the question and its answer's first sentence in the screen's language, and the setting a tap opens. */
data class HelpHit(val answer: HelpAnswer, val question: String, val line: String, val item: SettingsIndex.Item)

/** Settings search's Help answers ("How do I pay…"), as the computer's search has them apart from the settings. */
object SettingsHelp {
    val answers: List<HelpAnswer> = listOf(
        HelpAnswer(
            "help.article.pay",
            R.string.v2_set_help_q_pay,
            R.string.v2_set_help_a_pay,
            "plan.usage",
            "how do i pay for pro or business upgrade buy bank transfer price khareedna"
        ),
        HelpAnswer(
            "help.article.approval_time",
            R.string.v2_set_help_q_approval,
            R.string.v2_set_help_a_approval,
            "plan.usage",
            "how long does approval take approved wait receipt check request"
        ),
        HelpAnswer(
            "help.article.receipt",
            R.string.v2_set_help_q_receipt,
            R.string.v2_set_help_a_receipt,
            "plan.usage",
            "how do i send my payment screenshot receipt proof add"
        ),
        HelpAnswer(
            "help.article.free_key",
            R.string.v2_set_help_q_key,
            R.string.v2_set_help_a_key,
            "key.groq",
            "when do transcripts use my own groq key transcription free plan"
        ),
        HelpAnswer(
            "help.article.minutes_reset",
            R.string.v2_set_help_q_minutes,
            R.string.v2_set_help_a_minutes,
            "plan.usage",
            "when do my minutes reset month carry over left"
        ),
        HelpAnswer(
            "help.article.dark_mode",
            R.string.v2_set_help_q_dark,
            R.string.v2_set_help_a_dark,
            "appearance.theme",
            "how do i turn on dark mode theme night black andhera"
        ),
        HelpAnswer(
            "help.article.delete",
            R.string.v2_set_help_q_delete,
            R.string.v2_set_help_a_delete,
            "account.delete",
            "how do i delete my account close erase remove"
        )
    )

    /** An answer's first sentence, the result's second line (the computer's firstSentence), in English or Urdu. */
    fun firstSentence(text: String): String = Regex("^.*?[.?!۔؟](?=\\s|$)").find(text.trim())?.value ?: text.trim()

    /**
     * The answers matching [query], in the list's order: each word of it starts a word of the answer's search words
     * (English and Roman Urdu), or the question in the screen's language contains the query (Urdu). Only those whose
     * setting is in [shown] (a tap opens it).
     */
    fun search(res: Resources, query: String, shown: Map<String, SettingsIndex.Item>): List<HelpHit> {
        val q = query.trim()
        if (q.isEmpty()) return emptyList()
        val typed = q.lowercase().split(Regex("\\s+")).filter { it.isNotBlank() }
        return answers.mapNotNull { a ->
            val item = shown[a.opens] ?: return@mapNotNull null
            val question = res.getString(a.question)
            val words = a.keywords.split(' ')
            val found = typed.all { w -> words.any { it.startsWith(w) } } || question.contains(q, ignoreCase = true)
            if (found) HelpHit(a, question, firstSentence(res.getString(a.answer)), item) else null
        }
    }
}
