package com.echoledger.mobile.madad.agreed

import android.app.Application
import android.net.Uri
import com.echoledger.mobile.madad.CallTexts
import com.echoledger.mobile.madad.SavedCall
import com.echoledger.mobile.net.ApiException
import java.io.IOException
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.async
import kotlinx.coroutines.launch
import kotlinx.coroutines.test.TestScope
import kotlinx.coroutines.test.advanceTimeBy
import kotlinx.coroutines.test.currentTime
import kotlinx.coroutines.test.runCurrent
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** Which agreement goes, when, and what never does. */
@OptIn(ExperimentalCoroutinesApi::class)
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34], application = Application::class)
class CardSenderTest {
    private val texts: CallTexts = SavedCall.words("en").texts
    private val agreed = SavedCall.at("ar", SavedCall.AGREED).agreed
    private val deal = DealNow(agreed, "ar", "en", "James")

    /** The same yes, as the server writes the moment. */
    private val right = SavedAgreement("A2", "2026-12-22T08:09:32.000000Z")

    /** Before it the price was another one. */
    private val older = SavedAgreement("A1", "2026-12-22T08:01:00.000000Z")

    private class Server(var saved: SavedAgreement?) : CardServer {
        var offline = false
        var page = AgreementPage()
        var looks = 0
        val presses = ArrayList<Pair<String, String>>()
        var answers: suspend (press: String) -> String = { "https://transcript.example/m/a/$it" }

        override suspend fun saved(): SavedAgreement? {
            looks++
            if (offline) throw IOException("no network")
            return saved
        }

        override suspend fun page(agreement: String): AgreementPage = if (offline) throw IOException("no network") else page

        override suspend fun address(agreement: String, press: String): AgreementAddress {
            presses += agreement to press
            if (offline) throw IOException("no network")
            return AgreementAddress(answers(press))
        }
    }

    private class Door : CardDoor {
        val went = ArrayList<Pair<Uri?, String>>()
        var draws = true
        var opens = true

        override suspend fun picture(card: AgreementCard): Uri? = if (draws) Uri.parse("content://x/${card.day}") else null

        override fun open(picture: Uri?, text: String): Boolean = opens.also { if (it) went += picture to text }
    }

    private val server = Server(right)
    private val door = Door()

    private fun TestScope.sender(shows: DealNow? = deal) = CardSender(server, door, texts) { currentTime }.apply {
        shows(shows)
        backgroundScope.launch { follow() }
        runCurrent()
    }

    @Test
    fun `it waits until the server has what the screen says, and says so`() = runTest {
        server.saved = null
        val sender = sender()
        assertEquals(CardNow(canGo = false, note = CardNote.SAVING), sender.state.value)
        assertFalse(sender.send())
        server.saved = right
        advanceTimeBy(CardSender.SAVE_EVERY_MS + 1)
        assertEquals(CardNow(canGo = true), sender.state.value)
        val looks = server.looks
        advanceTimeBy(CardSender.LOOK_EVERY_MS - 1)
        assertEquals("saved, it is asked seldom", looks, server.looks)
        assertTrue(sender.send())
        assertEquals("A2", server.presses.single().first)
        val (picture, text) = door.went.single()
        assertEquals("content://x/2026-12-22", "$picture")
        assertTrue(
            text,
            text.startsWith("Hi James.") && text.endsWith("\nhttps://transcript.example/m/a/${server.presses.single().second}")
        )
    }

    @Test
    fun `an older agreement of the call is never sent for the deal on the screen`() = runTest {
        server.saved = older
        val sender = sender()
        assertEquals(CardNote.SAVING, sender.state.value?.note)
        assertFalse(sender.send())
        assertTrue(server.presses.isEmpty() && door.went.isEmpty())
    }

    @Test
    fun `a yes to the same words again needs no new version`() = runTest {
        val sender = sender()
        val later = deal.copy(agreed = agreed.copy(agreedAt = "2026-12-22T11:20:00+03:00"))
        sender.shows(later)
        assertEquals("the server keeps the first one", true, sender.state.value?.canGo)
        sender.shows(later.copy(agreed = later.agreed.copy(agreedAt = "2026-12-22T11:21:00+03:00", items = agreed.items.drop(1))))
        assertEquals("another deal is another one", false, sender.state.value?.canGo)
    }

    @Test
    fun `a point that was taken out after the yes waits for the next version`() = runTest {
        val sender = sender()
        assertEquals(true, sender.state.value?.canGo)
        // The time of the yes stays. What is saved still has the point that is out.
        sender.shows(deal.copy(agreed = agreed.copy(items = agreed.items.drop(1))))
        assertEquals(CardNow(canGo = false, note = CardNote.SAVING), sender.state.value)
        assertFalse(sender.send())
        server.saved = right.copy(agreement = "A3")
        advanceTimeBy(CardSender.LOOK_EVERY_MS + 1)
        assertEquals(true, sender.state.value?.canGo)
        assertTrue(sender.send())
        assertEquals("A3", server.presses.single().first)
    }

    @Test
    fun `it stays saved while a point that nobody said a value for comes or goes`() = runTest {
        val sender = sender()
        val open = agreed.items.first().copy(id = "ag-new", version = 0, deal = null)
        for (items in listOf(agreed.items + open, listOf(open) + agreed.items, agreed.items)) {
            sender.shows(deal.copy(agreed = agreed.copy(items = items)))
            assertEquals(CardNow(canGo = true), sender.state.value)
        }
        assertTrue(sender.send())
        assertEquals("A2", server.presses.single().first)
    }

    @Test
    fun `one that was taken back has no button, and its press sends nothing`() = runTest {
        val sender = sender()
        assertEquals(true, sender.state.value?.canGo)
        server.saved = right.copy(takenBack = true)
        advanceTimeBy(CardSender.LOOK_EVERY_MS + 1)
        assertNull(sender.state.value)
        assertFalse(sender.send())
        assertTrue(server.presses.isEmpty() && door.went.isEmpty())
        server.saved = older.copy(takenBack = true)
        advanceTimeBy(CardSender.LOOK_EVERY_MS + 1)
        assertEquals("an older one was, and the new yes is being saved", CardNote.SAVING, sender.state.value?.note)
    }

    @Test
    fun `without a deal, or with a point that cannot be written, there is no button`() = runTest {
        val sender = sender(shows = null)
        assertNull(sender.state.value)
        sender.shows(deal.copy(agreed = agreed.copy(state = "draft")))
        assertNull(sender.state.value)
        assertFalse(sender.send())
    }

    @Test
    fun `two presses make one address`() = runTest {
        val gate = CompletableDeferred<Unit>()
        server.answers = {
            gate.await()
            "https://transcript.example/m/a/1"
        }
        val sender = sender()
        val first = async { sender.send() }
        runCurrent()
        assertEquals(true, sender.state.value?.busy)
        assertFalse("while the first one is on its way", sender.send())
        gate.complete(Unit)
        assertTrue(first.await())
        assertEquals(1, server.presses.size)
        assertEquals(1, door.went.size)
        // The share sheet was closed again, maybe without sending.
        assertTrue(sender.send())
        assertEquals("the same address again", 1, server.presses.distinct().size)
        advanceTimeBy(CardSender.SAME_MS)
        assertTrue(sender.send())
        assertEquals("the server knows a press for some minutes only", 2, server.presses.distinct().size)
    }

    @Test
    fun `a link that was taken back since is not sent again`() = runTest {
        val sender = sender()
        assertTrue(sender.send())
        val taken = server.presses.single().second
        server.answers =
            { if (it == taken) throw ApiException(409, "gone", code = "link_taken_back") else "https://transcript.example/m/a/2" }
        assertTrue(sender.send())
        assertTrue(door.went.last().second.endsWith("/m/a/2"))
    }

    @Test
    fun `when another call or another deal comes in between, nothing goes`() = runTest {
        for (next in listOf(null, deal.copy(name = "Khalid"), deal.copy(agreed = agreed.copy(items = agreed.items.drop(1))))) {
            val gate = CompletableDeferred<Unit>()
            server.answers = {
                gate.await()
                "https://transcript.example/m/a/1"
            }
            val sender = sender()
            val press = async { sender.send() }
            runCurrent()
            sender.shows(next)
            gate.complete(Unit)
            assertFalse(press.await())
            assertTrue(door.went.isEmpty())
            if (next == null) assertNull(sender.state.value)
        }
    }

    @Test
    fun `offline the person is told, and the next press is the same one`() = runTest {
        val sender = sender()
        server.offline = true
        assertFalse(sender.send())
        assertEquals(CardNow(canGo = true, note = CardNote.FAILED), sender.state.value)
        assertTrue(door.went.isEmpty())
        advanceTimeBy(CardSender.LOOK_EVERY_MS + 1)
        assertEquals("what is known stays", true, sender.state.value?.canGo)
        server.offline = false
        assertTrue(sender.send())
        assertNull(sender.state.value?.note)
        assertEquals(1, server.presses.distinct().size)
    }

    @Test
    fun `a refusal or a phone without a share sheet is told too`() = runTest {
        val sender = sender()
        door.opens = false
        assertFalse(sender.send())
        assertEquals(CardNote.FAILED, sender.state.value?.note)
        door.opens = true
        server.answers = { throw ApiException(409, "newer", code = "newer_version") }
        assertFalse(sender.send())
        assertEquals(CardNote.FAILED, sender.state.value?.note)
        assertTrue(door.went.isEmpty())
    }

    @Test
    fun `without a picture the text goes alone, and the person is told`() = runTest {
        door.draws = false
        val sender = sender()
        assertTrue(sender.send())
        assertNull(door.went.single().first)
        assertEquals(CardNote.NO_PICTURE, sender.state.value?.note)
    }

    @Test
    fun `what came back is of the version that was sent, and a yes keeps its first time`() = runTest {
        fun answer(version: Int, answer: String, at: String, words: String? = null) = AgreementPage.Answer(version, answer, words, at)
        val page = AgreementPage("open", AgreementPage.Moment(2, "t0"), AgreementPage.Moment(2, "t1"), listOf(answer(2, "yes", "t3")))
        server.page = page
        val sender = sender()
        assertEquals(PageNews(PageNews.Kind.YES, 2, "t1"), sender.state.value?.news)
        val different = page.copy(answers = listOf(answer(2, "different", "t4", "We said 40%.")) + page.answers)
        assertEquals(PageNews(PageNews.Kind.DIFFERENT, 2, "t4", "We said 40%."), different.news())
        assertEquals(PageNews(PageNews.Kind.READY, 2, "t0"), page.copy(answers = listOf(answer(1, "yes", "t"))).news())
        assertEquals(PageNews.Kind.TAKEN_BACK, page.copy(state = "taken_back").news()?.kind)
        assertEquals(PageNews.Kind.ENDED, page.copy(state = "ended").news()?.kind)
        assertNull(AgreementPage().news())
    }
}
