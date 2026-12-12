package com.echoledger.mobile.ui.v2.settings

import androidx.compose.foundation.ExperimentalFoundationApi
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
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
import androidx.compose.runtime.remember
import androidx.compose.runtime.staticCompositionLocalOf
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.Dp
import com.echoledger.mobile.ui.v2.components.EchoSectionHeader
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
 * opened at it scrolls here.
 */
@Composable
fun SettingsPageFrame(
    title: String,
    onBack: () -> Unit,
    modifier: Modifier = Modifier,
    id: String? = null,
    bottom: Dp = EchoTokens.Space.s0,
    content: @Composable ColumnScope.() -> Unit
) {
    val section = LocalSettingsSection.current
    if (section.inGroup) {
        val shown = title.takeIf { section.titles && it != section.group }
        Column(modifier.fillMaxWidth()) {
            if (shown != null) SettingsSectionTitle(shown, Modifier.broughtIntoViewIf(id != null && section.target == id))
            CompositionLocalProvider(LocalSectionTitle provides shown) { content() }
        }
    } else {
        Column(modifier.fillMaxSize().background(EchoV2.colors.bgCanvas)) {
            EchoTopBar(title, onBack = onBack)
            Column(Modifier.weight(1f).verticalScroll(rememberScrollState()).padding(bottom = bottom), content = content)
        }
    }
}

/**
 * A section's title on a group's page ("Calls & meetings" on Recording): 16 sp, strong, in the text colour, above the
 * section's own headings (14 sp, secondary); a heading for TalkBack.
 */
@Composable
fun SettingsSectionTitle(text: String, modifier: Modifier = Modifier) {
    Text(
        text,
        style = EchoV2.type.titleS,
        color = EchoV2.colors.textPrimary,
        modifier = modifier
            .fillMaxWidth()
            .padding(
                start = LocalPageMargin.current,
                end = LocalPageMargin.current,
                top = EchoTokens.Space.s32,
                bottom = EchoTokens.Space.s4
            )
            .semantics { heading() }
    )
}

/** Scrolls this part into view once, when [on]: the setting a search result opened, or the section a group opened at. */
@OptIn(ExperimentalFoundationApi::class)
@Composable
fun Modifier.broughtIntoViewIf(on: Boolean): Modifier {
    if (!on) return this
    val requester = remember { BringIntoViewRequester() }
    LaunchedEffect(requester) { requester.bringIntoView() }
    return bringIntoViewRequester(requester)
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
    content: @Composable ColumnScope.() -> Unit
) {
    Column(modifier.fillMaxSize().background(EchoV2.colors.bgCanvas)) {
        EchoTopBar(title, onBack = onBack)
        Column(Modifier.weight(1f).verticalScroll(rememberScrollState()).padding(bottom = EchoTokens.Space.s32)) {
            CompositionLocalProvider(
                LocalSettingsSection provides SettingsSection(inGroup = true, target = target, titles = titles, group = title)
            ) {
                content()
            }
        }
    }
}
