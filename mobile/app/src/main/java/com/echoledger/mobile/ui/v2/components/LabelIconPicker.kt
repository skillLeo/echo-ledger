package com.echoledger.mobile.ui.v2.components

import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.defaultMinSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.lazy.grid.GridCells
import androidx.compose.foundation.lazy.grid.GridItemSpan
import androidx.compose.foundation.lazy.grid.LazyVerticalGrid
import androidx.compose.foundation.lazy.grid.items
import androidx.compose.foundation.selection.selectable
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.Dp
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.EchoV2Colors
import com.echoledger.mobile.ui.v2.theme.systemEchoLanguage
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/**
 * The label editor's icon picker (labels_v2), as the computer's: a search over the shared icons' names and their English
 * and Urdu words, then No icon and the 11 groups under their names; while searching, the icons found, under Matches. The
 * icons sit in a lazy grid with a height of its own, so all 201 stay quick inside the sheet. Each is drawn as the label
 * will show it in [colour]; the chosen one ([value]) is outlined, and [onPick] gets an icon's name, or null for No icon.
 */
@Composable
fun LabelIconPicker(value: String?, colour: String, words: LabelEditorWords, onPick: (String?) -> Unit, modifier: Modifier = Modifier) {
    val list = LabelIcons.current
    val urdu = systemEchoLanguage() == EchoLanguage.Urdu
    var query by remember { mutableStateOf("") }
    val searching = query.isNotBlank()
    val sections = remember(list, query, words.iconGroups, words.iconMatches) {
        val all = if (searching) {
            listOf(IconSection(MATCHES_KEY, words.iconMatches, list.icons.filter { LabelIcons.matches(it, query) }))
        } else {
            list.groups.map { IconSection(it.name, words.iconGroups[it.name] ?: it.name, it.icons) }
        }
        all.filter { it.icons.isNotEmpty() }
    }
    Column(modifier, verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
        EchoSearchField(query, { query = it }, words.searchIcons, Modifier.testTag(LABEL_ICON_SEARCH_TAG))
        LazyVerticalGrid(
            columns = GridCells.Adaptive(EchoTokens.Layout.controlTouchMin),
            modifier = Modifier
                .fillMaxWidth()
                .height(pickerHeight())
                .selectableGroup()
                .testTag(LABEL_ICON_GRID_TAG),
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s2)
        ) {
            // No icon comes first, as on the computer; a search shows only the icons it finds.
            if (!searching) {
                item(key = NONE_KEY, span = { GridItemSpan(maxLineSpan) }) {
                    NoIconChoice(words.noIcon, value == null, colour) { onPick(null) }
                }
            }
            sections.forEach { section ->
                item(key = "group:${section.key}", span = { GridItemSpan(maxLineSpan) }, contentType = HEADING) {
                    GroupHeading(section.title)
                }
                items(section.icons, key = { it.name }, contentType = { CHOICE }) { icon ->
                    IconChoice(icon.name, LabelIcons.words(icon, urdu), value == icon.name, colour) { onPick(icon.name) }
                }
            }
            if (searching && sections.isEmpty()) {
                item(key = EMPTY_KEY, span = { GridItemSpan(maxLineSpan) }) {
                    Text(
                        words.noIconMatch,
                        Modifier.padding(vertical = EchoTokens.Space.s8),
                        style = EchoV2.type.meta,
                        color = EchoV2.colors.textSecondary
                    )
                }
            }
        }
    }
}

/** One group of the grid: its key (the list's name), its title in the screen's language, its icons. */
private data class IconSection(val key: String, val title: String, val icons: List<LabelIcons.Entry>)

/**
 * The grid's height: two fifths of the screen's, kept between 256 and 512 dp, so a small phone still shows the Save button
 * below it and a tall one shows more icons at once.
 */
@Composable
private fun pickerHeight(): Dp {
    val tall = LocalConfiguration.current.screenHeightDp
    val screen = with(LocalDensity.current) { (tall * density).toDp() }
    return (screen * PICKER_SHARE).coerceIn(EchoTokens.Space.s64 * MIN_STEPS, EchoTokens.Space.s64 * MAX_STEPS)
}

@Composable
private fun GroupHeading(title: String) {
    Text(
        title,
        Modifier
            .fillMaxWidth()
            .padding(top = EchoTokens.Space.s8, bottom = EchoTokens.Space.s4)
            .semantics { heading() },
        style = EchoV2.type.label,
        color = EchoV2.colors.textSecondary
    )
}

/** No icon: the label's dot and the words, on a line of its own (the label shows its dot). */
@Composable
private fun NoIconChoice(words: String, selected: Boolean, colour: String, onPick: () -> Unit) {
    Box(Modifier.fillMaxWidth()) {
        Row(
            Modifier
                .defaultMinSize(minHeight = EchoTokens.Layout.controlTouchMin)
                .chosen(selected, EchoV2.colors)
                .selectable(selected, role = Role.RadioButton, onClick = onPick)
                .padding(horizontal = EchoTokens.Space.s12)
                .testTag(LABEL_ICON_TAG + "none"),
            verticalAlignment = Alignment.CenterVertically,
            horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
        ) {
            LabelMark(colour, null)
            Text(words, style = EchoV2.type.body, color = EchoV2.colors.textPrimary)
        }
    }
}

/** One icon to pick, in the label's colour; TalkBack reads its first word and whether it is chosen. */
@Composable
private fun IconChoice(name: String, words: String, selected: Boolean, colour: String, onPick: () -> Unit) {
    Box(Modifier.fillMaxWidth(), contentAlignment = Alignment.Center) {
        Box(
            Modifier
                .size(EchoTokens.Layout.controlTouchMin)
                .chosen(selected, EchoV2.colors)
                .selectable(selected, role = Role.RadioButton, onClick = onPick)
                .semantics { contentDescription = words }
                .testTag(LABEL_ICON_TAG + name),
            contentAlignment = Alignment.Center
        ) {
            LabelMark(colour, name, iconSize = EchoTokens.Icon.lg)
        }
    }
}

/** A choice's shape, filled and outlined when it is the chosen one (as the computer's picker marks it). */
private fun Modifier.chosen(selected: Boolean, c: EchoV2Colors): Modifier {
    val shape = RoundedCornerShape(EchoTokens.Radius.md)
    return clip(shape).then(
        if (selected) Modifier.background(c.accentSoft).border(EchoTokens.Border.strong, c.textPrimary, shape) else Modifier
    )
}

private const val PICKER_SHARE = 0.4f
private const val MIN_STEPS = 4
private const val MAX_STEPS = 8
private const val NONE_KEY = "none"
private const val EMPTY_KEY = "empty"
private const val MATCHES_KEY = "matches"
private const val HEADING = "heading"
private const val CHOICE = "choice"

internal const val LABEL_ICON_GRID_TAG = "label-icons"
internal const val LABEL_ICON_SEARCH_TAG = "label-icons-search"
