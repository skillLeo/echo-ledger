package com.echoledger.mobile.ui.v2

import android.app.Application
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.test.junit4.createComposeRule
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.text.TextLayoutResult
import com.echoledger.mobile.ui.v2.library.daysWords
import com.echoledger.mobile.ui.v2.shell.Profile
import com.echoledger.mobile.ui.v2.shell.ProfileCardSlot
import com.echoledger.mobile.ui.v2.shell.ProfileState
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * The profile card's storage line in Urdu ("محفوظ آڈیو: 31 ریکارڈنگز میں 2.1 GB · 30 دن بعد …") reads right to left in
 * its logical order: the size, then the dot, then the days. Laid out for real, so the dot between two numbers is
 * placed where the text puts it.
 */
@RunWith(RobolectricTestRunner::class)
// Wide enough for the whole line on one row of text.
@Config(sdk = [34], qualifiers = "w1600dp-h800dp-mdpi", application = Application::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
class UrduStorageLineTest {
    @get:Rule
    val compose = createComposeRule()

    private val profile = Profile("Ayesha Siddiqui", "ayesha@bilaltraders.pk", "Free", null, null, 2_100_000_000, 31, retentionDays = 30)

    @Test
    fun inUrduAWordSitsBetweenTheSizeAndTheDayCount() {
        // Two numbers with only "·" between them read as one left-to-right run ("30 · 1.5 GB") in a right-to-left line.
        val res = V2Testing.resources(EchoLanguage.Urdu)
        val used = res.getString(com.echoledger.mobile.R.string.v2_storage_used, "1.5 GB", 12)
        val line = res.getString(com.echoledger.mobile.R.string.v2_set_audio_kept, used, daysWords(res, 30))
        val between = line.substring(line.indexOf("GB") + 2, line.indexOf("30"))
        assertTrue("only \"$between\" between the size and the days: $line", between.any { it in '\u0621'..'\u06FF' })
    }

    @Test
    fun inUrduTheSizeComesBeforeTheDotAndTheDaysAfterIt() {
        compose.setContent {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.Urdu) {
                ProfileCardSlot(ProfileState.Ready(profile), {}, {})
            }
        }
        val node = compose.onNodeWithText("GB", substring = true, useUnmergedTree = true).fetchSemanticsNode()
        val out = mutableListOf<TextLayoutResult>()
        node.config[SemanticsActions.GetTextLayoutResult].action?.invoke(out)
        val layout = out.single()
        val text = layout.layoutInput.text.text
        val size = text.indexOf("2.1")
        val dot = text.indexOf("·")
        val days = text.indexOf("30")
        assertTrue(text, size >= 0 && dot > size && days > dot)
        val line = layout.getLineForOffset(size)
        listOf(dot, days).forEach { assertEquals(text, line, layout.getLineForOffset(it)) }
        val x = { at: Int -> layout.getBoundingBox(at).center.x }
        // Read from the right: "2.1 GB", then "·", then "30 دن".
        assertTrue("size ${x(size)} dot ${x(dot)} days ${x(days)}: $text", x(size) > x(dot) && x(dot) > x(days))
    }
}
