package com.echoledger.mobile.overlay

import android.graphics.PixelFormat
import android.os.Looper
import android.view.Gravity
import android.view.MotionEvent
import android.view.View
import android.view.ViewGroup
import android.view.WindowManager
import android.widget.FrameLayout
import com.echoledger.mobile.core.ShareGuard
import com.echoledger.mobile.recording.PillEvent
import com.echoledger.mobile.recording.PillState
import com.echoledger.mobile.testsupport.AppTest
import java.time.Duration
import kotlin.math.roundToInt
import kotlinx.coroutines.flow.MutableStateFlow
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.Config
import org.robolectric.shadow.api.Shadow
import org.robolectric.shadows.ShadowSettings
import org.robolectric.shadows.ShadowWindowManagerImpl

/**
 * The phone pill's windows (PILL-08): a touch within the touch slop is the content's (a tap opens the pill), a longer one
 * drags the window from the finger's screen position; the drop glides to an edge (or jumps there with animations off)
 * and the pill stays anchored to it; the v2 pill's More menu has its own window that follows the state, closes on a touch
 * outside it and goes when the pill is dragged; a pill without a recording closes by itself.
 *
 * Touches are sent the way Android sends them: the raw position on the screen, the position inside a window that sits
 * where its LayoutParams put it now.
 */
@Config(qualifiers = "w411dp-h891dp")
class PillWindowTest : AppTest() {
    private val wm by lazy { app.getSystemService(WindowManager::class.java) }
    private val closers = mutableListOf<() -> Unit>()
    private val events = mutableListOf<PillEvent>()
    private val moved = mutableListOf<Pair<String, Float>>()
    private val screenWidth get() = app.resources.displayMetrics.widthPixels
    private val screenHeight get() = app.resources.displayMetrics.heightPixels
    private val margin get() = (8 * app.resources.displayMetrics.density).toInt()

    @Before
    fun allowOverlays() {
        ShadowSettings.setCanDrawOverlays(true)
        ShareGuard.setHidden(false)
    }

    @After
    fun closeWindows() {
        closers.asReversed().forEach { runCatching { it() } }
        closers.clear()
        animatorScale(1f)
        idle()
    }

    /** The system's animator duration scale (a hidden ValueAnimator call, as the system makes it). */
    private fun animatorScale(scale: Float) {
        android.animation.ValueAnimator::class.java.getDeclaredMethod("setDurationScale", java.lang.Float.TYPE)
            .apply { isAccessible = true }
            .invoke(null, scale)
    }

    private fun idle(ms: Long = 50) = shadowOf(Looper.getMainLooper()).idleFor(Duration.ofMillis(ms))

    private fun windowOf(window: FloatingWindow): View? = Shadow.extract<ShadowWindowManagerImpl>(wm).views.firstOrNull {
        (it.layoutParams as? WindowManager.LayoutParams)?.title == window.title
    }

    private val pillRoot: View get() = checkNotNull(windowOf(FloatingWindow.RECORDING_CONTROLS)) { "no pill on screen" }
    private val menuRoot: View get() = checkNotNull(windowOf(FloatingWindow.PILL_MENU)) { "no menu on screen" }

    private fun View.params() = layoutParams as WindowManager.LayoutParams

    private fun WindowManager.LayoutParams.anchoredRight() = (gravity and Gravity.HORIZONTAL_GRAVITY_MASK) == Gravity.RIGHT

    /** The window's left side on the screen, from its gravity and x. */
    private fun View.left(): Int = params().let { if (it.anchoredRight()) screenWidth - width - it.x else it.x }

    /** Paused unless said otherwise: a live dot's pulse never lets the looper go idle. */
    private fun paused(mode: PillState.Mode = PillState.Mode.PILL, more: Boolean = false) =
        MutableStateFlow(PillState(mode = mode, more = more, elapsedMs = 61_000, paused = true))

    private fun pill(
        state: MutableStateFlow<PillState> = paused(),
        v2: Boolean = false,
        recording: () -> Boolean = { true },
        saving: () -> Boolean = { false }
    ) = ControlPill(app, state, { events += it }, { edge, y -> moved += edge to y }, "right", 0.2f, v2, recording, saving).also {
        it.show()
        closers += { it.hide() }
    }

    /** Sends [action] at ([rawX], [rawY]) on the screen to the window [root], inside it where it sits now. */
    private fun send(root: View, action: Int, rawX: Float, rawY: Float, down: Long, at: Long) {
        val event = MotionEvent.obtain(down, at, action, rawX, rawY, 0)
        event.offsetLocation(-root.left().toFloat(), -root.params().y.toFloat())
        root.dispatchTouchEvent(event)
        event.recycle()
    }

    /** The v2 look waits for the settings (read off the main thread) and its clock ticks on a timer: let both run. */
    private fun waitFor(what: String, condition: () -> Boolean) {
        repeat(500) {
            idle(20)
            if (condition()) return
            Thread.sleep(5)
        }
        throw AssertionError("timed out waiting for $what")
    }

    /** Drags [root] by ([dx], [dy]) from its middle: past the slop at once, then still for a while (no fling), then up. */
    private fun dragSlowly(root: View, dx: Float, dy: Float, down: Long = 1_000L) {
        val x = root.left() + root.width / 2f
        val y = root.params().y + root.height / 2f
        send(root, MotionEvent.ACTION_DOWN, x, y, down, down)
        send(root, MotionEvent.ACTION_MOVE, x + dx / 2, y + dy / 2, down, down + 16)
        send(root, MotionEvent.ACTION_MOVE, x + dx, y + dy, down, down + 32)
        send(root, MotionEvent.ACTION_MOVE, x + dx, y + dy, down, down + 200)
        send(root, MotionEvent.ACTION_MOVE, x + dx, y + dy, down, down + 300)
        send(root, MotionEvent.ACTION_UP, x + dx, y + dy, down, down + 400)
    }

    @Test
    fun `the touches carry the finger's screen position apart from the position inside the window`() {
        val event = MotionEvent.obtain(0L, 0L, MotionEvent.ACTION_DOWN, 500f, 300f, 0)
        event.offsetLocation(-400f, -250f)
        assertEquals(100f, event.x)
        assertEquals(500f, event.rawX)
        assertEquals(300f, event.rawY)
    }

    @Test
    fun `a tap within the touch slop reaches the content and a longer move drags the window by the finger's travel`() {
        var clicks = 0
        val travel = mutableListOf<Pair<Float, Float>>()
        val steps = mutableListOf<String>()
        val params = WindowManager.LayoutParams(
            200,
            100,
            WindowManager.LayoutParams.TYPE_APPLICATION_OVERLAY,
            WindowManager.LayoutParams.FLAG_NOT_FOCUSABLE,
            PixelFormat.TRANSLUCENT
        ).apply {
            gravity = Gravity.TOP or Gravity.LEFT
            x = 40
            y = 300
            title = "host under test"
        }
        lateinit var host: PillHost
        var fromX = 0
        var fromY = 0
        val drag = object : PillHost.Drag {
            override fun onDragStart() {
                steps += "start"
                fromX = params.x
                fromY = params.y
            }

            override fun onDrag(dx: Float, dy: Float) {
                travel += dx to dy
                params.x = fromX + dx.roundToInt()
                params.y = fromY + dy.roundToInt()
                wm.updateViewLayout(host, params)
            }

            override fun onDrop(velocityX: Float, velocityY: Float) {
                steps += "drop"
            }
        }
        host = PillHost(app, drag, onOutside = { _, _ -> steps += "outside" }).apply {
            addView(
                View(app).apply { setOnClickListener { clicks++ } },
                FrameLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT)
            )
        }
        wm.addView(host, params)
        closers += { wm.removeView(host) }
        idle()
        val slop = android.view.ViewConfiguration.get(app).scaledTouchSlop

        // A tap: the content's click.
        send(host, MotionEvent.ACTION_DOWN, 140f, 350f, 100L, 100L)
        send(host, MotionEvent.ACTION_UP, 140f, 350f, 100L, 150L)
        idle()
        assertEquals(1, clicks)

        // A wiggle within the slop is still a tap.
        val wiggle = slop / 2f
        send(host, MotionEvent.ACTION_DOWN, 140f, 350f, 200L, 200L)
        send(host, MotionEvent.ACTION_MOVE, 140f + wiggle, 350f, 200L, 216L)
        send(host, MotionEvent.ACTION_UP, 140f + wiggle, 350f, 200L, 232L)
        idle()
        assertEquals(2, clicks)
        assertTrue("nothing dragged", steps.isEmpty())
        assertEquals(40, params.x)

        // Past the slop: a drag that follows the finger on the screen, never a click.
        send(host, MotionEvent.ACTION_DOWN, 140f, 350f, 300L, 300L)
        send(host, MotionEvent.ACTION_MOVE, 170f, 362f, 300L, 316L)
        assertEquals(Pair(70, 312), params.x to params.y)
        // The window has moved under the finger: its position inside the window lies, the screen position does not.
        send(host, MotionEvent.ACTION_MOVE, 200f, 370f, 300L, 332L)
        assertEquals(Pair(100, 320), params.x to params.y)
        send(host, MotionEvent.ACTION_UP, 200f, 370f, 300L, 348L)
        idle()
        assertEquals(listOf(30f to 12f, 60f to 20f), travel)
        assertEquals(listOf("start", "drop"), steps)
        assertEquals("the drag never clicked", 2, clicks)
        assertEquals(Pair(100, 320), (host.layoutParams as WindowManager.LayoutParams).let { it.x to it.y })
    }

    @Test
    fun `the pill opens anchored to its edge and grows towards the middle without moving`() {
        val state = paused()
        pill(state)
        val before = pillRoot.params()
        assertEquals("anchored before its first frame", Gravity.TOP or Gravity.RIGHT, before.gravity)
        assertEquals(margin, before.x)
        assertEquals((0.2f * screenHeight).roundToInt(), before.y)
        idle()
        val small = pillRoot.width
        val right = pillRoot.left() + small

        state.value = state.value.copy(mode = PillState.Mode.MENU)
        idle()
        val open = pillRoot.params()
        assertTrue("the open pill is wider", pillRoot.width > small)
        assertEquals(Gravity.TOP or Gravity.RIGHT, open.gravity)
        assertEquals(margin, open.x)
        assertEquals(before.y, open.y)
        assertEquals("its right side stays", right, pillRoot.left() + pillRoot.width)
    }

    @Test
    fun `a tap on the pill opens it and does not move it`() {
        pill()
        idle()
        val root = pillRoot
        val x = root.left() + root.width / 2f
        val y = root.params().y + root.height / 2f
        send(root, MotionEvent.ACTION_DOWN, x, y, 500L, 500L)
        send(root, MotionEvent.ACTION_UP, x, y, 500L, 560L)
        idle()
        assertEquals(listOf<PillEvent>(PillEvent.Tap), events)
        assertEquals(Gravity.TOP or Gravity.RIGHT, root.params().gravity)
        assertEquals(margin, root.params().x)
        assertTrue(moved.isEmpty())
    }

    @Test
    fun `a drag moves the pill by the finger's travel, never taps it, and glides to the nearer edge`() {
        pill()
        idle()
        val root = pillRoot
        val left = root.left()
        val top = root.params().y
        val x = left + root.width / 2f
        val y = top + root.height / 2f
        send(root, MotionEvent.ACTION_DOWN, x, y, 1_000L, 1_000L)
        send(root, MotionEvent.ACTION_MOVE, x - 3f, y, 1_000L, 1_016L)
        assertEquals("within the slop nothing moves", Gravity.TOP or Gravity.RIGHT, root.params().gravity)

        send(root, MotionEvent.ACTION_MOVE, x - 100f, y + 30f, 1_000L, 1_032L)
        assertEquals("from the left while it is dragged", Gravity.TOP or Gravity.LEFT, root.params().gravity)
        assertEquals(left - 100, root.params().x)
        assertEquals(top + 30, root.params().y)
        send(root, MotionEvent.ACTION_MOVE, x - 250f, y + 40f, 1_000L, 1_048L)
        assertEquals(left - 250, root.params().x)
        assertEquals(top + 40, root.params().y)
        send(root, MotionEvent.ACTION_MOVE, x - 250f, y + 40f, 1_000L, 1_200L)
        send(root, MotionEvent.ACTION_MOVE, x - 250f, y + 40f, 1_000L, 1_300L)
        send(root, MotionEvent.ACTION_UP, x - 250f, y + 40f, 1_000L, 1_400L)

        assertEquals("remembered at the drop", listOf("left" to (top + 40) / screenHeight.toFloat()), moved)
        assertEquals("gliding", Gravity.TOP or Gravity.LEFT, root.params().gravity)
        idle(400)
        assertEquals("anchored to the left edge at the glide's end", Gravity.TOP or Gravity.LEFT, root.params().gravity)
        assertEquals(margin, root.params().x)
        assertEquals(top + 40, root.params().y)
        assertTrue("a drag is never a tap", events.none { it == PillEvent.Tap })
    }

    @Test
    fun `a sideways fling throws the pill to that edge even with its centre on the other side`() {
        pill()
        idle()
        val root = pillRoot
        val x = root.left() + root.width / 2f
        val y = root.params().y + root.height / 2f
        send(root, MotionEvent.ACTION_DOWN, x, y, 2_000L, 2_000L)
        send(root, MotionEvent.ACTION_MOVE, x - 20f, y, 2_000L, 2_010L)
        send(root, MotionEvent.ACTION_MOVE, x - 40f, y, 2_000L, 2_020L)
        send(root, MotionEvent.ACTION_MOVE, x - 60f, y, 2_000L, 2_030L)
        assertTrue("its centre is still on the right", root.left() + root.width / 2 > screenWidth / 2)
        send(root, MotionEvent.ACTION_UP, x - 60f, y, 2_000L, 2_035L)
        assertEquals("left", moved.single().first)
        idle(400)
        assertEquals(Gravity.TOP or Gravity.LEFT, root.params().gravity)
        assertEquals(margin, root.params().x)
    }

    @Test
    fun `a drop keeps the top out of a call's buttons and under the status bar`() {
        pill()
        idle()
        dragSlowly(pillRoot, 0f, screenHeight.toFloat())
        idle(400)
        assertEquals((screenHeight * 0.45f).toInt(), pillRoot.params().y)
        assertEquals("right", moved.last().first)
        assertEquals(Gravity.TOP or Gravity.RIGHT, pillRoot.params().gravity)
        dragSlowly(pillRoot, 0f, -screenHeight.toFloat(), down = 5_000L)
        idle(400)
        assertEquals((56 * app.resources.displayMetrics.density).toInt(), pillRoot.params().y)
    }

    @Test
    fun `with animations off the pill goes to its edge at once`() {
        animatorScale(0f) // Developer options › Animator duration scale off, as Remove animations sets it
        pill()
        idle()
        dragSlowly(pillRoot, -300f, 0f)
        assertEquals("no glide: anchored before anything runs", Gravity.TOP or Gravity.LEFT, pillRoot.params().gravity)
        assertEquals(margin, pillRoot.params().x)
    }

    @Test
    fun `the More menu has its own window beside the pill and follows the state`() {
        val state = paused(PillState.Mode.MENU, more = true)
        val pill = pill(state, v2 = true)
        assertTrue(pill.menuShowing)
        waitFor("the menu drawn and shown") { menuRoot.height > 0 && pillRoot.height > 0 && menuRoot.visibility == View.VISIBLE }
        val menu = menuRoot
        val p = menu.params()
        assertEquals("on the pill's edge", Gravity.TOP or Gravity.RIGHT, p.gravity)
        assertEquals(margin, p.x)
        assertEquals("shown once placed", View.VISIBLE, menu.visibility)
        val top = (24 * app.resources.displayMetrics.density).toInt()
        val bottom = (screenHeight * 0.8f).toInt()
        assertTrue("on the screen, out of the bottom 20 %", p.y >= top && p.y + menu.height <= bottom)
        val gap = margin
        val pillTop = pillRoot.params().y
        val pillBottom = pillTop + pillRoot.height
        assertTrue("under or over the pill, never on it", p.y >= pillBottom + gap || p.y + menu.height <= pillTop - gap)

        state.value = state.value.copy(more = false)
        idle()
        assertFalse(pill.menuShowing)
        assertNull(windowOf(FloatingWindow.PILL_MENU))
        state.value = state.value.copy(more = true)
        idle()
        assertTrue(pill.menuShowing)
        state.value = state.value.copy(mode = PillState.Mode.PILL, more = true)
        idle()
        assertFalse("only while the pill is open", pill.menuShowing)

        state.value = state.value.copy(mode = PillState.Mode.MENU, more = true)
        idle()
        pill.hide()
        assertNull(windowOf(FloatingWindow.PILL_MENU))
        assertNull(windowOf(FloatingWindow.RECORDING_CONTROLS))
        pill.hide()
        assertFalse(pill.showing)
    }

    @Test
    fun `the classic pill never opens the menu window`() {
        val pill = pill(paused(PillState.Mode.MENU, more = true), v2 = false)
        idle()
        assertFalse(pill.menuShowing)
        assertNull(windowOf(FloatingWindow.PILL_MENU))
    }

    @Test
    fun `a touch outside closes the menu, but one in the menu does not close the pill and one on the pill keeps the menu`() {
        val state = paused(PillState.Mode.MENU, more = true)
        pill(state, v2 = true)
        waitFor("the menu drawn") { menuRoot.height > 0 && pillRoot.height > 0 }
        val pill = pillRoot
        val menu = menuRoot
        assertTrue("the menu has a size", menu.width > 0 && menu.height > 0)

        fun box(v: View): IntArray = IntArray(2).also { v.getLocationOnScreen(it) }.let { intArrayOf(it[0], it[1], v.width, v.height) }

        fun on(v: View, x: Float, y: Float) = box(v).let { PillPlacement.inside(x, y, it[0], it[1], it[2], it[3]) }

        fun middle(v: View) = box(v).let { (it[0] + it[2] / 2f) to (it[1] + it[3] / 2f) }

        fun outside(root: View, at: Pair<Float, Float>) {
            val e = MotionEvent.obtain(0L, 0L, MotionEvent.ACTION_OUTSIDE, at.first, at.second, 0)
            root.dispatchTouchEvent(e)
            e.recycle()
        }

        val elsewhere = listOf(1f to 1f, screenWidth - 2f to screenHeight - 2f, 1f to screenHeight - 2f, screenWidth - 2f to 1f)
            .firstOrNull { !on(pill, it.first, it.second) && !on(menu, it.first, it.second) }
        assertNotNull("a place on neither window", elsewhere)

        outside(pill, middle(menu))
        assertTrue("a touch in the menu leaves the pill open", events.isEmpty())
        outside(menu, middle(pill))
        assertTrue("a touch on the pill (its More button) leaves the menu to the pill", events.isEmpty())

        outside(menu, elsewhere!!)
        assertEquals(listOf<PillEvent>(PillEvent.CloseMore), events)
        outside(pill, elsewhere)
        assertEquals(listOf(PillEvent.CloseMore, PillEvent.CloseMenu), events)
    }

    @Test
    fun `dragging the pill closes its menu`() {
        val state = paused(PillState.Mode.MENU, more = true)
        val controls = pill(state, v2 = true)
        waitFor("the pill drawn") { pillRoot.height > 0 }
        val root = pillRoot
        val x = root.left() + root.width / 2f
        val y = root.params().y + root.height / 2f
        send(root, MotionEvent.ACTION_DOWN, x, y, 3_000L, 3_000L)
        send(root, MotionEvent.ACTION_MOVE, x - 60f, y + 10f, 3_000L, 3_016L)
        assertFalse("gone as the drag begins", controls.menuShowing)
        assertTrue(events.contains(PillEvent.CloseMore))
        send(root, MotionEvent.ACTION_UP, x - 60f, y + 10f, 3_000L, 3_300L)
    }

    @Test
    fun `a pill whose recording has gone closes after three seconds, and opens again for the next one`() {
        var live = false
        val controls = pill(recording = { live })
        idle(2_500)
        assertTrue("two looks without a recording", controls.showing)
        idle(600)
        assertFalse("the third closes it", controls.showing)
        assertNull(windowOf(FloatingWindow.RECORDING_CONTROLS))
        controls.hide()
        assertFalse(controls.showing)

        live = true
        controls.show()
        assertNotNull(windowOf(FloatingWindow.RECORDING_CONTROLS))
        idle(5_000)
        assertTrue("a recording under way keeps it", controls.showing)
    }

    @Test
    fun `a pill stays while its recording is being saved`() {
        val controls = pill(recording = { false }, saving = { true })
        idle(5_000)
        assertTrue(controls.showing)
    }
}
