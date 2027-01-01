package com.echoledger.mobile.dictation

import com.echoledger.mobile.core.Owner
import com.echoledger.mobile.data.AppSettings
import java.io.File
import kotlin.concurrent.thread
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.rules.TemporaryFolder

/**
 * Whose the dictated texts on this phone are: the person's who said them. Nobody else ever reads one, and as soon as it is
 * known that somebody else is here they are gone from the phone's storage as well.
 */
class DictationHistoryTest {
    @get:Rule
    val folder = TemporaryFolder()

    private val place = "https://ledger.example.test"
    private val me = "owner@example.test"
    private val other = "other@example.test"
    private val none = emptyList<String>()
    private val file by lazy { File(folder.root, "dictation_history.json") }

    /** Who is signed in on the phone, as its settings say. */
    private var here = AppSettings()

    /** A new one each time, as the keyboard and the pages make them. */
    private val history get() = DictationHistory(file) { here }

    private fun texts() = history.all().map { it.text }

    private fun onDisk() = folder.root.walkTopDown().filter { it.isFile }.joinToString { it.readText() }

    /** The key of a new sign-in is saved: as [email], or (null) nobody has read yet whose account it is. */
    private fun keySaved(email: String?, at: String = place) {
        here = here.copy(serverUrl = at, deviceId = "d", signIns = here.signIns + 2, account = Owner.of(at, email))
    }

    private fun signIn(email: String?, at: String = place) {
        history.settle()
        keySaved(email, at)
        history.settle()
    }

    /** The server has said whose account it is. */
    private fun read(email: String) {
        here = here.copy(account = Owner.of(here.serverUrl!!, email))
        history.settle()
    }

    /** Counted, no device; the account stays known. */
    private fun signOut() {
        here = here.copy(signIns = here.signIns + 1, deviceId = null)
    }

    private fun say(text: String, began: AppSettings = here) = history.add("2027-01-01T08:00:00Z", text, began)

    @Test
    fun `somebody else reads none of it, and it is gone from the storage`() {
        signIn(me)
        say("call the supplier")
        assertEquals(listOf("call the supplier"), texts())
        signOut()

        keySaved(other)
        assertEquals("not for a moment", none, texts())
        history.settle()
        assertFalse(onDisk(), "supplier" in onDisk())

        signOut()
        signIn(me)
        assertEquals("gone is gone", none, texts())
    }

    @Test
    fun `the same person finds it again`() {
        signIn(me)
        say("call the supplier")
        signOut()

        signIn(" Owner@Example.test ", "$place/")
        say("and the bank")

        assertEquals(listOf("and the bank", "call the supplier"), texts())
    }

    @Test
    fun `the same address on another server is somebody else`() {
        signIn(me)
        say("call the supplier")
        signOut()

        signIn(me, "https://other.example.test")

        assertEquals(none, texts())
        assertFalse("supplier" in onDisk())
    }

    @Test
    fun `while nobody has read whose account it is nothing is shown, and nothing is lost for the same person`() {
        signIn(me)
        say("call the supplier")
        signOut()

        signIn(null)
        assertEquals("it may be somebody else", none, texts())
        say("and the bank")
        assertEquals(listOf("and the bank"), texts())

        read(me)
        assertEquals(listOf("and the bank", "call the supplier"), texts())
        signOut()
        signIn(me)
        assertEquals(listOf("and the bank", "call the supplier"), texts())
    }

    @Test
    fun `once it is read as somebody else's the texts before are gone, and theirs stay`() {
        signIn(me)
        say("call the supplier")
        signOut()
        signIn(null)
        say("and the bank")

        here = here.copy(account = Owner.of(place, other))
        assertEquals("not for a moment", listOf("and the bank"), texts())
        history.settle()
        assertFalse("supplier" in onDisk())

        signOut()
        signIn(other)
        assertEquals(listOf("and the bank"), texts())
    }

    @Test
    fun `what was said in an account that nobody ever read is nobody's in the next sign-in`() {
        for (next in listOf(null, me)) {
            signIn(null)
            say("call the supplier")
            assertEquals(listOf("call the supplier"), texts())
            signOut()

            signIn(next)
            assertEquals("$next", none, texts())
            assertFalse("$next", "supplier" in onDisk())
            signOut()
        }
    }

    @Test
    fun `a dictation that began before somebody else signed in is kept nowhere`() {
        signIn(me)
        val began = here
        signOut()
        signIn(other)
        say("mine")

        say("call the supplier", began)

        assertEquals(listOf("mine"), texts())
        assertFalse("supplier" in onDisk())
    }

    @Test
    fun `one that its own person ends after signing out, or in again, is kept for them`() {
        signIn(me)
        val began = here
        signOut()
        say("call the supplier", began)
        signIn(null)
        say("and the bank", began)
        assertEquals("nobody knows yet that it is the same person", none, texts())

        read(me)

        assertEquals(listOf("and the bank", "call the supplier"), texts())
    }

    @Test
    fun `a sign-in that fails takes nothing away`() {
        signIn(me)
        say("call the supplier")
        signOut()
        history.settle()
        // It got as far as naming the account, and its key could not be saved.
        here = here.copy(signIns = here.signIns + 1, account = Owner.of(place, other))
        assertEquals(none, texts())

        signIn(me)

        assertEquals(listOf("call the supplier"), texts())
    }

    @Test
    fun `a list of an older version is that of the account that was here until now`() {
        val before = """[{"at":"2026-10-25T10:00:00Z","text":"call the supplier"}]"""
        signIn(me)
        file.writeText(before)
        assertEquals(listOf("call the supplier"), texts())
        signOut()
        signIn(me)
        assertEquals("the same person's again", listOf("call the supplier"), texts())
        signOut()

        file.writeText(before)
        signIn(other)
        assertEquals(none, texts())
        assertFalse("supplier" in onDisk())
    }

    @Test
    fun `it holds the newest fifty of the person who is here`() {
        signIn(me)
        repeat(DictationHistory.LIMIT) { say("before $it") }
        signOut()
        signIn(other)
        repeat(DictationHistory.LIMIT + 3) { say("note $it") }

        assertEquals((DictationHistory.LIMIT + 2 downTo 3).map { "note $it" }, texts())
    }

    @Test
    fun `a phone that can write no new list keeps none of somebody else's, and all of the same person's`() {
        signIn(me)
        say("call the supplier")
        signOut()
        signIn(null)
        say("and the bank")
        // The place where the new list is written first is taken.
        val taken = File(folder.root, "${file.name}.tmp")
        taken.mkdir()

        read(other)

        assertFalse("supplier" in onDisk())
        assertEquals("better none at all", none, texts())

        say("call the supplier")
        taken.mkdir()
        signOut()
        signIn(other)
        assertEquals("nothing has to be written for the same person", listOf("call the supplier"), texts())
    }

    @Test
    fun `the keyboard and a page at the same moment lose no text`() {
        signIn(me)
        val twoOfThem = listOf(history, history)

        twoOfThem.mapIndexed { i, one ->
            thread { repeat(20) { one.add("2027-01-01T08:00:00Z", "$i-$it", here) } }
        }.forEach { it.join() }

        assertEquals(40, texts().toSet().size)
    }
}
