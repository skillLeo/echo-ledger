package com.echoledger.mobile.ui.v2.components

import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.interaction.collectIsFocusedAsState
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.defaultMinSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.BasicTextField
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material3.Icon
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.alpha
import androidx.compose.ui.graphics.SolidColor
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.error
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.input.PasswordVisualTransformation
import androidx.compose.ui.text.input.VisualTransformation
import androidx.compose.ui.text.style.TextOverflow
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/**
 * A labelled text field. The label sits above the box (it never floats away), [supportingText] or [error] below it.
 * The label, the value and the error are read together by screen readers; the field is at least 48 dp high.
 */
@Composable
fun EchoTextField(
    value: String,
    onValueChange: (String) -> Unit,
    label: String,
    modifier: Modifier = Modifier,
    placeholder: String? = null,
    supportingText: String? = null,
    error: String? = null,
    enabled: Boolean = true,
    singleLine: Boolean = true,
    leadingIcon: ImageVector? = null,
    keyboardOptions: KeyboardOptions = KeyboardOptions.Default,
    keyboardActions: KeyboardActions = KeyboardActions.Default,
    /** A secret (a key, a password): shown as dots, with the password keyboard. */
    secret: Boolean = false,
    /** Drawn as refused (the danger border) while the caller draws its line, e.g. under a row with a button beside it. */
    invalid: Boolean = false
) {
    val c = EchoV2.colors
    val type = EchoV2.type
    val interaction = remember { MutableInteractionSource() }
    val focused by interaction.collectIsFocusedAsState()
    val refused = error != null || invalid
    val borderColor = when {
        refused -> c.danger
        focused -> c.accentFocus
        else -> c.borderStrong
    }
    val borderWidth = if (focused || refused) EchoTokens.Focus.width else EchoTokens.Border.hairline
    BasicTextField(
        value = value,
        onValueChange = onValueChange,
        enabled = enabled,
        singleLine = singleLine,
        // The face follows what is typed: a Latin name or address on an Urdu screen in the Latin face, as everywhere
        // else (Nastaliq's own Latin letters are serif). Empty, the screen's own, so nothing moves before the first key.
        textStyle = (if (value.isEmpty()) type.body else type.content(value, type.body))
            .copy(color = if (enabled) c.textPrimary else c.textDisabled),
        cursorBrush = SolidColor(c.accent),
        keyboardOptions = if (secret) keyboardOptions.copy(keyboardType = KeyboardType.Password) else keyboardOptions,
        visualTransformation = if (secret) PasswordVisualTransformation() else VisualTransformation.None,
        keyboardActions = keyboardActions,
        interactionSource = interaction,
        modifier = modifier
            .fillMaxWidth()
            .semantics { if (error != null) error(error) },
        decorationBox = { inner ->
            Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)) {
                Text(label, style = type.label, color = c.textPrimary)
                Row(
                    Modifier
                        .fillMaxWidth()
                        .defaultMinSize(minHeight = EchoTokens.Layout.controlHeightMobile)
                        .background(c.bgSurface, RoundedCornerShape(EchoTokens.Phone.controlRadius))
                        .border(borderWidth, borderColor, RoundedCornerShape(EchoTokens.Phone.controlRadius))
                        .padding(horizontal = EchoTokens.Space.s12, vertical = EchoTokens.Space.s8),
                    verticalAlignment = Alignment.CenterVertically,
                    horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
                ) {
                    leadingIcon?.let { Icon(it, null, Modifier.size(EchoTokens.Icon.md), tint = c.textSecondary) }
                    Box(Modifier.weight(1f)) {
                        if (value.isEmpty() && placeholder != null) {
                            // A field of several lines shows its whole example, wrapped, not cut at the first line.
                            Text(placeholder, style = type.body, color = c.textSecondary, maxLines = if (singleLine) 1 else Int.MAX_VALUE)
                        }
                        inner()
                    }
                }
                when {
                    error != null -> Row(horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)) {
                        Icon(EchoIcons.Error, null, Modifier.size(EchoTokens.Icon.md), tint = c.danger)
                        Text(error, style = type.meta, color = c.danger)
                    }

                    supportingText != null -> Text(supportingText, style = type.meta, color = c.textSecondary)
                }
            }
        }
    )
}

/** A hint may hold a long name of a project: with the largest letters it must not take half the screen. */
private const val HINT_ROWS = 3

/**
 * The search field of Library, Ask and Settings: a filled box with the search icon, the [placeholder] as its name, and
 * a clear button once something is typed.
 */
@Composable
fun EchoSearchField(
    query: String,
    onQueryChange: (String) -> Unit,
    placeholder: String,
    modifier: Modifier = Modifier,
    onSearch: (String) -> Unit = {}
) {
    val c = EchoV2.colors
    val type = EchoV2.type
    val interaction = remember { MutableInteractionSource() }
    val focused by interaction.collectIsFocusedAsState()
    BasicTextField(
        value = query,
        onValueChange = onQueryChange,
        singleLine = true,
        textStyle = type.body.copy(color = c.textPrimary),
        cursorBrush = SolidColor(c.accent),
        keyboardOptions = KeyboardOptions(imeAction = ImeAction.Search),
        keyboardActions = KeyboardActions(onSearch = { onSearch(query) }),
        interactionSource = interaction,
        modifier = modifier.fillMaxWidth(),
        decorationBox = { inner ->
            Row(
                Modifier
                    .fillMaxWidth()
                    .defaultMinSize(minHeight = EchoTokens.Layout.controlHeightMobile)
                    .background(c.bgSubtle, RoundedCornerShape(EchoTokens.Phone.controlRadius))
                    .border(
                        if (focused) EchoTokens.Focus.width else EchoTokens.Border.hairline,
                        if (focused) c.accentFocus else c.bgSubtle,
                        RoundedCornerShape(EchoTokens.Phone.controlRadius)
                    )
                    .padding(start = EchoTokens.Space.s12),
                verticalAlignment = Alignment.CenterVertically,
                horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
            ) {
                Icon(EchoIcons.Search, null, Modifier.size(EchoTokens.Icon.lg), tint = c.textSecondary)
                // The hint has the same room whether something is typed or not, and the clear button stands over its end: so nothing
                // under the field moves with the first letter. With the largest letters it takes more rows and is read whole.
                Box(Modifier.weight(1f), contentAlignment = if (query.isEmpty()) Alignment.TopStart else Alignment.CenterStart) {
                    Text(
                        placeholder,
                        Modifier
                            .padding(end = EchoTokens.Space.s12)
                            .then(if (query.isEmpty()) Modifier else Modifier.alpha(0f).clearAndSetSemantics {}),
                        style = type.body,
                        color = c.textSecondary,
                        maxLines = HINT_ROWS,
                        overflow = TextOverflow.Ellipsis
                    )
                    Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
                        Box(Modifier.weight(1f)) { inner() }
                        if (query.isNotEmpty()) {
                            val clear = EchoV2.strings.clearSearch
                            EchoIconButton(EchoIcons.Close, clear, onClick = { onQueryChange("") }, tint = c.textSecondary)
                        }
                    }
                }
            }
        }
    )
}
