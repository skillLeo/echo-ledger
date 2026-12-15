package com.echoledger.mobile.ui.v2.storage

import android.content.res.Resources
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.runtime.staticCompositionLocalOf
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.stringResource
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.compose.LifecycleEventEffect
import com.echoledger.mobile.R
import com.echoledger.mobile.core.StorageRules
import com.echoledger.mobile.data.FreeUpDto
import com.echoledger.mobile.net.StorageWatch
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.components.EchoDialog
import com.echoledger.mobile.ui.v2.components.LocalHeaderBanner
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext

/** Free up space and Get more storage (or Upgrade), wherever a screen offers them; null outside the shell. */
class StorageActions(val freeUp: () -> Unit, val getMore: () -> Unit)

val LocalStorageActions = staticCompositionLocalOf<StorageActions?> { null }

/**
 * The storage for the v2 shell (STO-C), in one place: reads it as the app opens and comes back and every few minutes
 * while open; gives the main screens' headers their banner ([LocalHeaderBanner]); shows "Storage full" once a day at
 * full (not over another sheet, [sheetsAllowed]); and hosts Free up space for every screen ([LocalStorageActions]).
 * [openFreeUp] going up opens Free up space (a notification's button).
 */
@Composable
fun StorageHost(onGetMore: () -> Unit, clock: () -> Long, sheetsAllowed: Boolean, openFreeUp: Int = 0, content: @Composable () -> Unit) {
    val context = LocalContext.current
    val scope = rememberCoroutineScope()
    val info by StorageWatch.info.collectAsState()
    suspend fun read() {
        withContext(Dispatchers.IO) { runCatching { StorageWatch.refresh(context) } }
    }
    LifecycleEventEffect(Lifecycle.Event.ON_RESUME) {
        scope.launch {
            read()
            // The background watch and the safety net's reminders follow what is held on this phone now.
            withContext(Dispatchers.IO) {
                runCatching {
                    StorageWatch.ensureWatch(context)
                    com.echoledger.mobile.notify.StorageReminders.post(context)
                }
            }
        }
    }
    LaunchedEffect(Unit) {
        while (true) {
            delay(StorageWatch.REFRESH_MS)
            read()
        }
    }
    var freeUp by remember { mutableStateOf(false) }
    LaunchedEffect(openFreeUp) { if (openFreeUp > 0) freeUp = true }
    var closed by remember { mutableStateOf(StorageWatch.closed(context)) }
    val current = info
    val level = StorageRules.Level.of(current?.level)
    val banner = if (current == null) StorageRules.Banner.NONE else StorageRules.banner(level, current.unlimited, closed, clock())
    // Get more storage: the website's page when the storage answer gives one (STO-D), else the app's own upgrade.
    val actions = remember(onGetMore) {
        StorageActions(
            freeUp = { freeUp = true },
            getMore = { if (!com.echoledger.mobile.net.GetMoreStorage.open(context, StorageWatch.info.value)) onGetMore() }
        )
    }
    val header: (@Composable () -> Unit)? = if (current != null && banner != StorageRules.Banner.NONE) {
        {
            HeaderStorageBanner(
                banner,
                current,
                onFreeUp = actions.freeUp,
                onGetMore = actions.getMore,
                onClose = if (StorageRules.closable(banner)) {
                    {
                        val now = clock()
                        StorageWatch.close(context, level, now)
                        closed = StorageRules.Closed(level, now)
                    }
                } else {
                    null
                }
            )
        }
    } else {
        null
    }
    CompositionLocalProvider(LocalStorageActions provides actions, LocalHeaderBanner provides header) {
        content()
    }
    // "Storage full" once a day, counted as it shows (a sheet closed any way is seen).
    var fullSheet by remember { mutableStateOf(false) }
    LaunchedEffect(current?.level, current?.totalBytes, sheetsAllowed, freeUp) {
        val now = clock()
        if (!fullSheet && sheetsAllowed && !freeUp && current != null &&
            StorageRules.fullSheetDue(level, current.unlimited, StorageWatch.sheetShownAt(context), now)
        ) {
            StorageWatch.sheetShown(context, now)
            fullSheet = true
        }
    }
    if (fullSheet && current != null) {
        EchoBottomSheet(onDismiss = { fullSheet = false }, title = stringResource(R.string.sto_full_title)) {
            StorageFullBody(
                getMoreWords(current),
                onFreeUp = {
                    fullSheet = false
                    freeUp = true
                },
                onGetMore = {
                    fullSheet = false
                    actions.getMore()
                },
                onNotNow = { fullSheet = false },
                safetyNet = current.fullDeviceDays > 0
            )
        }
    }
    if (freeUp) FreeUpSheet(onDismiss = { freeUp = false }, scope = scope)
}

/**
 * Free up space: the preview first (old audio past the first choice of days, large imports, the Trash), then the chosen ones, the Trash
 * after a confirm; the storage follows the answer, held recordings that now fit go again, and a toast says what happened.
 */
@Composable
fun FreeUpSheet(
    onDismiss: () -> Unit,
    /** A scope that outlives the sheet: what it did is said after it closed. */
    scope: kotlinx.coroutines.CoroutineScope
) {
    val context = LocalContext.current
    val res = context.resources
    val toasts = LocalEchoToasts.current
    var view by remember { mutableStateOf(FreeUpView()) }
    var attempt by remember { mutableIntStateOf(0) }
    var confirm by remember { mutableStateOf(false) }
    LaunchedEffect(view.days, attempt) {
        view = view.copy(loading = true, failed = false)
        val answer = withContext(Dispatchers.IO) {
            runCatching { StorageWatch.freeUp(context, preview = true, oldAudioDays = view.days, largeImports = true, emptyTrash = true) }
        }.getOrNull()
        val first = view.preview == null
        view = if (answer == null) {
            view.copy(loading = false, failed = true)
        } else {
            view.copy(
                preview = answer,
                loading = false,
                // At first the choices that only move audio to the Trash are ticked; emptying it is the person's choice.
                oldAudio = if (first) answer.items.oldAudio.count > 0 else view.oldAudio,
                largeImports = if (first) answer.items.largeImports.count > 0 else view.largeImports
            )
        }
    }
    fun apply() {
        val items = view.preview?.items ?: return
        val chosen = view
        view = view.copy(applying = true)
        scope.launch {
            val done = withContext(Dispatchers.IO) {
                runCatching {
                    StorageWatch.freeUp(
                        context,
                        preview = false,
                        oldAudioDays = chosen.days.takeIf { chosen.oldAudio && items.oldAudio.count > 0 },
                        largeImports = chosen.largeImports && items.largeImports.count > 0,
                        emptyTrash = chosen.emptyTrash && items.emptyTrash.count > 0
                    )
                }
            }.getOrNull()
            if (done == null) {
                view = view.copy(applying = false)
                toasts.show(res.getString(R.string.sto_fu_failed))
            } else {
                onDismiss()
                toasts.show(freedWords(res, done))
            }
        }
    }
    EchoBottomSheet(onDismiss = onDismiss, title = stringResource(R.string.sto_free_up)) {
        FreeUpBody(
            view,
            onDays = { view = view.copy(days = it) },
            onOldAudio = { view = view.copy(oldAudio = it) },
            onLargeImports = { view = view.copy(largeImports = it) },
            onEmptyTrash = { view = view.copy(emptyTrash = it) },
            onFree = { if (view.emptyTrash && (view.preview?.items?.emptyTrash?.count ?: 0) > 0) confirm = true else apply() },
            onRetry = { attempt++ }
        )
    }
    if (confirm) {
        EchoDialog(
            title = stringResource(R.string.sto_fu_confirm_title),
            text = stringResource(R.string.sto_fu_confirm_body),
            confirmLabel = stringResource(R.string.sto_fu_trash),
            onConfirm = {
                confirm = false
                apply()
            },
            dismissLabel = stringResource(R.string.sto_cancel),
            onDismiss = { confirm = false },
            destructive = true
        )
    }
}

/** What Free up space did: "Freed 8 MB", "Audio of 4 recordings moved to the Trash", or both. */
fun freedWords(res: Resources, done: FreeUpDto): String {
    val items = listOf(done.items.oldAudio, done.items.largeImports, done.items.emptyTrash).filter { it.count > 0 }
    val freedNow = items.filter { it.freesNow }.sumOf { it.bytes }
    val moved = listOf(done.items.oldAudio, done.items.largeImports).filter { it.count > 0 && !it.permanent }.sumOf { it.count }
    val freed = res.getString(R.string.sto_fu_freed, StorageRules.size(freedNow))
    val movedWords = res.getQuantityString(R.plurals.sto_fu_moved, moved, moved)
    return when {
        freedNow > 0 && moved > 0 -> res.getString(R.string.sto_fu_both, freed, movedWords)
        moved > 0 -> movedWords
        else -> freed
    }
}
