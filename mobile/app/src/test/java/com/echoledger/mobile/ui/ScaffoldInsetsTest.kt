package com.echoledger.mobile.ui

import android.view.ViewGroup
import androidx.activity.ComponentActivity
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.statusBarsPadding
import androidx.compose.material3.Scaffold
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.unit.dp
import androidx.core.graphics.Insets
import androidx.core.view.ViewCompat
import androidx.core.view.WindowCompat
import androidx.core.view.WindowInsetsCompat
import com.echoledger.mobile.testsupport.EndsTheApp
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/**
 * The app's screens sit under its Scaffold, which pads them for the status bar and the navigation bar. A screen of the
 * new design pads for the bars itself (the shell, a recording page shown on its own), so the Scaffold has to mark them
 * as used: otherwise the status bar's height is added twice, the empty space the owner saw above the recording page's
 * back arrow (PLAN_BUGS_PILL section 7), and the navigation bar's twice under the bottom bar.
 */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34], qualifiers = "w360dp-h780dp-mdpi")
class ScaffoldInsetsTest {
    @get:Rule(order = Int.MIN_VALUE)
    val endsTheApp = EndsTheApp()

    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    @Test
    fun aScreenThatPadsForTheBarsItselfGetsEachBarOnce() {
        compose.runOnUiThread { WindowCompat.setDecorFitsSystemWindows(compose.activity.window, false) }
        compose.setContent {
            Scaffold { padding ->
                ScaffoldBody(padding) {
                    Column(Modifier.fillMaxSize().statusBarsPadding().navigationBarsPadding()) {
                        Box(Modifier.size(10.dp).testTag("top"))
                        Box(Modifier.weight(1f))
                        Box(Modifier.size(10.dp).testTag("bottom"))
                    }
                }
            }
        }
        val bars = WindowInsetsCompat.Builder()
            .setInsets(WindowInsetsCompat.Type.statusBars(), Insets.of(0, STATUS, 0, 0))
            .setInsets(WindowInsetsCompat.Type.navigationBars(), Insets.of(0, 0, 0, NAVIGATION))
            .build()
        compose.runOnUiThread {
            ViewCompat.dispatchApplyWindowInsets(compose.activity.findViewById<ViewGroup>(android.R.id.content), bars)
        }
        compose.waitForIdle()
        val root = compose.activity.findViewById<ViewGroup>(android.R.id.content).height.toFloat()
        val top = compose.onNodeWithTag("top").fetchSemanticsNode().boundsInRoot
        val bottom = compose.onNodeWithTag("bottom").fetchSemanticsNode().boundsInRoot
        assertEquals("one status bar above the screen", STATUS.toFloat(), top.top, 0.5f)
        assertEquals("one navigation bar under it", NAVIGATION.toFloat(), root - bottom.bottom, 0.5f)
    }

    /**
     * A page that makes room for the keyboard (sign-in, setup, upgrade) pads for the navigation bar and the keyboard
     * itself: under the Scaffold its bottom then sits on the keyboard. Before, the Scaffold's navigation bar padding came
     * on top of the keyboard's, a gap of that height above the keyboard.
     */
    @Test
    fun aScreenThatMakesRoomForTheKeyboardEndsOnTheKeyboard() {
        compose.runOnUiThread { WindowCompat.setDecorFitsSystemWindows(compose.activity.window, false) }
        compose.setContent {
            Scaffold { padding ->
                ScaffoldBody(padding) {
                    Column(Modifier.fillMaxSize().statusBarsPadding().navigationBarsPadding().imePadding()) {
                        Box(Modifier.weight(1f))
                        Box(Modifier.size(10.dp).testTag("bottom"))
                    }
                }
            }
        }
        val bars = WindowInsetsCompat.Builder()
            .setInsets(WindowInsetsCompat.Type.statusBars(), Insets.of(0, STATUS, 0, 0))
            .setInsets(WindowInsetsCompat.Type.navigationBars(), Insets.of(0, 0, 0, NAVIGATION))
            .setInsets(WindowInsetsCompat.Type.ime(), Insets.of(0, 0, 0, KEYBOARD))
            .setVisible(WindowInsetsCompat.Type.ime(), true)
            .build()
        compose.runOnUiThread {
            ViewCompat.dispatchApplyWindowInsets(compose.activity.findViewById<ViewGroup>(android.R.id.content), bars)
        }
        compose.waitForIdle()
        val root = compose.activity.findViewById<ViewGroup>(android.R.id.content).height.toFloat()
        val bottom = compose.onNodeWithTag("bottom").fetchSemanticsNode().boundsInRoot
        assertEquals("the page ends on the keyboard", KEYBOARD.toFloat(), root - bottom.bottom, 0.5f)
    }

    private companion object {
        const val STATUS = 40
        const val NAVIGATION = 24
        const val KEYBOARD = 300
    }
}
