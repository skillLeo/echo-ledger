package com.echoledger.mobile.recording

import com.echoledger.mobile.core.Owner
import com.echoledger.mobile.core.PlanState
import com.echoledger.mobile.data.AppSettings
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** Whose a recording is when the account changes while it runs: the one it began under. */
class RecordingOwnerTest {
    private val place = "https://ledger.example.com"
    private val ana = Owner.of(place, "ana@example.com")
    private val ben = Owner.of(place, "ben@example.com")
    private val asAna = AppSettings(serverUrl = place, deviceId = "d1", signIns = 2, account = ana)

    private val unread = Owner.of(place, null)

    /** Signed in, and nobody has read whose account it is: the phone names its server alone. */
    private val asUnread = asAna.copy(account = unread)

    /** As a sign-out leaves them: counted, no device; the account stays known. */
    private fun AppSettings.signedOut() = copy(signIns = signIns + 1, deviceId = null)

    /** As a sign-in without a typed email leaves them until the server has said whose it is. The same phone gets its device again. */
    private fun AppSettings.signingIn() = copy(serverUrl = place, signIns = signIns + 2, deviceId = "d1", account = Owner.of(place, null))

    private fun AppSettings.signedInAs(account: Owner) = signingIn().copy(account = account)

    @Test
    fun `someone else who signs in while it runs gets none of it`() {
        val owner = RecordingOwner(asAna)
        val asBen = asAna.signedOut().signedInAs(ben)

        assertTrue(owner.left(asBen))
        assertEquals("its note", ana, owner.account(asBen))
        assertEquals("the stored recording", ana, owner.heldFor(asBen))

        val elsewhere = Owner.of("https://other.example.com", "ana@example.com")
        val there = asBen.copy(serverUrl = elsewhere.server, account = elsewhere)
        assertEquals("the same address on another server", ana, owner.heldFor(there))
    }

    @Test
    fun `the same account again, or nobody, leaves it as ever`() {
        val owner = RecordingOwner(asAna)

        assertFalse(owner.left(asAna))
        assertNull("nothing changed", owner.heldFor(asAna))
        assertNull("signed out", owner.heldFor(asAna.signedOut()))
        assertNull("signed in again", owner.heldFor(asAna.signedOut().signedInAs(ana)))
        assertEquals("its note", ana, owner.account(asAna.signedOut()))
    }

    @Test
    fun `a phone that never had an account gives it to the first one that signs in`() {
        val owner = RecordingOwner(AppSettings())

        assertNull(owner.heldFor(AppSettings()))
        assertNull(owner.heldFor(AppSettings().signedInAs(ben)))
        assertNull("its note", owner.account(AppSettings().signedInAs(ben)))
    }

    /** A sign-in without a typed email is in use before the server's first answer says whose it is: the phone names only the server. */
    @Test
    fun `begun before a sign-in knows whose it is, it belongs to that sign-in`() {
        val learning = asAna.signedOut().signingIn()
        val owner = RecordingOwner(learning)
        val asBen = learning.copy(account = ben)

        assertNull(owner.heldFor(asBen))
        assertEquals("its note", ben, owner.account(asBen))
        assertEquals("and Ana, back after him, gets none of it", ben, owner.heldFor(asBen.signedOut().signedInAs(ana)))
    }

    /** Only the server can tell then whether it is that account which is back: by the project. */
    @Test
    fun `in a project it stays with an account nobody ever read once someone has signed in since`() {
        val asBen = asUnread.signedOut().signedInAs(ben)
        val owner = RecordingOwner(asUnread, project = "p1")

        assertEquals("its note", unread, owner.account(asBen))
        assertEquals("the stored recording", unread, owner.heldFor(asBen))
        assertEquals("before it is known who that is", unread, owner.heldFor(asUnread.signedOut().signingIn()))
        assertNull("in no project it goes on as before", RecordingOwner(asUnread).heldFor(asBen))
    }

    /** As a phone keeps it that was paired before accounts were known. The next sign-in marks what is in the library by then. */
    @Test
    fun `on a phone that names no account it is marked once someone has signed in, and not by a sign-out`() {
        val asNobody = asAna.copy(account = null)
        val owner = RecordingOwner(asNobody, project = "p1")

        assertNull("nothing changed", owner.heldFor(asNobody))
        assertNull("signed out", owner.heldFor(asNobody.signedOut()))
        assertEquals("signed in", unread, owner.heldFor(asNobody.signedOut().signedInAs(ben)))
    }

    @Test
    fun `while the sign-in it began under holds it is that one's, whatever becomes known of it`() {
        val began = asUnread.copy(plan = PlanState(workspaceId = 1))
        val owner = RecordingOwner(began, project = "p1")

        assertNull("nothing changed", owner.heldFor(began))
        assertNull("another workspace of the same account", owner.heldFor(began.copy(plan = PlanState(workspaceId = 2))))
        assertNull("its account is read", owner.heldFor(began.copy(account = ana)))
        assertEquals("and by then it is hers", ana, owner.heldFor(began.copy(account = ana).signedOut().signedInAs(ben)))
    }

    @Test
    fun `in a project the same known account keeps it as ever, and nobody else gets it`() {
        val owner = RecordingOwner(asAna, project = "p1")

        assertNull("signed out", owner.heldFor(asAna.signedOut()))
        assertNull("signed in again", owner.heldFor(asAna.signedOut().signedInAs(ana)))
        assertEquals("someone else", ana, owner.heldFor(asAna.signedOut().signedInAs(ben)))
    }

    @Test
    fun `the phone's key is there for it only while the sign-in it began under holds`() {
        val owner = RecordingOwner(asAna)
        fun key(now: AppSettings) = runBlocking { owner.key({ "the phone's key" }, { now }) }

        assertEquals("the phone's key", key(asAna))
        assertNull("signed out", key(asAna.signedOut()))
        assertNull("someone else", key(asAna.signedOut().signedInAs(ben)))
        assertNull("before that one's account is known", key(asAna.signedOut().signingIn()))
        assertNull("her own next sign-in", key(asAna.signedOut().signedInAs(ana)))
    }

    /** A sign-in counts itself before it saves its key, so a look at the sign-in after the key was taken is sure. */
    @Test
    fun `a sign-in that comes while the key is being taken gives it none`() {
        val owner = RecordingOwner(asAna)
        var now = asAna

        val key = runBlocking {
            owner.key(
                {
                    now = asAna.signedOut().signingIn()
                    "the next one's key"
                },
                { now }
            )
        }

        assertNull(key)
    }
}
