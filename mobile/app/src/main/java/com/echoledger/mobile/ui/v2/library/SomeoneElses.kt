package com.echoledger.mobile.ui.v2.library

import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import com.echoledger.mobile.R
import com.echoledger.mobile.ui.v2.components.LocalPageMargin
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/** Under the row of a recording that somebody else made on this phone, in the place of its words: what can be done with it. */
@Composable
internal fun SomeoneElsesLine() = Text(
    stringResource(R.string.v2_someone_elses),
    style = EchoV2.type.meta,
    color = EchoV2.colors.textSecondary,
    // Where the row's own words begin: after its avatar.
    modifier = Modifier.fillMaxWidth().padding(
        start = LocalPageMargin.current + EchoTokens.Component.avatarSize + EchoTokens.Space.s16,
        end = LocalPageMargin.current,
        bottom = EchoTokens.Space.s8
    )
)
