package com.echoledger.mobile.net

import com.echoledger.mobile.assist.ApiAssistServer
import com.echoledger.mobile.core.AiFeedback
import com.echoledger.mobile.data.AskAnswerDto
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.ui.v2.ask.askReport
import com.echoledger.mobile.ui.v2.assist.AssistCard
import com.echoledger.mobile.ui.v2.assist.AssistMessage
import com.echoledger.mobile.ui.v2.assist.EndStatus
import com.echoledger.mobile.ui.v2.assist.LiveMode
import com.echoledger.mobile.ui.v2.assist.SuggestionKind
import com.echoledger.mobile.ui.v2.assist.assistReport
import com.echoledger.mobile.ui.v2.components.AnswerVerdict
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Rating and reporting an AI answer (`POST /api/v1/ai-feedback`, Google Play's rule for AI-made content): what is sent,
 * cut to the server's limits, with the phone's own sign-in; a thumb sends no text, a report the answer's text and the
 * person's note only.
 */
class AiFeedbackTest : AppTest() {
    private fun sent(): JsonObject = Json.parseToJsonElement(server.requestsTo("POST", "/api/v1/ai-feedback").last().bodyText()).jsonObject

    private fun JsonObject.text(key: String) = get(key)?.jsonPrimitive?.content

    @Test
    fun `a report is cut to the server's limits, leaves out empty text and says it is the phone`() {
        val body = AiFeedback.body(
            AiFeedback.Report(
                AiFeedback.Surface.LiveAssist,
                reason = AiFeedback.Reason.Offensive,
                note = "  " + "n".repeat(600) + "  ",
                excerpt = "e".repeat(2_500)
            )
        )
        assertEquals("live_assist", body.text("surface"))
        assertEquals("offensive", body.text("reason"))
        assertNull(body["rating"])
        assertEquals(AiFeedback.NOTE_MAX, body.text("note")!!.length)
        assertEquals(AiFeedback.EXCERPT_MAX, body.text("answer_excerpt")!!.length)
        assertEquals("android", body.text("client"))

        val thumb = AiFeedback.body(AiFeedback.Report(AiFeedback.Surface.Ask, rating = AiFeedback.Rating.Down, note = " ", excerpt = ""))
        assertEquals(setOf("surface", "rating", "client"), thumb.keys)
        assertEquals("down", thumb.text("rating"))
    }

    @Test
    fun `every surface, rating and reason has the server's word`() {
        assertEquals(listOf("ask", "live_assist", "practice"), AiFeedback.Surface.entries.map { it.wire })
        assertEquals(listOf("up", "down"), AiFeedback.Rating.entries.map { it.wire })
        assertEquals(listOf("wrong", "harmful", "offensive", "other"), AiFeedback.Reason.entries.map { it.wire })
    }

    @Test(expected = IllegalArgumentException::class)
    fun `feedback with neither a rating nor a reason is never made`() {
        AiFeedback.Report(AiFeedback.Surface.Ask)
    }

    @Test
    fun `a report written to a log never holds the answer or the note`() {
        val line = AiFeedback.Report(
            AiFeedback.Surface.Ask,
            reason = AiFeedback.Reason.Wrong,
            note = "secret note",
            excerpt = "Bilal's price"
        ).toString()
        assertFalse(line.contains("secret"))
        assertFalse(line.contains("Bilal"))
        assertTrue(line.contains("11 chars"))
    }

    @Test
    fun `it posts JSON with the phone's sign-in and reads the saved id`() = runBlocking {
        server.on("POST", "/api/v1/ai-feedback", FakeServer.json(201, """{"id":"01JFEEDBACK"}"""))
        val api = ApiClient(server.baseUrl, emptyList(), token = "7|eld_testtoken")
        val id = api.sendAiFeedback(AiFeedback.Report(AiFeedback.Surface.Practice, rating = AiFeedback.Rating.Up))
        assertEquals("01JFEEDBACK", id)
        val request = server.requestsTo("POST", "/api/v1/ai-feedback").single()
        assertEquals("Bearer 7|eld_testtoken", request.headers["Authorization"])
        assertTrue(request.headers["Content-Type"]!!.startsWith("application/json"))
        assertEquals("practice", sent().text("surface"))
        assertEquals("up", sent().text("rating"))

        // An answer that wraps it in data, or a number, reads the same.
        server.on("POST", "/api/v1/ai-feedback", FakeServer.json(201, """{"data":{"id":42}}"""))
        assertEquals("42", api.sendAiFeedback(AiFeedback.Report(AiFeedback.Surface.Ask, rating = AiFeedback.Rating.Down)))
        server.on("POST", "/api/v1/ai-feedback", FakeServer.empty(201))
        assertNull(api.sendAiFeedback(AiFeedback.Report(AiFeedback.Surface.Ask, rating = AiFeedback.Rating.Down)))
    }

    @Test
    fun `the app says whether feedback arrived`() = runBlocking {
        val report = AiFeedback.Report(AiFeedback.Surface.Ask, reason = AiFeedback.Reason.Harmful, note = "Unsafe advice")
        val vm = com.echoledger.mobile.ui.MainViewModel(app).clearedAfterTest()
        assertEquals("not signed in: nothing to send it with", AiFeedback.Outcome.Failed, vm.sendAiFeedback(report))
        assertTrue(server.requestsTo("POST", "/api/v1/ai-feedback").isEmpty())

        app.pairLocally(server)
        server.on("POST", "/api/v1/ai-feedback", FakeServer.json(201, """{"id":"f1"}"""))
        assertEquals(AiFeedback.Outcome.Sent, vm.sendAiFeedback(report))
        assertEquals("harmful", sent().text("reason"))
        assertEquals("Unsafe advice", sent().text("note"))

        // The server answered no: plainly not sent, never "check the connection".
        server.on("POST", "/api/v1/ai-feedback", FakeServer.json(500, """{"message":"Server Error"}"""))
        assertEquals(AiFeedback.Outcome.Failed, vm.sendAiFeedback(report))
        server.on("POST", "/api/v1/ai-feedback", FakeServer.json(404, """{"message":"Not Found"}"""))
        assertEquals("an older server without the route", AiFeedback.Outcome.Failed, vm.sendAiFeedback(report))
        server.on("POST", "/api/v1/ai-feedback", FakeServer.json(422, """{"message":"The reason field is invalid."}"""))
        assertEquals(AiFeedback.Outcome.Failed, vm.sendAiFeedback(report))
        // No answer at all: the phone is offline.
        server.close()
        assertEquals(AiFeedback.Outcome.Offline, vm.sendAiFeedback(report))
    }

    @Test
    fun `how a send went is told apart by whether the server answered`() = runBlocking {
        assertEquals(AiFeedback.Outcome.Sent, AiFeedback.attempt { })
        assertEquals(AiFeedback.Outcome.Failed, AiFeedback.attempt { throw ApiException(422, "Invalid", "validation_failed") })
        assertEquals(AiFeedback.Outcome.Failed, AiFeedback.attempt { throw NotPairedException() })
        assertEquals(AiFeedback.Outcome.Failed, AiFeedback.attempt { throw java.io.IOException(EMPTY_ANSWER) })
        assertEquals(AiFeedback.Outcome.Offline, AiFeedback.attempt { throw java.net.UnknownHostException("no network") })
        assertEquals(AiFeedback.Outcome.Offline, AiFeedback.attempt { throw java.net.SocketTimeoutException("timeout") })
    }

    @Test
    fun `text is cut by characters, so an emoji at the limit is never split`() {
        val emoji = "\uD83D\uDC4D"
        val note = "a".repeat(AiFeedback.NOTE_MAX - 1) + emoji + emoji
        val cut = AiFeedback.cut(note, AiFeedback.NOTE_MAX)
        assertEquals(AiFeedback.NOTE_MAX, cut.codePointCount(0, cut.length))
        assertTrue("ends on a whole emoji", cut.endsWith(emoji))
        assertFalse("no lone half of a pair", Character.isHighSurrogate(cut.last()))
        val many = emoji.repeat(AiFeedback.EXCERPT_MAX + 10)
        val body = AiFeedback.body(AiFeedback.Report(AiFeedback.Surface.Ask, reason = AiFeedback.Reason.Other, note = note, excerpt = many))
        assertEquals(cut, body.text("note"))
        assertEquals(emoji.repeat(AiFeedback.EXCERPT_MAX), body.text("answer_excerpt"))
        assertEquals("short text stays as it is", "ok $emoji", AiFeedback.cut("ok $emoji", AiFeedback.NOTE_MAX))
    }

    @Test
    fun `Ask sends the answer's text with a report only`() {
        val answer = AskAnswerDto("Bilal agreed to 4,200 cartons by Thursday.")
        val thumb = askReport(answer, AnswerVerdict(rating = AiFeedback.Rating.Up))
        assertEquals(AiFeedback.Surface.Ask, thumb.surface)
        assertNull(thumb.excerpt)
        val report = askReport(answer, AnswerVerdict(reason = AiFeedback.Reason.Wrong, note = "It was Friday"))
        assertEquals(answer.answer, report.excerpt)
        assertEquals("It was Friday", report.note)
    }

    @Test
    fun `the Live Assist card says live_assist, or practice during a practice, and sends the suggestion with a report`() {
        val ready = AssistMessage.Ready("01JS", LiveMode.Balanced, listOf(LiveMode.Balanced), resumed = false, meetingType = null)
        val done = listOf(
            ready,
            AssistMessage.SuggestionStart("s-1", null, SuggestionKind.Answer, false, null, LiveMode.Balanced, false),
            AssistMessage.Token("s-1", "Yes, 4,200 holds."),
            AssistMessage.SuggestionEnd("s-1", EndStatus.Done)
        )
        val live = AssistCard.reduce(done)
        val on = live.shown!!
        val thumb = assistReport(live, on, AnswerVerdict(rating = AiFeedback.Rating.Down))
        assertEquals(AiFeedback.Surface.LiveAssist, thumb.surface)
        assertNull(thumb.excerpt)
        assertEquals("Yes, 4,200 holds.", assistReport(live, on, AnswerVerdict(reason = AiFeedback.Reason.Wrong)).excerpt)

        val practice = AssistCard.reduce(
            listOf(ready, AssistMessage.PracticeQuestion("q-1", "t-1", 1, 5, "Tell me about yourself.")) + done.drop(1)
        )
        assertEquals(
            AiFeedback.Surface.Practice,
            assistReport(practice, practice.shown!!, AnswerVerdict(rating = AiFeedback.Rating.Up)).surface
        )
    }

    @Test
    fun `the Live Assist session sends it with the phone's API client, and says when it didn't arrive`() = runBlocking {
        val api = ApiClient(server.baseUrl, emptyList(), token = "t")
        val assist = ApiAssistServer({ api }, { emptyList() })
        val report = AiFeedback.Report(AiFeedback.Surface.LiveAssist, reason = AiFeedback.Reason.Other, excerpt = "Say yes.")
        server.on("POST", "/api/v1/ai-feedback", FakeServer.json(201, """{"id":"f2"}"""))
        assertEquals(AiFeedback.Outcome.Sent, assist.aiFeedback(report))
        assertEquals("Say yes.", sent().text("answer_excerpt"))
        server.on("POST", "/api/v1/ai-feedback", FakeServer.json(422, """{"message":"The reason field is invalid."}"""))
        assertEquals(AiFeedback.Outcome.Failed, assist.aiFeedback(report))
        assertEquals("signed out", AiFeedback.Outcome.Failed, ApiAssistServer({ null }, { emptyList() }).aiFeedback(report))
    }
}
