package com.echoledger.mobile.madad.people

import com.echoledger.mobile.net.ApiException
import com.echoledger.mobile.net.NotPairedException
import java.io.IOException
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** The server's documented answers for "Teach Madad", read. */
class TeachDataTest {
    @Test
    fun `the sources are read as documented, and all are read only when that is known of each`() {
        val sources = TeachSample.sources()
        assertEquals(listOf("text", "document", "call", "voice_note", "document"), sources.data.map { it.kind })
        assertTrue(sources.reading)
        assertFalse(sources.allRead)
        assertTrue(TeachSample.sources(TeachSample.ALL_READ).allRead)
        val cases = mapOf(
            "one nobody began with" to """{"data": [$READ, {"id": "b", "kind": "call"}], "meta": {"total": 2}}""",
            "older ones that are not in the answer" to """{"data": [$READ], "meta": {"total": 201}}""",
            "nothing at all" to """{"data": [], "meta": {"total": 0}}"""
        )
        for ((why, json) in cases) assertFalse(why, TeachSample.sources(json).allRead)
        val unreadable = """{"data": [$READ, {"id": "b", "kind": "call", "state": "unread"}], "meta": {"total": 2}}"""
        assertTrue("one that cannot be read does not wait", TeachSample.sources(unreadable).allRead)
    }

    @Test
    fun `an answer about earlier calls that leaves things out still counts`() {
        val calls = TeachSample.calls("""{"data": {"weather": 1}}""")
        assertEquals(0, calls.price.calls)
        assertNull(calls.offer)
        assertNull(calls.asks)
        assertEquals("ai_notes_off", TeachSample.calls("""{"data": {"off": {"code": "ai_notes_off"}}}""").off?.code)
    }

    @Test
    fun `only a recording whose voices can be known is asked about`() {
        assertEquals("r7", TeachSample.calls(TeachSample.ASKS).asks?.recordingId)
        val silent = """{"data": {"questions": [
          {"recording_id": "a", "voices": [{"voice": "1", "lines": [{"text": "Yes."}]}, {"voice": "2", "lines": []}]},
          {"recording_id": "b", "voices": [{"voice": "1", "lines": [{"text": "Yes."}]}]}]}}"""
        assertNull(TeachSample.calls(silent).asks)
    }

    @Test
    fun `a sum has two places and a point, whatever the phone speaks`() {
        assertEquals("$2.54", usd(2.54))
        assertEquals("$0.00", usd(0.0))
        assertEquals("$1234.50", usd(1234.5))
    }

    @Test
    fun `every refusal has its own words`() {
        assertEquals(WhyNot.PriceChanged, WhyNot.of(ApiException(409, "x", "price_changed")))
        assertEquals(WhyNot.NoCredits, WhyNot.of(ApiException(402, "x", "ai_budget_reached")))
        assertEquals("a code that this version does not know", WhyNot.ReadOnly, WhyNot.of(ApiException(403, "x", "new_reason")))
        assertEquals(WhyNot.Gone, WhyNot.of(ApiException(404, "x")))
        assertEquals(WhyNot.TooOften, WhyNot.of(ApiException(429, "x")))
        assertEquals(WhyNot.Failed, WhyNot.of(ApiException(500, "x")))
        assertEquals(WhyNot.Failed, WhyNot.of(NotPairedException()))
        assertEquals(WhyNot.Offline, WhyNot.of(IOException("no route")))
        assertEquals(WhyNot.LargeFile, WhyNot.of(FileRefused("Plan.pdf", WhyNot.LargeFile)))
        assertNull(WhyNot.of("new_reason"))
        val codes = WhyNot.entries.mapNotNull { it.code }
        assertEquals(codes.distinct(), codes)
    }

    @Test
    fun `no text of these answers tells a name, a line or a sum`() {
        val asked = TeachSample.calls(TeachSample.ASKS)
        val texts = listOf(
            TeachSample.sources(),
            TeachSample.sources().data[0],
            TeachSample.calls(),
            TeachSample.calls().offer,
            asked.asks,
            asked.asks!!.voices[0],
            asked.asks!!.voices[0].lines[0],
            TeachSample.tried(),
            Tryout.Quiet("The website is 4,000 riyals."),
            FileRefused("Quotation-v2.pdf", WhyNot.WrongFile)
        ).map { it.toString() }
        for (private in listOf("James", "Quotation", "2.54", "draft", "Recording 7", "4,000", "5000")) {
            for (text in texts) assertFalse("$private in $text", private in text)
        }
    }

    private companion object {
        const val READ = """{"id": "a", "kind": "call", "state": "read"}"""
    }
}
