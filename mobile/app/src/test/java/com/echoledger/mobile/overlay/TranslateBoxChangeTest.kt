package com.echoledger.mobile.overlay

import android.content.Context
import android.view.View
import androidx.test.core.app.ApplicationProvider
import com.echoledger.mobile.translate.BoxBackground
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * Live Translate's box from Android 15, until the phone is checked there: "Private · Change". Locked, every touch goes
 * to the game, so Change is no button; unlocked (the box takes a touch), a tap on Change opens Privacy & data.
 */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [35])
@GraphicsMode(GraphicsMode.Mode.NATIVE)
class TranslateBoxChangeTest {
    private fun box(): TranslateTextView {
        val view = TranslateTextView(ApplicationProvider.getApplicationContext<Context>(), subtitles = false)
        view.style(16, 2, BoxBackground.DARK, showOriginal = false, language = "en")
        view.share(true)
        val height = view.preferredHeight()
        view.measure(
            View.MeasureSpec.makeMeasureSpec(WIDTH, View.MeasureSpec.EXACTLY),
            View.MeasureSpec.makeMeasureSpec(height, View.MeasureSpec.EXACTLY)
        )
        view.layout(0, 0, WIDTH, height)
        return view
    }

    /** Along the box's last line, where a tap reaches Change. */
    private fun TranslateTextView.changeXs(): List<Int> = (0..WIDTH step 2).filter { changeAt(it.toFloat(), height - 2f) }

    @Test
    fun `Change is a button only while the box is unlocked, and only Change itself`() {
        val view = box()
        assertTrue("locked: no Change to tap", view.changeXs().isEmpty())
        view.setEditing(true)
        val xs = view.changeXs()
        assertTrue("unlocked: Change takes a tap", xs.isNotEmpty())
        // After "Private · ", so a tap on Private is still Done.
        assertTrue("not on Private: $xs", xs.first() > WIDTH / 20)
        assertFalse("not above the line", view.changeAt(xs[xs.size / 2].toFloat(), 1f))
        view.setEditing(false)
        assertTrue("locked again", view.changeXs().isEmpty())
    }

    private companion object {
        const val WIDTH = 600
    }
}
