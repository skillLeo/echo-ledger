package com.echoledger.mobile.core

import com.echoledger.mobile.data.AppSettings
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.buildJsonObject
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/**
 * "During calls, keep EchoLedger windows private" as the account keeps it (V23-12, the desktop's V23-11): what the phone
 * reads from `call_rules.preferences`, the merge rule, the one-time turn-on with `private_calls_migrated`, and how the
 * account's value reaches the windows (only new calls; a window the person showed stays shown).
 */
class ShareGuardMemoryTest {
    @Before fun reset() = ShareGuard.resetForTest(platform = 35)

    @After fun clean() = ShareGuard.resetForTest()

    private val migrated = AppSettings(privateCallsMigrated = true)

    @Test
    fun `the account's answer, with the contract's defaults`() {
        assertNull("the flag off: no choices kept", PrivateCalls.read(null))
        assertEquals(PrivateCalls.Account(privateCalls = true, migrated = null), PrivateCalls.read(buildJsonObject {}))
        val off = buildJsonObject {
            put(PrivateCalls.KEY, JsonPrimitive(false))
            put(PrivateCalls.MIGRATED, JsonPrimitive(true))
        }
        assertEquals(PrivateCalls.Account(privateCalls = false, migrated = true), PrivateCalls.read(off))
        val notYet = buildJsonObject { put(PrivateCalls.MIGRATED, JsonPrimitive(false)) }
        assertEquals("the server keeps the marker", false, PrivateCalls.read(notYet)!!.migrated)
        val odd = buildJsonObject { put(PrivateCalls.KEY, JsonPrimitive("yes")) }
        assertTrue("a value that isn't true or false reads as the default", PrivateCalls.read(odd)!!.privateCalls)
    }

    @Test
    fun `the account's value is kept, and nothing is sent once both sides are marked`() {
        val merged = PrivateCalls.merge(migrated, PrivateCalls.Account(privateCalls = false, migrated = true))
        assertEquals(false, merged.settings.accountPrivateCalls)
        assertEquals(emptyList<Pair<String, Boolean>>(), merged.send)
        assertFalse(merged.settings.privateCallsNotice)
    }

    @Test
    fun `someone whose live words were shown gets the switch on once, is told, and both sides are marked`() {
        val merged = PrivateCalls.merge(AppSettings(), PrivateCalls.Account(privateCalls = false, migrated = false))
        assertEquals(true, merged.settings.accountPrivateCalls)
        assertTrue(merged.settings.privateCallsMigrated)
        assertTrue("the one-time notice", merged.settings.privateCallsNotice)
        assertEquals(listOf(PrivateCalls.KEY to true, PrivateCalls.MIGRATED to true), merged.send)
        // The next config says the same: nothing again.
        val again = PrivateCalls.merge(merged.settings, PrivateCalls.Account(privateCalls = true, migrated = true))
        assertEquals(emptyList<Pair<String, Boolean>>(), again.send)
    }

    @Test
    fun `a server that doesn't keep the marker - marked here alone, nothing turned on or sent`() {
        // A new install, a cleared phone or a restore: the account's off stays, and the account is not pushed on.
        val fresh = PrivateCalls.merge(AppSettings(), PrivateCalls.Account(privateCalls = false, migrated = null))
        assertEquals(false, fresh.settings.accountPrivateCalls)
        assertTrue(fresh.settings.privateCallsMigrated)
        assertFalse(fresh.settings.privateCallsNotice)
        assertEquals(emptyList<Pair<String, Boolean>>(), fresh.send)
        // The server learns the marker later: a phone marked here never turns it on.
        val later = PrivateCalls.merge(fresh.settings, PrivateCalls.Account(privateCalls = false, migrated = false))
        assertEquals(false, later.settings.accountPrivateCalls)
        assertEquals(emptyList<Pair<String, Boolean>>(), later.send)
    }

    @Test
    fun `an account another device already turned on is only marked, and a later off is never overridden`() {
        val on = PrivateCalls.merge(AppSettings(), PrivateCalls.Account(privateCalls = true, migrated = false))
        assertEquals(listOf(PrivateCalls.MIGRATED to true), on.send)
        assertFalse(on.settings.privateCallsNotice)
        val marked = PrivateCalls.merge(AppSettings(), PrivateCalls.Account(privateCalls = false, migrated = true))
        assertEquals("another device marked it: the person's off stays", false, marked.settings.accountPrivateCalls)
        assertEquals(emptyList<Pair<String, Boolean>>(), marked.send)
        val later = PrivateCalls.merge(on.settings, PrivateCalls.Account(privateCalls = false, migrated = false))
        assertEquals("marked here already: the person's off stays", false, later.settings.accountPrivateCalls)
    }

    @Test
    fun `a change made here and not yet sent wins over the account's, and is sent again`() {
        val chosen = PrivateCalls.chosen(migrated, on = false)
        assertEquals(false, chosen.privateCallsPending)
        val merged = PrivateCalls.merge(chosen, PrivateCalls.Account(privateCalls = true, migrated = true))
        assertEquals(false, merged.settings.accountPrivateCalls)
        assertEquals(listOf(PrivateCalls.KEY to false), merged.send)
    }

    @Test
    fun `turning the switch hides the notice, and a phone without the account's value starts windows Private`() {
        val told = migrated.copy(privateCallsNotice = true)
        assertFalse(PrivateCalls.chosen(told, on = true).privateCallsNotice)
        assertTrue(PrivateCalls.default(AppSettings()))
        assertFalse(PrivateCalls.default(AppSettings(accountPrivateCalls = false)))
    }

    @Test
    fun `account true and a window the person showed during a call - still shown after a sync`() {
        ShareGuard.setAccountDefault(private = true, kept = true)
        ShareGuard.setCall(true)
        ShareGuard.opened(LiveWindow.CAPTIONS)
        ShareGuard.toggleCapture(LiveWindow.CAPTIONS)
        assertFalse(ShareGuard.hides(LiveWindow.CAPTIONS))
        // The next config brings the account's value again, and then the same after a round trip through off.
        ShareGuard.setAccountDefault(private = true, kept = true)
        assertFalse(ShareGuard.hides(LiveWindow.CAPTIONS))
        ShareGuard.setAccountDefault(private = false, kept = true)
        ShareGuard.setAccountDefault(private = true, kept = true)
        assertFalse("a sync never re-hides a window the person showed", ShareGuard.hides(LiveWindow.CAPTIONS))
        // Even once the call ends, while it stays open.
        ShareGuard.setCall(false)
        assertFalse(ShareGuard.hides(LiveWindow.CAPTIONS))
    }
}
