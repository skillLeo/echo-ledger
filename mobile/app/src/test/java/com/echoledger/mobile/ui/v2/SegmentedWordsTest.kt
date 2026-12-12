package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.width
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.test.getUnclippedBoundsInRoot
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.unit.Density
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.ui.v2.components.EchoSegmented
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.annotation.GraphicsMode

/**
 * A segmented control never breaks a word: when one can't fit its third, the options stand one under the other. Native
 * graphics, so words have their real widths.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
class SegmentedWordsTest : ScreenTest() {
    private fun segmented(fontScale: Float) = show {
        CompositionLocalProvider(LocalDensity provides Density(LocalDensity.current.density, fontScale)) {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                Box(Modifier.width(EchoTokens.Space.s32 * 10)) {
                    EchoSegmented(listOf("Light", "Dark", "System"), selectedIndex = 2, onSelect = {})
                }
            }
        }
    }

    private fun bounds(word: String) = compose.onNodeWithText(word).getUnclippedBoundsInRoot()

    @Test
    fun atTheUsualSizeTheOptionsSitSideBySide() {
        segmented(1f)
        assertEquals(bounds("Light").top, bounds("System").top)
        assertTrue(bounds("Light").right < bounds("Dark").left)
    }

    @Test
    fun atTheLargestTextAWordThatCannotFitPutsTheOptionsOneUnderTheOther() {
        segmented(2f)
        val light = bounds("Light")
        val dark = bounds("Dark")
        val system = bounds("System")
        assertTrue("one under the other", light.bottom <= dark.top && dark.bottom <= system.top)
        // "System" on one line: its height is one line of the label's size, not two.
        val systemHeight = system.bottom - system.top
        val lightHeight = light.bottom - light.top
        assertTrue("System is not broken: $systemHeight vs $lightHeight", systemHeight <= lightHeight)
    }
}
