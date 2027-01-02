package com.echoledger.mobile.overlay

import android.content.Context
import android.view.View
import androidx.test.core.app.ApplicationProvider
import com.echoledger.mobile.testsupport.EndsTheApp
import com.echoledger.mobile.translate.BoxBackground
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertTrue
import org.junit.Rule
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
    @get:Rule(order = Int.MIN_VALUE)
    val endsTheApp = EndsTheApp()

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

    @Test
    fun `a tap on Change opens Privacy and data and locks the box again`() {
        org.robolectric.shadows.ShadowSettings.setCanDrawOverlays(true)
        val app = ApplicationProvider.getApplicationContext<android.app.Application>()
        val did = mutableListOf<String>()
        val overlay = TranslateOverlay(app, subtitles = false, actions = Actions(did))
        try {
            assertTrue(overlay.show(null, 0.8f, showGrip = false))
            overlay.state(com.echoledger.mobile.translate.BoxState.EDIT)
            val wm = app.getSystemService(android.view.WindowManager::class.java)
            val text = org.robolectric.shadow.api.Shadow.extract<org.robolectric.shadows.ShadowWindowManagerImpl>(wm).views
                .filterIsInstance<TranslateTextView>().single()
            val height = text.preferredHeight()
            text.measure(
                View.MeasureSpec.makeMeasureSpec(WIDTH, View.MeasureSpec.EXACTLY),
                View.MeasureSpec.makeMeasureSpec(height, View.MeasureSpec.EXACTLY)
            )
            text.layout(0, 0, WIDTH, height)
            val x = text.changeXs().let { it[it.size / 2].toFloat() }
            val y = height - 2f
            for (action in listOf(android.view.MotionEvent.ACTION_DOWN, android.view.MotionEvent.ACTION_UP)) {
                val e = android.view.MotionEvent.obtain(0L, 0L, action, x, y, 0)
                text.dispatchTouchEvent(e)
                e.recycle()
            }
            assertEquals("the box locks again, as Done", 1, did.count { it == "done" })
            val opened = org.robolectric.Shadows.shadowOf(app).nextStartedActivity
            assertNotNull("Privacy & data opens", opened)
            assertEquals(
                com.echoledger.mobile.MainActivity.OPEN_SETTINGS_PREFIX + com.echoledger.mobile.ui.v2.components.SHARE_SETTING,
                opened.getStringExtra(com.echoledger.mobile.MainActivity.EXTRA_OPEN)
            )
        } finally {
            overlay.hideAll()
            com.echoledger.mobile.core.ShareGuard.resetForTest()
        }
    }

    private class Actions(val did: MutableList<String>) : TranslateBoxActions {
        override fun onGripTap() = Unit

        override fun onDone() {
            did += "done"
        }

        override fun onTouched() = Unit

        override fun onPause() = Unit

        override fun onResume() = Unit

        override fun onHide() = Unit

        override fun onStop() = Unit

        override fun onTextSize(step: Int) = Unit

        override fun onOpacity(step: Float) = Unit

        override fun onToggleOriginal() = Unit

        override fun onLanguage() = Unit

        override fun onPlaced(placement: com.echoledger.mobile.translate.BoxPlacement) = Unit
    }

    private companion object {
        const val WIDTH = 600
    }
}
