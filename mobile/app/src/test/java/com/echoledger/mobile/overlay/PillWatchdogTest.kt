package com.echoledger.mobile.overlay

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/** No ghost pills (PILL-01, PILL-08): three looks in a row without a recording or a save close the pill. */
class PillWatchdogTest {
    @Test
    fun `three looks in a row without a recording close the pill`() {
        val dog = PillWatchdog()
        assertFalse(dog.check(recording = false, saving = false))
        assertFalse(dog.check(recording = false, saving = false))
        assertTrue(dog.check(recording = false, saving = false))
    }

    @Test
    fun `a recording or a save in between starts the count again`() {
        val dog = PillWatchdog()
        assertFalse(dog.check(false, false))
        assertFalse(dog.check(false, false))
        assertFalse("recording again", dog.check(recording = true, saving = false))
        assertFalse(dog.check(false, false))
        assertFalse(dog.check(false, false))
        assertFalse("still saving the last one", dog.check(recording = false, saving = true))
        assertFalse(dog.check(false, false))
        assertFalse(dog.check(false, false))
        assertTrue(dog.check(false, false))
    }

    @Test
    fun `a recording under way never closes the pill`() {
        val dog = PillWatchdog()
        repeat(100) { assertFalse(dog.check(recording = true, saving = false)) }
    }

    @Test
    fun `a pill opened again counts from nothing`() {
        val dog = PillWatchdog()
        dog.check(false, false)
        dog.check(false, false)
        dog.reset()
        assertFalse(dog.check(false, false))
        assertFalse(dog.check(false, false))
        assertTrue(dog.check(false, false))
        assertEquals(3, PillWatchdog.MISSES)
        assertEquals(1_000L, PillWatchdog.EVERY_MS)
    }
}
