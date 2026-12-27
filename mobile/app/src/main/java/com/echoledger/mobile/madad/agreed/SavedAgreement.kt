package com.echoledger.mobile.madad.agreed

import java.time.DateTimeException
import java.time.OffsetDateTime
import java.time.ZoneId
import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable

/*
 * What the server says about the agreement of a call and about its client's page (docs/MADAD_API.md, MM-12b and MM-13b).
 */

@Serializable
internal class ServerAnswer<T>(val data: T)

/** Which saved agreement is the one of this call. No word of it is here: the screen has them from the call itself. */
@Serializable
internal data class SavedAgreement(
    val agreement: String,
    /** The moment of the yes, as the relay told it to the server. */
    @SerialName("agreed_at") val agreedAt: String? = null,
    @SerialName("taken_back") val takenBack: Boolean = false
)

/** A new address of the client's page. It is told once, and stands in no log: whoever has it can answer. */
@Serializable
internal class AgreementAddress(val url: String) {
    override fun toString(): String = "AgreementAddress"
}

/** The client's page: whether a link opens, and what came back. Never an address. */
@Serializable
internal data class AgreementPage(
    /** Null: no link was ever made. Else `open`, `taken_back` or `ended`. */
    val state: String? = null,
    val sent: Moment? = null,
    @SerialName("first_yes") val firstYes: Moment? = null,
    /** The newest first. */
    val answers: List<Answer> = emptyList()
) {
    @Serializable
    data class Moment(val version: Int, val at: String? = null)

    /** Somebody with the link pressed. [words] are a stranger's: they are shown as text and used for nothing. */
    @Serializable
    data class Answer(val version: Int, val answer: String, val words: String? = null, val at: String? = null)
}

/** The newest thing known of the client's page, with the word that says it. Never a name: nobody knows who pressed. */
internal data class PageNews(val kind: Kind, val version: Int? = null, val at: String? = null, val words: String? = null) {
    enum class Kind(val word: String) {
        /** There is a link, and nobody knows whether the message with it was sent. */
        READY("agreed.pageReady"),
        YES("agreed.pageYes"),
        DIFFERENT("agreed.pageDifferent"),
        TAKEN_BACK("agreed.pageTakenBack"),
        ENDED("agreed.pageEnded")
    }
}

/** Null: no link was made yet. What was answered to an older version is no answer to the one that was sent last. */
internal fun AgreementPage.news(): PageNews? {
    if (state == "taken_back") return PageNews(PageNews.Kind.TAKEN_BACK)
    if (state == "ended") return PageNews(PageNews.Kind.ENDED)
    val sent = sent.takeIf { state == "open" } ?: return null
    val newest = answers.firstOrNull { it.version == sent.version && (it.answer == "yes" || it.answer == "different") }
    if (newest == null) return PageNews(PageNews.Kind.READY, sent.version, sent.at)
    if (newest.answer == "different") return PageNews(PageNews.Kind.DIFFERENT, sent.version, newest.at, newest.words)
    return PageNews(PageNews.Kind.YES, sent.version, firstYes?.takeIf { it.version == sent.version }?.at ?: newest.at)
}

/** One moment, however it is written. Null when there is none, and that is no other moment's. */
internal fun secondOf(at: String?): Long? = momentOf(at)?.toEpochSecond()

/** The server's times are in UTC; the screen shows the clock of this phone. */
internal fun onThisClock(at: String?): String? = momentOf(at)?.atZoneSameInstant(ZoneId.systemDefault())?.toOffsetDateTime()?.toString()

private fun momentOf(at: String?): OffsetDateTime? = try {
    at?.let(OffsetDateTime::parse)
} catch (_: DateTimeException) {
    null
}
