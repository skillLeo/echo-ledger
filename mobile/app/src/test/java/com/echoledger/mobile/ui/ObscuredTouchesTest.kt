package com.echoledger.mobile.ui

import android.content.Intent
import android.view.InputDevice
import android.view.MotionEvent
import android.view.Window
import androidx.compose.ui.test.junit4.createEmptyComposeRule
import com.echoledger.mobile.MainActivity
import com.echoledger.mobile.share.ShareImportActivity
import com.echoledger.mobile.share.ShareIntoPrepActivity
import com.echoledger.mobile.testsupport.AppTest
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test

/**
 * Tapjacking (minSdk 29: Android 10 and 11 let another app's window pass taps through itself): the app's screens and its
 * share screens drop a tap that reached them through another app's window, and take a plain one.
 */
class ObscuredTouchesTest : AppTest() {
    @get:Rule
    val compose = createEmptyComposeRule()

    private fun tap(flags: Int): MotionEvent = MotionEvent.obtain(
        0L,
        0L,
        MotionEvent.ACTION_DOWN,
        1,
        arrayOf(
            MotionEvent.PointerProperties().apply {
                id = 0
                toolType = MotionEvent.TOOL_TYPE_FINGER
            }
        ),
        arrayOf(
            MotionEvent.PointerCoords().apply {
                x = 40f
                y = 40f
            }
        ),
        0,
        0,
        1f,
        1f,
        0,
        0,
        InputDevice.SOURCE_TOUCHSCREEN,
        flags
    )

    private fun assertDropsObscuredTaps(window: Window) {
        val root = window.decorView
        assertTrue(root.filterTouchesWhenObscured)
        assertFalse(
            "a tap through another app's window is dropped",
            root.onFilterTouchEventForSecurity(tap(MotionEvent.FLAG_WINDOW_IS_OBSCURED))
        )
        assertTrue("a plain tap goes through", root.onFilterTouchEventForSecurity(tap(0)))
        assertTrue(
            "a tap beside another app's window goes through",
            root.onFilterTouchEventForSecurity(tap(MotionEvent.FLAG_WINDOW_IS_PARTIALLY_OBSCURED))
        )
    }

    private fun shared(text: String) = Intent(Intent.ACTION_SEND).setType("text/plain").putExtra(Intent.EXTRA_TEXT, text)

    @Test
    fun `the app's screen drops taps that come through another app's window`() {
        assertDropsObscuredTaps(buildActivity(MainActivity::class.java).create().get().window)
    }

    @Test
    fun `the share screens drop them too`() {
        assertDropsObscuredTaps(buildActivity(ShareImportActivity::class.java, shared("A voice note")).create().get().window)
        assertDropsObscuredTaps(buildActivity(ShareIntoPrepActivity::class.java, shared("The job: senior designer")).create().get().window)
    }
}
