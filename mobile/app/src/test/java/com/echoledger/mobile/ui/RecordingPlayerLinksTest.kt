package com.echoledger.mobile.ui

import androidx.media3.common.PlaybackException
import androidx.media3.datasource.DataSpec
import androidx.media3.datasource.HttpDataSource
import androidx.test.core.app.ApplicationProvider
import com.echoledger.mobile.testsupport.EndsTheApp
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** A playback link that ran out while the recording page was open (403): a new one, and playback goes on where it was. */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class RecordingPlayerLinksTest {
    @get:Rule(order = Int.MIN_VALUE)
    val endsTheApp = EndsTheApp()

    @androidx.annotation.OptIn(markerClass = [androidx.media3.common.util.UnstableApi::class])
    private fun answered(code: Int) = PlaybackException(
        "Source error",
        HttpDataSource.InvalidResponseCodeException(
            code,
            null,
            null,
            emptyMap(),
            DataSpec(android.net.Uri.parse("http://127.0.0.1:9/old.ogg")),
            ByteArray(0)
        ),
        PlaybackException.ERROR_CODE_IO_BAD_HTTP_STATUS
    )

    @Test
    fun `only a 403 is a link that ran out, and a new one is asked for at most once in 30 seconds`() {
        assertTrue(PlayerLinks.expired(answered(403)))
        assertFalse(PlayerLinks.expired(answered(404)))
        assertFalse(PlayerLinks.expired(PlaybackException("decoder", null, PlaybackException.ERROR_CODE_DECODING_FAILED)))
        assertTrue(PlayerLinks.mayAskAgain(null, 5))
        assertFalse(PlayerLinks.mayAskAgain(1_000, 1_000 + PlayerLinks.ASK_AGAIN_AFTER_MS - 1))
        assertTrue(PlayerLinks.mayAskAgain(1_000, 1_000 + PlayerLinks.ASK_AGAIN_AFTER_MS))
    }

    @Test
    fun `a link that ran out is asked for again and playback goes on at the same spot, never in a loop`() {
        val state = RecordingPlayerState(ApplicationProvider.getApplicationContext(), CoroutineScope(Dispatchers.Unconfined))
        var asked = 0
        state.freshUrl = {
            asked++
            "http://127.0.0.1:9/fresh-$asked.ogg"
        }
        state.load("http://127.0.0.1:9/old.ogg")
        state.jump(42_000)

        state.failed(answered(403), now = 100_000)

        assertEquals(1, asked)
        assertEquals("http://127.0.0.1:9/fresh-1.ogg", state.streaming)
        assertEquals("at the same spot", 42_000L, state.at)
        assertNull(state.error)

        // The new link fails at once too: said, never asked for again in a loop.
        state.failed(answered(403), now = 110_000)
        assertEquals(1, asked)
        assertEquals(RecordingPlayerState.CANT_PLAY, state.error)

        // Much later the link may run out again: a new one once more.
        state.failed(answered(403), now = 200_000)
        assertEquals(2, asked)
        assertNull(state.error)
        state.release()
    }

    @Test
    fun `any other error, or a page that can't ask for a new link, is said at once`() {
        val state = RecordingPlayerState(ApplicationProvider.getApplicationContext(), CoroutineScope(Dispatchers.Unconfined))
        var asked = 0
        state.freshUrl = {
            asked++
            "http://127.0.0.1:9/fresh.ogg"
        }
        state.failed(answered(404), now = 1_000)
        assertEquals(RecordingPlayerState.CANT_PLAY, state.error)
        assertEquals(0, asked)

        val noFresh = RecordingPlayerState(ApplicationProvider.getApplicationContext(), CoroutineScope(Dispatchers.Unconfined))
        noFresh.failed(answered(403), now = 1_000)
        assertEquals(RecordingPlayerState.CANT_PLAY, noFresh.error)

        // No new link to be had: said.
        val none = RecordingPlayerState(ApplicationProvider.getApplicationContext(), CoroutineScope(Dispatchers.Unconfined))
        none.freshUrl = { null }
        none.failed(answered(403), now = 1_000)
        assertEquals(RecordingPlayerState.CANT_PLAY, none.error)
        listOf(state, noFresh, none).forEach { it.release() }
    }
}
