package com.echoledger.mobile.ui.design

import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.material3.BottomSheetDefaults
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.MenuDefaults
import androidx.compose.material3.SheetState
import androidx.compose.material3.contentColorFor
import androidx.compose.material3.rememberModalBottomSheetState
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.Shape
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.window.DialogProperties
import androidx.compose.ui.window.PopupPositionProvider
import androidx.compose.ui.window.PopupProperties
import com.echoledger.mobile.ui.RefuseObscuredTouches

/*
 * Material's dialogs, sheets and menus, and Compose's Dialog and Popup, open windows of their own, which the screen's
 * refusal of taps through another app's window doesn't reach. The app imports these in place of them (same names, the
 * parameters it uses): each calls RefuseObscuredTouches in its own window. ObscuredWindowsTest keeps every dialog,
 * sheet, menu and pop-up of the app on these.
 */

/** Material's alert dialog, dropping taps through another app's window in its own window. */
@Composable
fun AlertDialog(
    onDismissRequest: () -> Unit,
    confirmButton: @Composable () -> Unit,
    modifier: Modifier = Modifier,
    dismissButton: (@Composable () -> Unit)? = null,
    title: (@Composable () -> Unit)? = null,
    text: (@Composable () -> Unit)? = null
) = androidx.compose.material3.AlertDialog(
    onDismissRequest = onDismissRequest,
    // The one slot every alert has; the refusal adds nothing to the row of buttons.
    confirmButton = {
        RefuseObscuredTouches()
        confirmButton()
    },
    modifier = modifier,
    dismissButton = dismissButton,
    title = title,
    text = text
)

/** Material's modal bottom sheet, dropping taps through another app's window in its own window. */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun ModalBottomSheet(
    onDismissRequest: () -> Unit,
    modifier: Modifier = Modifier,
    sheetState: SheetState = rememberModalBottomSheetState(),
    shape: Shape = BottomSheetDefaults.ExpandedShape,
    containerColor: Color = BottomSheetDefaults.ContainerColor,
    contentColor: Color = contentColorFor(containerColor),
    dragHandle: @Composable (() -> Unit)? = { BottomSheetDefaults.DragHandle() },
    content: @Composable ColumnScope.() -> Unit
) = androidx.compose.material3.ModalBottomSheet(
    onDismissRequest = onDismissRequest,
    modifier = modifier,
    sheetState = sheetState,
    shape = shape,
    containerColor = containerColor,
    contentColor = contentColor,
    dragHandle = dragHandle
) {
    RefuseObscuredTouches()
    content()
}

/** Compose's dialog window, dropping taps through another app's window. */
@Composable
fun Dialog(onDismissRequest: () -> Unit, properties: DialogProperties = DialogProperties(), content: @Composable () -> Unit) =
    androidx.compose.ui.window.Dialog(onDismissRequest = onDismissRequest, properties = properties) {
        RefuseObscuredTouches()
        content()
    }

/** Material's drop-down menu, dropping taps through another app's window in its own window. */
@Composable
fun DropdownMenu(
    expanded: Boolean,
    onDismissRequest: () -> Unit,
    modifier: Modifier = Modifier,
    shape: Shape = MenuDefaults.shape,
    containerColor: Color = MenuDefaults.containerColor,
    shadowElevation: Dp = MenuDefaults.ShadowElevation,
    border: BorderStroke? = null,
    content: @Composable ColumnScope.() -> Unit
) = androidx.compose.material3.DropdownMenu(
    expanded = expanded,
    onDismissRequest = onDismissRequest,
    modifier = modifier,
    shape = shape,
    containerColor = containerColor,
    shadowElevation = shadowElevation,
    border = border
) {
    RefuseObscuredTouches()
    content()
}

/** Compose's pop-up window, dropping taps through another app's window. */
@Composable
fun Popup(
    popupPositionProvider: PopupPositionProvider,
    onDismissRequest: (() -> Unit)? = null,
    properties: PopupProperties = PopupProperties(),
    content: @Composable () -> Unit
) = androidx.compose.ui.window.Popup(
    popupPositionProvider = popupPositionProvider,
    onDismissRequest = onDismissRequest,
    properties = properties
) {
    RefuseObscuredTouches()
    content()
}

/** Material's date picker dialog, dropping taps through another app's window in its own window. */
@Composable
fun DatePickerDialog(
    onDismissRequest: () -> Unit,
    confirmButton: @Composable () -> Unit,
    modifier: Modifier = Modifier,
    dismissButton: (@Composable () -> Unit)? = null,
    content: @Composable ColumnScope.() -> Unit
) = androidx.compose.material3.DatePickerDialog(
    onDismissRequest = onDismissRequest,
    confirmButton = confirmButton,
    modifier = modifier,
    dismissButton = dismissButton
) {
    RefuseObscuredTouches()
    content()
}
