package com.echoledger.mobile.ui.v2.components

import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.selection.selectable
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Icon
import androidx.compose.material3.Text
import androidx.compose.material3.minimumInteractiveComponentSize
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardCapitalization
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.Dp
import com.echoledger.mobile.data.ListDto
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import com.echoledger.mobile.ui.v2.workspace.ProjectLook
import java.util.Locale

/** The label editor's words, in the screen's language; [duplicate] is given the other label's own name. */
data class LabelEditorWords(
    val title: String,
    val name: String,
    val colour: String,
    val custom: String,
    val code: String,
    val icon: String,
    val noIcon: String,
    val save: String,
    val tooLong: String,
    val duplicate: (String) -> String,
    val colourNames: Map<String, String>
)

/**
 * A label's editor (labels_v2, plans/LABELS.md 3), the same for New label and Edit: the name (at most 30 letters for a
 * new name; an older, longer one is kept while it is not changed), one of the 12 colours or grey or a colour of one's own
 * (`#rrggbb`), the icon (none: a coloured dot), and the chip as it will look. [onSave] gets the trimmed name, the colour
 * as the server keeps it and the icon's name. Done on the keyboard saves too.
 */
@OptIn(ExperimentalLayoutApi::class)
@Composable
fun EchoLabelEditorSheet(
    initial: ListDto?,
    existing: List<String>,
    usedColours: Collection<String?>,
    words: LabelEditorWords,
    onDismiss: () -> Unit,
    reserved: List<String> = emptyList(),
    onSave: (name: String, colour: String, icon: String?) -> Unit
) {
    var name by remember { mutableStateOf(initial?.name.orEmpty()) }
    var colour by remember {
        mutableStateOf(initial?.color?.takeIf { LabelLook.parse(it) != null } ?: LabelLook.PRESETS.getValue(nextListColour(usedColours)))
    }
    var custom by remember { mutableStateOf(LabelLook.presetOf(colour) == null) }
    var icon by remember { mutableStateOf(initial?.icon) }
    val trimmed = name.trim()
    val self = initial?.name?.trim()?.lowercase(Locale.ROOT)
    val clash = listNameTaken(name, existing.filterNot { it.trim().lowercase(Locale.ROOT) == self }, reserved)
    val tooLong = trimmed.length > LabelLook.MAX_NAME && trimmed != initial?.name?.trim()
    val ready = trimmed.isNotEmpty() && clash == null && !tooLong && LabelLook.parse(colour) != null
    val save = { if (ready) onSave(trimmed, colour.trim().lowercase(Locale.ROOT), icon) }
    EchoBottomSheet(onDismiss = onDismiss, title = words.title) {
        Column(
            // 13 colours and 31 icons are taller than a small phone: the sheet scrolls.
            Modifier
                .verticalScroll(rememberScrollState())
                .padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8),
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s16)
        ) {
            LabelPreview(trimmed.ifEmpty { words.name }, colour, icon)
            EchoTextField(
                value = name,
                onValueChange = { name = it },
                label = words.name,
                error = clash?.let(words.duplicate) ?: words.tooLong.takeIf { tooLong },
                keyboardOptions = KeyboardOptions(capitalization = KeyboardCapitalization.Sentences, imeAction = ImeAction.Done),
                keyboardActions = KeyboardActions(onDone = { save() })
            )
            Text(words.colour, style = EchoV2.type.label, color = EchoV2.colors.textSecondary)
            FlowRow(Modifier.selectableGroup()) {
                LabelLook.PRESETS.forEach { (preset, stored) ->
                    Swatch(stored, words.colourNames[preset] ?: preset, LABEL_COLOUR_TAG + preset, !custom && colour == stored) {
                        custom = false
                        colour = stored
                    }
                }
                Swatch(null, words.custom, LABEL_COLOUR_TAG + "custom", custom) { custom = true }
            }
            if (custom) {
                EchoTextField(value = colour, onValueChange = { colour = it.take(7) }, label = words.code)
            }
            Text(words.icon, style = EchoV2.type.label, color = EchoV2.colors.textSecondary)
            FlowRow(Modifier.selectableGroup()) {
                IconChoice(null, words.noIcon, icon == null, colour) { icon = null }
                ProjectLook.ICONS.keys.forEach { key -> IconChoice(key, key.replace('-', ' '), icon == key, colour) { icon = key } }
            }
            EchoButton(words.save, save, Modifier.fillMaxWidth(), enabled = ready)
        }
    }
}

/** The chip as it will look: its icon (or its dot) and its name, in its colour's shades. */
@Composable
fun LabelPreview(name: String, colour: String?, icon: String?, modifier: Modifier = Modifier) {
    val c = EchoV2.colors
    val look = LabelLook.look(colour, c.isDark, c.bgSurface)
    Row(
        modifier
            .background(look?.fill ?: c.bgSubtle, RoundedCornerShape(EchoTokens.Radius.full))
            .padding(horizontal = EchoTokens.Space.s12, vertical = EchoTokens.Space.s4)
            .testTag(LABEL_PREVIEW_TAG),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)
    ) {
        LabelMark(colour, icon)
        Text(name, style = EchoV2.type.label, color = look?.text ?: c.textPrimary, maxLines = 1, overflow = TextOverflow.Ellipsis)
    }
}

/**
 * A label's mark: its icon from the shared list ([LabelIcons]) in its colour ([iconSize]: a chip's small one, a menu
 * row's large one), or its dot when it has none or the list doesn't have that icon.
 */
@Composable
fun LabelMark(colour: String?, icon: String?, modifier: Modifier = Modifier, iconSize: Dp = EchoTokens.Icon.sm) {
    val c = EchoV2.colors
    val look = LabelLook.look(colour, c.isDark, c.bgSurface)
    val vector = LabelIcons.current.vector(icon)
    if (vector != null) {
        Icon(vector, null, modifier.size(iconSize).testTag(LABEL_MARK_ICON_TAG), tint = look?.text ?: c.textSecondary)
    } else {
        Box(modifier.size(EchoTokens.Component.statusDotSize).background(look?.dot ?: c.bgSubtle, CircleShape))
    }
}

@Composable
private fun Swatch(stored: String?, words: String, tag: String, selected: Boolean, onPick: () -> Unit) {
    val c = EchoV2.colors
    val dot = LabelLook.look(stored, c.isDark, c.bgSurface)?.dot
    Box(
        Modifier
            .minimumInteractiveComponentSize()
            .selectable(selected, role = Role.RadioButton, onClick = onPick)
            .semantics { contentDescription = words }
            .testTag(tag),
        contentAlignment = Alignment.Center
    ) {
        Box(
            Modifier
                .size(EchoTokens.Space.s40)
                .then(if (selected) Modifier.border(EchoTokens.Border.strong, c.textPrimary, CircleShape) else Modifier),
            contentAlignment = Alignment.Center
        ) {
            Box(Modifier.size(EchoTokens.Space.s32).background(dot ?: c.bgSubtle, CircleShape), contentAlignment = Alignment.Center) {
                when {
                    selected -> Icon(EchoIcons.Check, null, Modifier.size(EchoTokens.Icon.sm), tint = c.textPrimary)
                    stored == null -> Icon(EchoIcons.Palette, null, Modifier.size(EchoTokens.Icon.sm), tint = c.textSecondary)
                }
            }
        }
    }
}

@Composable
private fun IconChoice(key: String?, words: String, selected: Boolean, colour: String, onPick: () -> Unit) {
    val c = EchoV2.colors
    Box(
        Modifier
            .minimumInteractiveComponentSize()
            .background(if (selected) c.accentSoft else Color.Transparent, RoundedCornerShape(EchoTokens.Radius.md))
            .selectable(selected, role = Role.RadioButton, onClick = onPick)
            .semantics { contentDescription = words }
            .testTag(LABEL_ICON_TAG + (key ?: "none")),
        contentAlignment = Alignment.Center
    ) {
        LabelMark(colour, key)
    }
}

internal const val LABEL_COLOUR_TAG = "label-colour-"
internal const val LABEL_ICON_TAG = "label-icon-"
internal const val LABEL_PREVIEW_TAG = "label-preview"
internal const val LABEL_MARK_ICON_TAG = "label-mark-icon"
