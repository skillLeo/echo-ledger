package com.echoledger.mobile.assist

/**
 * Where a practice starts (as the desktop's): Get ready's [question] n first ("Practice this": its place among the
 * questions that have words, as the page lists them), or the chosen [questions] only, in order ("Practice these again").
 * None: from the beginning.
 */
data class PracticeFrom(val question: Int? = null, val questions: List<PracticeQuestion>? = null) {
    override fun toString(): String = "PracticeFrom(question $question, ${questions?.size} chosen)"
}

/** A question a practice asks, with its prepared answer (may be empty) and its type (`prepared`, `likely`…). */
data class PracticeQuestion(val q: String, val answer: String = "", val type: String = "likely") {
    override fun toString(): String = "PracticeQuestion(<${q.length} chars>, $type)"
}
