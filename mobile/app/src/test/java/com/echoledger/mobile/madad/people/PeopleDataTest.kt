package com.echoledger.mobile.madad.people

import com.echoledger.mobile.net.ApiException
import com.echoledger.mobile.net.NotPairedException
import java.io.IOException
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/** The server's documented answers, read and put in the order of the page. */
class PeopleDataTest {
    private val page = PersonPage(PeopleSample.person())

    @Test
    fun `a person's facts stand in their groups, what waits for a tap first`() {
        assertEquals(listOf("f2"), page.waits.map { it.id })
        assertEquals(listOf("f1", "f4"), page.counts.map { it.id })
        assertEquals("over its day first", listOf("f6", "f3"), page.promises.map { it.id })
        assertEquals("an open row is not said twice", listOf("f5"), page.also.map { it.id })
        assertFalse(page.isEmpty)
        assertTrue(PersonPage(PeopleSample.quiet("bilal", "Bilal")).isEmpty)
    }

    @Test
    fun `a fact without a proof is not shown, nor one whose proof this version does not know`() {
        val said = PeopleSample.person().topics.first { it.id == "f7" }
        assertFalse(said.proved)
        assertFalse("f7" in page.also.map { it.id })
        val strange = PeopleSample.person(
            """{"project": {"id": "a", "name": "A"}, "topics": [{"state": "agreed", "id": "x", "proof": [{"kind": "hologram", "text": "?"}]}]}"""
        )
        assertTrue(PersonPage(strange).isEmpty)
    }

    @Test
    fun `lines that were not heard clearly stand apart from all that is known`() {
        val unclear = PersonPage(PeopleSample.person(PeopleSample.NOT_HEARD))
        assertEquals("a paper has no line to hear", listOf(310_000L, 372_000L), unclear.notHeard.map { it.startMs })
        assertEquals(listOf("f1"), unclear.counts.map { it.id })
        assertTrue(listOf(unclear.waits, unclear.promises, unclear.asked, unclear.also).all { it.isEmpty() })
        assertTrue(page.notHeard.isEmpty())
    }

    @Test
    fun `one line that was not heard clearly is something to see`() {
        val topics = Regex(""""topics": \[.*], "calls""", RegexOption.DOT_MATCHES_ALL)
        val alone = PeopleSample.person(PeopleSample.NOT_HEARD.replace(topics, "\"topics\": [], \"calls"))
        assertTrue(alone.topics.isEmpty())
        assertFalse(PersonPage(alone).isEmpty)
    }

    @Test
    fun `new fields and missing ones do not break the page`() {
        val row = PeopleSample.list("""{"projects": [{"id": "a", "name": "A", "mood": "good"}], "weather": 1}""").projects.single()
        assertEquals(0, row.calls)
        assertEquals(emptyList<Fact>(), row.waits)
    }

    @Test
    fun `Right is asked only where it can be heard wrong`() {
        assertTrue(page.waits.single().asksRight)
        assertTrue(page.promises.all { it.asksRight })
        assertFalse("both agreed already", page.counts.any { it.asksRight })
    }

    @Test
    fun `the filters are the labels somebody has`() {
        assertEquals(listOf("client" to 2, "supplier" to 1), PeopleRules.kinds(PeopleSample.list().projects))
    }

    @Test
    fun `the search finds a name, a price and a word however they are written`() {
        val text = "James · Harbor Foods\nWebsite 5,000 SAR plus tax"
        val finds = listOf("harbor", "JAMES", "5000", "5,000", "website sar", " james ")
        for (query in finds) assertTrue(query, PeopleRules.matches(text, query))
        for (query in listOf("50001", "acme", "james acme")) assertFalse(query, PeopleRules.matches(text, query))
        assertTrue("without the marks", PeopleRules.matches("مَطبعة النُّور", "مطبعة النور"))
        assertTrue(PeopleRules.matches("Café Müller", "cafe muller"))
    }

    @Test
    fun `a name is the same in the letters of another keyboard`() {
        // The same names typed on an Arabic, an Urdu and a Persian keyboard, with and without a stretched letter.
        val same = listOf("علي" to "علی", "كريم" to "کریم", "فاطمة" to "فاطمہ", "أحمد" to "احمد", "محمـد" to "محمد")
        for ((one, other) in same + (" James  Lee " to "james lee")) {
            assertTrue("$one, $other", PeopleRules.same(one, other))
            assertTrue("$one, $other", PeopleRules.matches(one, other))
        }
        for ((one, other) in listOf("James" to "James Lee", "علی" to "عالی", "" to "James")) assertFalse(PeopleRules.same(one, other))
    }

    @Test
    fun `nothing private stands in the text of these objects`() {
        val list = PeopleSample.list()
        val person = PeopleSample.person()
        val sheet = Sheet(page.waits.single())
        val texts = listOf(list, list.projects.first(), person, person.project, person.topics.first(), page, sheet).map { "$it" }
        for (secret in listOf("James", "Harbor", "5000", "SAR", "Website", "خمسين")) assertFalse(secret, texts.any { secret in it })
    }

    @Test
    fun `each refusal has its own way on`() {
        fun refused(status: Int, code: String?) = Trouble.of(ApiException(status, "the server's words", code))
        assertEquals(Trouble.NeedsValue, refused(422, "fix_needs_value"))
        assertEquals(Trouble.NeedsValue, refused(422, "validation_failed"))
        assertEquals(Trouble.NeedsIncluded, refused(422, "fix_needs_included"))
        assertEquals(Trouble.NeedsDay, refused(422, "fix_needs_day"))
        assertEquals(Trouble.Changed, refused(409, "fact_changed"))
        assertEquals(Trouble.ReadOnly, refused(403, "not_allowed"))
        assertEquals(Trouble.Gone, refused(404, null))
        assertEquals(Trouble.Failed, refused(500, null))
        assertEquals(Trouble.Failed, Trouble.of(NotPairedException()))
        assertEquals(Trouble.Offline, Trouble.of(IOException("no route")))
        assertEquals(listOf(Trouble.NeedsValue, Trouble.NeedsIncluded, Trouble.NeedsDay), Trouble.entries.filter { it.inTheField })
    }
}
