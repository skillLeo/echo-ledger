package com.echoledger.mobile.ui.v2.assistant

import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.IntrinsicSize
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.selection.selectable
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Icon
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.CustomAccessibilityAction
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.customActions
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import com.echoledger.mobile.R
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoCard
import com.echoledger.mobile.ui.v2.components.EchoDialog
import com.echoledger.mobile.ui.v2.components.EchoGroupCard
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoListRow
import com.echoledger.mobile.ui.v2.components.EchoSectionHeader
import com.echoledger.mobile.ui.v2.components.EchoSkeletonList
import com.echoledger.mobile.ui.v2.components.EchoStatus
import com.echoledger.mobile.ui.v2.components.EchoStatusKind
import com.echoledger.mobile.ui.v2.components.EchoSwitch
import com.echoledger.mobile.ui.v2.library.MenuRow
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.screenLocale
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import com.echoledger.mobile.util.AppClock

/** What the hub shows (the host fills it; the screenshots give their own). */
data class HubUi(
    /** The kind chosen last time (none the first time). */
    val chosen: CallKind? = null,
    /** "Free" on Practice, on the Free plan only. */
    val free: Boolean = false,
    /** How it works was put away. */
    val howSeen: Boolean = true,
    /** "On a call · 2:15" while a call records with no assistant on it; null otherwise. */
    val onCall: String? = null,
    val helping: Boolean = false,
    /** Coming up and Past sessions; null while they load. */
    val comingUp: List<Prep>? = null,
    val past: List<Prep>? = null,
    val failed: Boolean = false,
    /** Why the last step didn't happen, in words. */
    val problem: String? = null,
    /** Another session runs: End it and start here. */
    val busy: Boolean = false,
    /** The prep a Start is under way for. */
    val starting: String? = null,
    /** "Help on every call automatically"; null until the phone's settings are read. */
    val everyCall: Boolean? = null,
    /** The plan has Call Assistant on calls (false: no live minutes, so no On every call); null until it is read. */
    val liveInPlan: Boolean? = null,
    /** The prep a Delete is under way for. */
    val deleting: String? = null,
    /** Something records (Check my setup waits: it needs the microphone to itself). */
    val recording: Boolean = false
)

/** What the hub's taps do. */
interface HubActions {
    fun choose(kind: CallKind)
    fun open(prep: Prep)
    fun start(prep: Prep)
    fun helpNow(endOther: Boolean = false)
    fun howSeen(practice: Boolean)
    fun retry()

    /** "Help on every call automatically" turned on or off. */
    fun everyCall(on: Boolean) {}

    /** Coming up's Delete, once the person said so. */
    fun delete(prep: Prep) {}

    /** Check my setup (V23-27): its page over the tab. */
    fun checkSetup() {}
}

/**
 * Call Assistant on the Assistant tab (V23-24, the desktop's V23-22 hub, CA-B1): its line; during a call with no
 * assistant on it, "On a call · 2:15 [Get help on this call]"; how it works on the first visit; three equal choices
 * (Job interview, Client or boss meeting, Practice), "Free" on Practice only on the Free plan; More types; Coming up
 * and Past sessions. A choice opens its Get ready with one tap. Drawn inside the tab's list, above Tools.
 */
@Composable
fun AssistantHub(ui: HubUi, actions: HubActions, modifier: Modifier = Modifier) {
    val c = EchoV2.colors
    val margin = EchoTokens.Layout.pagePaddingMobile
    Column(modifier.fillMaxWidth().testTag(HUB_TAG)) {
        Text(
            stringResource(R.string.ca_hub_line),
            style = EchoV2.type.body,
            color = c.textSecondary,
            modifier = Modifier.padding(horizontal = margin).padding(bottom = EchoTokens.Space.s12)
        )
        ui.onCall?.let { line -> OnCallCard(line, ui.helping, ui.busy, actions) }
        if (!ui.howSeen) {
            HowItWorks(onOk = { actions.howSeen(false) }, onPractice = { actions.howSeen(true) }, onCheck = actions::checkSetup)
        }
        Choices(ui.chosen, ui.free, actions::choose)
        MoreTypes(actions::choose)
        ui.problem?.let { Problem(it, Modifier.padding(horizontal = margin, vertical = EchoTokens.Space.s8)) }
        // A Coming up row's long press opens its menu (Delete), as the list rows' does; Delete asks first. The row each
        // is for is kept by its id, so a turn of the phone keeps the menu or the question.
        var menuFor by rememberSaveable { mutableStateOf<String?>(null) }
        var asking by rememberSaveable { mutableStateOf<String?>(null) }
        Sessions(
            title = stringResource(R.string.ca_coming_up),
            rows = ui.comingUp,
            failed = ui.failed,
            starting = ui.starting,
            onOpen = actions::open,
            onStart = actions::start,
            onRetry = actions::retry,
            onMenu = { menuFor = it.id },
            onDelete = { asking = it.id },
            deleting = ui.deleting
        )
        ui.comingUp?.firstOrNull { it.id == menuFor }?.let { p ->
            EchoBottomSheet(onDismiss = { menuFor = null }, title = rowTitle(p)) {
                MenuRow(EchoIcons.Delete, stringResource(R.string.ca_delete), {
                    menuFor = null
                    asking = p.id
                }, danger = true)
            }
        }
        ui.comingUp?.firstOrNull { it.id == asking }?.let { p ->
            EchoDialog(
                title = stringResource(R.string.ca_delete_session_title),
                text = stringResource(R.string.ca_delete_session_body),
                confirmLabel = stringResource(R.string.ca_delete),
                onConfirm = {
                    asking = null
                    actions.delete(p)
                },
                dismissLabel = stringResource(R.string.ca_cancel),
                onDismiss = { asking = null },
                destructive = true,
                confirmModifier = Modifier.testTag(DELETE_CONFIRM_TAG)
            )
        }
        Sessions(
            title = stringResource(R.string.ca_past),
            rows = ui.past,
            // One failure line is enough: Coming up says it.
            failed = false,
            starting = null,
            onOpen = actions::open,
            onStart = null,
            onRetry = actions::retry
        )
        // Not offered on a plan with no Call Assistant minutes on calls (it could never start), but kept while it is on,
        // so it can be turned off.
        ui.everyCall?.takeIf { on -> on || ui.liveInPlan != false }?.let { on -> EveryCallSwitch(on, actions::everyCall) }
        // Your setup (V23-27): Check my setup, about 20 seconds before a call.
        YourSetup(ui.recording, actions::checkSetup)
    }
}

/** On every call: "Help on every call automatically", and what it does (as the desktop's hub). */
@Composable
private fun EveryCallSwitch(on: Boolean, onChange: (Boolean) -> Unit) {
    EchoSectionHeader(stringResource(R.string.ca_every_call_title))
    EchoGroupCard(radius = EchoTokens.Phone.cardRadius) {
        EchoSwitch(
            checked = on,
            onCheckedChange = onChange,
            label = stringResource(R.string.ca_every_call),
            modifier = Modifier.testTag(EVERY_CALL_TAG),
            supporting = stringResource(R.string.ca_every_call_hint)
        )
    }
}

/** "On a call · WhatsApp · 2:15" and Get help on this call (a session elsewhere: End it and start here). */
@Composable
private fun OnCallCard(line: String, helping: Boolean, busy: Boolean, actions: HubActions) {
    val c = EchoV2.colors
    EchoCard(
        Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile).padding(bottom = EchoTokens.Space.s12).testTag(ON_CALL_TAG)
    ) {
        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
            Icon(EchoIcons.PhoneCall, null, Modifier.size(EchoTokens.Icon.md), tint = c.record)
            Text(line, style = EchoV2.type.bodyStrong, color = c.textPrimary)
        }
        if (busy) {
            Text(stringResource(R.string.v2_assist_start_busy), style = EchoV2.type.meta, color = c.textSecondary)
            EchoButton(
                stringResource(R.string.v2_assist_start_end_other),
                { actions.helpNow(endOther = true) },
                Modifier.fillMaxWidth(),
                loading = helping,
                loadingText = stringResource(R.string.ca_starting)
            )
        } else {
            EchoButton(
                stringResource(R.string.ca_help_on_call),
                { actions.helpNow() },
                Modifier.fillMaxWidth(),
                icon = EchoIcons.Assist,
                loading = helping,
                loadingText = stringResource(R.string.ca_starting)
            )
        }
    }
}

/** How it works, on the first visit: three steps, OK, Try a practice first, and Check my setup (V23-27). */
@Composable
private fun HowItWorks(onOk: () -> Unit, onPractice: () -> Unit, onCheck: () -> Unit) {
    val c = EchoV2.colors
    EchoCard(Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile).padding(bottom = EchoTokens.Space.s12).testTag(HOW_TAG)) {
        Text(
            stringResource(R.string.ca_how_title),
            style = EchoV2.type.titleS,
            color = c.textPrimary,
            modifier = Modifier.semantics { heading() }
        )
        Text(stringResource(R.string.ca_how_body), style = EchoV2.type.body, color = c.textSecondary)
        Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
            listOf(R.string.ca_how_step_1, R.string.ca_how_step_2, R.string.ca_how_step_3).forEachIndexed { i, step ->
                Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)) {
                    Box(Modifier.size(EchoTokens.Icon.lg).background(c.accentSoft, CircleShape), contentAlignment = Alignment.Center) {
                        // A number stays in the Latin face, also in Urdu, so it sits in the middle of its circle.
                        Text("${i + 1}", style = EchoV2.type.captionStrong.copy(fontFamily = EchoV2.type.latin), color = c.accentText)
                    }
                    Text(stringResource(step), style = EchoV2.type.body, color = c.textPrimary)
                }
            }
        }
        Row(horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
            EchoButton(stringResource(R.string.ca_ok), onOk, Modifier.weight(1f))
            EchoButton(stringResource(R.string.ca_how_practice), onPractice, Modifier.weight(1f), kind = EchoButtonKind.Secondary)
        }
        EchoButton(stringResource(R.string.ca_setup_title), onCheck, Modifier.fillMaxWidth(), kind = EchoButtonKind.Quiet)
    }
}

/**
 * The three equal choices as one group, the one chosen last marked: one under another on a phone, where three tiles side
 * by side would break "Client or boss meeting" over three lines; side by side on a wide screen (a tablet, a phone on its
 * side) at the usual text size.
 */
@Composable
private fun Choices(chosen: CallKind?, free: Boolean, onChoose: (CallKind) -> Unit) {
    BoxWithConstraints(Modifier.fillMaxWidth().padding(horizontal = EchoTokens.Layout.pagePaddingMobile)) {
        val scale = LocalDensity.current.fontScale
        val side = maxWidth >= WIDE && scale <= 1.15f
        val label = stringResource(R.string.ca_kinds)
        val group = Modifier.semantics { contentDescription = label }.selectableGroup()
        if (side) {
            Row(group.fillMaxWidth().height(IntrinsicSize.Min), horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
                CallKind.MAIN.forEach { kind ->
                    Choice(kind, chosen == kind, free, true, Modifier.weight(1f).fillMaxHeight()) { onChoose(kind) }
                }
            }
        } else {
            Column(group.fillMaxWidth(), verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
                CallKind.MAIN.forEach { kind -> Choice(kind, chosen == kind, free, false, Modifier.fillMaxWidth()) { onChoose(kind) } }
            }
        }
    }
}

/** As wide as the widest content column (tablets, unfolded and turned phones): room for three tiles. */
private val WIDE = com.echoledger.mobile.ui.Space.maxContent

@Composable
private fun Choice(kind: CallKind, chosen: Boolean, free: Boolean, tile: Boolean, modifier: Modifier, onClick: () -> Unit) {
    val c = EchoV2.colors
    Surface(
        modifier = modifier
            .selectable(selected = chosen, role = Role.RadioButton, onClick = onClick)
            .testTag("$CHOICE_TAG-${kind.wire}"),
        shape = RoundedCornerShape(EchoTokens.Phone.cardRadius),
        color = if (chosen) c.accentSoft else c.bgSurface,
        border = BorderStroke(
            if (chosen) EchoTokens.Border.strong else EchoTokens.Border.hairline,
            if (chosen) c.accent else c.borderDefault
        )
    ) {
        val icon = @Composable {
            Box(
                Modifier.size(EchoTokens.Icon.xl).background(if (chosen) c.bgSurface else c.accentSoft, CircleShape),
                contentAlignment = Alignment.Center
            ) {
                Icon(AssistantIcons.of(kind), null, Modifier.size(EchoTokens.Icon.md), tint = c.accentText)
            }
        }
        val badge = @Composable {
            if (kind == CallKind.Practice && free) EchoStatus(stringResource(R.string.ca_free), EchoStatusKind.Accent)
        }
        val words = @Composable { m: Modifier ->
            Column(m, verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)) {
                Text(stringResource(kind.nameRes), style = EchoV2.type.bodyStrong, color = c.textPrimary)
                Text(stringResource(kind.lineRes), style = EchoV2.type.caption, color = c.textSecondary)
            }
        }
        if (tile) {
            Column(Modifier.padding(EchoTokens.Space.s12), verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
                Row(Modifier.fillMaxWidth(), verticalAlignment = Alignment.Top, horizontalArrangement = Arrangement.SpaceBetween) {
                    icon()
                    if (chosen) Icon(EchoIcons.Check, null, Modifier.size(EchoTokens.Icon.sm), tint = c.accentText)
                }
                badge()
                words(Modifier)
            }
        } else {
            Row(
                Modifier.padding(EchoTokens.Space.s12),
                verticalAlignment = Alignment.CenterVertically,
                horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
            ) {
                icon()
                words(Modifier.weight(1f))
                badge()
                if (chosen) Icon(EchoIcons.Check, null, Modifier.size(EchoTokens.Icon.sm), tint = c.accentText)
            }
        }
    }
}

/** "More types:" Prospective client · Other meeting. */
@OptIn(ExperimentalLayoutApi::class)
@Composable
private fun MoreTypes(onChoose: (CallKind) -> Unit) {
    FlowRow(
        Modifier.fillMaxWidth().padding(horizontal = EchoTokens.Layout.pagePaddingMobile).padding(top = EchoTokens.Space.s4),
        verticalArrangement = Arrangement.Center,
        itemVerticalAlignment = Alignment.CenterVertically
    ) {
        Text(
            stringResource(R.string.ca_more_types),
            style = EchoV2.type.meta,
            color = EchoV2.colors.textSecondary,
            modifier = Modifier.padding(end = EchoTokens.Space.s4)
        )
        CallKind.MORE.forEach { kind ->
            EchoButton(stringResource(kind.nameRes), {
                onChoose(kind)
            }, Modifier.testTag("$CHOICE_TAG-${kind.wire}"), kind = EchoButtonKind.Plain)
        }
    }
}

/**
 * Coming up (with Start or Continue; a long press opens the row's menu ([onMenu]), and screen readers offer Delete
 * ([onDelete]) on the row itself) or Past sessions; an empty one isn't shown.
 */
@Composable
private fun Sessions(
    title: String,
    rows: List<Prep>?,
    failed: Boolean,
    starting: String?,
    onOpen: (Prep) -> Unit,
    onStart: ((Prep) -> Unit)?,
    onRetry: () -> Unit,
    onMenu: ((Prep) -> Unit)? = null,
    onDelete: ((Prep) -> Unit)? = null,
    deleting: String? = null
) {
    if (rows?.isEmpty() == true || (rows == null && !failed && onStart == null)) return
    EchoSectionHeader(title)
    EchoGroupCard(radius = EchoTokens.Phone.cardRadius) {
        when {
            rows == null && failed -> Column(
                Modifier.fillMaxWidth().padding(EchoTokens.Space.s16),
                verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
            ) {
                Text(stringResource(R.string.ca_sessions_failed_title), style = EchoV2.type.bodyStrong, color = EchoV2.colors.textPrimary)
                Text(stringResource(R.string.ca_sessions_failed_body), style = EchoV2.type.meta, color = EchoV2.colors.textSecondary)
                EchoButton(stringResource(R.string.ca_try_again), onRetry, kind = EchoButtonKind.Secondary)
            }

            rows == null -> EchoSkeletonList(2, avatar = false)

            else -> rows.forEachIndexed { i, p ->
                SessionRow(p, starting == p.id, i < rows.lastIndex, onOpen, onStart, onMenu, onDelete, deleting)
            }
        }
    }
}

@Composable
private fun SessionRow(
    p: Prep,
    starting: Boolean,
    divider: Boolean,
    onOpen: (Prep) -> Unit,
    onStart: ((Prep) -> Unit)?,
    onMenu: ((Prep) -> Unit)?,
    onDelete: ((Prep) -> Unit)?,
    deleting: String?
) {
    val c = EchoV2.colors
    val kind = CallKind.ofMeeting(p.meetingType)
    val kindName = stringResource(kind.nameRes)
    val title = rowTitle(p)
    val locale = screenLocale()
    val is24 = android.text.format.DateFormat.is24HourFormat(LocalContext.current)
    val res = LocalContext.current.resources
    // The time first, so a narrow row never cuts it off (one with its year takes more lines); times, names and file names
    // keep their own direction on the Urdu screens. An untitled draft says its first file's name, else when it was saved.
    val meta = PrepRules.comingUpMeta(
        p,
        kindName,
        whenOf = { iso -> AssistantWords.whenOf(iso, locale, is24)?.let(::isolated) },
        saved = { iso -> AssistantWords.dayOf(iso, locale)?.let { res.getString(R.string.ca_saved_on, isolated(it)) } },
        own = ::isolated
    ).joinToString(" · ").ifEmpty { null }
    val armed = p.status == "armed"
    // Delete only while no other Delete, nor this row's Start, is under way.
    val menu = onMenu?.takeIf { deleting == null && !starting }
    val ask = onDelete?.takeIf { deleting == null && !starting }
    val deleteWord = stringResource(R.string.ca_delete)
    val moreWord = stringResource(R.string.ca_more_options)
    EchoListRow(
        title = title,
        meta = meta,
        status = if (armed) ({ EchoStatus(stringResource(R.string.ca_ready), EchoStatusKind.Success) }) else null,
        leading = {
            Icon(
                if (onStart != null) AssistantIcons.Clock else EchoIcons.Assist,
                null,
                Modifier.size(EchoTokens.Icon.lg),
                tint = c.textSecondary
            )
        },
        // Start only on a prep that waits for its call; any other is opened to go on with it.
        trailing = onStart?.let { start ->
            {
                if (armed) {
                    EchoButton(
                        stringResource(R.string.ca_start),
                        { start(p) },
                        Modifier.testTag("$SESSION_START_TAG-${p.id}"),
                        kind = EchoButtonKind.Secondary,
                        loading = starting,
                        loadingText = stringResource(R.string.ca_starting)
                    )
                } else {
                    EchoButton(
                        stringResource(R.string.ca_continue),
                        { onOpen(p) },
                        Modifier.testTag("$CONTINUE_TAG-${p.id}"),
                        kind = EchoButtonKind.Secondary
                    )
                }
            }
        },
        divider = divider,
        metaWhole = AppClock.ofAnotherYear(p.scheduledAt ?: p.updatedAt),
        modifier = Modifier.testTag("$SESSION_TAG-${p.id}").then(
            ask?.let { delete ->
                Modifier.semantics {
                    customActions = listOf(
                        CustomAccessibilityAction(deleteWord) {
                            delete(p)
                            true
                        }
                    )
                }
            } ?: Modifier
        ),
        onLongClickLabel = menu?.let { moreWord },
        onLongClick = menu?.let { open -> { open(p) } },
        onClick = { onOpen(p) }
    )
}

/** A prep's name on its row and its menu: its title, else its kind's name. */
@Composable
private fun rowTitle(p: Prep): String = p.title.trim().ifEmpty { stringResource(CallKind.ofMeeting(p.meetingType).nameRes) }

/** A line saying why something didn't happen. */
@Composable
internal fun Problem(text: String, modifier: Modifier = Modifier) {
    Text(
        text,
        style = EchoV2.type.meta,
        color = EchoV2.colors.danger,
        modifier = modifier.semantics { liveRegion = LiveRegionMode.Polite }
    )
}

const val DELETE_CONFIRM_TAG = "assistant-session-delete-confirm"
const val HUB_TAG = "assistant-hub"
const val HOW_TAG = "assistant-how"
const val ON_CALL_TAG = "assistant-on-call"
const val CHOICE_TAG = "assistant-choice"
const val SESSION_TAG = "assistant-session"
const val SESSION_START_TAG = "assistant-session-start"
const val CONTINUE_TAG = "assistant-session-continue"
const val EVERY_CALL_TAG = "assistant-every-call"
