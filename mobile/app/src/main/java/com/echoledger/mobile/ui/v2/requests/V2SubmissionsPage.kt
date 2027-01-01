package com.echoledger.mobile.ui.v2.requests

import android.content.res.Resources
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.stringResource
import com.echoledger.mobile.R
import com.echoledger.mobile.data.SubmissionCounts
import com.echoledger.mobile.data.SubmissionDto
import com.echoledger.mobile.ui.MainViewModel
import com.echoledger.mobile.ui.formatWhen
import com.echoledger.mobile.ui.v2.components.EchoAvatar
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoEmptyState
import com.echoledger.mobile.ui.v2.components.EchoErrorState
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoListRow
import com.echoledger.mobile.ui.v2.components.EchoSkeletonList
import com.echoledger.mobile.ui.v2.components.EchoTopBar
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import com.echoledger.mobile.util.AppClock
import kotlinx.coroutines.launch

/**
 * The submissions through request links (contract 2.0.0-cc, flag request_messages), newest first, 30 at a time with
 * Show more: a project's ([clientId]), or those with no project (null: the Library's Submissions). Each row is who sent
 * it, the link, what came and when; a tap opens the submission.
 */
@Composable
fun V2SubmissionsPage(vm: MainViewModel, clientId: String?, onBack: () -> Unit, onOpen: (String) -> Unit) {
    val c = EchoV2.colors
    val res = LocalContext.current.resources
    val scope = rememberCoroutineScope()
    var rows by remember(clientId) { mutableStateOf<List<SubmissionDto>?>(null) }
    var next by remember(clientId) { mutableStateOf<String?>(null) }
    var failed by remember(clientId) { mutableStateOf(false) }
    var loadingMore by remember { mutableStateOf(false) }
    var reload by remember { mutableIntStateOf(0) }
    val filter = clientId ?: NO_PROJECT
    LaunchedEffect(clientId, reload) {
        failed = false
        val page = vm.submissions(filter)
        if (page == null) {
            failed = rows == null
        } else {
            rows = page.data
            next = page.nextCursor
        }
    }
    Column(Modifier.fillMaxSize().background(c.bgCanvas)) {
        EchoTopBar(stringResource(R.string.v2_sub_list_title), onBack = onBack)
        val list = rows
        when {
            list == null && failed -> EchoErrorState(
                stringResource(R.string.v2_fold_failed_title, stringResource(R.string.v2_sub_list_title)),
                stringResource(R.string.v2_fold_failed_body),
                actionLabel = stringResource(R.string.v2_fold_retry),
                onAction = { reload++ }
            )

            list == null -> EchoSkeletonList(4, avatar = true)

            list.isEmpty() -> EchoEmptyState(
                stringResource(R.string.v2_sub_list_empty_title),
                stringResource(if (clientId == null) R.string.v2_sub_list_empty_body else R.string.v2_sub_list_empty_project),
                icon = EchoIcons.RequestFiles
            )

            else -> LazyColumn(Modifier.weight(1f)) {
                items(list, key = { it.id }) { sub ->
                    EchoListRow(
                        title = senderOf(res, sub),
                        meta = listOfNotNull(
                            sub.requestLinkTitle,
                            partsSummary(res, sub.counts),
                            formatWhen(sub.createdAt).ifBlank { null }
                        ).joinToString(" · "),
                        leading = { EchoAvatar(icon = EchoIcons.RequestFiles) },
                        divider = true,
                        metaWhole = AppClock.ofAnotherYear(sub.createdAt),
                        onClick = { onOpen(sub.id) }
                    )
                }
                next?.let { cursor ->
                    item(key = "more") {
                        EchoButton(
                            stringResource(R.string.v2_sub_more),
                            onClick = {
                                loadingMore = true
                                scope.launch {
                                    vm.submissions(filter, cursor)?.let { page ->
                                        rows = (rows.orEmpty() + page.data).distinctBy { it.id }
                                        next = page.nextCursor
                                    }
                                    loadingMore = false
                                }
                            },
                            kind = EchoButtonKind.Quiet,
                            loading = loadingMore,
                            modifier = Modifier.fillMaxWidth().padding(EchoTokens.Space.s12)
                        )
                    }
                }
            }
        }
    }
}

/** The sender's name, else their email, else "Someone": a stranger's words, shown as plain text ([plainSender]). */
internal fun senderOf(res: Resources, sub: SubmissionDto): String =
    plainSender(sub.sender.name).ifEmpty { plainSender(sub.sender.email) }.ifEmpty { res.getString(R.string.v2_sub_someone) }

/**
 * A stranger's typed name or email without the marks that would turn it round or hide part of it: the bidi embeddings,
 * overrides and isolates (U+202A–U+202E, U+2066–U+2069) and control characters, so "Ahmed\u202Egnp.exe" can't pass
 * for "Ahmedexe.png". The server keeps the name as typed.
 */
internal fun plainSender(text: String?): String =
    text.orEmpty().filterNot { it in '\u202A'..'\u202E' || it in '\u2066'..'\u2069' || it.isISOControl() }.trim()

/** What came, by kind ("1 voice note, 2 files"); the message alone says Message. */
internal fun partsSummary(res: Resources, counts: SubmissionCounts): String = listOfNotNull(
    counts.voiceNotes.takeIf { it > 0 }?.let { res.getQuantityString(R.plurals.v2_sub_n_voice, it, it) },
    counts.recordings.takeIf { it > 0 }?.let { res.getQuantityString(R.plurals.v2_sub_n_recordings, it, it) },
    counts.screenshots.takeIf { it > 0 }?.let { res.getQuantityString(R.plurals.v2_sub_n_screenshots, it, it) },
    counts.files.takeIf { it > 0 }?.let { res.getQuantityString(R.plurals.v2_sub_n_files, it, it) }
).joinToString(", ").ifBlank { res.getString(R.string.v2_sub_kind_message) }

/** `client_id=none`: the submissions with no project. */
private const val NO_PROJECT = "none"
