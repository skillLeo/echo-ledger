package com.echoledger.mobile.ui.v2.library

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import com.echoledger.mobile.R
import com.echoledger.mobile.data.BinItemDto
import com.echoledger.mobile.ui.MainViewModel
import com.echoledger.mobile.ui.v2.components.EchoAvatar
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.components.EchoDialog
import com.echoledger.mobile.ui.v2.components.EchoEmptyState
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoListRow
import com.echoledger.mobile.ui.v2.components.EchoSkeletonList
import com.echoledger.mobile.ui.v2.components.EchoTopBar
import com.echoledger.mobile.ui.v2.shell.v2Text
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.screenLocale
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import java.time.OffsetDateTime
import java.time.ZoneId
import java.time.format.DateTimeFormatter
import java.util.Locale
import kotlinx.coroutines.launch

/** "19 Nov, 14:05" (Latin digits), when a binned recording is erased. */
fun eraseDay(iso: String?, locale: Locale, zone: ZoneId = ZoneId.systemDefault()): String? = runCatching {
    LibraryModel.latinDigits(OffsetDateTime.parse(iso).atZoneSameInstant(zone).format(DateTimeFormatter.ofPattern("d MMM, HH:mm", locale)))
}.getOrNull()

/** The server's Trash length when nothing says otherwise (docs/API.md 2.0.0-b, the privacy policy). */
const val DEFAULT_TRASH_HOURS = 48

/**
 * How many hours Trash keeps a recording: the config's `trash.keep_hours` when the app has it, else what the server's
 * own dates say (erase_at minus deleted_at of a binned recording), else 48.
 */
fun trashKeepHours(configHours: Int?, items: List<BinItemDto>?): Int {
    configHours?.takeIf { it > 0 }?.let { return it }
    items.orEmpty().firstNotNullOfOrNull { bin ->
        runCatching {
            val minutes = java.time.Duration.between(OffsetDateTime.parse(bin.deletedAt), OffsetDateTime.parse(bin.eraseAt)).toMinutes()
            ((minutes + 30) / 60).toInt().takeIf { it > 0 }
        }.getOrNull()
    }?.let { return it }
    return DEFAULT_TRASH_HOURS
}

/**
 * How long Trash keeps a recording, in words: hours up to two days ("48 hours"), whole days beyond (720 hours in days),
 * so a month never reads as 720 hours.
 */
fun keepWords(res: android.content.res.Resources, hours: Int): String = when {
    hours > 48 && hours % 24 == 0 -> daysWords(res, hours / 24)
    hours == 1 -> res.getString(com.echoledger.mobile.R.string.v2_priv_hour_one)
    else -> res.getString(com.echoledger.mobile.R.string.v2_priv_hours, hours)
}

/** "1 day", "2 days". */
fun daysWords(res: android.content.res.Resources, days: Int): String = if (days == 1) {
    res.getString(com.echoledger.mobile.R.string.v2_priv_day_one)
} else {
    res.getString(com.echoledger.mobile.R.string.v2_priv_days, days)
}

/**
 * Library › Trash: recordings the server keeps for [configKeepHours] (`trash.keep_hours`; null until the app reads it),
 * each restorable or erasable now (with a confirmation).
 */
@Composable
fun V2TrashScreen(vm: MainViewModel, configKeepHours: Int?, onBack: () -> Unit, modifier: Modifier = Modifier) {
    var items by remember { mutableStateOf<List<BinItemDto>?>(null) }
    var failed by remember { mutableStateOf(false) }
    var reload by remember { mutableIntStateOf(0) }
    // A Trash the server could not give is not an empty one (the UX audit): it says so, with Try again.
    LaunchedEffect(reload) {
        vm.binOrError().onSuccess { items = it }
        failed = items == null
    }
    val scope = rememberCoroutineScope()
    val toasts = com.echoledger.mobile.ui.v2.shell.LocalEchoToasts.current
    val res = androidx.compose.ui.platform.LocalContext.current.resources
    V2TrashContent(
        items = items,
        keepHours = trashKeepHours(configKeepHours, items),
        onBack = onBack,
        // Restored, with Keep forever: the clean-up only spares it for 7 days.
        onRestore = { id ->
            scope.launch {
                if (vm.restore(id, quiet = true)) {
                    reload++
                    offerKeepForever(toasts, vm, res, listOf(id), res.getString(R.string.v2_restored))
                }
            }
        },
        onErase = { id -> scope.launch { if (vm.eraseNow(id)) reload++ } },
        modifier = modifier,
        failed = failed,
        onRetry = {
            failed = false
            reload++
        }
    )
}

/** Trash without the view model; [items] null while loading; [failed]: the server could not give it ([onRetry] asks again). */
@Composable
fun V2TrashContent(
    items: List<BinItemDto>?,
    keepHours: Int,
    onBack: () -> Unit,
    onRestore: (String) -> Unit,
    onErase: (String) -> Unit,
    modifier: Modifier = Modifier,
    failed: Boolean = false,
    onRetry: () -> Unit = {}
) {
    val c = EchoV2.colors
    val text = v2Text
    val locale = screenLocale()
    var actionsFor by remember { mutableStateOf<BinItemDto?>(null) }
    var confirmErase by remember { mutableStateOf<BinItemDto?>(null) }
    Column(modifier.fillMaxSize().background(c.bgCanvas)) {
        EchoTopBar(text.trash, onBack = onBack)
        when {
            failed -> EchoEmptyState(text.trashError, "", icon = EchoIcons.Delete, actionLabel = text.tryAgain, onAction = onRetry)

            items == null -> EchoSkeletonList(4, Modifier.weight(1f))

            items.isEmpty() -> EchoEmptyState(text.trashEmptyTitle, text.trashKeeps(keepHours), icon = EchoIcons.Delete)

            else -> Box(Modifier.weight(1f)) {
                val trashList = androidx.compose.foundation.lazy.rememberLazyListState()
                LazyColumn(Modifier.fillMaxSize(), state = trashList) {
                    item {
                        Text(
                            text.trashKeeps(keepHours),
                            style = EchoV2.type.meta,
                            color = c.textSecondary,
                            modifier = Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8)
                        )
                    }
                    items(items, key = { it.id }) { bin ->
                        EchoListRow(
                            title = bin.title.ifBlank { text.recordings },
                            meta = listOfNotNull(
                                text.audioOnly.takeIf { bin.audioOnly },
                                eraseDay(bin.eraseAt, locale)?.let(text.erasesOn) ?: bin.client?.name
                            ).joinToString(" · ").ifEmpty { null },
                            leading = { EchoAvatar(icon = EchoIcons.Delete) },
                            tall = true,
                            onClick = { actionsFor = bin }
                        )
                    }
                }
                // Back to top (UX-25).
                com.echoledger.mobile.ui.v2.components.EchoBackToTop(trashList, Modifier.align(Alignment.BottomEnd))
            }
        }
    }
    actionsFor?.let { bin ->
        EchoBottomSheet(onDismiss = { actionsFor = null }, title = bin.title) {
            ActionSettingRow(PhoneAction.Restore) {
                actionsFor = null
                onRestore(bin.id)
            }
            ActionSettingRow(PhoneAction.DeleteNow) {
                actionsFor = null
                confirmErase = bin
            }
        }
    }
    confirmErase?.let { bin ->
        DeleteNowDialog(
            text = stringResource(R.string.v2_act_delete_now_body),
            onDelete = {
                confirmErase = null
                onErase(bin.id)
            },
            onDismiss = { confirmErase = null }
        )
    }
}

/**
 * Delete immediately…, asked first in its own words (actions.json's `confirm` for recording.deleteNow): "Delete
 * immediately?" over why ([text]), and the button says it again.
 */
@Composable
internal fun DeleteNowDialog(text: String, onDelete: () -> Unit, onDismiss: () -> Unit) = EchoDialog(
    title = stringResource(R.string.v2_act_delete_now_title),
    text = text,
    confirmLabel = stringResource(R.string.v2_act_delete_now_go),
    onConfirm = onDelete,
    dismissLabel = v2Text.cancel,
    onDismiss = onDismiss,
    destructive = true
)
