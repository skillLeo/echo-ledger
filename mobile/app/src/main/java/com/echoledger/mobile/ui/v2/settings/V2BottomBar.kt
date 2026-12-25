package com.echoledger.mobile.ui.v2.settings

import androidx.compose.animation.core.animateFloatAsState
import androidx.compose.animation.core.snap
import androidx.compose.animation.core.tween
import androidx.compose.foundation.background
import androidx.compose.foundation.gestures.detectDragGestures
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.defaultMinSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Icon
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.focus.focusProperties
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.hapticfeedback.HapticFeedbackType
import androidx.compose.ui.input.pointer.PointerEventPass
import androidx.compose.ui.input.pointer.changedToDownIgnoreConsumed
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.layout.onSizeChanged
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.LocalHapticFeedback
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.CustomAccessibilityAction
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.customActions
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.zIndex
import com.echoledger.mobile.R
import com.echoledger.mobile.ui.reduceMotion
import com.echoledger.mobile.ui.v2.components.EchoBottomBar
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoDialog
import com.echoledger.mobile.ui.v2.components.EchoGroupCard
import com.echoledger.mobile.ui.v2.components.EchoIconButton
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoSectionHeader
import com.echoledger.mobile.ui.v2.shell.BottomBar
import com.echoledger.mobile.ui.v2.shell.EchoRecordButton
import com.echoledger.mobile.ui.v2.shell.V2Tab
import com.echoledger.mobile.ui.v2.shell.barDestination
import com.echoledger.mobile.ui.v2.shell.barIcon
import com.echoledger.mobile.ui.v2.shell.barLabels
import com.echoledger.mobile.ui.v2.shell.barWords
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import kotlin.math.roundToInt

/**
 * Settings › Bottom bar (2.0.0-cg, behind `sidebar_custom`): a preview of the bar, its tabs in order (drag a handle,
 * or TalkBack's Move up and Move down, to change it; take one off), the tabs under More (put one on while the bar has
 * fewer than four), and Reset to default. Each change is one choice ([onChoose]): the bar shows it at once and the
 * account keeps it for every phone.
 */
@Composable
fun BottomBarPage(tabs: List<String>, onChoose: (List<String>) -> Unit, onBack: () -> Unit, modifier: Modifier = Modifier) {
    val shown = BottomBar.tabs(tabs)
    SettingsPageFrame(stringResource(R.string.v2_bar_title), onBack, modifier, id = BottomBar.PAGE) {
        BottomBarChoices(shown, onChoose)
    }
}

/** The page's content (also drawn on its own in tests and pictures). */
@Composable
fun BottomBarChoices(tabs: List<String>, onChoose: (List<String>) -> Unit) {
    val words = barWords()
    val onBar = tabs.mapNotNull(V2Tab::of)
    val more = BottomBar.more(tabs).mapNotNull(V2Tab::of)
    val full = tabs.size >= BottomBar.MAX
    var confirmReset by remember { mutableStateOf(false) }
    Text(
        stringResource(R.string.v2_bar_help),
        style = EchoV2.type.caption,
        color = EchoV2.colors.textSecondary,
        modifier = Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8)
    )
    BarPreview(onBar, words)
    EchoSectionHeader(stringResource(R.string.v2_bar_on))
    EchoGroupCard { OnBarRows(onBar, words, onChoose) }
    EchoSectionHeader(stringResource(R.string.v2_bar_under_more))
    if (full && more.isNotEmpty()) {
        Text(
            stringResource(R.string.v2_bar_full),
            style = EchoV2.type.caption,
            color = EchoV2.colors.textSecondary,
            modifier = Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile).padding(bottom = EchoTokens.Space.s8)
        )
    }
    EchoGroupCard {
        more.forEach { tab ->
            val name = words.getValue(tab)
            BarRow(
                tab,
                name,
                Modifier.semantics(mergeDescendants = true) {},
                described = stringResource(R.string.v2_bar_in_more, name)
            ) {
                EchoIconButton(
                    EchoIcons.AddTo,
                    stringResource(R.string.v2_bar_add, name),
                    { onChoose(BottomBar.added(tabs, tab.id)) },
                    enabled = !full,
                    tint = EchoV2.colors.accentText
                )
            }
        }
    }
    EchoButton(
        stringResource(R.string.v2_bar_reset),
        { confirmReset = true },
        Modifier.padding(horizontal = EchoTokens.Space.s8, vertical = EchoTokens.Space.s8),
        kind = EchoButtonKind.Quiet,
        enabled = !BottomBar.isDefault(tabs)
    )
    if (confirmReset) {
        EchoDialog(
            title = stringResource(R.string.v2_bar_reset),
            text = stringResource(R.string.v2_bar_reset_text),
            confirmLabel = stringResource(R.string.v2_bar_reset_confirm),
            onConfirm = {
                confirmReset = false
                onChoose(BottomBar.DEFAULT)
            },
            dismissLabel = stringResource(R.string.v2_calls_reset_cancel),
            onDismiss = { confirmReset = false }
        )
    }
}

/**
 * The bar as it will look (the person's tabs, Record in the middle), drawn small in a card and read as one line
 * ("Preview: Library, Projects, Record, Assistant, Ask"); it takes no taps and no keyboard focus, and a swipe that starts
 * on it still scrolls the page.
 */
@Composable
private fun BarPreview(onBar: List<V2Tab>, words: Map<V2Tab, String>) {
    val record = stringResource(R.string.v2_nav_record)
    val half = (onBar.size + 1) / 2
    val sep = stringResource(R.string.v2_chp_list_sep)
    val read = (onBar.take(half).map { words.getValue(it) } + record + onBar.drop(half).map { words.getValue(it) }).joinToString(sep)
    val described = stringResource(R.string.v2_bar_preview, read)
    val labels = barLabels()
    Box(
        Modifier
            .padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8)
            .fillMaxWidth()
            .clip(RoundedCornerShape(EchoTokens.Phone.controlRadius))
            .background(EchoV2.colors.bgSurface)
            .clearAndSetSemantics { contentDescription = described }
            // A picture of the bar: neither its tabs nor Record can take the keyboard's focus.
            .focusProperties { canFocus = false }
            // Each press stops here, so nothing in it is tapped or held; the moves go on, so the page still scrolls.
            .pointerInput(Unit) {
                awaitPointerEventScope {
                    while (true) {
                        val event = awaitPointerEvent(PointerEventPass.Initial)
                        event.changes.forEach { if (it.changedToDownIgnoreConsumed()) it.consume() }
                    }
                }
            }
    ) {
        EchoBottomBar(
            destinations = onBar.map { barDestination(it, labels, words) },
            selectedKey = onBar.firstOrNull()?.name.orEmpty(),
            onSelect = {},
            centreAt = half,
            insets = false,
            centre = { EchoRecordButton(recording = false, onTap = {}, onLongPress = {}) }
        )
    }
}

/**
 * The tabs on the bar, in order. A row's handle drags it (the rows it passes make room, 180 ms, none with reduced
 * motion) and the drop is one choice; TalkBack offers Move up, Move down and Take off the bar on the row, which says its
 * place ("Library, on the bar, 1 of 4"). The last tab can't be taken off. A choice shows here at once, before the bar's
 * own order comes back with it, so a dropped row stays where it was let go.
 */
@Composable
private fun OnBarRows(onBar: List<V2Tab>, words: Map<V2Tab, String>, onChoose: (List<String>) -> Unit) {
    // The order drawn: each choice made here at once, and the bar's own order again whenever that changes.
    var order by remember(onBar) { mutableStateOf(onBar) }
    val choose: (List<String>) -> Unit = { ids ->
        order = ids.mapNotNull(V2Tab::of)
        onChoose(ids)
    }
    // The drag keeps the lambdas it started with, so it reads the latest of these.
    val chooseNow by rememberUpdatedState(choose)
    val tabs = order.map { it.id }
    val now by rememberUpdatedState(tabs)
    val haptics = LocalHapticFeedback.current
    val still = reduceMotion()
    var dragged by remember { mutableStateOf<String?>(null) }
    var dragBy by remember { mutableFloatStateOf(0f) }
    var rowHeight by remember { mutableIntStateOf(0) }
    val from = dragged?.let { tabs.indexOf(it) }?.takeIf { it >= 0 }
    val to = from?.let { landing(it, dragBy, rowHeight, tabs.lastIndex) }
    val lift = with(LocalDensity.current) { EchoTokens.Space.s8.toPx() }
    val moveUp = stringResource(R.string.v2_lf_move_up)
    val moveDown = stringResource(R.string.v2_lf_move_down)
    order.forEachIndexed { i, tab ->
        // A row's slide and drag go with its tab when the order changes, not with its place.
        key(tab.id) {
            val name = words.getValue(tab)
            val remove = stringResource(R.string.v2_bar_remove, name)
            val place = stringResource(R.string.v2_bar_place, name, i + 1, tabs.size)
            val isDragged = i == from
            val room = when {
                from == null || to == null || isDragged -> 0f
                from < to && i in (from + 1)..to -> -rowHeight.toFloat()
                from > to && i in to until from -> rowHeight.toFloat()
                else -> 0f
            }
            // After a drop the rows that made room are already in their new places: none slides back.
            val shift by animateFloatAsState(room, if (still || from == null) snap() else tween(DRAG_MS), label = "room")
            fun act(label: String, choice: List<String>) = CustomAccessibilityAction(label) {
                choose(choice)
                true
            }
            val actions = buildList {
                if (i > 0) add(act(moveUp, BottomBar.moved(tabs, i, i - 1)))
                if (i < tabs.lastIndex) add(act(moveDown, BottomBar.moved(tabs, i, i + 1)))
                if (tabs.size > 1) add(act(remove, BottomBar.removed(tabs, tab.id)))
            }
            BarRow(
                tab,
                name,
                Modifier
                    .zIndex(if (isDragged) 1f else 0f)
                    .graphicsLayer {
                        translationY = when {
                            isDragged -> dragBy
                            from == null -> 0f
                            else -> shift
                        }
                        shadowElevation = if (isDragged) lift else 0f
                    }
                    .background(if (isDragged) EchoV2.colors.bgOverlay else EchoV2.colors.clear)
                    .onSizeChanged { rowHeight = it.height }
                    .semantics(mergeDescendants = true) { customActions = actions },
                described = place,
                handle = Modifier.pointerInput(tab.id) {
                    detectDragGestures(
                        onDragStart = {
                            dragged = tab.id
                            dragBy = 0f
                            haptics.performHapticFeedback(HapticFeedbackType.LongPress)
                        },
                        onDragEnd = {
                            // Worked out here, not read from what is drawn: a quick drop can come before the next frame.
                            val start = now.indexOf(tab.id)
                            val end = if (start < 0) start else landing(start, dragBy, rowHeight, now.lastIndex)
                            dragged = null
                            dragBy = 0f
                            if (end != start) chooseNow(BottomBar.moved(now, start, end))
                        },
                        onDragCancel = {
                            dragged = null
                            dragBy = 0f
                        },
                        onDrag = { change, amount ->
                            change.consume()
                            dragBy += amount.y
                        }
                    )
                }
            ) {
                EchoIconButton(
                    EchoIcons.Shrink,
                    remove,
                    { choose(BottomBar.removed(tabs, tab.id)) },
                    enabled = tabs.size > 1,
                    tint = EchoV2.colors.textSecondary
                )
            }
        }
    }
}

/** The place a row lands on when it is let go [dragBy] pixels from its own place, [start], kept inside the list. */
private fun landing(start: Int, dragBy: Float, rowHeight: Int, last: Int): Int =
    (start + (dragBy / rowHeight.coerceAtLeast(1)).roundToInt()).coerceIn(0, last)

/**
 * One tab's row: the handle (on the bar only), its icon and name, and one button at the end. [described] is what
 * TalkBack reads for the row; the handle is for the finger only (the row's actions do the same).
 */
@Composable
private fun BarRow(tab: V2Tab, name: String, modifier: Modifier, described: String, handle: Modifier? = null, end: @Composable () -> Unit) {
    Row(
        modifier
            .fillMaxWidth()
            .defaultMinSize(minHeight = EchoTokens.Layout.rowMobile)
            .padding(start = if (handle != null) EchoTokens.Space.s4 else EchoTokens.Layout.pagePaddingMobile, end = EchoTokens.Space.s4),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
    ) {
        if (handle != null) {
            Box(
                handle.size(EchoTokens.Layout.controlTouchMin).clearAndSetSemantics { },
                contentAlignment = Alignment.Center
            ) {
                Icon(EchoIcons.DragHandle, null, Modifier.size(EchoTokens.Icon.md), tint = EchoV2.colors.textSecondary)
            }
        }
        Row(
            Modifier.weight(1f).clearAndSetSemantics { contentDescription = described },
            verticalAlignment = Alignment.CenterVertically,
            horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
        ) {
            Icon(barIcon(tab), null, Modifier.size(EchoTokens.Icon.md), tint = EchoV2.colors.textPrimary)
            Column(Modifier.weight(1f)) {
                Text(name, style = EchoV2.type.body, color = EchoV2.colors.textPrimary, maxLines = 2, overflow = TextOverflow.Ellipsis)
            }
        }
        end()
    }
}

/** How long the rows a dragged tab passes take to make room. */
private const val DRAG_MS = 180
