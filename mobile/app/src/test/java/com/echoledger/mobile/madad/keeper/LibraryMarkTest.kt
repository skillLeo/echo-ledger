package com.echoledger.mobile.madad.keeper

import com.echoledger.mobile.madad.keeper.LibraryMark.Kept
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/** A crash that nobody can catch costs one call its checks, a second one the version; everything else costs nothing. */
class LibraryMarkTest {
    private var kept = Kept(0)
    private val store = object : LibraryMark.Store {
        override fun read() = kept

        override fun write(kept: Kept) {
            this@LibraryMarkTest.kept = kept
        }
    }

    /** The times of the native crashes Android knows of; null: this Android can't say. */
    private var crashes: List<Long>? = emptyList()

    /** The app as it starts: nothing but [kept] is left of the one before. */
    private fun app(version: Int = 17) = LibraryMark(store, version) { since -> crashes?.any { it >= since } }

    @Test
    fun `calls that end well leave no mark`() {
        val app = app()
        repeat(3) {
            assertTrue(app.mayWork(1_000L * it + 1))
            assertEquals(1_000L * it + 1, kept.sinceMs)
            app.done()
            assertEquals(Kept(17), kept)
        }
    }

    @Test
    fun `after a native crash one call goes without it, after the second one every call until the update`() {
        assertTrue(app().mayWork(1_000))
        crashes = listOf(1_500)
        assertFalse("the next call", app().mayWork(2_000))
        val third = app()
        assertTrue("the one after it", third.mayWork(3_000))
        third.done()
        assertTrue(app().mayWork(4_000))
        crashes = listOf(1_500, 4_500)
        repeat(4) { assertFalse(app().mayWork(5_000L + it)) }
        assertTrue("another version brings another library", app(version = 18).mayWork(6_000))
    }

    @Test
    fun `an app that ended for another reason, or crashed before the call, uses it on`() {
        crashes = listOf(500)
        repeat(5) { assertTrue(app().mayWork(1_000L + it)) }
    }

    @Test
    fun `where Android gives no reason only two ends in a row count`() {
        crashes = null
        assertTrue(app().mayWork(1_000))
        val second = app()
        assertTrue("once can be anything", second.mayWork(2_000))
        second.done()
        assertTrue(app().mayWork(3_000))
        assertTrue(app().mayWork(4_000))
        assertFalse("twice in a row", app().mayWork(5_000))
        assertTrue(app().mayWork(6_000))
    }

    @Test
    fun `a call that begins while the last one still ends is no crash`() {
        val app = app()
        assertTrue(app.mayWork(1_000))
        assertTrue(app.mayWork(2_000))
        app.done()
        assertEquals("the second one still works", 1_000, kept.sinceMs)
        app.done()
        assertEquals(0, kept.sinceMs)
    }
}
