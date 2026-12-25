package com.echoledger.mobile.ui.v2.workspace

import android.content.res.Resources
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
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
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import com.echoledger.mobile.R
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.ShareLinkDto
import com.echoledger.mobile.ui.MainViewModel
import com.echoledger.mobile.ui.v2.components.EchoAvatar
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoDialog
import com.echoledger.mobile.ui.v2.components.EchoEmptyState
import com.echoledger.mobile.ui.v2.components.EchoErrorState
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoListRow
import com.echoledger.mobile.ui.v2.components.EchoSkeletonList
import com.echoledger.mobile.ui.v2.components.EchoTopBar
import com.echoledger.mobile.ui.v2.library.linkAudience
import com.echoledger.mobile.ui.v2.library.linkMeta
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.screenLocale
import kotlinx.coroutines.launch

/**
 * What a link shares, in the screen's words (as the desktop's My links): the recording's title, "Project: Acme" for a
 * project's, or "A recording" and "a project" when this phone doesn't have it.
 */
internal fun linkTitle(res: Resources, link: ShareLinkDto, library: List<LibraryItem>, projects: List<ClientDto>): String = when {
    link.sessionId != null ->
        library.firstOrNull { it.id == link.sessionId }?.title?.trim()?.takeIf { it.isNotEmpty() }
            ?: res.getString(R.string.v2_links_a_recording)

    link.clientId != null -> res.getString(
        R.string.v2_links_project,
        projects.firstOrNull { it.id == link.clientId }?.name ?: res.getString(R.string.v2_links_a_project)
    )

    else -> res.getString(R.string.v2_links_a_link)
}

/**
 * Shared › My links (as the desktop's): every link the person made, a recording's or a project's, newest first, with who
 * it lets in, its views, downloads and how long it works. A tap opens what it shares; Revoke asks first, as it ends the
 * link for everyone who has it.
 */
@Composable
fun V2MyLinksPage(vm: MainViewModel, onBack: () -> Unit, onOpenRecording: (String) -> Unit, onOpenProject: (String) -> Unit) {
    val res = LocalContext.current.resources
    val locale = screenLocale()
    val c = EchoV2.colors
    val scope = rememberCoroutineScope()
    val library by vm.library.collectAsState()
    val clients by vm.clients.collectAsState()
    val archivedClients by vm.archivedClients.collectAsState()
    var links by remember { mutableStateOf<List<ShareLinkDto>?>(null) }
    var failed by remember { mutableStateOf(false) }
    var reload by remember { mutableIntStateOf(0) }
    var revoking by remember { mutableStateOf<String?>(null) }
    LaunchedEffect(reload) {
        val answer = vm.myLinks()
        failed = answer == null
        if (answer != null) links = answer
    }
    revoking?.let { id ->
        EchoDialog(
            title = stringResource(R.string.v2_share_revoke_title),
            text = stringResource(R.string.v2_share_revoke_question),
            confirmLabel = stringResource(R.string.v2_share_revoke),
            onConfirm = {
                revoking = null
                scope.launch { if (vm.revokeShare(id)) reload++ }
            },
            dismissLabel = stringResource(R.string.v2_cancel),
            onDismiss = { revoking = null },
            destructive = true
        )
    }
    val title = stringResource(R.string.v2_links_title)
    Column(Modifier.fillMaxSize().background(c.bgCanvas)) {
        EchoTopBar(title, onBack = onBack)
        Column(Modifier.weight(1f).verticalScroll(rememberScrollState())) {
            val list = links
            when {
                // Could not be read: say so with Retry, never "No links yet".
                failed && list == null -> EchoErrorState(
                    stringResource(R.string.v2_fold_failed_title, title),
                    stringResource(R.string.v2_fold_failed_body),
                    actionLabel = stringResource(R.string.v2_fold_retry),
                    onAction = { reload++ }
                )

                list == null -> EchoSkeletonList(3, avatar = false)

                list.isEmpty() -> EchoEmptyState(
                    stringResource(R.string.v2_links_empty_title),
                    stringResource(R.string.v2_links_empty_body),
                    icon = EchoIcons.Link
                )

                else -> list.forEach { link ->
                    val name = linkTitle(res, link, library, clients + archivedClients)
                    val open: (() -> Unit)? = link.sessionId?.let { id -> { onOpenRecording(id) } }
                        ?: link.clientId?.let { id -> { onOpenProject(id) } }
                    EchoListRow(
                        title = name,
                        meta = linkAudience(res, link) + " · " + linkMeta(res, link, locale),
                        leading = {
                            EchoAvatar(icon = if (link.sessionId == null && link.clientId != null) EchoIcons.Folder else EchoIcons.Link)
                        },
                        trailing = if (link.revokedAt == null) {
                            {
                                val named = stringResource(R.string.v2_links_revoke_named, name)
                                EchoButton(
                                    stringResource(R.string.v2_share_revoke),
                                    { revoking = link.id },
                                    Modifier.semantics { contentDescription = named },
                                    kind = EchoButtonKind.Quiet
                                )
                            }
                        } else {
                            null
                        },
                        onClick = open
                    )
                }
            }
        }
    }
}
