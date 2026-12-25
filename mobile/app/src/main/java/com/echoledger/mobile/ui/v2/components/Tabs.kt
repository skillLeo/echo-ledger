package com.echoledger.mobile.ui.v2.components

import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.IntrinsicSize
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.RowScope
import androidx.compose.foundation.layout.defaultMinSize
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.offset
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.relocation.BringIntoViewRequester
import androidx.compose.foundation.relocation.bringIntoViewRequester
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.selection.selectable
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.BasicText
import androidx.compose.foundation.text.TextAutoSize
import androidx.compose.material3.Icon
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.drawWithContent
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.layout.Layout
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.SemanticsPropertyKey
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.rememberTextMeasurer
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.Constraints
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.LayoutDirection
import androidx.compose.ui.unit.isSpecified
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.largeText
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import kotlin.math.floor
import kotlinx.coroutines.launch

/**
 * Tabs inside a page (Transcript · Summary · Ask · Moments · Details). When they fit they share the page's whole width
 * (closer together first, if that is what it takes); when they don't (a narrow phone, large text, Urdu) they scroll
 * sideways and the edge they go on past fades into the page, so a cut tab reads as "more this way". A tapped tab scrolls
 * fully into view. The selected tab has the accent underline and the strong text colour.
 */
@Composable
fun EchoTabs(tabs: List<String>, selectedIndex: Int, onSelect: (Int) -> Unit, modifier: Modifier = Modifier) {
    val c = EchoV2.colors
    val scroll = rememberScrollState()
    val scope = rememberCoroutineScope()
    val rtl = LocalLayoutDirection.current == LayoutDirection.Rtl
    // Read here, so the fades (and what they tell tests) follow the scroll.
    val more = buildSet {
        if (scroll.canScrollForward) add(TabsMore.END)
        if (scroll.canScrollBackward) add(TabsMore.START)
    }
    Column(modifier.fillMaxWidth()) {
        BoxWithConstraints(Modifier.fillMaxWidth()) {
            val room = if (constraints.hasBoundedWidth) constraints.maxWidth else 0
            Layout(
                content = {
                    tabs.forEachIndexed { index, label ->
                        val selected = index == selectedIndex
                        val seen = remember { BringIntoViewRequester() }
                        Column(
                            Modifier
                                .bringIntoViewRequester(seen)
                                .selectable(selected = selected, role = Role.Tab, onClick = {
                                    onSelect(index)
                                    scope.launch { seen.bringIntoView() }
                                })
                                .defaultMinSize(minHeight = EchoTokens.Layout.controlTouchMin),
                            horizontalAlignment = Alignment.CenterHorizontally
                        ) {
                            Text(
                                label,
                                style = EchoV2.type.label,
                                color = if (selected) c.textPrimary else c.textSecondary,
                                maxLines = 1,
                                softWrap = false,
                                modifier = Modifier.padding(vertical = EchoTokens.Space.s12)
                            )
                            Box(
                                Modifier
                                    .fillMaxWidth()
                                    .padding(horizontal = EchoTokens.Space.s8)
                                    .height(EchoTokens.Component.tabsIndicator)
                                    .background(if (selected) c.accent else EchoV2.colors.clear)
                            )
                        }
                    }
                },
                modifier = Modifier
                    .fillMaxWidth()
                    .semantics { this[TabsMoreKey] = more }
                    .drawWithContent {
                        drawContent()
                        val w = EchoTokens.Space.s32.toPx()
                        val right = if (rtl) TabsMore.START in more else TabsMore.END in more
                        val left = if (rtl) TabsMore.END in more else TabsMore.START in more
                        if (right) {
                            val fade = Brush.horizontalGradient(listOf(c.clear, c.bgCanvas), startX = size.width - w, endX = size.width)
                            drawRect(fade, topLeft = Offset(size.width - w, 0f), size = Size(w, size.height))
                        }
                        if (left) {
                            val fade = Brush.horizontalGradient(listOf(c.bgCanvas, c.clear), startX = 0f, endX = w)
                            drawRect(fade, topLeft = Offset.Zero, size = Size(w, size.height))
                        }
                    }
                    .horizontalScroll(scroll)
                    .selectableGroup()
            ) { measurables, _ ->
                val words = measurables.map { it.maxIntrinsicWidth(Constraints.Infinity) }
                fun row(pad: Int) = words.map { it + 2 * pad }
                val loose = row(EchoTokens.Space.s12.roundToPx())
                val tight = row(EchoTokens.Space.s8.roundToPx())
                val fits = listOf(loose, tight).firstOrNull { it.sum() <= room }
                // They fit: they span the page, each with a share of the room left over. They don't: they keep close
                // together, with a margin at each end of the scrolling row.
                val widths = fits?.let { n -> n.map { it + (room - n.sum()) * it / n.sum() } } ?: tight
                val edge = if (fits == null) EchoTokens.Space.s8.roundToPx() else 0
                val placeables = measurables.mapIndexed { i, m -> m.measure(Constraints.fixedWidth(widths[i])) }
                layout(widths.sum() + 2 * edge, placeables.maxOfOrNull { it.height } ?: 0) {
                    var x = edge
                    placeables.forEach {
                        it.placeRelative(x, 0)
                        x += it.width
                    }
                }
            }
        }
        EchoDivider()
    }
}

/** Which way a row of [EchoTabs] goes on past the page's edge (and fades there): toward its end, its start, or both. */
enum class TabsMore { START, END }

/** The sides a row of [EchoTabs] goes on past (tests: an empty set when every tab is on the page). */
val TabsMoreKey = SemanticsPropertyKey<Set<TabsMore>>("TabsMore")

/**
 * A segmented control: two to four options of one setting (System · Light · Dark), all visible at once. Each segment is
 * 48 dp high; the selected one is tinted and checked. A word is never broken: when the longest word of a label can't fit
 * its segment (the largest text sizes, long translations), the options stand one under the other, full width. Each option
 * may have a [supporting] line under its label ("~0.4 s"), kept whole.
 */
@Composable
fun EchoSegmented(
    options: List<String>,
    selectedIndex: Int,
    onSelect: (Int) -> Unit,
    modifier: Modifier = Modifier,
    supporting: List<String>? = null,
    /** The setting's name for screen readers, on the group ("Thinking"), when no visible label says it. */
    label: String? = null
) {
    val c = EchoV2.colors
    val style = EchoV2.type.label
    val measurer = rememberTextMeasurer()
    val density = LocalDensity.current
    val supportingStyle = EchoV2.type.meta
    val widestWord = remember(options, supporting, style, supportingStyle, density) {
        val words = options.flatMap { it.split(Regex("\\s+")) }.map { measurer.measure(it, style, density = density).size.width }
        val lines = supporting.orEmpty().map { measurer.measure(it, supportingStyle, density = density).size.width }
        (words + lines).maxOrNull() ?: 0
    }
    BoxWithConstraints(modifier.fillMaxWidth()) {
        val segment = (maxWidth - EchoTokens.Border.hairline * (options.size - 1)) / options.size - EchoTokens.Space.s8 * 2
        val stacked = with(density) { widestWord.toDp() } > segment
        Surface(
            modifier = Modifier.fillMaxWidth(),
            shape = RoundedCornerShape(EchoTokens.Phone.controlRadius),
            color = c.bgSurface,
            border = BorderStroke(EchoTokens.Border.hairline, c.borderStrong)
        ) {
            if (stacked) {
                Column(Modifier.selectableGroup().groupLabel(label)) {
                    options.forEachIndexed { index, option ->
                        if (index > 0) Box(Modifier.fillMaxWidth().height(EchoTokens.Border.hairline).background(c.borderStrong))
                        SegmentOption(option, supporting?.getOrNull(index), index == selectedIndex, check = true, Modifier.fillMaxWidth()) {
                            onSelect(index)
                        }
                    }
                }
            } else {
                // At large text sizes a third of the width can't hold the check and a word, so the tint alone marks the
                // choice there (screen readers still hear "selected").
                val check = !largeText()
                Row(Modifier.height(IntrinsicSize.Min).selectableGroup().groupLabel(label)) {
                    options.forEachIndexed { index, option ->
                        if (index > 0) Box(Modifier.width(EchoTokens.Border.hairline).fillMaxHeight().background(c.borderStrong))
                        SegmentOption(
                            option,
                            supporting?.getOrNull(index),
                            index == selectedIndex,
                            check,
                            Modifier.weight(1f).fillMaxHeight()
                        ) {
                            onSelect(index)
                        }
                    }
                }
            }
        }
    }
}

private fun Modifier.groupLabel(label: String?): Modifier = if (label == null) this else semantics { contentDescription = label }

@Composable
private fun SegmentOption(label: String, supporting: String?, selected: Boolean, check: Boolean, modifier: Modifier, onClick: () -> Unit) {
    val c = EchoV2.colors
    Row(
        modifier
            .defaultMinSize(minHeight = EchoTokens.Layout.controlTouchMin)
            .background(if (selected) c.accentSoft else c.bgSurface)
            .selectable(selected = selected, role = Role.RadioButton, onClick = onClick)
            .padding(horizontal = EchoTokens.Space.s8, vertical = EchoTokens.Space.s8),
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4, Alignment.CenterHorizontally),
        verticalAlignment = Alignment.CenterVertically
    ) {
        if (selected && check) Icon(EchoIcons.Check, null, Modifier.size(EchoTokens.Icon.md), tint = c.accentText)
        Column(horizontalAlignment = Alignment.CenterHorizontally) {
            Text(
                label,
                style = EchoV2.type.label,
                color = if (selected) c.accentText else c.textPrimary,
                textAlign = TextAlign.Center,
                maxLines = 2,
                overflow = TextOverflow.Ellipsis
            )
            supporting?.let {
                Text(
                    it,
                    style = EchoV2.type.meta,
                    color = if (selected) c.accentText else c.textSecondary,
                    textAlign = TextAlign.Center,
                    maxLines = 1,
                    softWrap = false
                )
            }
        }
    }
}

/**
 * One destination of the bottom bar. A [badge] above 0 shows on its icon (Activity's number), [badgeName] saying what
 * it counts ("Activity, 6 need you"); the destination is then read by that name. [badgeFailed]: the number is red, as
 * the bell's when something failed. [spoken]: the whole name, read in place of a [label] that is a short form of it.
 */
data class EchoDestination(
    val key: String,
    val label: String,
    val icon: ImageVector,
    val badge: Int = 0,
    val badgeName: String? = null,
    val badgeFailed: Boolean = false,
    val spoken: String? = null
)

/**
 * The phone's bottom bar (Library · Projects · [Record] · Live · Ask). Labels always show; the selected destination has
 * the strong text colour and a tinted indicator behind its icon. [centre] (the Record button) sits between two halves
 * of the same width, the destinations before [centreAt] in the first, so it is always in the middle (mirrored in Urdu)
 * however many there are: 4 make 2 | Record | 2, 3 make 2 | Record | 1 (the one taking its half). A destination tapped
 * again calls [onReselect] (its list scrolls to the top).
 */
@Composable
fun EchoBottomBar(
    destinations: List<EchoDestination>,
    selectedKey: String,
    onSelect: (String) -> Unit,
    modifier: Modifier = Modifier,
    onReselect: (String) -> Unit = {},
    centreAt: Int = (destinations.size + 1) / 2,
    /** Off for a preview inside a page (Settings › Bottom bar): no room kept for the system's navigation bar. */
    insets: Boolean = true,
    centre: (@Composable () -> Unit)? = null
) {
    val c = EchoV2.colors
    val half = centreAt.coerceIn(0, destinations.size)
    // Each half has room for two tabs (more only if a side had more): a lone tab sits in the middle of its half, in the
    // same place with 1, 2 or 3 tabs, and the narrowest tab is the bar's width over that many, twice, and Record.
    val side = maxOf(half, destinations.size - half, TABS_PER_SIDE)
    val slots = if (centre != null) side * 2 + 1 else destinations.size.coerceAtLeast(1)
    // The labels grow with the text size up to 1.3×, as Material's navigation bar does: four tabs and the Record
    // button share the phone's width, so at 200 % "Library" would be cut to "Libr…". The icons carry the meaning;
    // screen readers get the full label at any size.
    val fontScale = LocalDensity.current.fontScale
    val labelStyle = EchoV2.type.captionStrong.let { s ->
        if (fontScale <= LABEL_SCALE_MAX) {
            s
        } else {
            val k = LABEL_SCALE_MAX / fontScale
            s.copy(fontSize = s.fontSize * k, lineHeight = if (s.lineHeight.isSpecified) s.lineHeight * k else s.lineHeight)
        }
    }
    Column(modifier.fillMaxWidth().background(c.bgSurface)) {
        EchoDivider()
        BoxWithConstraints(Modifier.fillMaxWidth().then(if (insets) Modifier.navigationBarsPadding() else Modifier)) {
            val labels = sharedLabelStyle(destinations.map { it.label }, labelStyle, maxWidth / slots)
            Row(Modifier.fillMaxWidth().selectableGroup(), verticalAlignment = Alignment.CenterVertically) {
                val item: @Composable RowScope.(EchoDestination) -> Unit = { d ->
                    BarItem(d, d.key == selectedKey, labels, Modifier.weight(1f)) {
                        if (d.key == selectedKey) onReselect(d.key) else onSelect(d.key)
                    }
                }
                if (centre == null) {
                    destinations.forEach { item(it) }
                } else {
                    Row(Modifier.weight(side.toFloat()), verticalAlignment = Alignment.CenterVertically) {
                        destinations.take(half).forEach { item(it) }
                    }
                    Box(Modifier.weight(1f), contentAlignment = Alignment.Center) { centre() }
                    Row(Modifier.weight(side.toFloat()), verticalAlignment = Alignment.CenterVertically) {
                        destinations.drop(half).forEach { item(it) }
                    }
                }
            }
        }
    }
}

/**
 * One size for every label of the bar: the largest, up to [style]'s, at which each fits its tab whole (a gap of 2 dp
 * at each side), in steps of [EchoTokens.Type.shrinkStep] and no smaller than [LABEL_SHRINK_MIN] of it. So "Assistant"
 * at 200 % never stands smaller than "Ask" beside it.
 */
@Composable
private fun sharedLabelStyle(labels: List<String>, style: TextStyle, tab: Dp): TextStyle {
    val measurer = rememberTextMeasurer()
    val density = LocalDensity.current
    return remember(labels, style, tab, density) {
        val room = with(density) { (tab - EchoTokens.Space.s2 * 2).toPx() }
        val widest = labels.maxOfOrNull { measurer.measure(it, style, maxLines = 1, softWrap = false).size.width } ?: 0
        if (widest <= room || widest == 0) return@remember style
        val step = EchoTokens.Type.shrinkStep.value
        val fits = floor(style.fontSize.value * room / widest / step) * step
        val share = maxOf(fits / style.fontSize.value, LABEL_SHRINK_MIN)
        val line = if (style.lineHeight.isSpecified) style.lineHeight * share else style.lineHeight
        style.copy(fontSize = style.fontSize * share, lineHeight = line)
    }
}

/** One destination of [EchoBottomBar]: its icon in the indicator (with its badge), and its label under it. */
@Composable
private fun BarItem(d: EchoDestination, selected: Boolean, labelStyle: TextStyle, modifier: Modifier, onClick: () -> Unit) {
    val c = EchoV2.colors
    val counted = d.badgeName.takeIf { d.badge > 0 }
    val said = counted ?: d.spoken
    Column(
        modifier
            .selectable(selected = selected, role = Role.Tab, onClick = onClick)
            .then(if (said != null) Modifier.clearAndSetSemantics { contentDescription = said } else Modifier)
            .defaultMinSize(minHeight = EchoTokens.Space.s64)
            .padding(vertical = EchoTokens.Space.s8),
        horizontalAlignment = Alignment.CenterHorizontally,
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4, Alignment.CenterVertically)
    ) {
        val pill = if (selected) c.accentSoft else c.bgSurface
        Box(
            Modifier
                .background(pill, RoundedCornerShape(EchoTokens.Component.chipRadius))
                .padding(horizontal = EchoTokens.Space.s16, vertical = EchoTokens.Space.s4),
            contentAlignment = Alignment.Center
        ) {
            Icon(d.icon, null, Modifier.size(EchoTokens.Icon.lg), tint = if (selected) c.accentText else c.textSecondary)
            if (counted != null) {
                // Its start just past the icon's middle (on the icon's left in Urdu, mirrored), as the bell's, so the icon
                // stays readable and a wider number ("99+") grows outwards; ringed in the pill's colour, so it never
                // touches the icon.
                EchoCountBadge(
                    d.badge,
                    counted,
                    Modifier.align(Alignment.TopStart).offset(x = EchoTokens.Space.s16, y = -EchoTokens.Space.s8),
                    color = if (d.badgeFailed) c.danger else c.accent,
                    cap = 99,
                    ring = pill
                )
            }
        }
        // A small gap at each side, so a long word (Nastaliq at large text) never touches the next tab's. All labels
        // share one size ([sharedLabelStyle]); one that still doesn't fit gets smaller before it is cut.
        BasicText(
            d.label,
            modifier = Modifier.padding(horizontal = EchoTokens.Space.s2),
            style = labelStyle.copy(color = if (selected) c.textPrimary else c.textSecondary),
            maxLines = 1,
            overflow = TextOverflow.Ellipsis,
            autoSize = TextAutoSize.StepBased(
                minFontSize = labelStyle.fontSize * LABEL_SHRINK_MIN,
                maxFontSize = labelStyle.fontSize,
                stepSize = EchoTokens.Type.shrinkStep
            )
        )
    }
}

/**
 * A banner the shell puts under the header of every main screen (the storage banner, STO-C); null on other pages.
 * [EchoTopBar] draws it under itself.
 */
val LocalHeaderBanner = androidx.compose.runtime.compositionLocalOf<(@Composable () -> Unit)?> { null }

/**
 * The top bar of a page: an optional back button, the title, and up to two actions at the end. Back mirrors in
 * right-to-left. A banner the shell gives ([LocalHeaderBanner]) goes under it.
 */
@Composable
fun EchoTopBar(
    title: String,
    modifier: Modifier = Modifier,
    onBack: (() -> Unit)? = null,
    large: Boolean = false,
    onTitleClick: (() -> Unit)? = null,
    titleClickLabel: String? = null,
    actions: @Composable () -> Unit = {}
) {
    val banner = LocalHeaderBanner.current
    if (banner == null) {
        TopBarRow(title, modifier, onBack, large, onTitleClick, titleClickLabel, actions)
    } else {
        Column(modifier.fillMaxWidth().background(EchoV2.colors.bgCanvas)) {
            TopBarRow(title, Modifier, onBack, large, onTitleClick, titleClickLabel, actions)
            // Drawn once: a top bar inside this one's page never repeats it.
            CompositionLocalProvider(LocalHeaderBanner provides null) { banner() }
        }
    }
}

@Composable
private fun TopBarRow(
    title: String,
    modifier: Modifier = Modifier,
    onBack: (() -> Unit)? = null,
    large: Boolean = false,
    /** The title opens a menu of what the page shows (Library's "All recordings ▾"); [titleClickLabel] says what for. */
    onTitleClick: (() -> Unit)? = null,
    titleClickLabel: String? = null,
    actions: @Composable () -> Unit = {}
) {
    val c = EchoV2.colors
    val back: @Composable () -> Unit = { if (onBack != null) EchoIconButton(EchoIcons.Back, EchoV2.strings.back, onBack) }
    // A title can be someone's words (a project's or a recording's name): it takes their face and direction.
    val words: @Composable (Modifier, Int) -> Unit = { m, lines ->
        Text(
            EchoV2.type.latinRuns(title),
            style = EchoV2.type.content(title, if (large) EchoV2.type.titleL else EchoV2.type.titleM),
            color = c.textPrimary,
            textAlign = startAlign(),
            maxLines = lines,
            overflow = TextOverflow.Ellipsis,
            modifier = m
        )
    }
    val titleText: @Composable (Modifier, Int) -> Unit = { m, lines ->
        val start = m.padding(start = if (onBack != null) EchoTokens.Space.s4 else EchoTokens.Space.s0)
        if (onTitleClick == null) {
            words(start.semantics { heading() }, lines)
        } else {
            Box(start) {
                Row(
                    Modifier
                        .defaultMinSize(minHeight = EchoTokens.Layout.controlTouchMin)
                        .clickable(onClickLabel = titleClickLabel, role = Role.DropdownList, onClick = onTitleClick)
                        .semantics(mergeDescendants = true) { heading() },
                    verticalAlignment = Alignment.CenterVertically,
                    horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)
                ) {
                    words(Modifier.weight(1f, fill = false), lines)
                    Icon(EchoIcons.Expand, null, Modifier.size(EchoTokens.Icon.lg), tint = c.textSecondary)
                }
            }
        }
    }
    val padded = modifier
        .fillMaxWidth()
        .background(c.bgCanvas)
        .padding(start = if (onBack != null) EchoTokens.Space.s4 else LocalPageMargin.current, end = EchoTokens.Space.s4)
    // A page without a title (a recording, whose name is in its header) keeps one row at any text size.
    if (!largeText() || title.isBlank()) {
        Row(padded.defaultMinSize(minHeight = EchoTokens.Space.s64), verticalAlignment = Alignment.CenterVertically) {
            back()
            titleText(Modifier.weight(1f), 1)
            actions()
        }
    } else {
        // At 150 % text and more the title keeps its line with the actions only while it fits there whole (the avatar,
        // the bell beside "Assistant"); else it takes the whole width, up to two lines, and the actions go on a line of
        // their own under it ("Activ…" beside "Mark all as read" never).
        Layout(
            content = {
                Row(Modifier.defaultMinSize(minHeight = EchoTokens.Space.s64), verticalAlignment = Alignment.CenterVertically) {
                    back()
                    titleText(Modifier.weight(1f, fill = false), 2)
                }
                Row(verticalAlignment = Alignment.CenterVertically) { actions() }
            },
            modifier = padded.padding(bottom = EchoTokens.Space.s4)
        ) { measurables, constraints ->
            val width = constraints.maxWidth
            val loose = constraints.copy(minWidth = 0, minHeight = 0)
            val end = measurables[1].measure(loose)
            val beside = end.width == 0 || measurables[0].maxIntrinsicWidth(Constraints.Infinity) + end.width <= width
            if (beside) {
                val words = measurables[0].measure(loose.copy(maxWidth = (width - end.width).coerceAtLeast(0)))
                val height = maxOf(words.height, end.height)
                layout(width, height) {
                    words.placeRelative(0, (height - words.height) / 2)
                    end.placeRelative(width - end.width, (height - end.height) / 2)
                }
            } else {
                val words = measurables[0].measure(loose)
                layout(width, words.height + end.height) {
                    words.placeRelative(0, 0)
                    end.placeRelative(width - end.width, words.height)
                }
            }
        }
    }
}

/** The most the bottom bar's labels grow with the text size. */
private const val LABEL_SCALE_MAX = 1.3f

/** The tabs each half of the bottom bar has room for, either side of Record. */
private const val TABS_PER_SIDE = 2

/** How small a bottom bar label may get to fit its tab whole (of its size), in steps of [EchoTokens.Type.shrinkStep]. */
private const val LABEL_SHRINK_MIN = 0.7f
