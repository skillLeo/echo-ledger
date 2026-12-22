package com.echoledger.mobile.ui.v2.settings

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.padding
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import com.echoledger.mobile.R
import com.echoledger.mobile.core.LiveWindow
import com.echoledger.mobile.core.ShareGuard
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.ui.design.SettingsRowLayout
import com.echoledger.mobile.ui.v2.components.EchoGroupCard
import com.echoledger.mobile.ui.v2.components.EchoSwitch
import com.echoledger.mobile.ui.v2.components.ShareCapture
import com.echoledger.mobile.ui.v2.components.ShareCaptureButton
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/** Privacy & data's windows with their own switch (V23-12), in the order the desktop lists them: the words for each. */
internal val SHARE_ROWS: List<Pair<LiveWindow, Int>> = listOf(
    LiveWindow.PILL to R.string.share_row_pill,
    LiveWindow.CAPTIONS to R.string.share_row_captions,
    LiveWindow.ASSIST to R.string.share_row_card
)

/** "Applies from your next call." under the account's switch (tests). */
internal const val SHARE_NEXT_CALL_TAG = "share-next-call"

/** The tag of a window's row on Privacy & data (tests). */
internal fun shareRowTag(window: LiveWindow): String = "share-row-" + window.name

/** The tag of a closed window's state on its row (tests). */
internal fun shareValueTag(window: LiveWindow): String = "share-value-" + window.name

/**
 * Screen shares and recordings on Privacy & data with `ca_privacy_v2` (V23-12, the desktop's V23-11): the account's
 * switch with one short line (what it keeps out, or that EchoLedger shows), "Applies from your next call." under it in
 * its card during a call, a row for each window with its state now in colour and its own switch while it is open, and on
 * Android 14 and older the line that the switch decides there. The one-time notice that it was turned on is Library's:
 * here the switch says it already.
 */
@Composable
internal fun ShareAccountSection(settings: AppSettings, update: ((AppSettings) -> AppSettings) -> Unit, onPrivateCalls: (Boolean) -> Unit) {
    val on = settings.accountPrivateCalls ?: true
    val inCall by ShareGuard.inCall.collectAsState()
    val hidden by ShareGuard.captureHidden.collectAsState()
    val open by ShareGuard.openWindows.collectAsState()
    val fromAccount by ShareGuard.fromAccount.collectAsState()
    EchoGroupCard {
        EchoSwitch(
            checked = on,
            onCheckedChange = onPrivateCalls,
            label = stringResource(R.string.share_account_switch),
            supporting = stringResource(if (on) R.string.v2_priv_share_on else R.string.v2_priv_share_off)
        )
        // In a call the switch decides the next one: said under it, in its card.
        if (inCall) {
            Text(
                stringResource(R.string.share_next_call),
                style = EchoV2.type.meta,
                color = EchoV2.colors.textSecondary,
                modifier = Modifier
                    .padding(start = EchoTokens.Layout.pagePaddingMobile, end = EchoTokens.Layout.pagePaddingMobile)
                    .padding(bottom = EchoTokens.Space.s12)
                    .testTag(SHARE_NEXT_CALL_TAG)
            )
        }
    }
    EchoGroupCard(Modifier.padding(top = EchoTokens.Space.s8)) {
        SHARE_ROWS.forEach { (window, words) ->
            ShareWindowRow(
                stringResource(words),
                window,
                hidden = window in hidden,
                open = window in open,
                fromAccount = window in fromAccount
            )
        }
    }
    // Short here (one or two lines); Learn more opens the guide with the whole of it.
    if (!ShareGuard.detectsShares()) ShareNote(stringResource(R.string.v2_priv_decides_line), Modifier.testTag(SHARE_DECIDES_TAG))
    ShareNotCheckedNote()
}

/**
 * Android 15 and later, until a whole-screen share and the phone's own recorder are measured there: what isn't checked
 * yet, said here once, where each window's "Private · Change" leads.
 */
@Composable
internal fun ShareNotCheckedNote() {
    if (!ShareGuard.privateClaimChecked()) {
        ShareNote(
            stringResource(R.string.v2_priv_not_checked_line),
            Modifier.testTag(SHARE_NOT_CHECKED_TAG)
        )
    }
}

/**
 * One window's row: its name, and under it only why it is Private (the account's switch) and whether it is open; its
 * state now is said once: by its switch, in the state's colour (as on the window), while the window is open, else in
 * plain words. Screen readers hear the switch with the window's name.
 */
@Composable
private fun ShareWindowRow(title: String, window: LiveWindow, hidden: Boolean, open: Boolean, fromAccount: Boolean) {
    val c = EchoV2.colors
    val parts = buildList {
        if (hidden && fromAccount) add(stringResource(R.string.share_set_for_account))
        if (!open) add(stringResource(R.string.share_row_closed))
    }
    ShareRowLayout(
        Modifier
            .testTag(shareRowTag(window))
            .padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8),
        text = {
            Text(title, style = EchoV2.type.body, color = c.textPrimary)
            if (parts.isNotEmpty()) Text(parts.joinToString(SHARE_ROW_GAP), style = EchoV2.type.meta, color = c.textSecondary)
        }
    ) {
        if (open) {
            ShareCaptureButton(
                ShareCapture(hidden, window) { ShareGuard.toggleCapture(window) },
                privateColor = c.success,
                visibleColor = c.warning,
                name = stringResource(R.string.share_switch_named, midSentence(title))
            )
        } else {
            // A window that isn't open has nothing to switch: the state it starts with, as plain words. Beside the words
            // it keeps in line with the switches' outlines above and below it; under them (large text), with the words.
            val stacked = SettingsRowLayout.stacked(LocalDensity.current.fontScale)
            Text(
                stringResource(if (hidden) R.string.share_private else R.string.share_visible),
                style = EchoV2.type.meta,
                color = c.textSecondary,
                modifier = Modifier
                    .padding(horizontal = if (stacked) EchoTokens.Space.s0 else EchoTokens.Space.s4)
                    .testTag(shareValueTag(window))
            )
        }
    }
}

/**
 * A window's row: its words, then its switch at the end; with large text (as the settings rows, 130 % and up) the
 * switch goes under the words, so no word is broken.
 */
@Composable
internal fun ShareRowLayout(modifier: Modifier, text: @Composable () -> Unit, chip: @Composable () -> Unit) {
    if (SettingsRowLayout.stacked(LocalDensity.current.fontScale)) {
        Column(modifier, verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
            Column { text() }
            chip()
        }
        return
    }
    Row(
        modifier,
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
    ) {
        Column(Modifier.weight(1f)) { text() }
        chip()
    }
}

@Composable
private fun ShareNote(words: String, modifier: Modifier = Modifier) {
    Text(
        words,
        style = EchoV2.type.meta,
        color = EchoV2.colors.textSecondary,
        modifier = modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s4)
    )
}

/**
 * A window's name inside a sentence ("Hide captions from screen shares", "Hide recording pill…"); a name of two capitals
 * ("Call Assistant card") keeps them. Urdu has no capitals, so it is unchanged.
 */
internal fun midSentence(title: String): String {
    val words = title.split(' ')
    if (words.size > 1 && words[1].firstOrNull()?.isUpperCase() == true) return title
    return title.replaceFirstChar { it.lowercase() }
}

/** Between a row's reason and "Not open": the dot stays with the words before it when the line wraps. */
internal const val SHARE_ROW_GAP = "\u00A0· "

/** The tag of Android 14's line that the switch decides (tests). */
internal const val SHARE_DECIDES_TAG = "share-switch-decides"

/** The tag of Android 15's line on what isn't checked yet on this phone (tests). */
internal const val SHARE_NOT_CHECKED_TAG = "share-not-checked"
