package com.echoledger.mobile.madad.people

import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.SemanticsMatcher
import com.echoledger.mobile.data.ApiJson
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.net.ApiException
import java.io.IOException
import java.time.Instant
import java.time.ZoneId
import kotlinx.coroutines.CompletableDeferred

/** Made-up people with everything the pages can show, in the server's own words (docs/MADAD_API.md, "MM-04b"). */
internal object PeopleSample {
    val NOW: Instant = Instant.parse("2026-12-15T09:00:00Z")
    val ZONE: ZoneId = ZoneId.of("Asia/Riyadh")

    private const val WEBSITE = """{"id": "website", "kind": "price", "names": {"en": "Website", "ar": "الموقع", "ur": "ویب سائٹ"}}"""
    private const val PAGES =
        """{"id": "pages", "kind": "quantity", "names": {"en": "Number of pages", "ar": "عدد الصفحات", "ur": "صفحوں کی تعداد"}}"""
    private const val ADVANCE =
        """{"id": "advance", "kind": "price", "names": {"en": "Advance", "ar": "الدفعة المقدمة", "ur": "پیشگی رقم"}}"""
    private const val LOGO =
        """{"id": "logo", "kind": "work", "names": {"en": "Logo files", "ar": "ملفات الشعار", "ur": "لوگو کی فائلیں"}}"""
    private const val HOSTING = """{"id": "hosting", "kind": "price", "names": {"en": "Hosting", "ar": "الاستضافة", "ur": "ہوسٹنگ"}}"""

    const val LIST = """{"projects": [
      {"id": "james", "parent_id": null, "name": "James · Harbor Foods", "kind": "client", "pinned": false, "calls": 3, "voice_notes": 0,
       "documents": 1, "read": {"done": 4, "of": 4}, "knows": 4, "agreed": 2, "open": 3,
       "last_call_at": "2026-12-14T10:00:00+03:00", "next_call_at": "2026-12-16T15:00:00+03:00",
       "last_agreed": [{"what": "agreed", "id": "f1", "topic": $WEBSITE, "by": "them",
         "value": {"kind": "amount", "value": 5000, "unit": "SAR"}, "tax": "plus", "at": "2026-12-01T15:12:00+03:00"}],
       "to_settle": [
         {"what": "yes_waits", "id": "f2", "topic": $ADVANCE, "by": "me", "yes_by": "them",
          "value": {"kind": "percent", "value": 50}, "at": "2026-12-14T10:20:00+03:00"},
         {"what": "promise", "id": "f3", "topic": $LOGO, "by": "them", "at": "2026-12-01T15:14:00+03:00", "due": "2026-12-27",
          "late": false, "times": 2}]},
      {"id": "noor", "parent_id": "james", "name": "مطبعة النور", "kind": "supplier", "calls": 1, "voice_notes": 2, "documents": 0,
       "read": {"done": 3, "of": 3}, "knows": 1, "agreed": 0, "open": 1, "last_call_at": "2026-12-02T11:00:00+03:00", "next_call_at": null,
       "last_agreed": [], "to_settle": [{"what": "offer", "id": "f9", "topic": $HOSTING, "by": "them",
         "value": {"kind": "amount", "value": 1200, "unit": "SAR"}, "at": "2026-12-02T11:05:00+03:00"}]},
      {"id": "bilal", "parent_id": null, "name": "بلال ڈویلپر", "kind": "client", "calls": 0, "voice_notes": 0, "documents": 0,
       "read": {"done": 0, "of": 0}, "knows": 0, "agreed": 0, "open": 0, "last_call_at": null, "next_call_at": null, "last_agreed": [], "to_settle": []}
     ], "loose": {"count": 2, "calls": []}, "suggestion": null}"""

    private const val HEARD = """{"kind": "call", "recording_id": "r1", "start_ms": 872000, "end_ms": 879000, "said_by": "them",
      "quote": "Five thousand works for us.", "quote_lang": "en", "at": "2026-12-01T15:12:00+03:00", "playable": true}"""
    private const val YES = """{"kind": "call", "recording_id": "r2", "start_ms": 61000, "said_by": "them",
      "quote": "تمام، خمسين بالمئة مقدمًا.", "quote_lang": "ar", "at": "2026-12-14T10:20:00+03:00", "playable": true}"""
    private const val GONE = """{"kind": "voice_note", "recording_id": "r3", "start_ms": 4000, "said_by": "them",
      "quote": "میں لوگو کی فائلیں اتوار تک بھیج دوں گا۔", "quote_lang": "ur", "at": "2026-12-01T15:14:00+03:00", "playable": false}"""
    private const val PAPER =
        """{"kind": "document", "file_id": "d1", "name": "Quotation-v2.pdf", "page": 2, "quote": "Hosting per year: 1,200 SAR"}"""

    const val PERSON = """{"project": {"id": "james", "name": "James · Harbor Foods", "kind": "client"},
      "next_call_at": "2026-12-16T15:00:00+03:00", "last_call_at": "2026-12-14T10:00:00+03:00", "read": {"done": 3, "of": 4},
      "counts": {"calls": 3, "voice_notes": 0, "documents": 1, "knows": 4, "agreed": 2, "open": 3, "rules": 2},
      "topics": [
        {"state": "agreed", "id": "f1", "topic": $WEBSITE, "by": "them", "value": {"kind": "amount", "value": 5000, "unit": "SAR"},
         "tax": "plus", "at": "2026-12-01T15:12:00+03:00", "proof": [$HEARD], "open": []},
        {"state": "changed", "id": "f4", "topic": $PAGES, "by": "them", "value": {"kind": "count", "value": 8, "unit": "page"},
         "at": "2026-12-01T15:06:38+03:00", "proof": [$HEARD],
         "before": {"value": {"kind": "count", "value": 6, "unit": "page"}, "at": "2026-11-24T11:09:00+03:00"}, "open": []},
        {"state": "document", "id": "f5", "topic": $HOSTING, "value": {"kind": "amount", "value": 1200, "unit": "SAR"}, "proof": [$PAPER], "open": []},
        {"state": "open", "id": "f2", "topic": $ADVANCE, "by": "me", "value": {"kind": "percent", "value": 50}, "proof": [$YES],
         "open": [{"what": "yes_waits", "id": "f2", "topic": $ADVANCE, "by": "me", "yes_by": "them",
           "value": {"kind": "percent", "value": 50}, "at": "2026-12-14T10:20:00+03:00", "proof": [$YES]}]},
        {"state": "open", "id": "f3", "topic": $LOGO, "by": "them", "proof": [$GONE],
         "open": [{"what": "promise", "id": "f3", "topic": $LOGO, "by": "them", "at": "2026-12-01T15:14:00+03:00", "due": "2026-12-27",
           "late": false, "times": 2, "proof": [$GONE]},
          {"what": "promise", "id": "f6", "topic": $LOGO, "by": "me", "at": "2026-12-01T15:14:00+03:00", "due": "2026-12-10",
           "late": true, "times": 1, "proof": [$HEARD]}]},
        {"state": "said", "id": "f7", "topic": $HOSTING, "by": "them", "value": {"kind": "amount", "value": 990, "unit": "SAR"}, "proof": [], "open": []}
      ], "calls": [], "documents": []}"""

    private const val SAID = "I will send the logo files by 21 December."
    private const val HEARD_TWICE = """{"kind": "call", "recording_id": "r1", "start_ms": 310000, "end_ms": 313000, "said_by": "them",
      "quote": "$SAID", "quote_lang": "en", "at": "2026-12-01T15:05:10+03:00", "playable": true}"""
    private const val OKAY = """{"kind": "call", "recording_id": "r1", "start_ms": 315000, "said_by": "me",
      "quote": "Okay, agreed.", "quote_lang": "en", "at": "2026-12-01T15:05:15+03:00", "playable": true}"""

    /** The same person, with a day and a price that two engines heard differently; the last one is of no use. */
    val TWO_WAYS = PERSON.dropLast(1) + """, "two_ways": [
      {"id": "w1", "topic": $LOGO, "kind": "promise", "asks": "dates", "by": "them", "at": "2026-12-01T15:05:10+03:00", "proof": [$HEARD_TWICE],
       "readings": [{"quote": "$SAID", "value": {"kind": "date", "value": {"day": 21, "month": 12}}, "due": "2026-12-21"},
         {"quote": "I will send the logo files by 25 December.", "value": {"kind": "date", "value": {"day": 25, "month": 12}}, "due": "2026-12-25"}]},
      {"id": "w2", "topic": $HOSTING, "kind": "price", "asks": "prices", "by": "them", "at": "2026-12-01T15:05:10+03:00", "proof": [$HEARD_TWICE, $OKAY],
       "readings": [{"quote": "Hosting is 1,300.", "value": {"kind": "amount", "value": 1300, "unit": "SAR"}, "tax": "plus"}, {"quote": "Hosting is not 1,300."}]},
      {"id": "w3", "topic": $HOSTING, "kind": "price", "asks": "prices", "readings": [{"quote": "One."}], "proof": [$HEARD_TWICE]}]}"""

    /** What the server says after "25 December" was tapped: a promise like any other. */
    val TAPPED = PERSON.replace(
        """{"state": "open", "id": "f3", "topic": $LOGO, "by": "them", "proof": [$GONE],
         "open": [""",
        """{"state": "open", "id": "f3", "topic": $LOGO, "by": "them", "proof": [$GONE],
         "open": [{"what": "promise", "id": "w1", "topic": $LOGO, "by": "them", "at": "2026-12-01T15:05:10+03:00", "due": "2026-12-25",
           "late": false, "times": 1, "proof": [${HEARD_TWICE.replace("21 December", "25 December")}]}, """
    )

    fun list(json: String = LIST): PeopleAnswer = ApiJson.decodeFromString(PeopleAnswer.serializer(), json)

    fun person(json: String = PERSON): PersonAnswer = ApiJson.decodeFromString(PersonAnswer.serializer(), json)

    /** Another one of them, about whom nothing is known. */
    fun quiet(id: String, name: String): PersonAnswer = person("""{"project": {"id": "$id", "name": "$name"}, "topics": []}""")

    /** The names as the phone has them anyway. */
    val NAMES = listOf(ClientDto("james", "James · Harbor Foods"), ClientDto("noor", "مطبعة النور"), ClientDto("bilal", "بلال ڈویلپر"))
}

/** Text or a spoken name with [text] in it, or exactly that; marks of direction and spaces that do not break do not count. */
internal fun says(text: String, whole: Boolean = false): SemanticsMatcher {
    val looked = unmarked(text)
    return SemanticsMatcher("says \"$text\"") { node ->
        val seen = node.config.getOrNull(SemanticsProperties.Text).orEmpty().map { it.text } +
            node.config.getOrNull(SemanticsProperties.ContentDescription).orEmpty()
        seen.map(::unmarked).any { if (whole) it == looked else looked in it }
    }
}

private fun unmarked(text: String) = text.replace(MARKS, "").replace('\u00A0', ' ')

private val MARKS = Regex("[\u200E\u200F\u061C\u202A-\u202E\u2066-\u2069]")

/** The server in a test: what it answers, what it refuses, and what it was told. */
internal class FakePeople(var list: PeopleAnswer = PeopleSample.list(), var persons: (String) -> PersonAnswer = { PeopleSample.person() }) :
    PeopleSource {
    val told = mutableListOf<Triple<String, Verdict, String?>>()
    var fails: IOException? = null
    var refuses: IOException? = null

    /** Holds the answer about this person back until it is completed. */
    val held = mutableMapOf<String, CompletableDeferred<Unit>>()
    var asked = 0

    override suspend fun people(): PeopleAnswer {
        fails?.let { throw it }
        return list
    }

    override suspend fun person(id: String): PersonAnswer {
        asked++
        held[id]?.await()
        fails?.let { throw it }
        return persons(id)
    }

    override suspend fun answer(fact: String, verdict: Verdict, text: String?) {
        told += Triple(fact, verdict, text)
        refuses?.let { throw it }
    }

    /** What our user said of the people of the file; null: this server has no such part. */
    var forms: Map<String, String?>? = mapOf("James" to null)

    override suspend fun speak(id: String): SpeakAnswer {
        val said = forms ?: throw ApiException(404, "Not found.", "not_found")
        return SpeakAnswer(null, said.map { (name, form) -> SpeakAnswer.Person(name, form) })
    }

    override suspend fun sayForm(id: String, name: String, form: String?): SpeakAnswer {
        refuses?.let { throw it }
        forms = forms.orEmpty() + (name to form)
        return speak(id)
    }
}
