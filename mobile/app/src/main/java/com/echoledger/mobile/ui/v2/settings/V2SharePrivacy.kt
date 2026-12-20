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
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import com.echoledger.mobile.R
import com.echoledger.mobile.core.LiveWindow
import com.echoledger.mobile.core.ShareGuard
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.ui.v2.components.EchoBanner
import com.echoledger.mobile.ui.v2.components.EchoBannerKind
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

/** The tag of a window's row on Privacy & data (tests). */
internal fun shareRowTag(window: LiveWindow): String = "share-row-" + window.name

/**
 * Screen shares and recordings on Privacy & data with `ca_privacy_v2` (V23-12, the desktop's V23-11): the account's
 * "During calls, keep EchoLedger windows private" with its line (and, while it is off, what that means), "Applies from
 * your next call." during a call, the one-time notice when it was turned on for the person, a row for each window with
 * its state now in colour and its own switch while it is open, and on Android 14 and older the line that the switch
 * decides there.
 */
@Composable
internal fun ShareAccountSection(settings: AppSettings, update: ((AppSettings) -> AppSettings) -> Unit, onPrivateCalls: (Boolean) -> Unit) {
    val on = settings.accountPrivateCalls ?: true
    val inCall by ShareGuard.inCall.collectAsState()
    val hidden by ShareGuard.captureHidden.collectAsState()
    val open by ShareGuard.openWindows.collectAsState()
    val fromAccount by ShareGuard.fromAccount.collectAsState()
    if (settings.privateCallsNotice) {
        EchoBanner(
            stringResource(R.string.share_now_on),
            EchoBannerKind.Info,
            Modifier.padding(horizontal = EchoTokens.Space.s8, vertical = EchoTokens.Space.s4),
            onClose = { update { it.copy(privateCallsNotice = false) } },
            closeLabel = stringResource(R.string.v2_close)
        )
    }
    EchoGroupCard {
        EchoSwitch(
            checked = on,
            onCheckedChange = onPrivateCalls,
            label = stringResource(R.string.share_account_switch),
            supporting = stringResource(if (on) R.string.share_account_line else R.string.share_account_off)
        )
    }
    if (inCall) ShareNote(stringResource(R.string.share_next_call))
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
    if (!ShareGuard.detectsShares()) ShareNote(stringResource(R.string.share_switch_decides))
}

/**
 * One window's row: its name, its state now in its colour (green while Private where that is measured, muted where it is
 * not yet, the warning colour while Visible), why (the account's switch) and whether it is open; its switch works while
 * the window is open, the same state as the switch on the window.
 */
@Composable
private fun ShareWindowRow(title: String, window: LiveWindow, hidden: Boolean, open: Boolean, fromAccount: Boolean) {
    val c = EchoV2.colors
    val checked = ShareGuard.privateClaimChecked()
    val parts = buildList {
        add(stringResource(if (hidden) R.string.share_private else R.string.share_visible))
        if (hidden && fromAccount) add(stringResource(R.string.share_set_for_account))
        if (!open) add(stringResource(R.string.share_row_closed))
    }
    val colour = when {
        !hidden -> c.warning
        checked -> c.success
        else -> c.textSecondary
    }
    Row(
        Modifier
            .testTag(shareRowTag(window))
            .padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
    ) {
        Column(Modifier.weight(1f)) {
            Text(title, style = EchoV2.type.body, color = c.textPrimary)
            Text(parts.joinToString(" · "), style = EchoV2.type.meta, color = colour)
        }
        ShareCaptureButton(
            ShareCapture(hidden, window) { ShareGuard.toggleCapture(window) },
            enabled = open,
            privateColor = c.success,
            visibleColor = c.warning
        )
    }
}

@Composable
private fun ShareNote(words: String) {
    Text(
        words,
        style = EchoV2.type.meta,
        color = EchoV2.colors.textSecondary,
        modifier = Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s4)
    )
}
