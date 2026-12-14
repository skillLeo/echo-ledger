package com.echoledger.mobile.ui.v2

import android.app.Application
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.size
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.test.junit4.createComposeRule
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import com.echoledger.mobile.ui.v2.components.EchoToastState
import com.echoledger.mobile.ui.v2.components.liftsToasts
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** How far toasts sit above a page's bottom row ([liftsToasts]): only the page that lifted them puts them down. */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34], application = Application::class)
class ToastLiftTest {
    @get:Rule
    val compose = createComposeRule()

    private val toasts = EchoToastState()
    private var first by mutableStateOf(true)
    private var second by mutableStateOf(false)

    private fun px(dp: Dp) = with(compose.density) { dp.roundToPx() }

    /** A page that comes in lifts the toasts before the one it replaces has gone; that one going leaves the new lift. */
    @Test
    fun aPageGoingAwayLeavesTheLiftOfThePageThatCameIn() {
        compose.setContent {
            Column {
                if (first) Box(Modifier.size(10.dp, 40.dp).liftsToasts(toasts))
                if (second) Box(Modifier.size(10.dp, 60.dp).liftsToasts(toasts))
            }
        }
        compose.runOnIdle { assertEquals(px(40.dp), toasts.lift) }
        compose.runOnIdle { second = true }
        compose.runOnIdle { assertEquals(px(60.dp), toasts.lift) }
        compose.runOnIdle { first = false }
        compose.runOnIdle { assertEquals("the page that came in still lifts them", px(60.dp), toasts.lift) }
        compose.runOnIdle { second = false }
        compose.runOnIdle { assertEquals("no page lifts them: down again", 0, toasts.lift) }
    }
}
