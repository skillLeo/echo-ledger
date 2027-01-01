package com.echoledger.mobile.core

import com.echoledger.mobile.data.LocalRecording
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** Whose waiting recordings these are (since v1.5, the desktop app's rule): they upload only for the account that made them. */
class OwnerTest {
    private val ana = Owner.of("https://ledger.example.com/", " Ana@Example.com ")
    private val omar = Owner.of("https://ledger.example.com", "omar@example.com")
    private val serverOnly = Owner.of("https://ledger.example.com", null)

    private fun rec(id: String, owner: Owner? = null, project: String? = null, picked: String? = null) = LocalRecording(
        id = id, sourceApp = "voice_note", startedAt = "2026-11-06T10:00:00Z", endedAt = "2026-11-06T10:01:00Z", durationMs = 60_000,
        mime = "audio/ogg", codec = "opus", channels = 1, sampleRate = 48_000, plainSize = 1, sha256 = "x", state = "queued", owner = owner,
        clientId = project, pickedFile = picked
    )

    @Test
    fun `the words of a waiting recording are for its own person alone`() {
        fun read(owner: Owner?, reader: Owner?) = Owner.mayRead(owner, reader)
        assertTrue("her own", read(ana, ana))
        assertFalse("another person's", read(ana, omar))
        assertTrue("no account of its own: the one that is here", read(null, omar))
        assertTrue("also while that one's email is not known yet", read(null, serverOnly))
        assertFalse("her own, but nobody knows yet who is here", read(ana, serverOnly))
        for (reader in listOf(ana, omar, serverOnly)) assertFalse("nobody can tell whose it is", read(serverOnly, reader))
        for (owner in listOf(ana, serverOnly, null)) assertFalse("nobody is signed in", read(owner, null))
        assertTrue("nobody ever was: whoever holds the phone", read(null, Owner.NOBODY_YET))
        for (owner in listOf(ana, serverOnly)) assertFalse("but never what an account made", read(owner, Owner.NOBODY_YET))
        assertFalse("the same email on another server", read(ana, Owner.of("https://other.example.com", "ana@example.com")))
    }

    @Test
    fun `an account is its server and its email, written one way`() {
        assertEquals(Owner("https://ledger.example.com", "ana@example.com"), ana)
        assertEquals("ana@example.com", ana.label())
        assertEquals("ledger.example.com", serverOnly.label())
    }

    @Test
    fun `surely the same person are two accounts that were read and are one`() {
        assertTrue(Owner.samePerson(ana, Owner.of("https://LEDGER.example.com", "ana@example.com")))
        assertFalse(Owner.samePerson(ana, omar))
        assertFalse(Owner.samePerson(ana, Owner.of("https://other.example.com", "ana@example.com")))
        // One that could not be read counts as somebody else, whichever of the two it is.
        for (unread in listOf(serverOnly, null)) {
            assertFalse(Owner.samePerson(unread, ana))
            assertFalse(Owner.samePerson(ana, unread))
            assertFalse(Owner.samePerson(unread, unread))
        }
    }

    @Test
    fun `a recording uploads only for the account that made it, on its server`() {
        assertTrue(Owner.mayUpload(null, ana))
        assertTrue(Owner.mayUpload(ana, Owner.of("https://LEDGER.example.com", "ana@example.com")))
        assertFalse(Owner.mayUpload(ana, omar))
        assertFalse(Owner.mayUpload(ana, Owner.of("https://other.example.com", "ana@example.com")))
        // A known account never uploads while the one signed in is unknown; a server-only one goes with its server.
        assertFalse(Owner.mayUpload(ana, serverOnly))
        assertTrue(Owner.mayUpload(serverOnly, ana))
        assertFalse(Owner.mayUpload(ana, null))
        assertNull(Owner.heldFor(null, omar))
        assertEquals(ana, Owner.heldFor(ana, omar))
    }

    @Test
    fun `signing in as someone else stamps the recordings made before with the account they were made under`() {
        val recordings = listOf(rec("a"), rec("b"), rec("c", owner = omar))
        val stamped = Owner.stamp(recordings, previous = ana, next = omar)
        assertEquals(listOf("a", "b"), stamped.map { it.id })
        assertTrue(stamped.all { it.owner == ana })
        // The same account again, a first sign-in, or an install from before v1.5 on the same server: nothing changes.
        assertTrue(Owner.stamp(recordings, previous = ana, next = Owner.of("https://ledger.example.com", "ANA@example.com")).isEmpty())
        assertTrue(Owner.stamp(recordings, previous = null, next = omar).isEmpty())
        assertTrue(Owner.stamp(recordings, previous = serverOnly, next = omar).isEmpty())
    }

    @Test
    fun `while nobody can say whether it is someone else only the recordings in a project are stamped`() {
        val recordings = listOf(
            rec("in a project", project = "p"),
            rec("in none"),
            rec("a file picked for its call", picked = "q"),
            rec("both", project = "p", picked = "q"),
            rec("of someone known", owner = omar, project = "p")
        )
        val stamped = Owner.stampUnsure(recordings, previous = serverOnly, next = omar)
        assertEquals(listOf("in a project", "both"), stamped.map { it.id })
        assertTrue(stamped.all { it.owner == serverOnly })
        // They may still go out, but the phone isn't sure whose they are; of every other recording it is.
        assertTrue(stamped.all { Owner.mayUpload(it.owner, omar) })
        assertFalse(Owner.sure(serverOnly))
        assertTrue(Owner.sure(null))
        assertTrue(Owner.sure(ana))
        // And they don't become Omar's when a third person signs in after him.
        assertTrue(Owner.stamp(stamped, previous = omar, next = ana).isEmpty())
    }

    @Test
    fun `after a known account or on another server all of them are stamped as before, in a project or not`() {
        val recordings = listOf(rec("a", project = "p"), rec("b"), rec("c", owner = omar, project = "p"))
        assertEquals(listOf("a", "b"), Owner.stamp(recordings, previous = ana, next = omar).map { it.id })
        assertTrue(Owner.stampUnsure(recordings, previous = ana, next = omar).isEmpty())
        val elsewhere = Owner.of("https://other.example.com", "omar@example.com")
        assertEquals(listOf("a", "b"), Owner.stamp(recordings, previous = serverOnly, next = elsewhere).map { it.id })
        assertTrue(Owner.stampUnsure(recordings, previous = serverOnly, next = elsewhere).isEmpty())
        // A first sign-in stamps none.
        assertTrue(Owner.stampUnsure(recordings, previous = null, next = omar).isEmpty())
    }

    /** One that no sign-in could stamp, for it was not in the library yet: its owner is worked out by the same rule. */
    @Test
    fun `one that was still running at that sign-in stays with such an account only when it is in a project`() {
        assertEquals(serverOnly, Owner.keptFor(serverOnly, omar, inProject = true, newSignIn = true))
        assertEquals("nor read since", serverOnly, Owner.keptFor(serverOnly, serverOnly, inProject = true, newSignIn = true))
        assertNull("in no project", Owner.keptFor(serverOnly, omar, inProject = false, newSignIn = true))
        assertNull("the sign-in it was made in", Owner.keptFor(serverOnly, omar, inProject = true, newSignIn = false))
        assertNull(Owner.keptFor(serverOnly, serverOnly, inProject = true, newSignIn = false))
    }

    @Test
    fun `one made under a known account or on another server is held as before, in a project or not`() {
        val elsewhere = Owner.of("https://other.example.com", null)
        for (inProject in listOf(true, false)) {
            for (newSignIn in listOf(true, false)) {
                fun kept(made: Owner?, current: Owner?) = Owner.keptFor(made, current, inProject, newSignIn)
                assertEquals(ana, kept(ana, omar))
                assertEquals("until it is known who is here", ana, kept(ana, serverOnly))
                assertNull("the same account again", kept(ana, ana))
                assertEquals(elsewhere, kept(elsewhere, omar))
                assertNull("made under none", kept(null, omar))
            }
        }
    }

    /** What a sign-in writes to the recordings on the phone, for a list that was read before it. */
    @Test
    fun `a list read before a sign-in gets the owners that the sign-in gives its recordings`() {
        val read = listOf(rec("free"), rec("filed", project = "p"), rec("his", omar))
        fun owners(previous: Owner?, next: Owner) = Owner.marked(read, previous, next).map { it.owner }
        assertEquals("somebody else", listOf(ana, ana, omar), owners(ana, omar))
        assertEquals("the same person", listOf(null, null, omar), owners(ana, ana))
        assertEquals("the first person", listOf(null, null, omar), owners(null, ana))
        assertEquals("nobody can say: only what is in a project", listOf(null, serverOnly, omar), owners(serverOnly, ana))
    }
}
