package com.echoledger.mobile.shortcuts

import android.app.StatusBarManager
import android.content.ComponentName
import android.content.Context
import android.os.Build
import androidx.annotation.RequiresApi
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Icon
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.unit.dp
import com.echoledger.mobile.R
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.notify.AppWords
import com.echoledger.mobile.tile.RecordTileService
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/**
 * v2.1 UX-24: "Add the Record tile?", offered once (Android 13+ lets an app ask), after the first recording finished on
 * this phone, never at install and never while one runs. Add tile asks Android, which shows its own dialog; Not now, or
 * closing the sheet, is an answer too. Either way, or once the tile was added by hand, it is not offered again.
 */
object RecordTileOffer {
    /** Android 13 (API 33) is the first that lets an app ask to add its tile. */
    fun canAsk(sdk: Int = Build.VERSION.SDK_INT): Boolean = sdk >= Build.VERSION_CODES.TIRAMISU

    /** Whether to offer it now: signed in, a recording finished before, none running, not answered yet. */
    fun due(s: AppSettings, recording: Boolean, sdk: Int = Build.VERSION.SDK_INT): Boolean =
        canAsk(sdk) && s.paired && s.recordedOnce && !s.recordTileAnswered && !recording

    /** Asks Android to add the Record tile; [onAnswer] gets its result, or -1 when it could not be asked. */
    @RequiresApi(Build.VERSION_CODES.TIRAMISU)
    fun ask(context: Context, onAnswer: (Int) -> Unit = {}) {
        val bar = context.getSystemService(StatusBarManager::class.java) ?: return onAnswer(-1)
        val words = AppWords.resources(context)
        runCatching {
            bar.requestAddTileService(
                ComponentName(context, RecordTileService::class.java),
                words.getString(R.string.v2_tile_name),
                android.graphics.drawable.Icon.createWithResource(context, R.drawable.ic_stat_rec),
                context.mainExecutor
            ) { result -> onAnswer(result) }
        }.onFailure { onAnswer(-1) }
    }
}

/** The offer as a sheet: what the tile does, a picture of it, Add tile and Not now. */
@Composable
fun RecordTileOfferSheet(onAdd: () -> Unit, onLater: () -> Unit) {
    EchoBottomSheet(onDismiss = onLater, title = stringResource(R.string.v2_tile_offer_title)) {
        RecordTileOfferBody(onAdd, onLater)
    }
}

/** The sheet's words and buttons (also drawn on their own for the screenshots). */
@Composable
fun ColumnScope.RecordTileOfferBody(onAdd: () -> Unit, onLater: () -> Unit) {
    val c = EchoV2.colors
    Text(
        stringResource(R.string.v2_tile_offer_body),
        style = EchoV2.type.body,
        color = c.textSecondary,
        modifier = Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile)
    )
    // What it will look like in Quick Settings: the tile's own icon and name, as Android draws a tile that is off.
    Box(
        Modifier.fillMaxWidth().padding(vertical = EchoTokens.Space.s16).clearAndSetSemantics { },
        contentAlignment = Alignment.Center
    ) {
        Surface(shape = RoundedCornerShape(28.dp), color = c.bgSurface, contentColor = c.textPrimary, border = null) {
            Row(
                Modifier.padding(start = EchoTokens.Space.s8, end = EchoTokens.Space.s20).padding(vertical = EchoTokens.Space.s8),
                verticalAlignment = Alignment.CenterVertically,
                horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
            ) {
                Surface(shape = CircleShape, color = c.accent, contentColor = c.textOnAccent, modifier = Modifier.size(40.dp)) {
                    Box(contentAlignment = Alignment.Center) {
                        Icon(EchoIcons.Mic, contentDescription = null, modifier = Modifier.size(20.dp))
                    }
                }
                Text(stringResource(R.string.v2_tile_name), style = EchoV2.type.bodyStrong)
            }
        }
    }
    EchoButton(
        stringResource(R.string.v2_tile_offer_add),
        onAdd,
        Modifier.fillMaxWidth().padding(horizontal = EchoTokens.Layout.pagePaddingMobile)
    )
    EchoButton(
        stringResource(R.string.v2_tile_offer_later),
        onLater,
        Modifier.fillMaxWidth().padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8),
        kind = EchoButtonKind.Quiet
    )
}
