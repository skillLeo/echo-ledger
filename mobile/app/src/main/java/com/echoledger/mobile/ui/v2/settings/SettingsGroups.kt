package com.echoledger.mobile.ui.v2.settings

import androidx.compose.foundation.ExperimentalFoundationApi
import androidx.compose.foundation.ScrollState
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.relocation.BringIntoViewRequester
import androidx.compose.foundation.relocation.bringIntoViewRequester
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.SideEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.compose.runtime.staticCompositionLocalOf
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.input.pointer.PointerEventPass
import androidx.compose.ui.input.pointer.PointerEventType
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.layout.onSizeChanged
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.Dp
import com.echoledger.mobile.ui.v2.components.EchoSectionHeader
import com.echoledger.mobile.ui.v2.components.EchoStatus
import com.echoledger.mobile.ui.v2.components.EchoStatusKind
import com.echoledger.mobile.ui.v2.components.EchoTopBar
import com.echoledger.mobile.ui.v2.components.LocalPageMargin
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/**
 * Where a settings page is drawn (UX-11, two levels): on its own (a sub-page, or a test), or as one titled section of
 * its group's page. [target] is the page a group was opened at ("key" from a recording's Check your key): that
 * section's title is scrolled to. [group] is the group's name: a page named as its group isn't titled twice.
 */
data class SettingsSection(val inGroup: Boolean, val target: String? = null, val titles: Boolean = true, val group: String? = null)

/** Outside a group page every settings page draws on its own, with its bar and its own scrolling. */
val LocalSettingsSection = staticCompositionLocalOf { SettingsSection(inGroup = false) }

/** The title a group's page drew over this page's section (null when none), so the page doesn't say it again. */
private val LocalSectionTitle = staticCompositionLocalOf<String?> { null }

/**
 * A page's own heading ([EchoSectionHeader]), left out when its section's title above already says the same ("Games"
 * under Games); [modifier] (a search's light) stays in its place, so the setting is still scrolled to.
 */
@Composable
fun PageHeading(text: String, modifier: Modifier = Modifier) {
    if (text == LocalSectionTitle.current) Box(modifier.fillMaxWidth()) else EchoSectionHeader(text, modifier)
}

/**
 * A settings page's frame. On its own: its title in the top bar with Back, and its content scrolling under it. Inside
 * a group's page: its [title] as the section's heading (none on a group of one page, nor on a page named as its group,
 * as on the computer) and its content in place, the group's page doing the scrolling. [id] is the page's, so a group
 * opened at it scrolls here. [badge] is the plan's badge on a page the plan doesn't include ("Pro" on Games), beside
 * its title.
 */
@Composable
fun SettingsPageFrame(
    title: String,
    onBack: () -> Unit,
    modifier: Modifier = Modifier,
    id: String? = null,
    bottom: Dp = EchoTokens.Space.s0,
    badge: String? = null,
    content: @Composable ColumnScope.() -> Unit
) {
    val section = LocalSettingsSection.current
    if (section.inGroup) {
        val shown = title.takeIf { section.titles && it != section.group }
        Column(modifier.fillMaxWidth()) {
            if (shown != null) SettingsSectionTitle(shown, Modifier.broughtIntoViewIf(id != null && section.target == id), badge)
            CompositionLocalProvider(LocalSectionTitle provides shown) { content() }
        }
    } else {
        Column(modifier.fillMaxSize().background(EchoV2.colors.bgCanvas)) {
            EchoTopBar(title, onBack = onBack, actions = { badge?.let { PlanBadge(it, Modifier.padding(end = EchoTokens.Space.s16)) } })
            val keep = remember { KeepInView() }
            CompositionLocalProvider(LocalKeepInView provides keep) {
                Column(Modifier.weight(1f).keepingInView(keep, rememberScrollState()).padding(bottom = bottom), content = content)
            }
        }
    }
}

/**
 * A section's title on a group's page ("Calls & meetings" on Recording): 16 sp, strong, in the text colour, above the
 * section's own headings (14 sp, secondary); a heading for TalkBack, read with its [badge] when it has one.
 */
@Composable
fun SettingsSectionTitle(text: String, modifier: Modifier = Modifier, badge: String? = null) {
    Row(
        modifier
            .fillMaxWidth()
            .padding(
                start = LocalPageMargin.current,
                end = LocalPageMargin.current,
                top = EchoTokens.Space.s32,
                bottom = EchoTokens.Space.s4
            )
            .semantics(mergeDescendants = true) { heading() },
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
    ) {
        Text(text, Modifier.weight(1f, fill = false), style = EchoV2.type.titleS, color = EchoV2.colors.textPrimary)
        badge?.let { PlanBadge(it) }
    }
}

/** The plan's badge ("Pro") on a page or section the person's plan doesn't include. */
@Composable
private fun PlanBadge(text: String, modifier: Modifier = Modifier) = EchoStatus(text, EchoStatusKind.Accent, modifier)

/** How long a lit setting is kept in view while its page fills in around it, unless the person scrolls first (the computer's 8 s). */
const val KEEP_IN_VIEW_MS = 8_000L

/**
 * A settings page's scrolling, which keeps what a search or a link opened in view while sections above it load and
 * grow ([grew]), until the person touches or scrolls the page ([touched]) or [KEEP_IN_VIEW_MS] pass. [lit] is true once
 * a lit setting is drawn: from then on only it is kept in view, not its section's title.
 */
class KeepInView {
    var touched by mutableStateOf(false)
    var grew by mutableIntStateOf(0)
    var lit by mutableStateOf(false)
}

/** The page's [KeepInView]; none outside a settings page (a setting is then scrolled to once). */
val LocalKeepInView = staticCompositionLocalOf<KeepInView?> { null }

/** Scrolls with [scroll], noting each touch or scroll by the person and each change of the content's height in [keep]. */
fun Modifier.keepingInView(keep: KeepInView, scroll: ScrollState): Modifier = pointerInput(keep) {
    awaitPointerEventScope {
        while (true) {
            val event = awaitPointerEvent(PointerEventPass.Initial)
            if (event.type == PointerEventType.Press || event.type == PointerEventType.Scroll) keep.touched = true
        }
    }
}.verticalScroll(scroll).onSizeChanged { keep.grew++ }

/**
 * Scrolls this part into view when [on]: the setting a search result opened ([setting]), or the section a group opened
 * at; and again each time the page grows, until the person scrolls (see [KeepInView]).
 */
@OptIn(ExperimentalFoundationApi::class)
@Composable
fun Modifier.broughtIntoViewIf(on: Boolean, setting: Boolean = false): Modifier {
    if (!on) return this
    val requester = remember { BringIntoViewRequester() }
    val keep = LocalKeepInView.current
    if (setting && keep != null) SideEffect { keep.lit = true }
    LaunchedEffect(requester) {
        requester.bringIntoView()
        if (keep == null) return@LaunchedEffect
        val since = System.nanoTime()
        snapshotFlow { keep.grew }.collect {
            val mine = setting || !keep.lit
            if (mine && !keep.touched && System.nanoTime() - since < KEEP_IN_VIEW_MS * 1_000_000) requester.bringIntoView()
        }
    }
    return bringIntoViewRequester(requester)
}

/**
 * The row a page under this one was opened from, when Back comes back to it ([on]): scrolled to and focused, so
 * TalkBack is where the person left (the computer's SettingsPagesV2 returns to the row too).
 */
@Composable
fun Modifier.focusedIf(on: Boolean): Modifier {
    if (!on) return this
    val focus = remember { FocusRequester() }
    LaunchedEffect(focus) { runCatching { focus.requestFocus() } }
    return broughtIntoViewIf(true).focusRequester(focus)
}

/**
 * A group's page (UX-11, two levels): the group's name in the top bar with Back to Settings, and its pages one under
 * the other as titled sections, scrolling together; [target] (a page's id) is scrolled to, and a setting a search
 * opened lights and scrolls itself ([highlightedIf]). [page] draws one page of the group in its section.
 */
@Composable
fun SettingsGroupPage(
    goal: SettingsGoal,
    pages: List<String>,
    target: String?,
    onBack: () -> Unit,
    modifier: Modifier = Modifier,
    page: @Composable (id: String) -> Unit
) {
    SettingsGroupColumn(stringResource(goal.title), target, onBack, modifier, titles = pages.size > 1) {
        pages.forEach { id -> page(id) }
    }
}

/** A group's page frame: [title] in the top bar with Back, and [content] (its sections) scrolling under it. */
@Composable
fun SettingsGroupColumn(
    title: String,
    target: String?,
    onBack: () -> Unit,
    modifier: Modifier = Modifier,
    titles: Boolean = true,
    /** Kept by a page that opens pages under it (Account & plan), so Back finds the page where it was left. */
    scroll: ScrollState = rememberScrollState(),
    content: @Composable ColumnScope.() -> Unit
) {
    Column(modifier.fillMaxSize().background(EchoV2.colors.bgCanvas)) {
        EchoTopBar(title, onBack = onBack)
        val keep = remember { KeepInView() }
        Column(Modifier.weight(1f).keepingInView(keep, scroll).padding(bottom = EchoTokens.Space.s32)) {
            CompositionLocalProvider(
                LocalSettingsSection provides SettingsSection(inGroup = true, target = target, titles = titles, group = title),
                LocalKeepInView provides keep
            ) {
                content()
            }
        }
    }
}
