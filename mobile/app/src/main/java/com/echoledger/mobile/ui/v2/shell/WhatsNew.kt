package com.echoledger.mobile.ui.v2.shell

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Icon
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.paneTitle
import androidx.compose.ui.semantics.semantics
import com.echoledger.mobile.R
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/**
 * What's New for v2.1: once, after the update, a short list in plain words of what the person will see changed on this
 * phone, and only what this phone shows ([items]). Not for someone new to the app (finishing the first steps counts it
 * as seen), nor before signing in; not over a recording or another sheet (it waits); closing it, or Got it, is the once.
 */
object WhatsNew {
    /** The release this list is for. */
    const val RELEASE = "2.1"

    /** One line: its icon and words. */
    data class Item(val icon: ImageVector, val words: Int)

    /**
     * The changes this phone shows: Call Assistant first, while it is on for the person ([assist]), then in the order the
     * person meets them: the after-call notification only while it is on for the person ([afterCallNotice]), the new
     * Library's header only with the new Library ([library]), Assistant among the icon's shortcuts only with Call
     * Assistant.
     */
    fun items(afterCallNotice: Boolean, library: Boolean, assist: Boolean): List<Item> = listOfNotNull(
        Item(EchoIcons.Assist, R.string.v2_wn_call_assistant).takeIf { assist },
        Item(EchoIcons.Bell, R.string.v2_wn_after_call).takeIf { afterCallNotice },
        Item(EchoIcons.Search, R.string.v2_wn_header).takeIf { library },
        Item(EchoIcons.Record, R.string.v2_wn_record),
        Item(EchoIcons.Transcribe, R.string.v2_wn_improve),
        Item(EchoIcons.Home, if (assist) R.string.v2_wn_shortcuts else R.string.v2_wn_shortcuts_no_assist),
        Item(EchoIcons.Important, R.string.v2_wn_rows)
    )

    /** Owed to this phone: signed in, set up before the update, not shown yet. */
    fun due(s: AppSettings): Boolean = s.paired && s.onboardingDone && s.whatsNewSeen != RELEASE
}

/** The sheet with [items]; [onDone] when it is closed, either way (Got it, ✕, a swipe down or Back). */
@Composable
fun WhatsNewSheet(items: List<WhatsNew.Item>, onDone: () -> Unit) {
    EchoBottomSheet(onDismiss = onDone, title = stringResource(R.string.v2_wn_title)) {
        WhatsNewBody(items, onDone)
    }
}

/** Its lines and Got it (also drawn on their own for the screenshots). */
@Composable
fun ColumnScope.WhatsNewBody(items: List<WhatsNew.Item>, onDone: () -> Unit) {
    val c = EchoV2.colors
    val pad = Modifier.fillMaxWidth().padding(horizontal = EchoTokens.Layout.pagePaddingMobile)
    val title = stringResource(R.string.v2_wn_title)
    androidx.compose.foundation.layout.Column(
        Modifier.weight(1f, fill = false).semantics { paneTitle = title }.verticalScroll(rememberScrollState()),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s16)
    ) {
        items.forEach { item ->
            // One stop for TalkBack per line: its words (the icon only illustrates them).
            Row(
                pad.semantics(mergeDescendants = true) {},
                verticalAlignment = Alignment.Top,
                horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
            ) {
                Icon(
                    item.icon,
                    contentDescription = null,
                    tint = c.accent,
                    modifier = Modifier.padding(top = EchoTokens.Space.s2).size(EchoTokens.Space.s20)
                )
                Text(
                    EchoV2.type.latinRuns(stringResource(item.words)),
                    style = EchoV2.type.body,
                    color = c.textPrimary,
                    modifier = Modifier.weight(1f)
                )
            }
        }
    }
    EchoButton(stringResource(R.string.v2_wn_done), onDone, pad.padding(top = EchoTokens.Space.s20, bottom = EchoTokens.Space.s8))
}
