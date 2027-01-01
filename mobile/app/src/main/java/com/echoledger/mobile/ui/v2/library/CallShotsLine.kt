package com.echoledger.mobile.ui.v2.library

import android.graphics.BitmapFactory
import android.net.Uri
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.PickVisualMediaRequest
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.Image
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.aspectRatio
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.selection.toggleable
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Checkbox
import androidx.compose.material3.CheckboxDefaults
import androidx.compose.material3.Icon
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.produceState
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.ImageBitmap
import androidx.compose.ui.graphics.asImageBitmap
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.pluralStringResource
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.compose.LifecycleEventEffect
import androidx.work.WorkInfo
import androidx.work.WorkManager
import com.echoledger.mobile.EchoLedgerApp
import com.echoledger.mobile.R
import com.echoledger.mobile.account.isReadableHere
import com.echoledger.mobile.calls.AddScreenshotsWorker
import com.echoledger.mobile.calls.CallPictures
import com.echoledger.mobile.calls.CallScreenshots
import com.echoledger.mobile.calls.CallShot
import com.echoledger.mobile.calls.CallShotsStore
import com.echoledger.mobile.calls.ScreenUpload
import com.echoledger.mobile.calls.SystemScreenshots
import com.echoledger.mobile.core.SourceApp
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.LocalRecording
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoIconButton
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.formatClock
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.largeText
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import com.echoledger.mobile.util.AppClock
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.filter
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext

/** What the line under a call's actions says (MOM-03). */
internal enum class CallShotsLine {
    /** Nothing: no pictures, put away, or not a call. */
    None,

    /** "2 screenshots from this call · Add". */
    Found,

    /** "Took screenshots during this call? · Find them": asks for photo access, once. */
    Ask,

    /** "Took screenshots during this call? · Add screenshots": the photo picker, without photo access. */
    Pick
}

/**
 * Which line shows: the pictures found, once there are some; otherwise, on a call that has just ended, the question
 * that asks for photo access the first time (never again once asked), or the photo picker without it.
 */
internal fun callShotsLine(
    found: Int,
    access: SystemScreenshots.Access,
    canAsk: Boolean,
    asked: Boolean,
    put: Boolean,
    call: Boolean,
    recent: Boolean
): CallShotsLine = when {
    put -> CallShotsLine.None
    found > 0 -> CallShotsLine.Found
    !call || !recent || access == SystemScreenshots.Access.FULL -> CallShotsLine.None
    canAsk && !asked && access == SystemScreenshots.Access.NONE -> CallShotsLine.Ask
    else -> CallShotsLine.Pick
}

/**
 * The call's screenshots on its recording page: the line under the actions, Moments' Add screenshots, and [review], the
 * sheet that shows the pictures before any goes (drawn once, at the page's level).
 */
class CallShotsUi(val line: @Composable () -> Unit, val add: @Composable () -> Unit, val review: @Composable () -> Unit = {})

/**
 * Whether [item] is a call recorded on this phone ([deviceId], the phone's own): only then can the phone's screenshots be
 * of it. Never a voice note, an import (they come in as voice notes), or a recording made on another device. A call app
 * the person added comes in as "Other" and counts.
 */
internal fun recordedHere(item: LibraryItem, deviceId: String?): Boolean {
    val call = item.sourceApp != null && SourceApp.from(item.sourceApp) != SourceApp.VOICE_NOTE
    return call && deviceId != null && item.device?.id == deviceId
}

/**
 * The pictures of [item] (MOM-03) for its page: ours (the pill's 📷) and, with photo access, the phone's screenshots taken
 * during the call. Null for a recording that can take none: not the person's own, not a call recorded on this phone
 * ([here], [recordedHere]), or a plan without screen moments. Nothing goes before the person has seen it: Add shows the
 * pictures first, each ticked, and only the ticked ones go. [onAdded] reads the recording's screens again, so the added
 * ones show in Moments at their times.
 */
@Composable
internal fun rememberCallShots(
    item: LibraryItem,
    own: Boolean,
    here: Boolean,
    allowed: Boolean,
    onAdded: suspend () -> Unit
): CallShotsUi? {
    val start = CallScreenshots.epochMs(item.startedAt)
    if (!own || !here || !allowed || start == null) return null
    val context = LocalContext.current
    val toasts = LocalEchoToasts.current
    val scope = rememberCoroutineScope()
    val length = item.durationMs ?: 0L
    var access by remember(item.id) { mutableStateOf(SystemScreenshots.access(context)) }
    // Photo access given or taken away in Android's settings counts as soon as the page is back.
    LifecycleEventEffect(Lifecycle.Event.ON_RESUME) { access = SystemScreenshots.access(context) }
    var asked by remember(item.id) { mutableStateOf(CallShotsStore.asked(context)) }
    var put by remember(item.id) { mutableStateOf(CallShotsStore.dismissed(context, item.id)) }
    var found by remember(item.id) { mutableStateOf<List<CallShot>>(emptyList()) }
    var adding by remember(item.id) { mutableStateOf(false) }
    var round by remember(item.id) { mutableIntStateOf(0) }
    var looked by remember(item.id) { mutableStateOf(false) }
    var reviewing by remember(item.id) { mutableStateOf<List<CallShot>?>(null) }

    // Pictures picked while others are still going wait their turn; none is dropped.
    val waiting = remember(item.id) { mutableListOf<CallShot>() }
    // Those picked from the after-call notification go in the background: once they have, the page reads its screens
    // again and the line counts what is left.
    item.clientRef?.let { localId ->
        LaunchedEffect(localId) {
            WorkManager.getInstance(context).getWorkInfosForUniqueWorkFlow(AddScreenshotsWorker.workName(localId))
                .map { infos -> infos.any { it.state == WorkInfo.State.SUCCEEDED } }
                .distinctUntilChanged()
                .filter { it }
                .collect {
                    onAdded()
                    round++
                }
        }
    }
    LaunchedEffect(item.id, access, round) {
        found = withContext(Dispatchers.IO) {
            CallPictures.of(context, item.clientRef, start, length, CallShotsStore.added(context, item.id))
        }
        // Photo access just given and nothing from the call: said once, so the question does not seem ignored.
        if (looked && found.isEmpty()) toasts.show(context.getString(R.string.call_shots_none))
        looked = false
    }
    val words = context.resources
    fun send(shots: List<CallShot>) {
        if (shots.isEmpty()) return
        if (adding) {
            waiting += shots
            return
        }
        adding = true
        scope.launch {
            val api = (context.applicationContext as EchoLedgerApp).graph.api()
            val sent = if (api == null) {
                ScreenUpload.Result(emptyList(), shots.size)
            } else {
                withContext(Dispatchers.IO) { ScreenUpload.add(context, api, item.id, shots) }
            }
            adding = false
            if (sent.added.isNotEmpty()) onAdded()
            round++
            val next = waiting.toList()
            waiting.clear()
            send(next)
            toasts.show(
                when {
                    sent.notInPlan -> words.getString(R.string.call_shots_not_in_plan)
                    sent.added.isEmpty() -> words.getString(R.string.call_shots_failed)
                    else -> words.getQuantityString(R.plurals.call_shots_added, sent.added.size, sent.added.size)
                }
            )
        }
    }
    val pick = rememberLauncherForActivityResult(ActivityResultContracts.PickMultipleVisualMedia(MAX_PICKED)) { uris: List<Uri> ->
        scope.launch {
            val shots = withContext(Dispatchers.IO) {
                uris.map { uri ->
                    val taken = SystemScreenshots.takenAt(context, uri)
                    CallShot(uri, taken ?: start, CallScreenshots.place(start, length, taken))
                }
            }
            send(shots)
        }
    }
    val ask = rememberLauncherForActivityResult(ActivityResultContracts.RequestMultiplePermissions()) {
        CallShotsStore.markAsked(context)
        asked = true
        access = SystemScreenshots.access(context)
        looked = access != SystemScreenshots.Access.NONE
        round++
    }
    fun openPicker() = pick.launch(PickVisualMediaRequest(ActivityResultContracts.PickVisualMedia.ImageOnly))
    val canAsk = remember { SystemScreenshots.canAsk(context) }
    val recent = AppClock.millis() - (start + length) < RECENT_MS
    return CallShotsUi(
        line = {
            when (callShotsLine(found.size, access, canAsk, asked, put, call = here, recent)) {
                CallShotsLine.None -> Unit

                CallShotsLine.Found -> ShotsLine(
                    pluralStringResource(R.plurals.call_shots_found, found.size, found.size),
                    if (adding) stringResource(R.string.call_shots_adding) else stringResource(R.string.call_shots_add),
                    onAction = { if (!adding) reviewing = found },
                    onHide = {
                        CallShotsStore.dismiss(context, item.id)
                        put = true
                    }
                )

                CallShotsLine.Ask -> ShotsLine(
                    stringResource(R.string.call_shots_ask),
                    stringResource(R.string.call_shots_find),
                    onAction = { ask.launch(SystemScreenshots.permissions()) },
                    onHide = {
                        CallShotsStore.dismiss(context, item.id)
                        put = true
                    }
                )

                CallShotsLine.Pick -> ShotsLine(
                    stringResource(R.string.call_shots_ask),
                    stringResource(R.string.call_shots_add_screenshots),
                    onAction = ::openPicker,
                    onHide = {
                        CallShotsStore.dismiss(context, item.id)
                        put = true
                    }
                )
            }
        },
        add = {
            Row(
                Modifier.fillMaxWidth().padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8),
                horizontalArrangement = Arrangement.End
            ) {
                EchoButton(
                    stringResource(R.string.call_shots_add_screenshots),
                    // The pictures found are shown first; with none, the picker (what is picked there is the choice).
                    onClick = { if (found.isNotEmpty()) reviewing = found else openPicker() },
                    kind = EchoButtonKind.Secondary,
                    loading = adding
                )
            }
        },
        review = {
            reviewing?.let { shots ->
                CallShotsReview(
                    shots,
                    onAdd = { chosen ->
                        reviewing = null
                        send(chosen)
                    },
                    onDismiss = { reviewing = null }
                )
            }
        }
    )
}

/**
 * The after-call notification's Add (MOM-03): a screenshot taken during a call can be anything, so nothing
 * goes unseen. The app opens with the call's pictures in the review sheet, each ticked; Add N keeps only the ticked ones
 * for the call (sent once its recording is on the server, at once when it already is). Closing the sheet adds nothing.
 */
@Composable
internal fun CallShotsReviewFor(localId: String, onDone: () -> Unit) {
    val context = LocalContext.current
    val scope = rememberCoroutineScope()
    var found by remember(localId) { mutableStateOf<Pair<LocalRecording, List<CallShot>>?>(null) }
    var none by remember(localId) { mutableStateOf(false) }
    LaunchedEffect(localId) {
        val graph = (context.applicationContext as EchoLedgerApp).graph
        val call = withContext(Dispatchers.IO) {
            graph.recordings.get(localId)?.takeIf { it.isReadableHere(context) }
                ?.let { rec -> rec to AddScreenshotsWorker.pictures(context, rec) }
        }
        // Gone, somebody else's, or nothing left to add: the sheet says so rather than closing without a word.
        if (call == null || call.second.isEmpty()) none = true else found = call
    }
    if (none) {
        EchoBottomSheet(onDismiss = onDone, title = stringResource(R.string.call_shots_review_title)) {
            Text(
                stringResource(R.string.call_shots_none),
                style = EchoV2.type.body,
                color = EchoV2.colors.textSecondary,
                modifier = Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8)
            )
        }
        return
    }
    val (rec, shots) = found ?: return
    CallShotsReview(shots, onAdd = { chosen ->
        scope.launch {
            withContext(Dispatchers.IO) { AddScreenshotsWorker.want(context, rec, chosen) }
            onDone()
        }
    }, onDismiss = onDone)
}

/** The pictures about to go, before any does: each ticked, untick one to leave it out, then Add. */
@Composable
private fun CallShotsReview(shots: List<CallShot>, onAdd: (List<CallShot>) -> Unit, onDismiss: () -> Unit) {
    EchoBottomSheet(onDismiss = onDismiss, title = stringResource(R.string.call_shots_review_title)) {
        CallShotsReviewBody(shots, onAdd)
    }
}

/** The review sheet's body (also drawn on its own for pictures): the hint, the thumbnails three a row, and Add N. */
@Composable
internal fun CallShotsReviewBody(shots: List<CallShot>, onAdd: (List<CallShot>) -> Unit) {
    val c = EchoV2.colors
    // Kept when the screen is made again (rotation, dark mode, text size): a picture left out never comes back ticked.
    var left by rememberSaveable(shots) { mutableStateOf(emptySet<String>()) }
    val chosen = shots.filter { it.uri.toString() !in left }
    // The page's margin on both sides, as the sheet's title has: nothing runs to the screen's edge.
    Column(Modifier.fillMaxWidth().padding(horizontal = EchoTokens.Layout.pagePaddingMobile)) {
        Text(
            stringResource(R.string.call_shots_review_hint),
            style = EchoV2.type.meta,
            color = c.textSecondary,
            modifier = Modifier.padding(bottom = EchoTokens.Space.s12)
        )
        Column(
            Modifier.heightIn(max = REVIEW_MAX_HEIGHT).verticalScroll(rememberScrollState()),
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
        ) {
            shots.chunked(PER_ROW).forEach { row ->
                Row(horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
                    row.forEach { shot ->
                        val key = shot.uri.toString()
                        ShotThumb(
                            shot,
                            ticked = key !in left,
                            onToggle = { on -> left = if (on) left - key else left + key },
                            modifier = Modifier.weight(1f)
                        )
                    }
                    repeat(PER_ROW - row.size) { Spacer(Modifier.weight(1f)) }
                }
            }
        }
        EchoButton(
            pluralStringResource(R.plurals.call_shots_review_add, chosen.size, chosen.size),
            onClick = { onAdd(chosen) },
            enabled = chosen.isNotEmpty(),
            modifier = Modifier.fillMaxWidth().padding(top = EchoTokens.Space.s16)
        )
    }
}

/** One picture, small, with its tick; the whole picture toggles, and is read as "Screenshot at 0:12", ticked or not. */
@Composable
private fun ShotThumb(shot: CallShot, ticked: Boolean, onToggle: (Boolean) -> Unit, modifier: Modifier = Modifier) {
    val c = EchoV2.colors
    val context = LocalContext.current
    val picture by produceState<ImageBitmap?>(null, shot.uri) {
        value = withContext(Dispatchers.IO) { thumbnail(context, shot.uri) }
    }
    val said = stringResource(R.string.call_shots_review_at, formatClock(shot.offsetMs))
    val shape = RoundedCornerShape(EchoTokens.Radius.md)
    Box(
        modifier
            .aspectRatio(THUMB_RATIO)
            .clip(shape)
            .background(c.bgSubtle)
            .border(EchoTokens.Border.hairline, if (ticked) c.accent else c.borderDefault, shape)
            .toggleable(value = ticked, role = Role.Checkbox, onValueChange = onToggle)
            .semantics { contentDescription = said }
    ) {
        picture?.let {
            Image(
                it,
                contentDescription = null,
                contentScale = ContentScale.Crop,
                modifier = Modifier.matchParentSize(),
                alpha = if (ticked) 1f else UNTICKED_ALPHA
            )
        }
        Checkbox(
            checked = ticked,
            onCheckedChange = null,
            // An unticked box is filled too, so it shows on any picture, dark ones included.
            colors = CheckboxDefaults.colors(checkedColor = c.accent, uncheckedColor = c.borderStrong, checkmarkColor = c.textOnAccent)
                .copy(uncheckedBoxColor = c.bgCanvas),
            modifier = Modifier.align(Alignment.TopEnd)
        )
    }
}

/**
 * [uri] read small for its thumbnail: halved until no side is over twice [THUMB_SIDE], so a huge photo is never read whole;
 * null when it can't be read (gone, or no memory for it).
 */
private fun thumbnail(context: android.content.Context, uri: Uri): ImageBitmap? = runCatching {
    val bounds = BitmapFactory.Options().apply { inJustDecodeBounds = true }
    context.contentResolver.openInputStream(uri)?.use { BitmapFactory.decodeStream(it, null, bounds) }
    if (bounds.outWidth <= 0 || bounds.outHeight <= 0) return@runCatching null
    var sample = 1
    while (maxOf(bounds.outWidth, bounds.outHeight) / sample > THUMB_SIDE * 2) sample *= 2
    val options = BitmapFactory.Options().apply { inSampleSize = sample }
    context.contentResolver.openInputStream(uri)?.use { BitmapFactory.decodeStream(it, null, options) }?.asImageBitmap()
}.getOrNull()

/** Thumbnails a row in the review sheet, their shape (a phone screenshot's), and how faint one left out is. */
private const val PER_ROW = 3
private const val THUMB_RATIO = 0.6f
private const val UNTICKED_ALPHA = 0.4f

/** A thumbnail is read at most twice this many pixels a side. */
private const val THUMB_SIDE = 240

/** The thumbnails scroll within this height (two rows and part of a third, so more show there are more); Add stays below. */
private const val REVIEW_HEIGHT_STEPS = 6.5f
private val REVIEW_MAX_HEIGHT = EchoTokens.Space.s64 * REVIEW_HEIGHT_STEPS

/** The line: the pictures icon, the words, the one action and ×, on the soft fill; the action under the words at large text. */
@Composable
private fun ShotsLine(words: String, action: String, onAction: () -> Unit, onHide: () -> Unit) {
    val c = EchoV2.colors
    Surface(
        modifier = Modifier
            .fillMaxWidth()
            .padding(start = EchoTokens.Layout.pagePaddingMobile, end = EchoTokens.Layout.pagePaddingMobile, bottom = EchoTokens.Space.s8)
            .semantics { liveRegion = LiveRegionMode.Polite },
        shape = RoundedCornerShape(EchoTokens.Phone.cardRadius),
        color = c.bgSubtle,
        contentColor = c.textPrimary,
        border = BorderStroke(EchoTokens.Border.hairline, c.borderDefault)
    ) {
        val big = largeText()
        val s4 = EchoTokens.Space.s4
        val inside = Modifier.padding(start = EchoTokens.Space.s12, end = s4, top = s4, bottom = s4)
        Column(inside) {
            Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)) {
                Icon(EchoIcons.Screens, null, Modifier.size(EchoTokens.Icon.md), tint = c.textSecondary)
                Text(words, style = EchoV2.type.meta, modifier = Modifier.weight(1f).padding(vertical = EchoTokens.Space.s8))
                if (!big) EchoButton(action, onAction, kind = EchoButtonKind.Quiet)
                EchoIconButton(EchoIcons.Close, stringResource(R.string.call_shots_hide), onHide, tint = c.textSecondary)
            }
            if (big) {
                Box(Modifier.fillMaxWidth(), contentAlignment = Alignment.CenterEnd) {
                    EchoButton(action, onAction, kind = EchoButtonKind.Quiet)
                }
            }
        }
    }
}

/** At most this many pictures picked at once. */
private const val MAX_PICKED = 20

/** The question shows on a call that ended within this long: after a call, not on every old one. */
private const val RECENT_MS = 24L * 60 * 60 * 1000
