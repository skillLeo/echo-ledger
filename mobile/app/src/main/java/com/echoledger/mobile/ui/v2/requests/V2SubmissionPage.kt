package com.echoledger.mobile.ui.v2.requests

import android.content.ClipData
import android.content.ClipboardManager
import android.content.Context
import android.text.format.Formatter
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.style.TextDirection
import androidx.compose.ui.unit.dp
import androidx.lifecycle.viewModelScope
import com.echoledger.mobile.R
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.data.SubmissionDto
import com.echoledger.mobile.data.SubmissionPartDto
import com.echoledger.mobile.ui.MainViewModel
import com.echoledger.mobile.ui.ProjectTree
import com.echoledger.mobile.ui.formatWhen
import com.echoledger.mobile.ui.shareFile
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoCard
import com.echoledger.mobile.ui.v2.components.EchoDialog
import com.echoledger.mobile.ui.v2.components.EchoErrorState
import com.echoledger.mobile.ui.v2.components.EchoIconButton
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoListRow
import com.echoledger.mobile.ui.v2.components.EchoSectionHeader
import com.echoledger.mobile.ui.v2.components.EchoSettingRow
import com.echoledger.mobile.ui.v2.components.EchoSkeletonList
import com.echoledger.mobile.ui.v2.components.EchoTopBar
import com.echoledger.mobile.ui.v2.library.MoveSheet
import com.echoledger.mobile.ui.v2.library.SelectionAction
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import kotlinx.coroutines.launch

/** What the page is moving: the whole submission, or one of its parts. */
private sealed interface Moving {
    data object All : Moving
    data class Part(val part: SubmissionPartDto) : Moving
}

/**
 * One submission through a request link (contract 2.0.0-cc, flag request_messages): who sent it and when, the message
 * (the server's cleaned HTML, drawn by [MessageView], never as a web page), and each part where it is now. Voice notes
 * and recordings open as recordings; a part can move or go to Trash (7 days, with Undo); the whole submission can be
 * copied, shared as one ZIP, moved or deleted.
 */
@Composable
fun V2SubmissionPage(vm: MainViewModel, submissionId: String, onBack: () -> Unit, onOpenRecording: (String) -> Unit) {
    val context = LocalContext.current
    val c = EchoV2.colors
    val scope = rememberCoroutineScope()
    val toasts = LocalEchoToasts.current
    val clients by vm.clients.collectAsState()
    val archivedClients by vm.archivedClients.collectAsState()
    val projects = remember(clients) { ProjectTree.flatten(clients).map { it.first } }
    val allProjects = remember(clients, archivedClients) { clients + archivedClients }
    var sub by remember(submissionId) { mutableStateOf<SubmissionDto?>(null) }
    var failed by remember(submissionId) { mutableStateOf(false) }
    var reload by remember { mutableIntStateOf(0) }
    var moving by remember { mutableStateOf<Moving?>(null) }
    var partMenu by remember { mutableStateOf<SubmissionPartDto?>(null) }
    var deleting by remember { mutableStateOf(false) }
    var zipping by remember { mutableStateOf(false) }
    LaunchedEffect(submissionId, reload) {
        failed = false
        val got = vm.submission(submissionId)
        if (got == null) failed = sub == null else sub = got
    }

    val copied = stringResource(R.string.v2_sub_copied)
    val moved = stringResource(R.string.v2_sub_moved)
    val deleted = stringResource(R.string.v2_sub_deleted)
    val partGone = stringResource(R.string.v2_sub_part_removed)
    val partBack = stringResource(R.string.v2_sub_part_restored)
    val undo = stringResource(R.string.v2_undo)
    val zipTitle = stringResource(R.string.v2_sub_share_zip)

    fun restore(part: SubmissionPartDto) = scope.launch {
        vm.restoreSubmissionPart(submissionId, part.id)?.let {
            sub = it
            toasts.show(partBack)
        }
    }

    fun remove(part: SubmissionPartDto) = scope.launch {
        val after = vm.removeSubmissionPart(submissionId, part.id) ?: return@launch
        sub = after
        toasts.showUndo(partGone, undo) { restore(part) }
    }

    fun moveTo(what: Moving, clientId: String?) = scope.launch {
        val parts = (what as? Moving.Part)?.let { listOf(it.part.id) }
        vm.moveSubmission(submissionId, clientId, parts)?.let {
            sub = it
            toasts.show(moved)
        }
    }

    val pad = Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile)
    val shown = sub
    Column(Modifier.fillMaxSize().background(c.bgCanvas)) {
        EchoTopBar(shown?.let { senderName(it) } ?: stringResource(R.string.v2_sub_title), onBack = onBack) {
            if (shown != null) {
                EchoIconButton(EchoIcons.Share, zipTitle, {
                    if (!zipping) {
                        zipping = true
                        scope.launch {
                            vm.submissionZip(submissionId)?.let { shareFile(context, it, zipTitle) }
                            zipping = false
                        }
                    }
                }, modifier = Modifier.testTag(SUBMISSION_ZIP_TAG))
                EchoIconButton(EchoIcons.Move, stringResource(R.string.v2_sub_move), { moving = Moving.All })
                EchoIconButton(EchoIcons.Delete, stringResource(R.string.v2_sub_delete), { deleting = true })
            }
        }
        when {
            shown == null && failed -> EchoErrorState(
                stringResource(R.string.v2_fold_failed_title, stringResource(R.string.v2_sub_title)),
                stringResource(R.string.v2_fold_failed_body),
                actionLabel = stringResource(R.string.v2_fold_retry),
                onAction = { reload++ }
            )

            shown == null -> EchoSkeletonList(3, avatar = false)

            else -> Column(
                Modifier.weight(1f).verticalScroll(rememberScrollState()),
                verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
            ) {
                SubmissionHeader(shown, allProjects, pad)
                EchoCard(pad) {
                    Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)) {
                        when {
                            shown.messageHtml.isNotBlank() -> MessageView(shown.messageHtml)

                            shown.messageText.isNotBlank() -> Text(
                                shown.messageText,
                                style = EchoV2.type.content(shown.messageText, EchoV2.type.body),
                                color = c.textPrimary
                            )

                            else -> Text(stringResource(R.string.v2_sub_no_message), style = EchoV2.type.body, color = c.textSecondary)
                        }
                        if (shown.messageText.isNotBlank()) {
                            EchoButton(stringResource(R.string.v2_sub_copy), {
                                copyMessage(context, shown)
                                scope.launch { toasts.show(copied) }
                            }, kind = EchoButtonKind.Secondary, icon = EchoIcons.Copy)
                        }
                    }
                }
                val parts = shown.parts.filter { it.kind != "message" }
                if (parts.isNotEmpty()) {
                    EchoSectionHeader(stringResource(R.string.v2_sub_parts))
                    parts.forEach { part ->
                        PartRow(part, allProjects, onOpen = {
                            part.sessionId?.takeIf { part.recording && part.removedAt == null }?.let(onOpenRecording)
                        }, onMenu = { partMenu = part })
                    }
                }
            }
        }
    }

    partMenu?.let { part ->
        EchoBottomSheet(onDismiss = { partMenu = null }, title = partName(part)) {
            if (part.removedAt == null) {
                EchoSettingRow(stringResource(R.string.v2_sub_move), icon = EchoIcons.Move, onClick = {
                    partMenu = null
                    moving = Moving.Part(part)
                })
                EchoSettingRow(stringResource(R.string.v2_act_move_to_trash), icon = EchoIcons.Delete, onClick = {
                    partMenu = null
                    remove(part)
                })
            } else {
                EchoSettingRow(stringResource(R.string.v2_restore), icon = EchoIcons.Restore, onClick = {
                    partMenu = null
                    restore(part)
                })
            }
        }
    }

    moving?.let { what ->
        MoveSheet(projects, onDismiss = { moving = null }) { action ->
            moving = null
            when (action) {
                is SelectionAction.Move -> moveTo(what, action.clientId)
                is SelectionAction.NewProject -> scope.launch { vm.createClient(action.name)?.let { moveTo(what, it.id) } }
                else -> Unit
            }
        }
    }

    if (deleting) {
        EchoDialog(
            title = stringResource(R.string.v2_sub_delete_title),
            text = stringResource(R.string.v2_sub_delete_body),
            confirmLabel = stringResource(R.string.v2_delete),
            onConfirm = {
                deleting = false
                scope.launch {
                    if (vm.deleteSubmission(submissionId)) {
                        // The page goes at once; its toast lives on in the shell's host, on the view model's scope.
                        vm.viewModelScope.launch { toasts.show(deleted) }
                        onBack()
                    }
                }
            },
            dismissLabel = stringResource(R.string.v2_cancel),
            onDismiss = { deleting = false },
            destructive = true
        )
    }
}

@Composable
private fun SubmissionHeader(sub: SubmissionDto, projects: List<ClientDto>, pad: Modifier) {
    val c = EchoV2.colors
    Column(pad, verticalArrangement = Arrangement.spacedBy(2.dp)) {
        // An email reads left to right in every language; it is a stranger's words.
        sub.sender.email?.takeIf { sub.sender.name != null }?.let {
            Text(it, style = EchoV2.type.meta.copy(textDirection = TextDirection.Ltr), color = c.textSecondary)
        }
        val where = sub.clientId?.let { id -> projects.firstOrNull { it.id == id }?.name } ?: stringResource(R.string.v2_fold_inbox)
        val line = listOfNotNull(sub.requestLinkTitle, formatWhen(sub.createdAt).ifBlank { null }, where).joinToString(" · ")
        Text(line, style = EchoV2.type.content(line, EchoV2.type.meta), color = c.textSecondary)
    }
}

@Composable
private fun PartRow(part: SubmissionPartDto, projects: List<ClientDto>, onOpen: () -> Unit, onMenu: () -> Unit) {
    val context = LocalContext.current
    val name = partName(part)
    val where = when {
        part.removedAt != null -> stringResource(R.string.v2_sub_in_trash)
        part.clientId != null -> projects.firstOrNull { it.id == part.clientId }?.name ?: stringResource(R.string.v2_sub_with_it)
        part.recording -> stringResource(R.string.v2_fold_inbox)
        else -> stringResource(R.string.v2_sub_with_it)
    }
    val size = part.sizeBytes?.let { Formatter.formatShortFileSize(context, it) }
    val meta = listOfNotNull(stringResource(kindWords(part.kind)), size, where).joinToString(" · ")
    EchoListRow(
        title = name,
        meta = meta,
        leading = {
            androidx.compose.material3.Icon(
                kindIcon(part.kind),
                contentDescription = null,
                tint = if (part.removedAt == null) EchoV2.colors.textSecondary else EchoV2.colors.textDisabled
            )
        },
        trailing = {
            EchoIconButton(EchoIcons.More, stringResource(R.string.v2_sub_part_menu, name), onMenu)
        },
        divider = true,
        modifier = Modifier.testTag(SUBMISSION_PART_TAG + part.id),
        onClick = if (part.recording && part.sessionId != null && part.removedAt == null) onOpen else null
    )
}

@Composable
private fun senderName(sub: SubmissionDto): String =
    sub.sender.name?.takeIf { it.isNotBlank() } ?: sub.sender.email?.takeIf { it.isNotBlank() } ?: stringResource(R.string.v2_sub_someone)

@Composable
private fun partName(part: SubmissionPartDto): String = part.name?.takeIf { it.isNotBlank() } ?: stringResource(kindWords(part.kind))

private fun kindWords(kind: String): Int = when (kind) {
    "voice_note" -> R.string.v2_sub_kind_voice
    "recording" -> R.string.v2_sub_kind_recording
    "screenshot" -> R.string.v2_sub_kind_screenshot
    "message" -> R.string.v2_sub_kind_message
    else -> R.string.v2_sub_kind_file
}

private fun kindIcon(kind: String) = when (kind) {
    "voice_note" -> EchoIcons.Mic
    "recording" -> EchoIcons.AudioOnly
    "screenshot" -> EchoIcons.Screens
    else -> EchoIcons.Transcribe
}

/** The plain-text copy, which the server keeps beside the HTML; nothing of the HTML goes to the clipboard. */
private fun copyMessage(context: Context, sub: SubmissionDto) {
    context.getSystemService(ClipboardManager::class.java)?.setPrimaryClip(ClipData.newPlainText("message", sub.messageText))
}

internal const val SUBMISSION_ZIP_TAG = "submission-zip"
internal const val SUBMISSION_PART_TAG = "submission-part-"
