package com.echoledger.mobile.overlay

import android.content.Context
import android.graphics.PixelFormat
import android.provider.Settings
import android.view.Gravity
import android.view.MotionEvent
import android.view.View
import android.view.WindowManager
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.gestures.detectDragGestures
import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.derivedStateOf
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.platform.ComposeView
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontFamily
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.lifecycle.setViewTreeLifecycleOwner
import androidx.savedstate.setViewTreeSavedStateRegistryOwner
import com.echoledger.mobile.core.ShareGuard
import com.echoledger.mobile.data.CaptionStyle
import com.echoledger.mobile.recording.PillEvent
import com.echoledger.mobile.recording.PillMachine
import com.echoledger.mobile.recording.PillState
import com.echoledger.mobile.ui.DarkColors
import com.echoledger.mobile.ui.Radius
import kotlinx.coroutines.flow.StateFlow

/** One caption line: who spoke ("Me", "Client", "Speaker") and what was said. */
data class CaptionLine(val speaker: String, val text: String)

/**
 * The live captions of the recording in progress: final lines and the line still being heard, and a notice in their
 * place; [calm] draws it muted ("Connecting…", captions unavailable right now), not as a warning.
 */
data class CaptionFeed(
    val lines: List<CaptionLine> = emptyList(),
    val partial: CaptionLine? = null,
    val notice: String? = null,
    val calm: Boolean = false
)

private val GLASS = Color(0xFF1E1F23)

/**
 * A touchable overlay window that never takes the keyboard: the base of the recording controls and the captions. It
 * opens, moves and closes through [PrivateWindows]: the recording controls never carry FLAG_SECURE, the captions carry it
 * as [com.echoledger.mobile.core.ShareGuard.liveSecure] says.
 */
private abstract class OverlayWindow(protected val context: Context, kind: FloatingWindow) {
    protected val wm: WindowManager = context.getSystemService(WindowManager::class.java)
    protected var view: ComposeView? = null
    private var owner: OverlayOwner? = null
    protected val density = context.resources.displayMetrics.density
    protected val params = WindowManager.LayoutParams(
        WindowManager.LayoutParams.WRAP_CONTENT,
        WindowManager.LayoutParams.WRAP_CONTENT,
        WindowManager.LayoutParams.TYPE_APPLICATION_OVERLAY,
        kind.flags,
        PixelFormat.TRANSLUCENT
    ).apply {
        gravity = Gravity.TOP or Gravity.START
        title = kind.title
    }

    val showing: Boolean get() = view != null

    protected fun screenWidth(): Int = context.resources.displayMetrics.widthPixels

    protected fun screenHeight(): Int = context.resources.displayMetrics.heightPixels

    protected fun dp(value: Int): Int = (value * density).toInt()

    protected fun attach(content: @Composable () -> Unit, onOutside: () -> Unit = {}): Boolean {
        if (view != null) return true
        if (!Settings.canDrawOverlays(context)) return false
        val lifecycleOwner = OverlayOwner().also { it.start() }
        val compose = ComposeView(context).apply {
            setViewTreeLifecycleOwner(lifecycleOwner)
            setViewTreeSavedStateRegistryOwner(lifecycleOwner)
            setContent(content)
            setOnTouchListener { _, event ->
                if (event.actionMasked == MotionEvent.ACTION_OUTSIDE) onOutside()
                false
            }
            addOnLayoutChangeListener { v, _, _, _, _, _, _, _, _ -> onSized(v) }
        }
        if (!PrivateWindows.add(wm, compose, params)) {
            lifecycleOwner.stop()
            return false
        }
        view = compose
        owner = lifecycleOwner
        return true
    }

    protected open fun onSized(v: View) = Unit

    protected fun move(x: Int, y: Int) {
        params.x = x
        params.y = y
        view?.let { PrivateWindows.update(wm, it, params) }
    }

    open fun hide() {
        view?.let { PrivateWindows.remove(wm, it) }
        owner?.stop()
        view = null
        owner = null
    }
}

/**
 * The recording controls (since v1.3, replacing the old click-through "Listening" bubble; internally "the pill"): a small
 * pill ("● 02:14") on the right edge in the top third, away from a call screen's mute and end buttons. Drag it anywhere
 * (it snaps to the nearer edge and remembers where), tap it for the controls, or shrink it to a dot. Nothing in it
 * takes the keyboard.
 */
class ControlPill(
    context: Context,
    private val state: StateFlow<PillState>,
    private val onEvent: (PillEvent) -> Unit,
    private val onMoved: (edge: String, yFraction: Float) -> Unit,
    edge: String,
    yFraction: Float,
    /** The v2 pill (`ui_v2.recording_controls`, decided at the recording's start; since 2.0.0-a). */
    private val v2: Boolean = false
) {
    private val window = PillWindow(context, edge, yFraction)

    fun show() = window.open()

    fun hide() = window.hide()

    /** Keeps the pill below [bottomPx] (the caption panel's lower edge) while the panel is open; null lets it go back. */
    fun avoid(bottomPx: Int?) = window.avoid(bottomPx)

    private inner class PillWindow(context: Context, private var edge: String, private var yFraction: Float) :
        OverlayWindow(context, FloatingWindow.RECORDING_CONTROLS) {
        private var avoidBelow: Int? = null

        fun open() {
            attach({ PillContent() }, onOutside = { onEvent(PillEvent.CloseMenu) })
            place(view?.width ?: dp(110))
        }

        fun avoid(bottomPx: Int?) {
            avoidBelow = bottomPx
            place(view?.width ?: dp(110))
        }

        private fun minY() = dp(56)

        /** Never lower than 45 % of the screen: a call screen's mute, speaker and end buttons sit below that. */
        private fun maxY() = (screenHeight() * 0.45f).toInt()

        private fun place(width: Int) {
            val wanted = (yFraction * screenHeight()).toInt()
            val y = avoidBelow?.let { maxOf(wanted, it + dp(8)) } ?: wanted
            val (_, x, clamped) = PillMachine.snap(
                if (edge == "right") screenWidth() else 0,
                y,
                width,
                screenWidth(),
                minY(),
                if (avoidBelow != null) (screenHeight() * 0.62f).toInt() else maxY(),
                dp(8)
            )
            move(x, clamped)
        }

        /** The menu grows from the pill, so the window keeps hugging its edge whatever its width. */
        override fun onSized(v: View) {
            val x = if (edge == "right") screenWidth() - v.width - dp(8) else dp(8)
            if (x != params.x) move(x, params.y)
        }

        fun dragBy(dx: Float, dy: Float) = move((params.x + dx).toInt(), (params.y + dy).toInt())

        fun dropped() {
            val width = view?.width ?: return
            val (newEdge, x, y) = PillMachine.snap(params.x, params.y, width, screenWidth(), minY(), maxY(), dp(8))
            edge = newEdge
            yFraction = y / screenHeight().toFloat()
            move(x, y)
            onMoved(edge, yFraction)
        }

        @Composable
        private fun PillContent() {
            val s by state.collectAsState()
            val drag = Modifier
                .pointerInput(Unit) { detectTapGestures(onTap = { onEvent(PillEvent.Tap) }) }
                .pointerInput(Unit) {
                    detectDragGestures(onDragEnd = { dropped() }) { change, amount ->
                        change.consume()
                        dragBy(amount.x, amount.y)
                    }
                }
            // The dots take their tap as a button (TalkBack can press it); a drag still moves them.
            val drags = Modifier.pointerInput(Unit) {
                detectDragGestures(onDragEnd = { dropped() }) { change, amount ->
                    change.consume()
                    dragBy(amount.x, amount.y)
                }
            }
            // The pill always shows (2.0.5, the owner's decision): only the person's own Hide EchoLedger windows makes it a
            // plain grey dot, no clock, language or buttons, until a tap shows the windows again.
            val private = ShareGuard.hiddenByUser.collectAsState().value
            if (private && s.mode != PillState.Mode.HIDDEN) {
                PrivateDot(onShow = { ShareGuard.setHidden(false) }, modifier = drags)
                return
            }
            if (v2) {
                // Its own clock for the Undo countdown ("Undo · 4 s").
                val now by androidx.compose.runtime.produceState(System.currentTimeMillis()) {
                    while (true) {
                        value = System.currentTimeMillis()
                        kotlinx.coroutines.delay(V2_TICK_MS)
                    }
                }
                com.echoledger.mobile.ui.v2.shell.OverlayLook(com.echoledger.mobile.ui.v2.shell.overlaySettings(context)) {
                    com.echoledger.mobile.ui.v2.live.V2RecordingPill(s, now, title = null, onEvent = onEvent, modifier = drags)
                }
                return
            }
            when (s.mode) {
                PillState.Mode.HIDDEN -> Unit
                PillState.Mode.DOT -> PillDot(s, drags, onOpen = { onEvent(PillEvent.Tap) })
                PillState.Mode.PILL -> PillView(s, drag, onEvent)
                PillState.Mode.MENU -> PillToolbar(s, header = drag, onEvent = onEvent)
            }
        }
    }
}

/**
 * Live captions (since v1.3): a compact panel, at most 30 % of the screen high, that scrolls (with "Jump to latest"
 * when you scroll back), moves by its title bar and closes with its own ×. Closing it never stops the recording.
 */
class CaptionPanel(
    context: Context,
    private val feed: StateFlow<CaptionFeed>,
    private val language: StateFlow<PillState>,
    style: CaptionStyle,
    private val onClose: () -> Unit,
    private val onNextLanguage: () -> Unit,
    private val onMoved: (bottomPx: Int) -> Unit
) {
    private val window = PanelWindow(context)

    /** The caption style (B4): text size, compact (no speaker labels) and speaker colours. */
    private val style = style.sanitized()

    fun show() = window.open()

    fun hide() = window.hide()

    val showing: Boolean get() = window.showing

    private inner class PanelWindow(context: Context) : OverlayWindow(context, FloatingWindow.CAPTIONS) {
        fun open() {
            if (showing) return
            params.width = minOf(screenWidth() - dp(24), dp(440))
            attach({ PanelContent() })
            move((screenWidth() - params.width) / 2, dp(48))
        }

        override fun onSized(v: View) = onMoved(params.y + v.height)

        fun dragBy(dx: Float, dy: Float) {
            val maxY = screenHeight() - (view?.height ?: 0) - dp(24)
            move(params.x + dx.toInt(), (params.y + dy.toInt()).coerceIn(dp(24), maxOf(dp(24), maxY)))
            view?.let { onMoved(params.y + it.height) }
        }

        @Composable
        private fun PanelContent() {
            // Hidden, or in a screen share Android reports: the captions are not drawn at all (the grey dot stays).
            if (!ShareGuard.textVisible.collectAsState().value) return
            val f by feed.collectAsState()
            val s by language.collectAsState()
            val hideLive by ShareGuard.hideLive.collectAsState()
            val noScreenshots = ShareGuard.blocksScreenshots(hideLive, ShareGuard.detectsShares())
            CaptionPanelBody(f, s.language, style, (screenHeight() * 0.30f / density).dp, noScreenshots, ::dragBy, onNextLanguage, onClose)
        }
    }
}

/**
 * The caption bubble's content: its title row (drag, language, close), the screenshots line when [noScreenshots], then the
 * notice or a hint, then the lines, at most [maxHeight] tall, following the newest line until the person scrolls back.
 */
@Composable
internal fun CaptionPanelBody(
    f: CaptionFeed,
    language: String,
    style: CaptionStyle,
    maxHeight: androidx.compose.ui.unit.Dp,
    noScreenshots: Boolean,
    dragBy: (Float, Float) -> Unit,
    onNextLanguage: () -> Unit,
    onClose: () -> Unit
) {
    val list = rememberLazyListState()
    val atEnd by remember { derivedStateOf { !list.canScrollForward } }
    val follow = remember { mutableStateOf(true) }
    val count = f.lines.size + (if (f.partial != null) 1 else 0)
    LaunchedEffect(count, f.partial?.text) { if (follow.value && count > 0) list.scrollToItem(count - 1) }
    LaunchedEffect(atEnd) { follow.value = atEnd }
    Column(
        Modifier
            .fillMaxWidth()
            .heightIn(max = maxHeight)
            .background(GLASS.copy(alpha = 0.95f), RoundedCornerShape(Radius.lg))
            .border(1.dp, DarkColors.border, RoundedCornerShape(Radius.lg))
    ) {
        Row(
            Modifier
                .fillMaxWidth()
                .pointerInput(Unit) {
                    detectDragGestures { change, amount ->
                        change.consume()
                        dragBy(amount.x, amount.y)
                    }
                }
                .padding(start = 14.dp, end = 4.dp, top = 4.dp),
            verticalAlignment = Alignment.CenterVertically,
            horizontalArrangement = Arrangement.spacedBy(8.dp)
        ) {
            Text(
                androidx.compose.ui.res.stringResource(com.echoledger.mobile.R.string.v2_cap_panel_title),
                color = DarkColors.textMuted,
                fontSize = 12.sp,
                modifier = Modifier.weight(1f)
            )
            val changeLanguage = androidx.compose.ui.res.stringResource(com.echoledger.mobile.R.string.v2_cap_panel_language)
            Text(
                language,
                color = DarkColors.text,
                fontSize = 12.sp,
                fontWeight = FontWeight.SemiBold,
                modifier = Modifier
                    .border(1.dp, DarkColors.border, RoundedCornerShape(12.dp))
                    .clickable(role = Role.Button, onClickLabel = changeLanguage) { onNextLanguage() }
                    .padding(horizontal = 10.dp, vertical = 4.dp)
            )
            val closeCaptions = androidx.compose.ui.res.stringResource(com.echoledger.mobile.R.string.v2_cap_panel_close)
            Text(
                "×",
                color = DarkColors.text,
                fontSize = 22.sp,
                modifier = Modifier
                    .size(44.dp)
                    .clickable(role = Role.Button, onClickLabel = closeCaptions) { onClose() }
                    .padding(top = 6.dp),
                textAlign = androidx.compose.ui.text.style.TextAlign.Center
            )
        }
        // Android 14 and older with Hide live words on: this window blocks screenshots while it is open (MOM-02).
        if (noScreenshots) {
            Text(
                androidx.compose.ui.res.stringResource(com.echoledger.mobile.R.string.cc_captions_no_screenshots),
                color = DarkColors.textMuted,
                fontSize = 12.sp,
                modifier = Modifier.padding(start = 14.dp, end = 14.dp, bottom = 4.dp)
            )
        }
        val waitingWords = androidx.compose.ui.res.stringResource(com.echoledger.mobile.R.string.v2_cap_panel_empty)
        Box {
            LazyColumn(state = list, modifier = Modifier.fillMaxWidth().padding(start = 14.dp, end = 14.dp, bottom = 10.dp)) {
                f.notice?.let { notice ->
                    // A calm notice ("Connecting…", unavailable for now) is muted; one the person must act on, a warning.
                    item { Text(notice, color = if (f.calm) DarkColors.textMuted else DarkColors.warning, fontSize = 13.sp) }
                }
                if (f.lines.isEmpty() && f.partial == null && f.notice == null) {
                    item { Text(waitingWords, color = DarkColors.textMuted, fontSize = 13.sp) }
                }
                val shown =
                    bubbleLines(f.lines.map { it.speaker to it.text }, f.partial?.let { it.speaker to it.text }, style.compact)
                items(shown) { CaptionText(it, style) }
            }
            if (!atEnd && count > 0) {
                Text(
                    androidx.compose.ui.res.stringResource(com.echoledger.mobile.R.string.v2_cap_panel_latest),
                    color = DarkColors.text,
                    fontSize = 12.sp,
                    fontWeight = FontWeight.SemiBold,
                    modifier = Modifier
                        .align(Alignment.BottomEnd)
                        .padding(10.dp)
                        .background(GLASS, RoundedCornerShape(12.dp))
                        .border(1.dp, DarkColors.border, RoundedCornerShape(12.dp))
                        .clickable(role = Role.Button) { follow.value = true }
                        .padding(horizontal = 10.dp, vertical = 6.dp)
                )
                LaunchedEffect(follow.value) { if (follow.value && count > 0) list.animateScrollToItem(count - 1) }
            }
        }
    }
}

@Composable
private fun CaptionText(line: BubbleLine, style: CaptionStyle) {
    Text(
        line.text,
        color = if (line.client) bubbleColour(style.clientColor, DarkColors.client) else bubbleColour(style.meColor, DarkColors.text),
        fontSize = style.textSp.sp,
        fontWeight = if (line.partial) FontWeight.Normal else FontWeight.Medium,
        modifier = Modifier.padding(vertical = 3.dp).widthIn(max = 420.dp)
    )
}

/** How often the v2 pill reads the clock for its Undo countdown. */
private const val V2_TICK_MS = 250L
