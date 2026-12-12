package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.Rect
import androidx.compose.ui.layout.Layout
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.unit.Constraints
import androidx.compose.ui.unit.dp
import com.echoledger.mobile.R
import com.echoledger.mobile.overlay.PillEdge
import com.echoledger.mobile.overlay.PillFrame
import com.echoledger.mobile.overlay.PillPlacement
import com.echoledger.mobile.overlay.Sides
import com.echoledger.mobile.recording.PillState
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.ui.v2.live.V2PillMenu
import com.echoledger.mobile.ui.v2.live.V2RecordingPill
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import kotlin.math.abs
import kotlin.math.roundToInt
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/** The tags of the placed pill and its menu, for the tests that look at where they are. */
internal const val PLACED_PILL = "placed-pill"
internal const val PLACED_MENU = "placed-menu"

/**
 * The 360 × 780 dp phone of these pictures and tests, in pixels at [density]: a 24 dp status bar, a 30 dp cutout at the
 * top and a 48 dp navigation bar, as Android reports them to the pill's windows ([PillFrame.of]).
 */
internal fun phoneFrame(density: Float): PillFrame {
    fun px(dp: Int) = (dp * density).roundToInt()
    return PillFrame.of(Sides(0, 0, px(360), px(780)), Sides(0, px(24), 0, 0), Sides(0, 0, 0, px(48)), Sides(0, px(30), 0, 0))
}

/**
 * The pill and its More menu where their windows put them ([PillPlacement]), on a screen the size of the frame: the
 * pill anchored to [edge] with its top at [yFraction] (under [captionsBottom] while the captions are open), its menu
 * (with More on) measured at most as tall as its room, then placed as [PillPlacement.arrange] says. Placed by pixels
 * and never mirrored, as the windows are: the pill keeps its side in Urdu.
 */
@Composable
internal fun PlacedPill(
    frame: PillFrame,
    state: PillState,
    modifier: Modifier = Modifier,
    yFraction: Float = 0.22f,
    edge: PillEdge = PillEdge.RIGHT,
    captionsBottom: Int? = null
) {
    val withMenu = state.mode == PillState.Mode.MENU && state.more
    Layout(
        content = {
            Box(Modifier.testTag(PLACED_PILL)) { V2RecordingPill(state, 0, null, {}) }
            if (withMenu) Box(Modifier.testTag(PLACED_MENU)) { V2PillMenu(state, {}) }
        },
        modifier = modifier.fillMaxSize()
    ) { measurables, constraints ->
        val margin = 8.dp.roundToPx()
        val widest = (frame.width - 2 * margin).coerceAtLeast(0)
        val pill = measurables[0].measure(Constraints(maxWidth = widest))
        val resting = PillPlacement.restingTop(frame, yFraction, margin, captionsBottom)
        // The menu's window is at most as tall as its room, which does not depend on its own height.
        val most = PillPlacement.arrange(frame, resting, pill.height, 0, margin, margin).menu!!.maxHeight
        val menu = measurables.getOrNull(1)?.measure(Constraints(maxWidth = widest, maxHeight = most))
        val place = PillPlacement.arrange(frame, resting, pill.height, menu?.height, margin, margin)
        val anchor = PillPlacement.anchored(edge, frame, margin)
        layout(constraints.maxWidth, constraints.maxHeight) {
            pill.place(PillPlacement.leftOf(edge, anchor.x, pill.width, frame), place.pillTop)
            val at = place.menu
            if (menu != null && at != null) menu.place(PillPlacement.leftOf(edge, anchor.x, menu.width, frame), at.y)
        }
    }
}

/**
 * PILL-08 on a 360 × 780 dp phone with its bars and a cutout, in English and in Urdu: the pill and its More menu as
 * their windows place them. The menu is whole inside the frame and above the 80 % line, Stop and delete on the screen;
 * a menu over the pill starts below the status bar; the open pill stays above the line. Real text sizes (native
 * graphics), so Urdu's taller lines count.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w360dp-h780dp-xhdpi")
class PillOnPhoneTest : ScreenTest() {
    private val frame by lazy { phoneFrame(app.resources.displayMetrics.density) }
    private val margin by lazy { (8 * app.resources.displayMetrics.density).roundToInt() }

    private fun box(tag: String): Rect = compose.onNodeWithTag(tag).fetchSemanticsNode().boundsInRoot

    private fun stopAndDelete(language: EchoLanguage) = V2Testing.resources(language).getString(R.string.cc_pill_stop_delete)

    private fun call(language: EchoLanguage) = PillState(
        mode = PillState.Mode.MENU,
        more = true,
        elapsedMs = 100_000,
        source = "whatsapp",
        inCall = true,
        call = true,
        who = if (language == EchoLanguage.Urdu) "منیب" else "Muneeb"
    )

    /** The menu is whole in the frame, above the line, apart from the pill; Stop and delete is on the screen within it. */
    private fun assertWhole(language: EchoLanguage, what: String) {
        val pill = box(PLACED_PILL)
        val menu = box(PLACED_MENU)
        val highest = PillPlacement.highest(frame, margin)
        val at = "$what in $language: pill $pill, menu $menu, frame $frame"
        assertTrue("the menu below the status bar and cutout: $at", menu.top >= highest - 0.5f)
        assertTrue("the menu above the 80 % line: $at", menu.bottom <= frame.floor + 0.5f)
        assertTrue("the menu clear of the sides: $at", menu.left >= frame.left - 0.5f && menu.right <= frame.right + 0.5f)
        assertTrue("the open pill above the line: $at", pill.bottom <= frame.floor + 0.5f && pill.top >= highest - 0.5f)
        assertTrue("never on the pill: $at", menu.top >= pill.bottom + margin - 0.5f || menu.bottom <= pill.top - margin + 0.5f)
        val stop = compose.onNodeWithText(stopAndDelete(language)).assertIsDisplayed().fetchSemanticsNode().boundsInRoot
        val inside = stop.top >= menu.top - 0.5f && stop.bottom <= menu.bottom + 0.5f
        assertTrue("Stop and delete whole within the menu as shown: $stop, $at", inside)
    }

    private fun opened(language: EchoLanguage) {
        show { EchoV2Theme(darkTheme = true, language = language) { PlacedPill(frame, call(language)) } }
        compose.waitForIdle()
        assertWhole(language, "a call's menu at the pill's usual place")
    }

    @Test
    fun `a call's menu at the pill's usual place is whole above the line, Stop and delete on the screen, in English`() =
        opened(EchoLanguage.English)

    @Test
    fun `a call's menu at the pill's usual place is whole above the line, Stop and delete on the screen, in Urdu`() =
        opened(EchoLanguage.Urdu)

    private fun overThePill(language: EchoLanguage) {
        val recording = PillState(mode = PillState.Mode.MENU, more = true, elapsedMs = 100_000, source = "other", captions = true)
        // The caption panel down to where the pill rests lowest: no room under the pill, room over it.
        val captions = frame.top + (frame.height * PillPlacement.LOWEST_UNDER_CAPTIONS).roundToInt()
        show { EchoV2Theme(darkTheme = true, language = language) { PlacedPill(frame, recording, captionsBottom = captions) } }
        compose.waitForIdle()
        val pill = box(PLACED_PILL)
        val menu = box(PLACED_MENU)
        assertTrue("under the captions the menu opens over the pill in $language: $menu, $pill", menu.bottom <= pill.top + 0.5f)
        assertTrue("and starts below the status bar and cutout in $language: $menu", menu.top >= frame.top)
        assertWhole(language, "a menu over the pill")
    }

    @Test
    fun `under the captions a recording's menu opens over the pill, below the status bar, in English`() = overThePill(EchoLanguage.English)

    @Test
    fun `under the captions a recording's menu opens over the pill, below the status bar, in Urdu`() = overThePill(EchoLanguage.Urdu)

    private fun heldAbove(language: EchoLanguage) {
        val open = call(language).copy(more = false, warning = "Not hearing the other side for 12 s.")
        val captions = frame.top + (frame.height * 0.7f).roundToInt()
        show { EchoV2Theme(darkTheme = true, language = language) { PlacedPill(frame, open, captionsBottom = captions) } }
        compose.waitForIdle()
        val pill = box(PLACED_PILL)
        val resting = PillPlacement.restingTop(frame, 0.22f, margin, captions)
        val held = PillPlacement.arrange(frame, resting, pill.height.roundToInt(), null, margin, margin).pillTop
        assertTrue("open, it ends above the 80 % line in $language: $pill, line ${frame.floor}", pill.bottom <= frame.floor + 0.5f)
        assertTrue("where the windows hold it, never lower than it rests, in $language: $pill, $held, $resting", pill.top <= resting + 0.5f)
        assertTrue("as placed in $language: $pill, held at $held", abs(pill.top - held) <= 1f)
    }

    @Test
    fun `the open pill low under the captions stays above the 80 % line, in English`() = heldAbove(EchoLanguage.English)

    @Test
    fun `the open pill low under the captions stays above the 80 % line, in Urdu`() = heldAbove(EchoLanguage.Urdu)
}
