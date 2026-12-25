package com.echoledger.mobile.ui.v2.shell

import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.res.stringResource
import com.echoledger.mobile.R
import com.echoledger.mobile.ui.PlaceNames
import com.echoledger.mobile.ui.placeText
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.components.EchoCountBadge
import com.echoledger.mobile.ui.v2.components.EchoDestination
import com.echoledger.mobile.ui.v2.components.EchoDivider
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoSettingRow
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/** Each tab's name, in More and in Settings › Bottom bar (Live is "Assistant", Call Assistant's tab, D1). */
@Composable
fun barWords(): Map<V2Tab, String> {
    val text = v2Text
    return mapOf(
        V2Tab.Library to text.library,
        V2Tab.Projects to placeText(PlaceNames.Line.Nav),
        V2Tab.Live to text.live,
        V2Tab.Ask to text.ask,
        V2Tab.Activity to stringResource(R.string.v2_nav_activity)
    )
}

/**
 * What stands under each icon of the bar: [barWords], but "People" for "People & projects". All names of the bar share
 * one size, so the whole one would make every tab's 8.5 sp on a phone of 360 dp; a screen reader reads it whole.
 */
@Composable
fun barLabels(): Map<V2Tab, String> = barWords() + (V2Tab.Projects to placeText(PlaceNames.Line.Bar))

/** Each tab's icon, the same on the bar, in More and in Settings. */
fun barIcon(tab: V2Tab): ImageVector = when (tab) {
    V2Tab.Library -> EchoIcons.Library
    V2Tab.Projects -> EchoIcons.Projects
    V2Tab.Live -> EchoIcons.Assist
    V2Tab.Ask -> EchoIcons.Ask
    V2Tab.Activity -> EchoIcons.Bell
}

/** [tab] as a destination of the bar: its name there ([barLabels]), read whole ([barWords]). */
fun barDestination(tab: V2Tab, labels: Map<V2Tab, String>, words: Map<V2Tab, String> = labels): EchoDestination {
    val label = labels.getValue(tab)
    return EchoDestination(tab.name, label, barIcon(tab), spoken = words.getValue(tab).takeIf { it != label })
}

/** Activity's number on the bar or in More: [count] above 0, what it says ("Activity, 6 need you"), red when [failed]. */
data class BarCount(val count: Int, val name: String, val failed: Boolean = false)

/**
 * The bar's More (2.0.0-cg): the tabs not on the bar, each opening its page (none lit on the bar then), Activity with its
 * number ([activity]), then Edit bottom bar (Settings › Bottom bar; none while [onEdit] is null).
 */
@Composable
fun BottomBarMoreSheet(
    more: List<V2Tab>,
    words: Map<V2Tab, String>,
    activity: BarCount?,
    onOpen: (V2Tab) -> Unit,
    onEdit: (() -> Unit)?,
    onDismiss: () -> Unit
) {
    EchoBottomSheet(onDismiss = onDismiss, title = stringResource(R.string.v2_bar_more)) {
        Column(Modifier.verticalScroll(rememberScrollState()).padding(bottom = EchoTokens.Space.s8)) {
            BottomBarMoreRows(more, words, activity, onOpen, onEdit)
        }
    }
}

/** More's rows (also drawn on their own in tests and pictures). */
@Composable
fun BottomBarMoreRows(more: List<V2Tab>, words: Map<V2Tab, String>, activity: BarCount?, onOpen: (V2Tab) -> Unit, onEdit: (() -> Unit)?) {
    more.forEach { tab ->
        val counted = activity.takeIf { tab == V2Tab.Activity && it != null && it.count > 0 }
        val badge: (@Composable () -> Unit)? = counted?.let { c ->
            @Composable { EchoCountBadge(c.count, c.name, color = if (c.failed) EchoV2.colors.danger else EchoV2.colors.accent) }
        }
        EchoSettingRow(words.getValue(tab), icon = barIcon(tab), trailing = badge, onClick = { onOpen(tab) })
    }
    if (onEdit == null) return
    if (more.isNotEmpty()) EchoDivider(Modifier.padding(vertical = EchoTokens.Space.s4))
    EchoSettingRow(stringResource(R.string.v2_bar_edit), icon = EchoIcons.Rename, onClick = onEdit)
}
