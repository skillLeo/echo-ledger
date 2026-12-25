package com.echoledger.mobile.ui

import androidx.compose.ui.test.junit4.v2.createEmptyComposeRule
import androidx.core.view.WindowCompat
import com.echoledger.mobile.MainActivity
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.pumpUntil
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.Config

/**
 * A6.M10: the status and navigation bar icons follow the app's theme. Before, the app was always dark, so with the
 * phone in its light theme the bars drew dark icons on the dark app background.
 */
class SystemBarsThemeTest : AppTest() {
    /**
     * The screen draws on this rule's frames, not on Compose's own frame loop, which is one for the whole process: a test
     * before this one can leave it waiting for a frame, and the theme arrives with the settings after the first frame. The
     * likely reason why this class failed now and then in a full run (24 and 25 December 2026), never on its own.
     */
    @get:Rule
    val compose = createEmptyComposeRule()

    /**
     * Whether the bars draw dark-on-light icons once the saved theme is applied. The theme arrives with the settings, a
     * moment after the window shows the phone's own (P-103): after the five idles the test always had, it waits for
     * [expected], so a theme never applied fails.
     */
    private fun barsAreLight(themeMode: String, expected: Boolean): Boolean {
        runBlocking { app.graph.settings.update { it.copy(themeMode = themeMode, onboardingDone = true) } }
        val activity = buildActivity(MainActivity::class.java).setup().get()
        val controller = WindowCompat.getInsetsController(activity.window, activity.window.decorView)
        val light = { controller.isAppearanceLightStatusBars && controller.isAppearanceLightNavigationBars }
        // As before, first: the window settles. Only then wait, so a value the window happens to start with (dark bars)
        // can't answer before the saved theme had its chance to apply.
        repeat(5) { shadowOf(activity.mainLooper).idle() }
        pumpUntil("the saved theme's bars") {
            compose.waitForIdle()
            light() == expected
        }
        return light()
    }

    @Test
    @Config(qualifiers = "notnight")
    fun `a dark app theme on a light phone draws light bar icons`() {
        assertFalse(barsAreLight("dark", expected = false))
    }

    @Test
    @Config(qualifiers = "notnight")
    fun `the light app theme draws dark bar icons`() {
        assertTrue(barsAreLight("light", expected = true))
    }

    @Test
    @Config(qualifiers = "night")
    fun `the system theme follows a dark phone`() {
        assertFalse(barsAreLight("system", expected = false))
    }
}
