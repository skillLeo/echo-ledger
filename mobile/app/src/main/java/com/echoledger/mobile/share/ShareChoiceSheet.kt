package com.echoledger.mobile.share

import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.pluralStringResource
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.testTagsAsResourceId
import com.echoledger.mobile.R
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/** Test tags of the two choices (device tests find them by resource id). */
const val SHARE_TRANSCRIBE_TAG = "share-transcribe"
const val SHARE_AUDIO_ONLY_TAG = "share-audio-only"

/**
 * Audio shared into EchoLedger (v2.1 UX-24): Transcribe, or Audio only (kept as audio, transcribed later from the
 * Library). [count] files were shared; [onChoose] gets true for Transcribe; closing the sheet saves nothing.
 */
@Composable
fun ShareChoiceSheet(count: Int, onChoose: (Boolean) -> Unit, onDismiss: () -> Unit) {
    EchoBottomSheet(onDismiss = onDismiss, title = pluralStringResource(R.plurals.v2_share_in_title, count, count)) {
        ShareChoiceBody(count, onChoose)
    }
}

/** The sheet's words and its two choices (also drawn on their own for the screenshots). */
@Composable
fun ColumnScope.ShareChoiceBody(count: Int, onChoose: (Boolean) -> Unit) {
    val c = EchoV2.colors
    val pad = Modifier.fillMaxWidth().padding(horizontal = EchoTokens.Layout.pagePaddingMobile)
    Text(
        pluralStringResource(R.plurals.v2_share_in_body, count),
        style = EchoV2.type.body,
        color = c.textSecondary,
        modifier = pad.padding(bottom = EchoTokens.Space.s16)
    )
    EchoButton(
        stringResource(R.string.v2_share_in_transcribe),
        { onChoose(true) },
        pad.semantics { testTagsAsResourceId = true }.testTag(SHARE_TRANSCRIBE_TAG),
        icon = EchoIcons.Transcribe
    )
    EchoButton(
        stringResource(R.string.v2_share_in_audio_only),
        { onChoose(false) },
        pad.padding(top = EchoTokens.Space.s8).semantics { testTagsAsResourceId = true }.testTag(SHARE_AUDIO_ONLY_TAG),
        kind = EchoButtonKind.Secondary,
        icon = EchoIcons.AudioOnly
    )
}
