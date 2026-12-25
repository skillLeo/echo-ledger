package com.echoledger.mobile.madad.people

import android.net.Uri
import com.echoledger.mobile.data.ApiJson
import java.io.IOException
import kotlinx.coroutines.CompletableDeferred

/** What "Teach Madad" gets, in the server's own words (docs/MADAD_API.md, "MM-15", "MM-15b", "MM-15c"). Nobody in it is real. */
internal object TeachSample {
    const val SOURCES = """{"data": [
      {"id": "s1", "name": "WhatsApp chat with James", "kind": "text", "pages": null,
       "at": "2026-12-14T15:20:00+03:00", "ms": null, "state": "reading"},
      {"id": "s2", "name": "Quotation-v2.pdf", "kind": "document", "pages": 3,
       "at": "2026-12-02T11:00:00+03:00", "ms": null, "state": "read"},
      {"id": "s3", "name": null, "kind": "call", "pages": null, "at": "2026-12-01T15:00:00+03:00", "ms": 1868000, "state": "read"},
      {"id": "s4", "name": "صوتی پیغام", "kind": "voice_note", "pages": null,
       "at": "2026-11-30T09:00:00+03:00", "ms": 12000, "state": "unread"},
      {"id": "s5", "name": "Notes.txt", "kind": "document", "pages": null, "at": null, "ms": null, "state": null}
     ], "meta": {"total": 5}}"""

    const val ALL_READ = """{"data": [
      {"id": "s2", "name": "Quotation-v2.pdf", "kind": "document", "pages": 3, "state": "read"}], "meta": {"total": 1}}"""

    /** 14 calls wait, and the month's credits pay the 12 newest of them. */
    const val OFFER = """{"data": {"price": {"calls": 14, "minutes": 190, "usd": 2.98}, "offer": {"calls": 12, "minutes": 161, "usd": 2.54},
      "credits_left_usd": 2.6, "left_out": 1, "done": 0, "waiting": 0, "asked": false, "failed": [], "waits_for": null,
      "questions": [], "off": null}}"""

    const val DEARER = """{"data": {"price": {"calls": 14, "minutes": 190, "usd": 3.4}, "offer": {"calls": 12, "minutes": 161, "usd": 2.9},
      "credits_left_usd": 3.0}}"""

    const val GOING = """{"data": {"price": {"calls": 2, "minutes": 29, "usd": 0.44}, "offer": null, "credits_left_usd": 0.06,
      "done": 4, "waiting": 8, "asked": true}}"""

    const val DONE = """{"data": {"price": {"calls": 0, "minutes": 0, "usd": 0}, "offer": null, "credits_left_usd": 0.06,
      "done": 12, "waiting": 0, "asked": false, "failed": [{"why": "refused", "calls": 1}]}}"""

    const val ASKS = """{"data": {"price": {"calls": 0, "minutes": 0, "usd": 0}, "credits_left_usd": 3, "done": 3, "questions": [
      {"recording_id": "r7", "name": "Recording 7", "at": "2026-11-20T10:00:00+03:00", "usd": 0.21, "voices": [
        {"voice": "1", "lines": [{"text": "I can send the draft on Sunday.", "language": "en"}]},
        {"voice": "2", "lines": [{"text": "تمام، ننتظر المسودة.", "language": "ar"}, {"text": "ٹھیک ہے، شکریہ۔", "language": null}]}]}]}}"""

    private const val WEBSITE = """{"id": "website", "kind": "price", "names": {"en": "Website", "ar": "الموقع", "ur": "ویب سائٹ"}}"""

    const val CARD = """{"answer": "card", "card": {"id": "card-them-1-1", "check": 1, "level": "amber", "title_key": "check.price_changed",
      "topic": $WEBSITE, "vars": {"agreed": {"kind": "amount", "value": 5000, "unit": "SAR"},
      "now": {"kind": "amount", "value": 4000, "unit": "SAR"}},
      "proof": [{"kind": "call", "recording_id": "r1", "start_ms": 872000, "said_by": "them", "quote": "Five thousand works for us.",
        "quote_lang": "en", "at": "2026-12-01T15:12:00+03:00", "playable": true}]}}"""

    /** One that forgot its mark of a private one: its proof tells all the same. */
    const val RULE = """{"answer": "card", "card": {"id": "card-them-1-2", "check": 6, "level": "amber", "title_key": "check.your_rule",
      "topic": $WEBSITE, "vars": {"op": "at_least", "limit": {"kind": "amount", "value": 4500, "unit": "SAR"},
      "now": {"kind": "amount", "value": 4000, "unit": "SAR"}}, "proof": [{"kind": "rule", "text": "Never below 4,500"}]}}"""

    const val QUIET = """{"answer": "quiet", "card": null}"""

    fun sources(json: String = SOURCES): SourcesAnswer = ApiJson.decodeFromString(SourcesAnswer.serializer(), json)

    fun calls(json: String = OFFER): OldCalls = ApiJson.decodeFromString(OldCallsAnswer.serializer(), json).data

    fun tried(json: String = CARD): Tried = ApiJson.decodeFromString(Tried.serializer(), json)
}

/** The server in a test: what it answers, what it refuses, and what it was told and paid. */
internal class FakeTeach(override var tries: Boolean = true) : TeachSource {
    var sources: SourcesAnswer? = TeachSample.sources()
    var calls: OldCalls? = null
    var answer: (String) -> Tried = { TeachSample.tried() }

    /** Everything that was sent, in its order. */
    val told = mutableListOf<String>()
    var looks = 0
    var refuses: IOException? = null

    /** Why a file of this name is not taken. */
    val refusedFiles = mutableMapOf<String, WhyNot>()

    /** Holds the answer to a look back, which then says what was true when it was asked. */
    var heldLook: CompletableDeferred<Unit>? = null
    var looksFail: IOException? = null

    /** What a press leads to; null leaves the calls as they are. */
    var next: OldCalls? = null

    /** Holds the answer to a press, a file or a sentence back until it is completed. */
    var held: CompletableDeferred<Unit>? = null

    private suspend fun take(what: String) {
        told += what
        held?.await()
        refuses?.let { throw it }
    }

    private fun pressed(): OldCalls {
        next?.let { calls = it }
        return calls!!
    }

    override suspend fun sources(id: String): SourcesAnswer? = sources

    override suspend fun addText(id: String, text: String) = take("text $id: $text")

    override suspend fun addFile(id: String, file: Uri) {
        val name = file.lastPathSegment.orEmpty()
        take("file $id: $name")
        refusedFiles[name]?.let { throw FileRefused(name, it) }
    }

    override suspend fun oldCalls(id: String): OldCalls? {
        looks++
        val now = calls
        heldLook?.await()
        looksFail?.let { throw it }
        return now
    }

    override suspend fun readOldCalls(id: String, offer: OldPrice): OldCalls {
        take("read $id: ${offer.calls} for ${offer.usd}")
        return pressed()
    }

    override suspend fun stopOldCalls(id: String): OldCalls {
        take("stop $id")
        return pressed()
    }

    override suspend fun myVoice(id: String, asked: WhichVoice, voice: String?): OldCalls {
        take("voice $id: ${asked.recordingId} $voice for ${asked.usd}")
        return pressed()
    }

    override suspend fun trySentence(id: String, words: String): Tried {
        take("try $id: $words")
        return answer(words)
    }
}
