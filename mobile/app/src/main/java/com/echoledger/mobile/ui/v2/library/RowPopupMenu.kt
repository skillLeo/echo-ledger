package com.echoledger.mobile.ui.v2.library

import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.gestures.awaitEachGesture
import androidx.compose.foundation.gestures.awaitFirstDown
import androidx.compose.foundation.gestures.waitForUpOrCancellation
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Surface
import androidx.compose.runtime.Composable
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.input.pointer.PointerEventPass
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.layout.LayoutCoordinates
import androidx.compose.ui.layout.onGloballyPositioned
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.IntOffset
import androidx.compose.ui.unit.IntRect
import androidx.compose.ui.unit.IntSize
import androidx.compose.ui.unit.LayoutDirection
import androidx.compose.ui.unit.round
import androidx.compose.ui.window.PopupPositionProvider
import androidx.compose.ui.window.PopupProperties
import com.echoledger.mobile.R
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.ui.design.Popup
import com.echoledger.mobile.ui.v2.components.EchoDivider
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/**
 * Where the row menu goes (plans/ROW_MENU.md RM1): at the press, inside the window and at least [margin] from every edge.
 * Below the press when it fits, else above; to the reading side of it (right, or left in right-to-left) when it fits,
 * else the other way; then pushed in from any edge it would still cross. Window pixels throughout.
 */
internal object RowMenuPlacement {
    fun place(press: IntOffset, menu: IntSize, window: IntSize, margin: Int, rtl: Boolean): IntOffset {
        val y = if (press.y + menu.height <= window.height - margin) press.y else press.y - menu.height
        val forward = if (rtl) press.x - menu.width else press.x
        val fits = if (rtl) forward >= margin else forward + menu.width <= window.width - margin
        val x = when {
            fits -> forward
            rtl -> press.x
            else -> press.x - menu.width
        }
        return IntOffset(
            x.coerceIn(margin, maxOf(margin, window.width - margin - menu.width)),
            y.coerceIn(margin, maxOf(margin, window.height - margin - menu.height))
        )
    }
}

/** The menu's place from the press, [press] in window pixels (where the list it was opened on saw it). */
private class RowMenuPosition(private val press: IntOffset, private val margin: Int) : PopupPositionProvider {
    override fun calculatePosition(
        anchorBounds: IntRect,
        windowSize: IntSize,
        layoutDirection: LayoutDirection,
        popupContentSize: IntSize
    ) = RowMenuPlacement.place(press, popupContentSize, windowSize, margin, layoutDirection == LayoutDirection.Rtl)
}

/** The menu's sub-menus: each takes the menu's place, with a way back. */
internal enum class RowSub { Labels, Move, Export, ForAi }

/**
 * The row menu (owner, 24 Dec 2026; flag row_menu_v2): a recording's one menu, opened by a long press where the finger
 * is, with the items, names and order of the computer's and the website's. A sub-menu (Labels, Move to project, Export,
 * For AI, with screens) takes the menu's place; New label… and New project… open their sheets ([onSheet]).
 */
@Composable
internal fun RowPopupMenu(
    item: LibraryItem,
    press: IntOffset,
    folders: List<ClientDto>,
    labels: List<String>,
    onOpen: () -> Unit,
    onAction: (SelectionAction) -> Unit,
    onSheet: (RowPage) -> Unit,
    /** Select: choosing starts with this row; null: the list has no choosing (Select is not offered). */
    onSelect: (() -> Unit)?,
    onTrash: () -> Unit,
    onDismiss: () -> Unit,
    /** labels_v2: Labels › opens the labels sheet (icons, search, several at once) in place of the short list. */
    labelsV2: Boolean = false
) {
    var sub by remember(item.id) { mutableStateOf<RowSub?>(null) }
    fun then(run: () -> Unit) {
        onDismiss()
        run()
    }
    RowMenuPopup(press, onDismiss) {
        when (sub) {
            null -> RowMenuItems(
                item,
                canTranscribe = LibraryModel.audioOnly(item),
                onOpen = { then(onOpen) },
                onAction = { a -> then { onAction(a) } },
                onSub = { if (labelsV2 && it == RowSub.Labels) then { onSheet(RowPage.Labels) } else sub = it },
                onSelect = onSelect?.let { select -> { then(select) } },
                onSheet = { page -> then { onSheet(page) } },
                onTrash = { then(onTrash) }
            )

            RowSub.Labels -> {
                SubHeader(R.string.v2_rec_labels) { sub = null }
                labels.forEach { l ->
                    val has = l in item.labels
                    val icon = if (has) EchoIcons.Check else EchoIcons.Label
                    MenuRow(icon, l, { then { onAction(SelectionAction.Label(l, !has)) } })
                }
                MenuRow(PhoneAction.NewLabel, { then { onSheet(RowPage.Labels) } })
            }

            RowSub.Move -> {
                SubHeader(R.string.v2_rec_move) { sub = null }
                val none = stringResource(R.string.v2_lib_no_project)
                MenuRow(EchoIcons.Library, none, { then { onAction(SelectionAction.Move(null)) } })
                folders.forEach { f ->
                    val here = f.id == item.client?.id
                    val icon = if (here) EchoIcons.Check else EchoIcons.Folder
                    MenuRow(icon, f.name, { then { onAction(SelectionAction.Move(f.id)) } })
                }
                MenuRow(PhoneAction.NewProject, { then { onSheet(RowPage.Move) } })
            }

            RowSub.Export -> {
                SubHeader(R.string.v2_rec_menu_export) { sub = null }
                SELECTION_EXPORTS.forEach { format ->
                    MenuRow(EchoIcons.Export, exportName(format), { then { onAction(SelectionAction.Export(format)) } })
                }
            }

            RowSub.ForAi -> {
                SubHeader(R.string.v2_rec_export_for_ai) { sub = null }
                val copy = stringResource(R.string.v2_rec_copy_ai)
                MenuRow(RecordingIcons.Copy, copy, { then { onAction(SelectionAction.CopyForAi) } })
                ExportFormat.entries.filter { it.ai }.forEach { f ->
                    MenuRow(EchoIcons.Export, stringResource(f.label), { then { onAction(SelectionAction.ExportForAi(f.wire)) } })
                }
            }
        }
    }
}

/**
 * The row menu's frame (ROW_MENU.md 7), for every list's rows: at [press] in window pixels, inside the window, 220 to
 * 260 dp wide, 8 dp corners, a soft shadow, scrolled when taller than the window; focusable, so Back and a tap outside
 * close it.
 */
@Composable
internal fun RowMenuPopup(press: IntOffset, onDismiss: () -> Unit, content: @Composable ColumnScope.() -> Unit) {
    val margin = with(LocalDensity.current) { EchoTokens.Space.s8.roundToPx() }
    val screen = LocalConfiguration.current.screenHeightDp
    val tall = with(LocalDensity.current) { (screen * density).toDp() }
    val tallest = (tall - EchoTokens.Space.s8 * 2).coerceAtLeast(EchoTokens.Layout.controlTouchMin)
    Popup(remember(press, margin) { RowMenuPosition(press, margin) }, onDismiss, PopupProperties(focusable = true)) {
        Surface(
            shape = RoundedCornerShape(EchoTokens.Radius.md),
            color = EchoV2.colors.bgSurface,
            shadowElevation = EchoTokens.Elevation.floating,
            border = BorderStroke(EchoTokens.Border.hairline, EchoV2.colors.borderDefault),
            modifier = Modifier.widthIn(min = MENU_MIN, max = MENU_MAX).heightIn(max = tallest)
        ) {
            Column(Modifier.verticalScroll(rememberScrollState()).padding(vertical = EchoTokens.Space.s4), content = content)
        }
    }
}

/**
 * Where the last press on a list was, in window pixels: a row menu opens there. Watched, never taken, so taps, long
 * presses and scrolling work as before; between presses (TalkBack's long press) [at] is the list's middle.
 */
@Stable
internal class RowPress {
    private var list by mutableStateOf<LayoutCoordinates?>(null)
    private var press by mutableStateOf<IntOffset?>(null)

    /** On the list (a LazyColumn): it sees each press go down, without taking it. */
    val modifier: Modifier = Modifier.onGloballyPositioned { list = it }.pointerInput(Unit) {
        awaitEachGesture {
            val down = awaitFirstDown(requireUnconsumed = false, pass = PointerEventPass.Initial)
            press = list?.takeIf { it.isAttached }?.localToWindow(down.position)?.round()
            waitForUpOrCancellation(PointerEventPass.Initial)
            press = null
        }
    }

    fun at(): IntOffset = press ?: list?.takeIf { it.isAttached }?.let { l ->
        l.localToWindow(Offset(l.size.width / 2f, l.size.height / 2f)).round()
    } ?: IntOffset.Zero
}

@Composable
internal fun rememberRowPress(): RowPress = remember { RowPress() }

/**
 * The menu's lines (plans/ROW_MENU.md §5 and RM5), without the pop-up (tests and pictures): Open · Transcribe… (audio
 * only) | Pin or Unpin · Mark as important or Remove important · Mark as unread or read · Labels › · Move to project › |
 * Select · Rename… · Share › · Export › · For AI, with screens › | Move to Trash, in red (at once, with Undo).
 */
@Composable
internal fun RowMenuItems(
    item: LibraryItem,
    canTranscribe: Boolean,
    onOpen: () -> Unit,
    onAction: (SelectionAction) -> Unit,
    onSub: (RowSub) -> Unit,
    onSelect: (() -> Unit)?,
    /** Rename… and Share ›: the ⋮'s own sheets, at that step. */
    onSheet: (RowPage) -> Unit,
    onTrash: () -> Unit
) {
    MenuRow(PhoneAction.Open, onOpen)
    if (canTranscribe) MenuRow(PhoneAction.Transcribe, { onAction(SelectionAction.Transcribe) })
    EchoDivider()
    val (pin, important, reading) = rowTalkBack(item)
    MenuRow(pin.action, { onAction(SelectionAction.Pin(!item.pinned)) }, stateOn = pin.stateOn)
    if (important.stateOn) {
        // The plan's words for the off side here, as the computer's and the website's row menus say it.
        MenuRow(important.action.icon(stateOn = true), stringResource(R.string.v2_row_remove_important), {
            onAction(SelectionAction.Important(false))
        })
    } else {
        MenuRow(important.action, { onAction(SelectionAction.Important(true)) })
    }
    MenuRow(
        reading.action,
        { onAction(if (reading.stateOn) SelectionAction.MarkRead else SelectionAction.MarkUnread) },
        stateOn = reading.stateOn
    )
    MenuRow(PhoneAction.Labels, { onSub(RowSub.Labels) }, trailing = EchoIcons.Next)
    MenuRow(PhoneAction.MoveToProject, { onSub(RowSub.Move) }, trailing = EchoIcons.Next)
    EchoDivider()
    onSelect?.let { MenuRow(PhoneAction.Select, it) }
    MenuRow(PhoneAction.Rename, { onSheet(RowPage.Rename) })
    MenuRow(PhoneAction.Share, { onSheet(RowPage.Share) }, trailing = EchoIcons.Next)
    MenuRow(PhoneAction.Export, { onSub(RowSub.Export) }, trailing = EchoIcons.Next)
    MenuRow(PhoneAction.ExportForAi, { onSub(RowSub.ForAi) }, trailing = EchoIcons.Next)
    EchoDivider()
    MenuRow(PhoneAction.SwipeToTrash, onTrash, danger = true)
}

/** A sub-menu's first line: back (‹, mirrored in right-to-left) and its name; it goes back to the menu. */
@Composable
private fun SubHeader(words: Int, onBack: () -> Unit) {
    val name = stringResource(words)
    val back = stringResource(R.string.v2_back)
    Column(Modifier.semantics(mergeDescendants = true) { contentDescription = "$back, $name" }) {
        MenuRow(EchoIcons.Previous, name, onBack)
    }
}

/** The menu is 220 to 260 dp wide. */
private val MENU_MIN = EchoTokens.Space.s20 * 11
private val MENU_MAX = EchoTokens.Space.s20 * 13
