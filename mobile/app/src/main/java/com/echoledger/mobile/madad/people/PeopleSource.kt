package com.echoledger.mobile.madad.people

import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.net.ApiException
import com.echoledger.mobile.net.NotPairedException
import java.io.IOException

/** Where the pages read and what they say about a fact. */
interface PeopleSource {
    suspend fun people(): PeopleAnswer

    suspend fun person(id: String): PersonAnswer

    /** [text]: what our user typed as the right value, with [Verdict.Fix] only. */
    suspend fun answer(fact: String, verdict: Verdict, text: String? = null)
}

/** The server. Every answer is asked for new and kept nowhere. */
class ServerPeople(private val api: suspend () -> ApiClient?) : PeopleSource {
    override suspend fun people(): PeopleAnswer = client().people()

    override suspend fun person(id: String): PersonAnswer = client().person(id)

    override suspend fun answer(fact: String, verdict: Verdict, text: String?) = client().answerFact(fact, verdict.wire, text)

    private suspend fun client() = api() ?: throw NotPairedException()
}

/** Why something did not work. The page says it in its own words: a server's words could repeat what was typed. */
enum class Trouble {
    Offline,
    Failed,
    Gone,
    ReadOnly,
    Changed,
    NeedsValue,
    NeedsIncluded,
    NeedsDay;

    /** Our user can mend it in the field where they typed. */
    val inTheField: Boolean get() = this == NeedsValue || this == NeedsIncluded || this == NeedsDay

    companion object {
        fun of(e: IOException): Trouble = when (e) {
            is ApiException -> when {
                e.code == "fix_needs_value" || e.code == "validation_failed" -> NeedsValue
                e.code == "fix_needs_included" -> NeedsIncluded
                e.code == "fix_needs_day" -> NeedsDay
                e.code == "fact_changed" -> Changed
                e.status == 403 -> ReadOnly
                e.status == 404 -> Gone
                else -> Failed
            }

            is NotPairedException -> Failed

            else -> Offline
        }
    }
}
