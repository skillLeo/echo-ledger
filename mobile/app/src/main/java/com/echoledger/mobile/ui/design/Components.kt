package com.echoledger.mobile.ui.design

import androidx.compose.animation.AnimatedContent
import androidx.compose.animation.core.Animatable
import androidx.compose.animation.core.LinearEasing
import androidx.compose.animation.core.RepeatMode
import androidx.compose.animation.core.Spring
import androidx.compose.animation.core.animateFloat
import androidx.compose.animation.core.animateFloatAsState
import androidx.compose.animation.core.infiniteRepeatable
import androidx.compose.animation.core.rememberInfiniteTransition
import androidx.compose.animation.core.spring
import androidx.compose.animation.core.tween
import androidx.compose.animation.fadeIn
import androidx.compose.animation.fadeOut
import androidx.compose.animation.togetherWith
import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.ExperimentalFoundationApi
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.combinedClickable
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.interaction.collectIsPressedAsState
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.RowScope
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.Check
import androidx.compose.material.icons.rounded.Close
import androidx.compose.material.icons.rounded.ErrorOutline
import androidx.compose.material.icons.rounded.Info
import androidx.compose.material.icons.rounded.PushPin
import androidx.compose.material.icons.rounded.Search
import androidx.compose.material.icons.rounded.WarningAmber
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.LocalContentColor
import androidx.compose.material3.PlainTooltip
import androidx.compose.material3.Snackbar
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Text
import androidx.compose.material3.minimumInteractiveComponentSize
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateMapOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.scale
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.hapticfeedback.HapticFeedbackType
import androidx.compose.ui.layout.IntrinsicMeasurable
import androidx.compose.ui.layout.IntrinsicMeasureScope
import androidx.compose.ui.layout.Layout
import androidx.compose.ui.layout.Measurable
import androidx.compose.ui.layout.MeasurePolicy
import androidx.compose.ui.layout.MeasureResult
import androidx.compose.ui.layout.MeasureScope
import androidx.compose.ui.layout.onPlaced
import androidx.compose.ui.layout.positionInParent
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.LocalHapticFeedback
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.selected
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.semantics.traversalIndex
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.rememberTextMeasurer
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.Constraints
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import com.echoledger.mobile.ui.Brand
import com.echoledger.mobile.ui.LocalEchoColors
import com.echoledger.mobile.ui.LocalEchoType
import com.echoledger.mobile.ui.Motion
import com.echoledger.mobile.ui.Radius
import com.echoledger.mobile.ui.Space
import com.echoledger.mobile.ui.reduceMotion

/** A thing just worked (since v1.5): a check that pops in; with Remove animations on, it is simply there. */
@Composable
fun SuccessCheck(tint: Color, modifier: Modifier = Modifier, size: Dp = 18.dp) {
    val still = reduceMotion()
    val pop = remember { Animatable(if (still) 1f else 0.4f) }
    LaunchedEffect(Unit) { if (!still) pop.animateTo(1f, spring(dampingRatio = 0.5f, stiffness = Spring.StiffnessMediumLow)) }
    Icon(
        Icons.Rounded.Check,
        contentDescription = null,
        tint = tint,
        modifier = modifier.size(size).graphicsLayer {
            scaleX = pop.value
            scaleY = pop.value
        }
    )
}

/** Messages that confirm something worked get the check; every other message stays plain. */
fun isConfirmation(message: String): Boolean = CONFIRMATIONS.any { message.startsWith(it) }

private val CONFIRMATIONS = listOf("Saved", "Copied", "Restored", "Renamed", "Added", "Moved", "Signed in", "Shared", "Sent")

/** The app's messages at the bottom of the screen; a confirmation carries [SuccessCheck]. */
@Composable
fun EchoSnackbarHost(state: SnackbarHostState) {
    SnackbarHost(state) { data ->
        if (isConfirmation(data.visuals.message)) {
            Snackbar(Modifier.padding(Space.s3)) {
                Row(verticalAlignment = Alignment.CenterVertically) {
                    SuccessCheck(LocalContentColor.current, Modifier.padding(end = Space.s2))
                    Text(data.visuals.message)
                }
            }
        } else {
            Snackbar(data, Modifier.padding(Space.s3))
        }
    }
}

/** Press feedback shared by every tappable surface: scales to 0.96 while held (none when animations are off). */
@Composable
fun Modifier.pressScale(interaction: MutableInteractionSource): Modifier {
    val pressed by interaction.collectIsPressedAsState()
    val target = if (pressed && !reduceMotion()) 0.96f else 1f
    val scale by animateFloatAsState(target, tween(Motion.PRESS, easing = Motion.Standard), label = "press")
    return this.scale(scale)
}

// ---- Buttons ------------------------------------------------------------------------------------------------

enum class ButtonKind { Primary, Secondary, Text, Destructive }

/** The one button: 48 dp, full radius, label-l. Primary is indigo (one per screen); destructive is red. */
@Composable
fun EchoButton(
    text: String,
    onClick: () -> Unit,
    modifier: Modifier = Modifier,
    kind: ButtonKind = ButtonKind.Primary,
    icon: ImageVector? = null,
    enabled: Boolean = true,
    loading: Boolean = false,
    /** Lines the label may take (one by default); a long label on a page with large text may take two. */
    maxLines: Int = 1
) {
    val c = LocalEchoColors.current
    val interaction = remember { MutableInteractionSource() }
    val pressed by interaction.collectIsPressedAsState()
    val (fill, content) = when (kind) {
        ButtonKind.Primary -> (if (pressed) c.accentPressed else c.accentStrong) to c.onAccent
        ButtonKind.Secondary -> (if (pressed) c.surface3 else c.surface2) to c.text
        ButtonKind.Text -> (if (pressed) c.surface2 else Color.Transparent) to c.accentText
        ButtonKind.Destructive -> c.dangerStrong to Color.White
    }
    Row(
        modifier
            .pressScale(interaction)
            .heightIn(min = 48.dp)
            .clip(CircleShape)
            .background(if (enabled) fill else c.surface2)
            .combinedClickable(interaction, indication = null, enabled = enabled && !loading, role = Role.Button, onClick = onClick)
            .padding(horizontal = if (kind == ButtonKind.Text) Space.s3 else Space.s5),
        horizontalArrangement = Arrangement.Center,
        verticalAlignment = Alignment.CenterVertically
    ) {
        val tint = if (enabled) content else c.textFaint
        if (loading) {
            Spinner(16.dp, tint)
            Spacer(Modifier.width(Space.s2))
        } else if (icon != null) {
            Icon(icon, contentDescription = null, tint = tint, modifier = Modifier.size(20.dp))
            Spacer(Modifier.width(Space.s2))
        }
        Text(text, style = LocalEchoType.current.labelL, color = tint, maxLines = maxLines)
    }
}

/** A small indeterminate ring (processing); stands still when animations are off. */
@Composable
fun Spinner(size: Dp = 16.dp, color: Color = Brand.AccentText) {
    val still = reduceMotion()
    val angle = if (still) {
        0f
    } else {
        val t = rememberInfiniteTransition(label = "spinner")
        t.animateFloat(0f, 360f, infiniteRepeatable(tween(900, easing = LinearEasing)), label = "angle").value
    }
    androidx.compose.foundation.Canvas(Modifier.size(size).graphicsLayer { rotationZ = angle }) {
        val stroke = this.size.minDimension / 8f
        drawArc(
            color,
            startAngle = 0f,
            sweepAngle = 270f,
            useCenter = false,
            topLeft = androidx.compose.ui.geometry.Offset(stroke / 2, stroke / 2),
            size = androidx.compose.ui.geometry.Size(this.size.width - stroke, this.size.height - stroke),
            style = androidx.compose.ui.graphics.drawscope.Stroke(stroke, cap = androidx.compose.ui.graphics.StrokeCap.Round)
        )
    }
}

// ---- Bars and headers ---------------------------------------------------------------------------------------

/** Top bar: a title-l title (or title-m on detail pages), an optional back button and at most a few quiet icons. */
@Composable
fun EchoTopBar(
    title: String,
    modifier: Modifier = Modifier,
    navigation: (@Composable () -> Unit)? = null,
    large: Boolean = true,
    actions: @Composable RowScope.() -> Unit = {}
) {
    val type = LocalEchoType.current
    Row(
        modifier.fillMaxWidth().height(64.dp).padding(start = if (navigation == null) Space.screen else Space.s1, end = Space.s1),
        verticalAlignment = Alignment.CenterVertically
    ) {
        navigation?.invoke()
        Text(
            title,
            style = if (large) type.titleL else type.titleM,
            color = Brand.Text,
            maxLines = 1,
            overflow = TextOverflow.Ellipsis,
            modifier = Modifier.weight(1f).padding(start = if (navigation == null) 0.dp else Space.s1)
        )
        actions()
    }
}

/** A 48 dp icon button in bar grey (24 icon); [label] is what TalkBack reads. */
@Composable
fun BarIcon(icon: ImageVector, label: String, onClick: () -> Unit, tint: Color = Brand.Muted) {
    IconButton(onClick = onClick, modifier = Modifier.size(48.dp)) {
        Icon(icon, contentDescription = label, tint = tint, modifier = Modifier.size(24.dp))
    }
}

/** Section title in a list ("Today", "Waiting for you"): label-m semibold, secondary. */
@Composable
fun SectionHeader(text: String, modifier: Modifier = Modifier, trailing: (@Composable () -> Unit)? = null) {
    Row(
        modifier.fillMaxWidth().background(Brand.Background).padding(horizontal = Space.screen).padding(top = Space.s4, bottom = Space.s2),
        verticalAlignment = Alignment.CenterVertically
    ) {
        Text(
            text,
            style = LocalEchoType.current.labelM.copy(fontWeight = FontWeight.SemiBold),
            color = Brand.Muted,
            modifier = Modifier.weight(1f)
        )
        trailing?.invoke()
    }
}

/** The search entry: a 48 dp pill on surface-muted; tapping it opens the full search. */
@Composable
fun SearchPill(placeholder: String, onClick: () -> Unit, modifier: Modifier = Modifier, trailing: (@Composable () -> Unit)? = null) {
    val interaction = remember { MutableInteractionSource() }
    Row(
        modifier
            .fillMaxWidth()
            .height(48.dp)
            .clip(CircleShape)
            .background(Brand.SurfaceAlt)
            .combinedClickable(interaction, indication = null, role = Role.Button, onClick = onClick)
            .padding(start = Space.s4, end = Space.s1),
        verticalAlignment = Alignment.CenterVertically
    ) {
        Icon(Icons.Rounded.Search, contentDescription = null, tint = Brand.Muted, modifier = Modifier.size(20.dp))
        Spacer(Modifier.width(Space.s3))
        Text(
            placeholder,
            style = LocalEchoType.current.bodyM,
            color = Brand.Muted,
            maxLines = 1,
            overflow = TextOverflow.Ellipsis,
            modifier = Modifier.weight(1f)
        )
        trailing?.invoke()
    }
}

/**
 * Filter chip: 32 dp, radius 10, in a 48 dp touch area (P-031: the space around it is kept clear); active = brand subtle
 * with brand text and the number of choices.
 */
@Composable
fun EchoFilterChip(
    label: String,
    active: Boolean,
    onClick: () -> Unit,
    modifier: Modifier = Modifier,
    count: Int = 0,
    enabled: Boolean = true
) {
    val c = LocalEchoColors.current
    val shape = RoundedCornerShape(Radius.sm)
    Row(
        modifier
            .minimumInteractiveComponentSize()
            .height(32.dp)
            .clip(shape)
            .background(if (active) c.accentSoft else Color.Transparent)
            .border(BorderStroke(1.dp, if (active) Color.Transparent else c.borderStrong), shape)
            .combinedClickable(enabled = enabled, role = Role.Checkbox, onClick = onClick)
            .semantics { selected = active }
            .padding(horizontal = Space.s3),
        verticalAlignment = Alignment.CenterVertically
    ) {
        Text(
            if (active &&
                count > 0
            ) {
                "$label · $count"
            } else {
                label
            },
            style = LocalEchoType.current.labelM,
            color = when {
                !enabled -> c.textFaint
                active -> c.accentText
                else -> c.textMuted
            },
            maxLines = 1
        )
    }
}

// ---- Rows ----------------------------------------------------------------------------------------------------

/** A tile holding a source icon: 44 dp, radius 12, on a 12% tint of [tint]. */
@Composable
fun IconTile(icon: ImageVector, tint: Color, modifier: Modifier = Modifier, size: Dp = 44.dp) {
    Box(
        modifier.size(size).clip(RoundedCornerShape(Radius.field)).background(tint.copy(alpha = 0.12f)),
        contentAlignment = Alignment.Center
    ) {
        Icon(icon, contentDescription = null, tint = tint, modifier = Modifier.size(size * 0.5f))
    }
}

/**
 * One recording in a list (72 dp): tile, one-line title with the time at the end, a meta line of only the parts that
 * exist, and a status only when it needs attention. In selection the tile turns into a check circle and the row gets
 * the brand-subtle background. Unopened recordings have a semibold title and a brand dot.
 */
@Composable
fun RecordingRow(
    title: String,
    time: String,
    meta: String,
    tile: @Composable () -> Unit,
    /** Null for a row with nowhere to go (P-043): it isn't a button then, and is still read as one line. */
    onClick: (() -> Unit)?,
    onLongClick: () -> Unit,
    modifier: Modifier = Modifier,
    onTileClick: () -> Unit = onLongClick,
    selected: Boolean = false,
    selecting: Boolean = false,
    unopened: Boolean = false,
    pinned: Boolean = false,
    metaColor: Color = Brand.Muted,
    status: (@Composable () -> Unit)? = null,
    badge: (@Composable () -> Unit)? = null,
    stateLabel: String? = null,
    sharedKey: String? = null,
    divider: Boolean = true,
    /** 56 dp with a smaller tile (since v1.6, the Library's Density Compact). */
    compact: Boolean = false,
    /** At the row's end after the time (since v1.8.1: an upload's ⋮ menu). */
    trailing: (@Composable () -> Unit)? = null,
    /** [meta] says a day with its year: it takes all the lines it needs and is never cut. */
    metaWhole: Boolean = false
) {
    val c = LocalEchoColors.current
    val type = LocalEchoType.current
    val haptics = LocalHapticFeedback.current
    val tileSize = if (compact) 36.dp else 44.dp
    Column(modifier.fillMaxWidth().background(if (selected) c.accentSoft else Color.Transparent)) {
        Row(
            Modifier
                .fillMaxWidth()
                .heightIn(min = if (compact) 56.dp else 72.dp)
                .then(
                    if (onClick != null) {
                        Modifier.combinedClickable(
                            onClick = onClick,
                            onLongClick = {
                                haptics.performHapticFeedback(HapticFeedbackType.LongPress)
                                onLongClick()
                            }
                        )
                    } else {
                        Modifier.semantics(mergeDescendants = true) {}
                    }
                )
                .semantics {
                    this.selected = selected
                    stateLabel?.let { stateDescription = it }
                }
                .padding(horizontal = Space.screen, vertical = if (compact) Space.s2 else Space.s3),
            verticalAlignment = Alignment.CenterVertically
        ) {
            Box(
                Modifier.size(tileSize).then(
                    if (sharedKey !=
                        null
                    ) {
                        Modifier.sharedElement("tile-$sharedKey")
                    } else {
                        Modifier
                    }
                ).then(if (onClick != null) Modifier.combinedClickable(onClick = onTileClick, role = Role.Checkbox) else Modifier)
            ) {
                AnimatedContent(
                    targetState = selecting && selected,
                    transitionSpec = { fadeIn(tween(Motion.BASE)) togetherWith fadeOut(tween(Motion.BASE)) },
                    label = "tile"
                ) { checked ->
                    if (checked) {
                        Box(Modifier.size(tileSize).clip(CircleShape).background(c.accentStrong), contentAlignment = Alignment.Center) {
                            Icon(Icons.Rounded.Check, contentDescription = null, tint = c.onAccent, modifier = Modifier.size(24.dp))
                        }
                    } else {
                        Box { tile() }
                    }
                }
                if (badge != null && !(selecting && selected)) Box(Modifier.align(Alignment.BottomEnd)) { badge() }
            }
            Spacer(Modifier.width(Space.s3))
            // P-028: at 150 % text and more the title takes two lines and the time moves under it, into the meta line,
            // so the title has the row's width (at 200 % it was cut to "Invoice questi…" beside a wide date).
            // A time with its year is longer: it moves with any text larger than normal.
            val scale = LocalDensity.current.fontScale
            val large = scale >= 1.5f || (scale > 1f && saysItsYear(time))
            Column(Modifier.weight(1f)) {
                Row(verticalAlignment = Alignment.CenterVertically) {
                    Row(Modifier.weight(1f), verticalAlignment = Alignment.CenterVertically) {
                        if (unopened) {
                            Box(Modifier.size(6.dp).clip(CircleShape).background(c.accentStrong))
                            Spacer(Modifier.width(Space.s1 + Space.s0))
                        }
                        Text(
                            title,
                            style = type.bodyL.copy(fontWeight = if (unopened) FontWeight.SemiBold else FontWeight.Medium),
                            color = c.text,
                            maxLines = if (large) 2 else 1,
                            overflow = TextOverflow.Ellipsis,
                            modifier = Modifier.weight(1f, fill = false).then(
                                if (sharedKey !=
                                    null
                                ) {
                                    Modifier.sharedElement("title-$sharedKey")
                                } else {
                                    Modifier
                                }
                            )
                        )
                        if (pinned) {
                            Spacer(Modifier.width(Space.s1))
                            Icon(Icons.Rounded.PushPin, contentDescription = "Pinned", tint = c.textFaint, modifier = Modifier.size(14.dp))
                        }
                    }
                    if (!large) {
                        Spacer(Modifier.width(Space.s2))
                        Text(time, style = type.caption.tabular(), color = c.textFaint, maxLines = 1)
                    }
                }
                Spacer(Modifier.height(Space.s0))
                Row(verticalAlignment = Alignment.CenterVertically) {
                    if (large && time.isNotBlank()) {
                        Text(time, style = type.caption.tabular(), color = c.textFaint, maxLines = 1)
                        Text(" · ", style = type.labelM.copy(fontWeight = FontWeight.Normal), color = c.textFaint, maxLines = 1)
                    }
                    if (status != null) {
                        status()
                        Spacer(Modifier.width(Space.s1 + Space.s0))
                    }
                    Text(
                        meta,
                        style = type.labelM.copy(fontWeight = FontWeight.Normal),
                        color = metaColor,
                        maxLines = if (metaWhole) Int.MAX_VALUE else 1,
                        overflow = TextOverflow.Ellipsis
                    )
                }
            }
            trailing?.invoke()
        }
        if (divider) HorizontalDivider(Modifier.padding(start = Space.screen + 44.dp + Space.s3), thickness = 1.dp, color = c.border)
    }
}

/** When a settings row puts its value under the title (since v1.8.1): text at 130 % or larger. */
object SettingsRowLayout {
    const val LARGE_TEXT = 1.3f

    fun stacked(fontScale: Float): Boolean = fontScale >= LARGE_TEXT
}

/**
 * A settings row (since v1.7, docs/DESIGN_SYSTEM.md "Settings"): an optional 24 dp icon in the muted text colour, never
 * on a tile; the title; the current value at the end ("Dark", "On", "2 signed in"); then a chevron, switch or tag.
 * Subtitles are rare: [summary] is for the few rows whose title needs it. The whole row is the touch target.
 */
@Composable
fun SettingsRow(
    icon: ImageVector?,
    title: String,
    modifier: Modifier = Modifier,
    summary: String? = null,
    value: String? = null,
    tint: Color = Brand.Muted,
    titleColor: Color = Brand.Text,
    onClick: (() -> Unit)? = null,
    trailing: (@Composable () -> Unit)? = null
) {
    val type = LocalEchoType.current
    // Large text (since v1.8.1, bug P-010): the value goes under the title, as Android's own Settings do, so the
    // title keeps whole words instead of breaking inside them beside the value.
    val stacked = value != null && SettingsRowLayout.stacked(androidx.compose.ui.platform.LocalDensity.current.fontScale)
    Row(
        modifier
            .fillMaxWidth()
            .heightIn(min = 56.dp)
            .then(if (onClick != null) Modifier.combinedClickable(onClick = onClick) else Modifier)
            .padding(horizontal = Space.screen, vertical = Space.s3),
        verticalAlignment = Alignment.CenterVertically
    ) {
        if (icon != null) {
            Icon(icon, contentDescription = null, tint = tint, modifier = Modifier.size(24.dp))
            Spacer(Modifier.width(Space.s4))
        }
        Column(Modifier.weight(1f)) {
            Text(title, style = type.body, color = titleColor, maxLines = if (stacked) 3 else 2, overflow = TextOverflow.Ellipsis)
            if (stacked && value != null) Text(value, style = type.body, color = Brand.Muted)
            if (summary != null) {
                Text(
                    summary,
                    style = type.labelM.copy(fontWeight = FontWeight.Normal),
                    color = Brand.Muted,
                    maxLines = 2,
                    overflow = TextOverflow.Ellipsis
                )
            }
        }
        if (value != null && !stacked) {
            Spacer(Modifier.width(Space.s3))
            Text(
                value,
                style = type.body,
                color = Brand.Muted,
                maxLines = 1,
                overflow = TextOverflow.Ellipsis,
                textAlign = androidx.compose.ui.text.style.TextAlign.End,
                modifier = Modifier.widthIn(max = 160.dp)
            )
        }
        trailing?.let {
            Spacer(Modifier.width(Space.s2))
            it()
        }
    }
}

/** Selection mode replaces the top bar: ✕ · "3 selected" · actions. Back also leaves selection (the caller handles it). */
@Composable
fun SelectionBar(count: Int, onClose: () -> Unit, modifier: Modifier = Modifier, actions: @Composable RowScope.() -> Unit) {
    Row(
        modifier.fillMaxWidth().height(64.dp).background(Brand.Background).padding(horizontal = Space.s1),
        verticalAlignment = Alignment.CenterVertically
    ) {
        BarIcon(Icons.Rounded.Close, "Leave selection", onClose, tint = Brand.Text)
        // One line, whatever the screen width (since 1.3.2: "4 / selected" wrapped on 360 dp phones).
        Text(
            "$count selected",
            style = LocalEchoType.current.titleS,
            color = Brand.Text,
            maxLines = 1,
            softWrap = false,
            overflow = TextOverflow.Ellipsis,
            modifier = Modifier.weight(1f).padding(start = Space.s1)
        )
        actions()
    }
}

/** A 40 dp bar icon whose name shows on a long-press (selection and other crowded bars); TalkBack reads [label]. */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun CompactBarIcon(icon: ImageVector, label: String, onClick: () -> Unit, tint: Color = Brand.Muted) {
    androidx.compose.material3.TooltipBox(
        positionProvider = androidx.compose.material3.TooltipDefaults.rememberPlainTooltipPositionProvider(),
        tooltip = { PlainTooltip { Text(label) } },
        state = androidx.compose.material3.rememberTooltipState()
    ) {
        IconButton(onClick = onClick, modifier = Modifier.size(40.dp)) {
            Icon(icon, contentDescription = label, tint = tint, modifier = Modifier.size(22.dp))
        }
    }
}

// ---- States --------------------------------------------------------------------------------------------------

/** Empty, no-results and offline states: a 40 dp icon in a 72 dp circle, a title, one line and at most one button. */
@Composable
fun EchoEmptyState(
    icon: ImageVector,
    title: String,
    modifier: Modifier = Modifier,
    body: String? = null,
    action: String? = null,
    onAction: () -> Unit = {}
) {
    val type = LocalEchoType.current
    Column(
        modifier.fillMaxWidth().padding(horizontal = Space.s6, vertical = Space.s7),
        horizontalAlignment = Alignment.CenterHorizontally
    ) {
        Box(Modifier.size(72.dp).clip(CircleShape).background(Brand.SurfaceAlt), contentAlignment = Alignment.Center) {
            Icon(icon, contentDescription = null, tint = Brand.Muted, modifier = Modifier.size(40.dp))
        }
        Spacer(Modifier.height(Space.s4))
        Text(title, style = type.titleS, color = Brand.Text)
        if (body != null) {
            Spacer(Modifier.height(Space.s1))
            Text(body, style = type.bodyM, color = Brand.Muted, textAlign = androidx.compose.ui.text.style.TextAlign.Center)
        }
        if (action != null) {
            Spacer(Modifier.height(Space.s5))
            EchoButton(action, onAction, kind = ButtonKind.Secondary)
        }
    }
}

/** A loading placeholder shaped like a [RecordingRow]; the shimmer runs every 1.2 s (still when animations are off). */
@Composable
fun SkeletonRow(modifier: Modifier = Modifier) {
    val c = LocalEchoColors.current
    val alpha = if (reduceMotion()) {
        1f
    } else {
        val t = rememberInfiniteTransition(label = "skeleton")
        t.animateFloat(0.55f, 1f, infiniteRepeatable(tween(600), RepeatMode.Reverse), label = "alpha").value
    }
    Row(
        modifier.fillMaxWidth().height(72.dp).padding(horizontal = Space.screen).graphicsLayer {
            this.alpha = alpha
        },
        verticalAlignment = Alignment.CenterVertically
    ) {
        Box(Modifier.size(44.dp).clip(RoundedCornerShape(Radius.field)).background(c.surface2))
        Spacer(Modifier.width(Space.s3))
        Column(Modifier.weight(1f)) {
            Box(Modifier.fillMaxWidth(0.6f).height(14.dp).clip(RoundedCornerShape(Radius.tag)).background(c.surface2))
            Spacer(Modifier.height(Space.s2))
            Box(Modifier.fillMaxWidth(0.4f).height(12.dp).clip(RoundedCornerShape(Radius.tag)).background(c.surface2))
        }
    }
}

enum class BannerKind { Info, Warning, Error }

/** One compact inline message with an action and an optional dismiss: info, warning or error tint. */
@Composable
fun InlineBanner(
    text: String,
    modifier: Modifier = Modifier,
    kind: BannerKind = BannerKind.Info,
    action: String? = null,
    onAction: () -> Unit = {},
    onDismiss: (() -> Unit)? = null,
    /** Where a tap on the banner goes (since v1.6.1); by default what its action does. */
    onClick: (() -> Unit)? = if (action != null) onAction else null
) {
    // Since v1.6.1 (docs/DESIGN_SYSTEM.md "Notices"): every banner has × and closes with a swipe either way. A banner
    // whose caller does not keep the closing stays closed until this screen is opened again (it describes something that
    // is still true, so it has no timer).
    var closedHere by rememberSaveable(text) { mutableStateOf(false) }
    if (onDismiss == null && closedHere) return
    val close = onDismiss ?: { closedHere = true }
    val c = LocalEchoColors.current
    val (bg, fg, icon) = when (kind) {
        BannerKind.Info -> Triple(c.accentSoft, c.accentSoftText, Icons.Rounded.Info)
        BannerKind.Warning -> Triple(c.warningFill.copy(alpha = if (c.isDark) 0.14f else 0.18f), c.warning, Icons.Rounded.WarningAmber)
        BannerKind.Error -> Triple(c.dangerSoft, c.danger, Icons.Rounded.ErrorOutline)
    }
    val style = LocalEchoType.current.labelM.copy(fontWeight = FontWeight.Normal)
    val measurer = rememberTextMeasurer()
    // Its widest word, between spaces: Android breaks inside a word only when the word is wider than the line, and keeps
    // "Re-transcribe" whole even where a hyphen could end a line (P-114).
    val widestWord = remember(text, style, measurer) {
        text.split(' ', '\n').filter { it.isNotEmpty() }
            .maxOfOrNull { measurer.measure(it, style, softWrap = false, maxLines = 1).size.width } ?: 0
    }
    SwipeAway(onGone = close, modifier = modifier) {
        Layout(
            content = {
                Icon(icon, contentDescription = null, tint = fg, modifier = Modifier.size(20.dp))
                Text(
                    text,
                    style = style,
                    color = c.text,
                    modifier = Modifier.padding(vertical = Space.s2)
                )
                if (action != null) EchoButton(action, onAction, kind = ButtonKind.Text)
                // BarIcon's ×, read last by TalkBack even when the action goes under the text.
                IconButton(onClick = close, modifier = Modifier.size(48.dp).semantics { traversalIndex = 1f }) {
                    Icon(Icons.Rounded.Close, contentDescription = "Dismiss", tint = Brand.Muted, modifier = Modifier.size(24.dp))
                }
            },
            modifier = Modifier.fillMaxWidth().clip(
                RoundedCornerShape(Radius.md)
            ).background(bg)
                .then(onClick?.let { Modifier.clickable(onClick = it) } ?: Modifier)
                .padding(start = Space.s3, top = Space.s1, bottom = Space.s1),
            measurePolicy = remember(widestWord) { BannerRow(gap = Space.s2, actionInset = Space.s3, widestWord = widestWord) }
        )
    }
}

/**
 * [InlineBanner]'s icon, text, optional action and ×. Until 2.0.x they were a centred Row with the text taking what was
 * left, so on a small phone with large text the action squeezed the text until "Re-transcribe" broke inside the word
 * (P-114). Now the action goes under the text, its label in line with the text ([actionInset] is the button's own
 * padding), only when the text's widest word ([widestWord], in px) would not fit beside it; otherwise every part is measured and placed
 * exactly as that Row did (InlineBannerLayoutTest, at 393 and 360 dp, both directions).
 */
private class BannerRow(private val gap: Dp, private val actionInset: Dp, private val widestWord: Int) : MeasurePolicy {
    override fun MeasureScope.measure(measurables: List<Measurable>, constraints: Constraints): MeasureResult {
        val loose = constraints.copy(minWidth = 0, minHeight = 0)
        val gapPx = gap.roundToPx()
        if (!constraints.hasBoundedWidth) {
            // Nothing to share (a scrolling or intrinsic parent): every part at its own width, side by side.
            val all = measurables.map { it.measure(loose) }
            val height = (all.maxOfOrNull { it.height } ?: 0).coerceAtLeast(constraints.minHeight)
            return layout(all.sumOf { it.width } + gapPx, height) {
                var x = 0
                all.forEachIndexed { i, part ->
                    part.placeRelative(x, Alignment.CenterVertically.align(part.height, height))
                    x += part.width + if (i == 0) gapPx else 0
                }
            }
        }
        val action = if (measurables.size == 4) measurables[2] else null
        val width = constraints.maxWidth
        // As the Row measured: the parts without a weight first, each in what was left, then the text in the rest.
        val icon = measurables[0].measure(loose)
        var used = icon.width + gapPx
        val button = action?.measure(loose.copy(maxWidth = (width - used).coerceAtLeast(0)))
        used += button?.width ?: 0
        val closer = measurables.last().measure(loose.copy(maxWidth = (width - used).coerceAtLeast(0)))
        used += closer.width
        val room = (width - used).coerceAtLeast(0)
        val area = room + (button?.width ?: 0)
        val beside = button == null || room >= widestWord
        val textWidth = if (beside) room else area
        val words = measurables[1].measure(loose.copy(minWidth = textWidth, maxWidth = textWidth))
        val middle = if (beside) maxOf(words.height, button?.height ?: 0) else words.height + button!!.height
        val height = maxOf(icon.height, middle, closer.height).coerceAtLeast(constraints.minHeight)
        fun y(h: Int) = Alignment.CenterVertically.align(h, height)
        return layout(width, height) {
            val textX = icon.width + gapPx
            icon.placeRelative(0, y(icon.height))
            if (beside) {
                words.placeRelative(textX, y(words.height))
                button?.placeRelative(textX + room, y(button.height))
            } else {
                val top = y(middle)
                words.placeRelative(textX, top)
                button!!.placeRelative(textX - actionInset.roundToPx(), top + words.height)
            }
            closer.placeRelative(textX + area, y(closer.height))
        }
    }

    override fun IntrinsicMeasureScope.minIntrinsicWidth(measurables: List<IntrinsicMeasurable>, height: Int): Int {
        // At its narrowest the action is under the text.
        val action = if (measurables.size == 4) measurables[2].minIntrinsicWidth(height) else 0
        return measurables[0].minIntrinsicWidth(height) + gap.roundToPx() + maxOf(measurables[1].minIntrinsicWidth(height), action) +
            measurables.last().minIntrinsicWidth(height)
    }

    override fun IntrinsicMeasureScope.maxIntrinsicWidth(measurables: List<IntrinsicMeasurable>, height: Int): Int =
        measurables.sumOf { it.maxIntrinsicWidth(height) } + gap.roundToPx()

    override fun IntrinsicMeasureScope.minIntrinsicHeight(measurables: List<IntrinsicMeasurable>, width: Int): Int =
        heightAt(measurables, width) { part, w -> part.minIntrinsicHeight(w) }

    override fun IntrinsicMeasureScope.maxIntrinsicHeight(measurables: List<IntrinsicMeasurable>, width: Int): Int =
        heightAt(measurables, width) { part, w -> part.maxIntrinsicHeight(w) }

    private fun IntrinsicMeasureScope.heightAt(parts: List<IntrinsicMeasurable>, width: Int, of: (IntrinsicMeasurable, Int) -> Int): Int {
        if (width == Constraints.Infinity) return parts.maxOf { of(it, Constraints.Infinity) }
        val action = if (parts.size == 4) parts[2] else null
        val iconWidth = parts[0].maxIntrinsicWidth(Constraints.Infinity)
        val actionWidth = action?.maxIntrinsicWidth(Constraints.Infinity) ?: 0
        val closeWidth = parts.last().maxIntrinsicWidth(Constraints.Infinity)
        val room = (width - iconWidth - gap.roundToPx() - actionWidth - closeWidth).coerceAtLeast(0)
        val beside = action == null || room >= widestWord
        val middle = if (beside) {
            maxOf(of(parts[1], room), action?.let { of(it, actionWidth) } ?: 0)
        } else {
            of(parts[1], room + actionWidth) + of(action!!, actionWidth)
        }
        return maxOf(of(parts[0], iconWidth), middle, of(parts.last(), closeWidth))
    }
}

/**
 * The undo message after a delete or discard: dark, radius 12, for as long as its caller says (a call's Delete: 8 s, as
 * on the desktop; the Library's delete: 5 s). Since v1.6.1 × and a swipe
 * either way close it without undoing ([onDismiss]).
 */
@Composable
fun UndoSnackbar(text: String, onUndo: () -> Unit, modifier: Modifier = Modifier, onDismiss: (() -> Unit)? = null) {
    if (onDismiss == null) {
        UndoRow(text, onUndo, modifier, null)
    } else {
        SwipeAway(onGone = onDismiss, modifier = modifier) { UndoRow(text, onUndo, Modifier, onDismiss) }
    }
}

@Composable
private fun UndoRow(text: String, onUndo: () -> Unit, modifier: Modifier, onDismiss: (() -> Unit)?) {
    Row(
        modifier
            .fillMaxWidth()
            .padding(horizontal = Space.screen)
            .clip(RoundedCornerShape(Radius.field))
            .background(Color(0xFF1C2024))
            .padding(start = Space.s4),
        verticalAlignment = Alignment.CenterVertically
    ) {
        Text(
            text,
            style = LocalEchoType.current.bodyM,
            color = Color(0xFFEDEEF0),
            modifier = Modifier.weight(1f).padding(vertical = Space.s3)
        )
        Text(
            "Undo",
            style = LocalEchoType.current.labelL,
            color = Color(0xFF9EB1FF),
            modifier = Modifier.heightIn(
                min = 48.dp
            ).combinedClickable(role = Role.Button, onClick = onUndo).padding(horizontal = Space.s4, vertical = 14.dp)
        )
        if (onDismiss != null) {
            Icon(
                Icons.Rounded.Close,
                contentDescription = "Dismiss",
                tint = Color(0xFFB0B4BA),
                modifier = Modifier.heightIn(min = 48.dp).combinedClickable(role = Role.Button, onClick = onDismiss)
                    .padding(end = Space.s3, start = Space.s1)
            )
        }
    }
}

// ---- People --------------------------------------------------------------------------------------------------

/** Eight soft avatar colours (background, initials) per theme; a name always gets the same one. */
private val AvatarLight = listOf(
    0xFFE1E9FF to 0xFF3A5BC7,
    0xFFDDF3E4 to 0xFF218358,
    0xFFFFE9C2 to 0xFFAB6400,
    0xFFFEE7E9 to 0xFFCE2C31,
    0xFFE0F4F7 to 0xFF0D74A7,
    0xFFF3E7FC to 0xFF8145B5,
    0xFFE5F6EF to 0xFF008573,
    0xFFF0F0F3 to 0xFF60646C
)
private val AvatarDark = listOf(
    0xFF1D2E62 to 0xFF9EB1FF,
    0xFF132D21 to 0xFF3DD68C,
    0xFF302008 to 0xFFFFCA16,
    0xFF3B1219 to 0xFFFF9592,
    0xFF0F2A3D to 0xFF70B8FF,
    0xFF301C3B to 0xFFD19DFF,
    0xFF0D2D2A to 0xFF0BD8B6,
    0xFF272A2D to 0xFFB0B4BA
)

/** Initials of [name] on its own soft colour ("Omar Khan" → "OK"). */
@Composable
fun Avatar(name: String, modifier: Modifier = Modifier, size: Dp = 32.dp) {
    val palette = if (LocalEchoColors.current.isDark) AvatarDark else AvatarLight
    val (bg, fg) = palette[Math.floorMod(name.trim().lowercase().hashCode(), palette.size)]
    val initials = name.trim().split(Regex("\\s+")).filter {
        it.isNotEmpty()
    }.take(2).joinToString("") { it.take(1).uppercase() }.ifEmpty { "?" }
    Box(
        modifier.size(size).clip(CircleShape).background(Color(bg)).semantics {
            contentDescription = name
        },
        contentAlignment = Alignment.Center
    ) {
        // P-029: the initials keep their 100 % size at any text scale, so they stay inside the circle (sized in dp); the
        // name, in contentDescription and beside the avatar, still scales.
        val label = LocalEchoType.current.labelM
        val scale = LocalDensity.current.fontScale
        Text(
            initials,
            style = label.copy(fontWeight = FontWeight.SemiBold, fontSize = label.fontSize / scale, lineHeight = label.lineHeight / scale),
            color = Color(fg),
            maxLines = 1
        )
    }
}

// ---- Choice --------------------------------------------------------------------------------------------------

/**
 * Choices side by side (40 dp): the chosen one sits on a raised surface. They share the width while every word fits; on a
 * narrow phone or at large text the row scrolls instead of cutting them ("Recordi"), and the chosen one is brought into view.
 */
@Composable
fun SegmentedControl(options: List<String>, selected: Int, onSelect: (Int) -> Unit, modifier: Modifier = Modifier) {
    val c = LocalEchoColors.current
    val style = LocalEchoType.current.labelM
    val measurer = rememberTextMeasurer()
    val density = LocalDensity.current
    BoxWithConstraints(modifier.fillMaxWidth().height(40.dp).clip(CircleShape).background(c.surface2).padding(Space.s0 + Space.s0 / 2)) {
        val share = constraints.maxWidth / options.size.coerceAtLeast(1)
        val margin = with(density) { (Space.s3 * 2).roundToPx() }
        val fits = remember(options, share, style, density) {
            options.all {
                measurer.measure(it, style, maxLines = 1).size.width + margin <=
                    share
            }
        }
        val scroll = rememberScrollState()
        val starts = remember { mutableStateMapOf<Int, Int>() }
        LaunchedEffect(selected, fits) { if (!fits) starts[selected]?.let { scroll.animateScrollTo(it) } }
        Row(if (fits) Modifier.fillMaxWidth() else Modifier.horizontalScroll(scroll)) {
            options.forEachIndexed { index, label ->
                val on = index == selected
                Box(
                    (if (fits) Modifier.weight(1f) else Modifier.onPlaced { starts[index] = it.positionInParent().x.toInt() })
                        .height(34.dp)
                        .clip(CircleShape)
                        .background(if (on) c.surface else Color.Transparent)
                        .then(if (on && !c.isDark) Modifier.border(1.dp, c.border, CircleShape) else Modifier)
                        .combinedClickable(role = Role.Tab, onClick = { onSelect(index) })
                        .semantics { this.selected = on }
                        .padding(horizontal = Space.s3),
                    contentAlignment = Alignment.Center
                ) {
                    Text(label, style = style, color = if (on) c.text else c.textMuted, maxLines = 1, softWrap = false)
                }
            }
        }
    }
}

/** Default content padding of lists on a screen (side margin and room above the bottom bar). */
val ListPadding = PaddingValues(bottom = 96.dp)

@OptIn(ExperimentalFoundationApi::class)
private fun Modifier.combinedClickable(
    interaction: MutableInteractionSource,
    indication: Nothing?,
    enabled: Boolean = true,
    role: Role? = null,
    onClick: () -> Unit
): Modifier =
    this.combinedClickable(interactionSource = interaction, indication = indication, enabled = enabled, role = role, onClick = onClick)
