package com.echoledger.mobile.ui.v2.workspace

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.defaultMinSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.produceState
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.LayoutDirection
import com.echoledger.mobile.R
import com.echoledger.mobile.account.AccountFormat
import com.echoledger.mobile.data.AccountDto
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.ui.MainViewModel
import com.echoledger.mobile.ui.v2.components.EchoAvatar
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoErrorState
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoPersonAvatar
import com.echoledger.mobile.ui.v2.components.EchoSectionHeader
import com.echoledger.mobile.ui.v2.components.EchoSkeletonList
import com.echoledger.mobile.ui.v2.components.LocalPageMargin
import com.echoledger.mobile.ui.v2.library.linkAudience
import com.echoledger.mobile.ui.v2.library.linkMeta
import com.echoledger.mobile.ui.v2.shell.initialsOf
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.screenLocale
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/**
 * A project's Members (UX-09, the desktop's MembersTab): who can open it. A project is private to the person who made
 * it (docs/API.md "Workspaces, roles and privacy") until it is shared, so its members are you; the teammates it was sent
 * to (read-only and kept current, until you stop sharing), and for a folder those the projects it sits in were sent
 * to, as a send holds its folders; and whoever its open share links let in, and those of the projects it sits in (the
 * server counts them since 2.0.0-bp, as the web's Members tab does). Its links are listed with their views.
 * Share opens the share sheet, Send to a teammate… the send sheet.
 */
@Composable
fun MembersTab(vm: MainViewModel, project: ClientDto, within: List<ClientDto>, onShare: () -> Unit, onSend: () -> Unit) {
    var members by remember(project.id) { mutableStateOf<ProjectMembers?>(null) }
    var failed by remember(project.id) { mutableStateOf(false) }
    var attempt by remember { mutableIntStateOf(0) }
    // `parents` stands for `within`: read again when the projects it sits in change.
    val parents = within.joinToString("|") { "${it.id}:${it.name}" }
    LaunchedEffect(project.id, parents, attempt) {
        failed = false
        val read = vm.projectMembers(project.id, within)
        if (read == null) failed = true else members = read
    }
    val me by produceState<AccountDto?>(null) { value = vm.accountQuietly() }
    MembersContent(project.name, members, failed, me?.name, me?.email ?: vm.settings.value.account?.email, { attempt++ }, onShare, onSend)
}

/** Members without the view model (tests and screenshots): [members] null while they load. */
@OptIn(ExperimentalLayoutApi::class)
@Composable
fun MembersContent(
    projectName: String,
    members: ProjectMembers?,
    failed: Boolean,
    myName: String?,
    myEmail: String?,
    onRetry: () -> Unit,
    onShare: () -> Unit,
    onSend: () -> Unit
) {
    val c = EchoV2.colors
    val res = LocalContext.current.resources
    val locale = screenLocale()
    val rtl = LocalLayoutDirection.current == LayoutDirection.Rtl
    // A name or an email inside the app's own words keeps its own direction in a right-to-left line.
    val own = { value: String -> if (rtl) AccountFormat.isolate(value) else value }
    if (members == null) {
        if (failed) {
            EchoErrorState(
                stringResource(R.string.v2_ws_mem_failed),
                stringResource(R.string.v2_ws_failed_body),
                actionLabel = stringResource(R.string.v2_ws_try_again),
                onAction = onRetry
            )
        } else {
            EchoSkeletonList(2)
        }
        return
    }
    val links = members.links
    val open = Members.open(links.orEmpty())
    val people = remember(members) { members.rows ?: Members.rows(open, members.sent) }
    val anyone = Members.anyone(open)
    val shared = people.isNotEmpty() || open.isNotEmpty()
    val separator = stringResource(R.string.v2_ws_mem_ways_sep)
    val sent = stringResource(R.string.v2_ws_mem_sent)
    val byLink = stringResource(R.string.v2_ws_mem_link)
    Column {
        EchoSectionHeader(stringResource(R.string.v2_ws_mem_title))
        val me = myName?.takeIf { it.isNotBlank() } ?: myEmail?.takeIf { it.isNotBlank() }
        MemberLine(
            title = me?.let { stringResource(R.string.v2_ws_mem_you_named, own(it)) } ?: stringResource(R.string.v2_ws_mem_you),
            meta = stringResource(R.string.v2_ws_mem_created),
            leading = { EchoPersonAvatar(initialsOf(me)) }
        )
        people.forEach { person ->
            val ways = person.ways.map { way ->
                when (way) {
                    MemberWay.Sent -> sent
                    MemberWay.Link -> byLink
                    is MemberWay.SentWith -> stringResource(R.string.v2_ws_mem_sent_with, own(way.name))
                    is MemberWay.LinkOf -> stringResource(R.string.v2_ws_mem_link_of, own(way.name))
                }
            }.joinToString(separator)
            MemberLine(
                title = person.who,
                meta = person.email?.let { "${own(it)} · $ways" } ?: ways,
                leading = { EchoPersonAvatar(initialsOf(person.who.takeIf { person.email != null || '@' !in it })) }
            )
        }
        if (anyone.isNotEmpty()) {
            val of = anyone.first().project?.name
            MemberLine(
                title = linkAudience(res, anyone.first()),
                meta = of?.let { stringResource(R.string.v2_ws_mem_link_of, own(it)) } ?: byLink,
                leading = { EchoAvatar(icon = EchoIcons.Link) }
            )
        }
        Text(
            when {
                links == null && members.sent.isEmpty() -> stringResource(R.string.v2_ws_mem_legacy)
                shared -> stringResource(R.string.v2_ws_mem_shared_note, own(projectName))
                else -> stringResource(R.string.v2_ws_mem_private_note, own(projectName))
            },
            style = EchoV2.type.meta,
            color = c.textSecondary,
            modifier = Modifier.padding(horizontal = LocalPageMargin.current, vertical = EchoTokens.Space.s8)
        )
        if (open.isNotEmpty()) {
            EchoSectionHeader(stringResource(R.string.v2_ws_mem_links))
            open.forEach { link ->
                // A link of a project it sits in says whose it is, as on the web.
                val whose = link.project?.name?.let { stringResource(R.string.v2_ws_mem_a_link_of, own(it)) }
                MemberLine(
                    title = linkAudience(res, link),
                    meta = listOfNotNull(whose, linkMeta(res, link, locale)).joinToString(" · "),
                    leading = { EchoAvatar(icon = EchoIcons.Link) }
                )
            }
        }
        // A server without a project's links has nothing to share it with yet.
        if (links != null) {
            FlowRow(
                Modifier.fillMaxWidth().padding(horizontal = LocalPageMargin.current, vertical = EchoTokens.Space.s8),
                horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8),
                verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
            ) {
                EchoButton(stringResource(R.string.v2_ws_share), onShare, kind = EchoButtonKind.Secondary, icon = EchoIcons.Share)
                // One label for Send, here and in the project menu, with its own icon (not Share's).
                EchoButton(stringResource(R.string.v2_ws_m_send), onSend, kind = EchoButtonKind.Secondary, icon = EchoIcons.Send)
            }
        }
    }
}

/**
 * One person or link: who, then why on as many lines as it takes (a list row's meta is one line, and "Sent to them ·
 * can open it until you stop sharing" is the point of the row). Read as one item; nothing to tap.
 */
@Composable
private fun MemberLine(title: String, meta: String, leading: @Composable () -> Unit) {
    val type = EchoV2.type
    Row(
        Modifier
            .fillMaxWidth()
            .defaultMinSize(minHeight = EchoTokens.Layout.rowMobile)
            .semantics(mergeDescendants = true) {}
            .padding(horizontal = LocalPageMargin.current, vertical = EchoTokens.Space.s8),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s16)
    ) {
        leading()
        Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s2)) {
            Text(title, style = type.content(title, type.bodyStrong), color = EchoV2.colors.textPrimary)
            Text(meta, style = type.content(meta, type.meta), color = EchoV2.colors.textSecondary)
        }
    }
}
