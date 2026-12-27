package com.echoledger.mobile.ui.v2.library

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.defaultMinSize
import androidx.compose.foundation.layout.size
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.Icon
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.selected
import androidx.compose.ui.semantics.semantics
import com.echoledger.mobile.R
import com.echoledger.mobile.core.Problems
import com.echoledger.mobile.data.TranscriptViewsDto
import com.echoledger.mobile.ui.ShowAs
import com.echoledger.mobile.ui.design.DropdownMenu
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.ProvidePageLook
import com.echoledger.mobile.ui.v2.theme.rememberPageLook
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/** The scripts the menu lists after Original, in its order (the desktop's View › Transcript › Script: Urdu · Roman Urdu). */
private val SCRIPTS = listOf(ShowAs.URDU, ShowAs.ROMAN, ShowAs.ENGLISH, ShowAs.ARABIC)

/** The scripts actions.json has (View › Script); Original, English and Arabic are the phone's own. */
private val SCRIPT_ACTIONS = mapOf(ShowAs.URDU to PhoneAction.ScriptUrdu, ShowAs.ROMAN to PhoneAction.ScriptRomanUrdu)

/** A script's name in the screen's language ("Urdu", "Roman Urdu"; اردو, رومن اردو). */
@Composable
fun scriptWords(view: ShowAs): String = if (view == ShowAs.URDU) stringResource(R.string.v2_rec_script_urdu) else viewWords(view)

/**
 * The transcript's script, one line instead of a row of buttons: "Script: Original ▾" opens Original and the views made
 * for this transcript (Urdu, Roman Urdu, and English or Arabic when one was made), switching at once. The line under it says the
 * view is ready (the transcript itself unchanged), being written, or failed.
 */
@Composable
fun ScriptMenu(available: List<String>, selected: ShowAs, views: TranscriptViewsDto?, onPick: (ShowAs) -> Unit) {
    val c = EchoV2.colors
    val options = listOf(ShowAs.ORIGINAL) + SCRIPTS.filter { it.key in available }
    var open by remember { mutableStateOf(false) }
    val look = rememberPageLook()
    Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)) {
        Box {
            Row(
                Modifier
                    .defaultMinSize(minHeight = EchoTokens.Layout.controlTouchMin)
                    .clickable(role = Role.DropdownList) { open = true },
                verticalAlignment = Alignment.CenterVertically,
                horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)
            ) {
                Text(stringResource(R.string.v2_rec_script, scriptWords(selected)), style = EchoV2.type.label, color = c.textPrimary)
                Icon(EchoIcons.Expand, null, Modifier.size(EchoTokens.Icon.md), tint = c.textSecondary)
            }
            DropdownMenu(expanded = open, onDismissRequest = { open = false }) {
                ProvidePageLook(look) {
                    Column {
                        options.forEach { option ->
                            val chosen = option == selected
                            // A script actions.json has says that action's words; the others are the phone's own.
                            val action = SCRIPT_ACTIONS[option]
                            val words = action?.let { stringResource(it.label) } ?: scriptWords(option)
                            DropdownMenuItem(
                                text = { Text(words, style = EchoV2.type.body, color = c.textPrimary) },
                                trailingIcon = if (chosen) ({ Icon(EchoIcons.Check, null, tint = c.accentText) }) else null,
                                onClick = {
                                    open = false
                                    onPick(option)
                                },
                                modifier = Modifier.semantics { this.selected = chosen }
                                    .then(action?.let { Modifier.actionId(it) } ?: Modifier)
                            )
                        }
                    }
                }
            }
        }
        if (selected != ShowAs.ORIGINAL) {
            val name = scriptWords(selected)
            Text(
                when (views?.status) {
                    "ready" -> stringResource(R.string.v2_rec_view_ready, name)

                    "failed" -> stringResource(
                        if (views?.error == Problems.VIEWS_PAUSED) R.string.v2_vm_views_paused else R.string.v2_rec_view_failed
                    )

                    else -> stringResource(R.string.v2_rec_view_making, name)
                },
                style = EchoV2.type.meta,
                color = c.textSecondary,
                modifier = Modifier.semantics { liveRegion = LiveRegionMode.Polite }
            )
        }
    }
}
