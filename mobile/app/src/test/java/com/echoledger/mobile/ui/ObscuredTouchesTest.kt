package com.echoledger.mobile.ui

import android.app.Activity
import android.content.Intent
import android.view.InputDevice
import android.view.MotionEvent
import android.view.View
import androidx.compose.ui.test.junit4.createEmptyComposeRule
import com.echoledger.mobile.MainActivity
import com.echoledger.mobile.share.ShareImportActivity
import com.echoledger.mobile.share.ShareIntoPrepActivity
import com.echoledger.mobile.testsupport.AppTest
import java.time.Duration
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.robolectric.shadows.ShadowSystemClock
import org.robolectric.shadows.ShadowToast

/**
 * Tapjacking (minSdk 29: Android 10 and 11 let another app's window pass taps through itself): the app's screens and its
 * share screens drop a tap that reached them through another app's window, and take a plain one.
 */
class ObscuredTouchesTest : AppTest() {
    @get:Rule
    val compose = createEmptyComposeRule()

    private val covered = "Another app covers EchoLedger, so taps don't work. Turn off screen filters."

    private fun shared(text: String) = Intent(Intent.ACTION_SEND).setType("text/plain").putExtra(Intent.EXTRA_TEXT, text)

    @Test
    fun `the app's screen drops taps that come through another app's window`() {
        assertDropsObscuredTaps(buildActivity(MainActivity::class.java).create().get().window.decorView)
    }

    @Test
    fun `a dropped tap says why, once a minute, and a plain tap says nothing`() {
        DroppedTapNotice.reset()
        val screen = buildActivity(MainActivity::class.java).create().get()
        val toasts = { ShadowToast.shownToastCount() }
        screen.dispatchTouchEvent(fingerDown(0))
        screen.dispatchTouchEvent(fingerDown(MotionEvent.FLAG_WINDOW_IS_PARTIALLY_OBSCURED))
        assertEquals("plain taps say nothing", 0, toasts())
        screen.dispatchTouchEvent(fingerDown(MotionEvent.FLAG_WINDOW_IS_OBSCURED))
        assertEquals(1, toasts())
        assertEquals(covered, ShadowToast.getTextOfLatestToast())
        screen.dispatchTouchEvent(fingerDown(MotionEvent.FLAG_WINDOW_IS_OBSCURED))
        assertEquals("said once a minute", 1, toasts())
        ShadowSystemClock.advanceBy(Duration.ofMillis(DroppedTapNotice.EVERY_MS))
        screen.dispatchTouchEvent(fingerDown(MotionEvent.FLAG_WINDOW_IS_OBSCURED))
        assertEquals("and again after it", 2, toasts())
    }

    @Test
    fun `the share screens say why too`() {
        saysWhy(buildActivity(ShareImportActivity::class.java, shared("A voice note")).create().get())
        saysWhy(buildActivity(ShareIntoPrepActivity::class.java, shared("The job: senior designer")).create().get())
    }

    private fun saysWhy(screen: Activity) {
        DroppedTapNotice.reset()
        val before = ShadowToast.shownToastCount()
        screen.dispatchTouchEvent(fingerDown(MotionEvent.FLAG_WINDOW_IS_OBSCURED))
        assertEquals("${screen.javaClass.simpleName} says one thing", before + 1, ShadowToast.shownToastCount())
        assertEquals(covered, ShadowToast.getTextOfLatestToast())
    }

    @Test
    fun `the share screens drop them too`() {
        assertDropsObscuredTaps(buildActivity(ShareImportActivity::class.java, shared("A voice note")).create().get().window.decorView)
        assertDropsObscuredTaps(
            buildActivity(ShareIntoPrepActivity::class.java, shared("The job: senior designer")).create().get().window.decorView
        )
    }
}

/** A finger's touch with the window flags Android sets on it ([MotionEvent.FLAG_WINDOW_IS_OBSCURED]…). */
internal fun fingerDown(flags: Int): MotionEvent = MotionEvent.obtain(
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

/** What [root], a window's root view, gets wrong about taps through another app's window (nothing: it drops them). */
internal fun obscuredTapProblems(root: View): List<String> = listOfNotNull(
    "leaves filterTouchesWhenObscured off".takeUnless { root.filterTouchesWhenObscured },
    "takes a tap through another app's window"
        .takeIf { root.onFilterTouchEventForSecurity(fingerDown(MotionEvent.FLAG_WINDOW_IS_OBSCURED)) },
    "drops a plain tap".takeUnless { root.onFilterTouchEventForSecurity(fingerDown(0)) },
    "drops a tap beside another app's window"
        .takeUnless { root.onFilterTouchEventForSecurity(fingerDown(MotionEvent.FLAG_WINDOW_IS_PARTIALLY_OBSCURED)) }
)

/** [root], a window's root view, drops a tap that came through another app's window and takes the others. */
internal fun assertDropsObscuredTaps(root: View) = assertEquals(emptyList<String>(), obscuredTapProblems(root))
