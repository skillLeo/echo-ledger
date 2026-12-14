package com.echoledger.mobile.ui.v2

import android.content.res.Configuration
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsNode
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.text.TextLayoutResult
import androidx.compose.ui.unit.Density
import com.echoledger.mobile.R
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.settings.LanguagePage
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * P-147: Settings › Language's hint for a custom word ("A name or term the engine gets wrong") is read whole at every
 * text size, in English and Urdu; it was a one-line hint inside the field, cut short with no "…" (measured with native
 * graphics).
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w411dp-h891dp-420dpi")
class LanguageHintTest : ScreenTest() {
    private var scale by mutableFloatStateOf(1f)
    private var language by mutableStateOf(EchoLanguage.English)

    private fun page() = show {
        val base = LocalContext.current
        val config = LocalConfiguration.current
        val scaled = remember(scale) { base.createConfigurationContext(Configuration(config).apply { fontScale = scale }) }
        val settings by vm.settings.collectAsState()
        CompositionLocalProvider(LocalDensity provides Density(scaled), LocalConfiguration provides scaled.resources.configuration) {
            EchoV2Theme(darkTheme = false, language = language) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    LanguagePage(vm, settings, highlight = null, onBack = {})
                }
            }
        }
    }

    private fun SemanticsNode.layout(): TextLayoutResult? {
        val results = mutableListOf<TextLayoutResult>()
        config.getOrNull(SemanticsActions.GetTextLayoutResult)?.action?.invoke(results)
        return results.firstOrNull()
    }

    @Test
    fun theCustomWordHintIsWholeAtEveryTextSizeInEnglishAndUrdu() {
        page()
        for (lang in listOf(EchoLanguage.English, EchoLanguage.Urdu)) {
            val hint = V2Testing.resources(lang).getString(R.string.v2_tr_vocab_hint)
            for (s in listOf(1f, 1.3f, 2f)) {
                language = lang
                scale = s
                compose.waitForIdle()
                val at = "$lang at ${(s * 100).toInt()} %"
                val nodes = compose.onAllNodes(
                    SemanticsMatcher("says the hint") { node ->
                        node.config.getOrNull(SemanticsProperties.Text)?.any { it.text == hint } == true
                    },
                    useUnmergedTree = true
                ).fetchSemanticsNodes()
                assertTrue("$at: the hint is on the page", nodes.isNotEmpty())
                val layout = nodes.firstNotNullOf { it.layout() }
                // Whole: no line past the last one allowed, the last line ending with the hint's last letter, every line
                // within the box. (hasVisualOverflow says nothing here: a wrapped text's box is its longest line, narrower
                // than the width its paragraph was laid out in.)
                val lines = 0 until layout.lineCount
                val how = "${layout.lineCount} line(s) in ${layout.size} for “$hint”"
                assertFalse("$at: lines past the last one allowed ($how)", layout.multiParagraph.didExceedMaxLines)
                assertEquals("$at: the last line ends with the hint ($how)", hint.length, layout.getLineEnd(lines.last, visibleEnd = true))
                val longest = lines.maxOf { layout.getLineRight(it) - layout.getLineLeft(it) }
                assertTrue("$at: a line wider than its box ($longest, $how)", longest <= layout.size.width + 0.5f)
                assertFalse("$at: the hint ends in “…”", (0 until layout.lineCount).any { layout.isLineEllipsized(it) })
            }
        }
    }
}
