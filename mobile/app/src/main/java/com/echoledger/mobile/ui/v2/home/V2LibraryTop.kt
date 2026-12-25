package com.echoledger.mobile.ui.v2.home

import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Icon
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.rememberTextMeasurer
import androidx.compose.ui.unit.Dp
import com.echoledger.mobile.R
import com.echoledger.mobile.core.ReadyChip
import com.echoledger.mobile.ui.v2.components.EchoBanner
import com.echoledger.mobile.ui.v2.components.EchoBannerKind
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoCard
import com.echoledger.mobile.ui.v2.components.EchoIconButton
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.LocalPageMargin
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/** Where the top of Library leads. */
class LibraryTopActions(
    val onSetup: () -> Unit,
    val onAllow: () -> Unit,
    val onRecord: () -> Unit,
    val onChooseLanguage: () -> Unit,
    val onHideSetup: () -> Unit,
    /** Calls are not being recorded: the Ready check. */
    val onFix: () -> Unit,
    /** Opens Activity, where everything that needs the person is listed. */
    val onReview: () -> Unit,
    val onRetryUploads: () -> Unit,
    /** A server banner's Update: the update check (the website build) or the store page. */
    val onUpdate: () -> Unit = {},
    /** A server announcement's ×: closed on this phone until the text changes. */
    val onCloseAnnouncement: (String) -> Unit = {},
    /** The one-time "Private during calls is now on" notice (V23-12): Settings opens Privacy & data at its switch. */
    val onPrivacy: () -> Unit = {},
    /** Its ×: put away for good (here and on Privacy & data). */
    val onClosePrivateCalls: () -> Unit = {},
    /**
     * A Needs action line's × (not calls not recorded): that one hidden until its count changes, for as long as the app
     * runs, as the computer's Home rows; the next one shows. Null: the line closes until anything on it changes.
     */
    val onHideNeeds: ((NeedsBanner) -> Unit)? = null
)

/** The one thing the Needs action banner says, and how many more there are. */
data class NeedsBanner(
    val kind: Kind,
    val count: Int,
    val more: Int,
    /** Why calls are not recorded, as Setup & health words it (a string resource); null when unknown. */
    val reason: Int? = null
) {
    enum class Kind { CallsOff, Waiting, FailedUploads, FailedTranscripts, Skipped, Notifications }
}

object LibraryTop {
    /**
     * The banner (most urgent first: calls not recorded, calls waiting, uploads, transcripts, then as the computer's
     * Home short calls skipped in the last day and notifications that need the person), or none. While the setup
     * card shows its "Call recording ready" row ([setupShowsCapture]), calls not recorded is left to that row and the
     * Calls chip, so the page says it once.
     */
    fun banner(
        chip: ReadyChip,
        needs: List<NeedsAction>,
        setupShowsCapture: Boolean = false,
        blocking: String? = null,
        /** What × hid, and at which count: each stays hidden until its count is another one. */
        hidden: Map<NeedsBanner.Kind, Int> = emptyMap()
    ): NeedsBanner? {
        val listed = buildList {
            if (chip == ReadyChip.NOT_READY && !setupShowsCapture) add(NeedsBanner.Kind.CallsOff to 1)
            needs.filterIsInstance<NeedsAction.WaitingDecision>().size.takeIf { it > 0 }?.let { add(NeedsBanner.Kind.Waiting to it) }
            needs.filterIsInstance<NeedsAction.FailedUploads>().firstOrNull()?.let { add(NeedsBanner.Kind.FailedUploads to it.ids.size) }
            needs.filterIsInstance<NeedsAction.FailedTranscripts>().firstOrNull()?.let {
                add(NeedsBanner.Kind.FailedTranscripts to it.count)
            }
            needs.filterIsInstance<NeedsAction.Skipped>().firstOrNull()?.let { add(NeedsBanner.Kind.Skipped to it.count) }
            needs.filterIsInstance<NeedsAction.Notifications>().firstOrNull()?.let { add(NeedsBanner.Kind.Notifications to it.count) }
        }
        val all = listed.filter { (kind, count) -> hidden[kind] != count }
        val (kind, count) = all.firstOrNull() ?: return null
        val reason = if (kind ==
            NeedsBanner.Kind.CallsOff
        ) {
            blocking?.let { com.echoledger.mobile.ui.v2.setup.HealthChecks.failWords(it) }
        } else {
            null
        }
        return NeedsBanner(kind, count, all.size - 1, reason)
    }
}

/**
 * The top of Library (docs/PLAN_V2_PARITY.md section 2): the setup checklist as a card that can be hidden, until setup
 * is done, then one quiet Needs action banner with its one button (Fix, Review or Retry).
 */
@Composable
fun V2LibraryTop(
    checklist: List<Pair<ChecklistItem, Boolean>>,
    setupHidden: Boolean,
    banner: NeedsBanner?,
    actions: LibraryTopActions,
    server: List<com.echoledger.mobile.core.ServerBanners.Banner> = emptyList(),
    /** The account's first day (PR-H06): the question and its steps; null when not known. */
    firstDay: FirstDayUi? = null,
    /** The free Pro trial's days left (plan.trial), or null without a trial. */
    trialDays: Int? = null,
    /** Plan & usage, from the trial's line. */
    onPlans: () -> Unit = {},
    /** The free trial this account may still start (2.0.0-bt), or null; shown only while no trial runs. */
    trialOffer: com.echoledger.mobile.core.PlanState.TrialOffer? = null,
    /** Opens the website's trial page in the browser. */
    onStartTrial: () -> Unit = {},
    /** The account's switch was turned on once for this person (V23-12): its notice, until put away. */
    privateCallsNotice: Boolean = false
) {
    var sampleOpen by remember { mutableStateOf(false) }
    // As classic (v1.6.1): every banner has ×. An announcement stays closed on this phone; the others close for now and
    // come back once what they say changes (another reason, another count).
    var closed by remember { mutableStateOf(emptySet<String>()) }
    Column {
        server.forEach { b ->
            val key = "server:${b.kind}:${b.text}"
            if (key !in closed) {
                ServerLine(b, actions) { b.key?.let(actions.onCloseAnnouncement) ?: run { closed = closed + key } }
            }
        }
        if (privateCallsNotice) {
            EchoBanner(
                stringResource(R.string.share_now_on_home),
                EchoBannerKind.Info,
                Modifier.padding(horizontal = LocalPageMargin.current, vertical = EchoTokens.Space.s8),
                actionLabel = stringResource(R.string.v2_settings),
                onAction = actions.onPrivacy,
                onClose = actions.onClosePrivateCalls,
                closeLabel = stringResource(R.string.v2_close)
            )
        }
        trialDays?.let { TrialLine(it, onPlans) }
        if (trialDays == null) trialOffer?.let { TrialOfferLine(it, onStartTrial) }
        if (checklist.isNotEmpty() && !setupHidden) SetupCard(checklist, actions, firstDay) { sampleOpen = true }
        banner?.let { b ->
            val key = "needs:$b"
            val hide = actions.onHideNeeds?.takeIf { b.kind != NeedsBanner.Kind.CallsOff }
            if (key !in closed) NeedsLine(b, actions, hiding = hide != null) { hide?.invoke(b) ?: run { closed = closed + key } }
        }
    }
    if (sampleOpen) {
        EchoBottomSheet(onDismiss = {
            sampleOpen = false
            firstDay?.onSampleSeen?.invoke()
        }, title = stringResource(R.string.v2_fd_sample_title)) { SampleRecording() }
    }
}

/** What the first day shows and where its answers go (PR-H06). */
class FirstDayUi(
    val state: FirstDayState,
    val onUseCase: (UseCase) -> Unit,
    val onSkip: () -> Unit,
    /** The sample recording was opened and closed: its step is done. */
    val onSampleSeen: () -> Unit,
    /** Live Assist's coach (the Live tab's coach card), for interviews. */
    val onCoach: () -> Unit
)

/** "5 days left in your free Pro trial · See plans", above Get started while the trial runs. */
@Composable
private fun TrialLine(days: Int, onPlans: () -> Unit) {
    val c = EchoV2.colors
    val res = LocalContext.current.resources
    val words = if (days <= 0) res.getString(R.string.v2_fd_trial_today) else res.getQuantityString(R.plurals.v2_fd_trial_days, days, days)
    EchoCard(Modifier.padding(horizontal = LocalPageMargin.current, vertical = EchoTokens.Space.s8)) {
        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
            Icon(EchoIcons.Plan, null, Modifier.size(EchoTokens.Icon.md), tint = c.accentText)
            Text(words, style = EchoV2.type.body, color = c.textPrimary, modifier = Modifier.weight(1f))
            EchoButton(stringResource(R.string.v2_fd_see_plans), onPlans, kind = EchoButtonKind.Quiet)
        }
    }
}

/** The free trial on offer (2.0.0-bt): what it gives, and the button that opens the website's trial page. */
@Composable
private fun TrialOfferLine(offer: com.echoledger.mobile.core.PlanState.TrialOffer, onStart: () -> Unit) {
    val c = EchoV2.colors
    val res = LocalContext.current.resources
    val words = res.getQuantityString(R.plurals.v2_fd_trial_offer, offer.days, offer.plan, offer.days)
    EchoCard(Modifier.padding(horizontal = LocalPageMargin.current, vertical = EchoTokens.Space.s8)) {
        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
            Icon(EchoIcons.Plan, null, Modifier.size(EchoTokens.Icon.md), tint = c.accentText)
            Text(EchoV2.type.latinRuns(words), style = EchoV2.type.body, color = c.textPrimary, modifier = Modifier.weight(1f))
        }
        EchoButton(stringResource(R.string.v2_fd_trial_start), onStart, modifier = Modifier.fillMaxWidth(), kind = EchoButtonKind.Primary)
    }
}

/** The question: calls, meetings or interviews, each with its line; Not now puts it off for good. */
@Composable
private fun UseCaseQuestion(ui: FirstDayUi) {
    val c = EchoV2.colors
    Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8), modifier = Modifier.padding(vertical = EchoTokens.Space.s4)) {
        Text(stringResource(R.string.v2_fd_question), style = EchoV2.type.body, color = c.textPrimary)
        listOf(
            Triple(UseCase.Calls, EchoIcons.PhoneCall, R.string.v2_fd_calls to R.string.v2_fd_calls_line),
            Triple(UseCase.Meetings, EchoIcons.Meeting, R.string.v2_fd_meetings to R.string.v2_fd_meetings_line),
            Triple(UseCase.Interviews, EchoIcons.Interviews, R.string.v2_fd_interviews to R.string.v2_fd_interviews_line)
        ).forEach { (use, icon, words) ->
            Row(
                Modifier
                    .fillMaxWidth()
                    .clip(RoundedCornerShape(EchoTokens.Phone.cardRadius))
                    .border(EchoTokens.Border.hairline, c.borderDefault, RoundedCornerShape(EchoTokens.Phone.cardRadius))
                    .clickable(role = Role.Button) { ui.onUseCase(use) }
                    .padding(EchoTokens.Space.s12),
                verticalAlignment = Alignment.CenterVertically,
                horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
            ) {
                // A plain icon in the accent colour, no tile behind it.
                Icon(icon, null, Modifier.size(EchoTokens.Icon.lg), tint = c.accentText)
                Column(Modifier.weight(1f)) {
                    Text(stringResource(words.first), style = EchoV2.type.bodyStrong, color = c.textPrimary)
                    Text(stringResource(words.second), style = EchoV2.type.meta, color = c.textSecondary)
                }
            }
        }
        EchoButton(stringResource(R.string.v2_fd_not_now), ui.onSkip, kind = EchoButtonKind.Quiet)
    }
}

/**
 * The sample recording: a short made-up call with what EchoLedger gives after each call (summary, action items,
 * transcript). It lives only here: never in the library or on the server.
 */
@Composable
fun SampleRecording() {
    val c = EchoV2.colors
    Column(
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12),
        modifier = Modifier
            .verticalScroll(rememberScrollState())
            .padding(horizontal = EchoTokens.Layout.pagePaddingMobile)
            .padding(top = EchoTokens.Space.s8, bottom = EchoTokens.Space.s16)
    ) {
        Text(stringResource(R.string.v2_fd_sample_about), style = EchoV2.type.meta, color = c.textSecondary)
        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
            Icon(EchoIcons.WhatsApp, null, Modifier.size(EchoTokens.Icon.sm), tint = c.textSecondary)
            Text(stringResource(R.string.v2_fd_sample_meta), style = EchoV2.type.meta, color = c.textSecondary)
        }
        SampleHeading(R.string.v2_fd_summary)
        Text(stringResource(R.string.v2_fd_sample_summary), style = EchoV2.type.body, color = c.textPrimary)
        SampleHeading(R.string.v2_fd_action_items)
        listOf(R.string.v2_fd_sample_action_1, R.string.v2_fd_sample_action_2, R.string.v2_fd_sample_action_3).forEach {
            Row(horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
                Icon(EchoIcons.Check, null, Modifier.size(EchoTokens.Icon.sm), tint = c.accentText)
                Text(stringResource(it), style = EchoV2.type.body, color = c.textPrimary)
            }
        }
        SampleHeading(R.string.v2_fd_transcript)
        listOf(
            Triple(true, "0:00", R.string.v2_fd_sample_line_1),
            Triple(false, "0:06", R.string.v2_fd_sample_line_2),
            Triple(true, "0:11", R.string.v2_fd_sample_line_3),
            Triple(false, "0:17", R.string.v2_fd_sample_line_4),
            Triple(true, "0:22", R.string.v2_fd_sample_line_5)
        ).forEach { (me, at, line) ->
            Row(horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
                Text(
                    stringResource(if (me) R.string.v2_fd_me else R.string.v2_fd_bilal),
                    style = EchoV2.type.caption,
                    color = if (me) c.accentText else c.textSecondary
                )
                Text(at, style = EchoV2.type.caption, color = c.textSecondary)
                Text(stringResource(line), style = EchoV2.type.body, color = c.textPrimary, modifier = Modifier.weight(1f))
            }
        }
    }
}

@Composable
private fun SampleHeading(words: Int) {
    Text(
        stringResource(words),
        style = EchoV2.type.bodyStrong,
        color = EchoV2.colors.textPrimary,
        modifier = Modifier.semantics { heading() }
    )
}

@Composable
private fun NeedsLine(banner: NeedsBanner, actions: LibraryTopActions, hiding: Boolean, onClose: () -> Unit) {
    val res = LocalContext.current.resources
    val words = when (banner.kind) {
        // Since v1.5, in its own words ("…: the helper stopped when the phone restarted"), never only "not recorded".
        // v2.1 UX-14: "Calls won't record · Fix", in its own words when it has them.
        NeedsBanner.Kind.CallsOff -> banner.reason?.let {
            res.getString(R.string.v2_lib_need_wont_record_why, res.getString(it).replaceFirstChar { ch -> ch.lowercase() })
        } ?: res.getString(R.string.v2_lib_need_wont_record)

        NeedsBanner.Kind.Waiting -> if (banner.count == 1) {
            res.getString(R.string.v2_lib_need_waiting_one)
        } else {
            res.getString(R.string.v2_lib_need_waiting, banner.count)
        }

        // "3 didn't upload · Retry all".
        NeedsBanner.Kind.FailedUploads -> res.getQuantityString(R.plurals.v2_lib_need_not_uploaded, banner.count, banner.count)

        NeedsBanner.Kind.FailedTranscripts -> if (banner.count == 1) {
            res.getString(R.string.v2_home_failed_transcript_one)
        } else {
            res.getString(R.string.v2_home_failed_transcripts, banner.count)
        }

        // As the computer's Home: "2 short calls were skipped in the last day · Review", "1 notification needs you".
        NeedsBanner.Kind.Skipped -> res.getQuantityString(R.plurals.v2_lib_need_skipped, banner.count, banner.count)

        NeedsBanner.Kind.Notifications -> res.getQuantityString(R.plurals.v2_lib_need_notifications, banner.count, banner.count)
    }
    val (label, run) = when (banner.kind) {
        NeedsBanner.Kind.CallsOff -> res.getString(R.string.v2_lib_need_fix) to actions.onFix

        NeedsBanner.Kind.FailedUploads -> if (banner.more ==
            0
        ) {
            res.getString(if (banner.count > 1) R.string.v2_lib_need_retry_all else R.string.v2_home_retry) to actions.onRetryUploads
        } else {
            res.getString(R.string.v2_lib_need_review) to
                actions.onReview
        }

        else -> res.getString(R.string.v2_lib_need_review) to actions.onReview
    }
    EchoBanner(
        if (banner.more > 0) res.getString(R.string.v2_lib_need_more, words, banner.more) else words,
        if (banner.kind == NeedsBanner.Kind.CallsOff) EchoBannerKind.Warning else EchoBannerKind.Info,
        Modifier.padding(horizontal = LocalPageMargin.current, vertical = EchoTokens.Space.s8),
        actionLabel = label,
        onAction = run,
        onClose = onClose,
        closeLabel = res.getString(if (hiding) R.string.v2_lib_need_hide else R.string.v2_lib_server_close)
    )
}

/**
 * A server banner, as classic shows it at the top of Library: an app update (Update), maintenance, or the admin's
 * announcement (its × closes it on this phone for good; the others' for now). The server's own words; the app's fallbacks in the screen's language.
 */
@Composable
private fun ServerLine(banner: com.echoledger.mobile.core.ServerBanners.Banner, actions: LibraryTopActions, onClose: () -> Unit) {
    val res = LocalContext.current.resources
    val words = when (banner.text) {
        com.echoledger.mobile.core.ServerBanners.UPDATE_FALLBACK -> res.getString(R.string.v2_lib_server_update)
        com.echoledger.mobile.core.ServerBanners.REFUSED -> res.getString(R.string.v2_lib_server_refused)
        com.echoledger.mobile.core.ServerBanners.MAINTENANCE_FALLBACK -> res.getString(R.string.v2_lib_server_maintenance)
        else -> banner.text
    }
    val update = banner.kind == com.echoledger.mobile.core.ServerBanners.Kind.UPDATE
    EchoBanner(
        words,
        if (banner.warning) EchoBannerKind.Warning else EchoBannerKind.Info,
        Modifier.padding(horizontal = LocalPageMargin.current, vertical = EchoTokens.Space.s8),
        actionLabel = if (update) res.getString(R.string.v2_lib_server_update_action) else null,
        onAction = actions.onUpdate,
        onClose = onClose,
        closeLabel = res.getString(R.string.v2_lib_server_close)
    )
}

/** A checklist item's action word. */
private fun actionWords(item: ChecklistItem): Int = when (item) {
    ChecklistItem.Capture -> R.string.v2_home_action_set_up
    ChecklistItem.Permissions -> R.string.v2_home_action_allow
    ChecklistItem.FirstRecording -> R.string.v2_home_action_record
    ChecklistItem.Language -> R.string.v2_home_action_choose
    ChecklistItem.Coach -> R.string.v2_fd_action_start
    ChecklistItem.Sample -> R.string.v2_fd_action_open
}

/**
 * The width the setup card's action buttons share: the widest of [words] as a button draws it (its words, its sides
 * and its border); null when that is more than a third of the screen, so the words beside it keep their room.
 */
@Composable
private fun actionsWidth(words: List<Int>): Dp? {
    if (words.isEmpty()) return null
    val measurer = rememberTextMeasurer()
    val style = EchoV2.type.label
    val labels = words.map { stringResource(it) }
    val density = LocalDensity.current
    val screen = LocalConfiguration.current.screenWidthDp * density.density
    val widest = labels.maxOf { measurer.measure(it, style).size.width }
    val width = with(density) { widest + (EchoTokens.Space.s16 * 2 + EchoTokens.Border.hairline * 2).toPx() }
    return with(density) { width.toDp() }.takeIf { width <= screen / 3 }
}

/** Whether the setup card is on screen with its "Call recording ready" row still to do. */
fun setupShowsCapture(checklist: List<Pair<ChecklistItem, Boolean>>, setupHidden: Boolean): Boolean =
    !setupHidden && checklist.any { (item, done) -> item == ChecklistItem.Capture && !done }

/** "Finish setting up": what is done and what is left, each with its one action; Hide puts it away. */
@Composable
private fun SetupCard(items: List<Pair<ChecklistItem, Boolean>>, actions: LibraryTopActions, firstDay: FirstDayUi?, onSample: () -> Unit) {
    val c = EchoV2.colors
    EchoCard(Modifier.padding(horizontal = LocalPageMargin.current, vertical = EchoTokens.Space.s8)) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Column(Modifier.weight(1f)) {
                Text(
                    stringResource(R.string.v2_lib_setup_title),
                    style = EchoV2.type.bodyStrong,
                    color = c.textPrimary,
                    modifier = Modifier.semantics { heading() }
                )
                Text(
                    stringResource(R.string.v2_home_get_started_progress, items.count { it.second }, items.size),
                    style = EchoV2.type.caption,
                    color = c.textSecondary
                )
            }
            EchoIconButton(EchoIcons.Close, stringResource(R.string.v2_lib_setup_hide), actions.onHideSetup)
        }
        firstDay?.takeIf { it.state.asks }?.let { UseCaseQuestion(it) }
        // The actions on the right share one width (the widest's), so they line up; not when that would crowd the
        // words (large text, a narrow phone): then each is as wide as its own.
        val actionWidth = actionsWidth(items.filter { !it.second }.map { actionWords(it.first) })
        items.forEach { (item, done) ->
            val (title, action, run) = when (item) {
                ChecklistItem.Capture -> Triple(R.string.v2_home_check_capture, R.string.v2_home_action_set_up, actions.onSetup)

                ChecklistItem.Permissions -> Triple(R.string.v2_home_check_permissions, R.string.v2_home_action_allow, actions.onAllow)

                ChecklistItem.FirstRecording -> Triple(
                    R.string.v2_home_check_first_recording,
                    R.string.v2_home_action_record,
                    actions.onRecord
                )

                ChecklistItem.Language -> Triple(R.string.v2_home_check_language, R.string.v2_home_action_choose, actions.onChooseLanguage)

                ChecklistItem.Coach -> Triple(R.string.v2_fd_check_coach, R.string.v2_fd_action_start, firstDay?.onCoach ?: {})

                ChecklistItem.Sample -> Triple(R.string.v2_fd_check_sample, R.string.v2_fd_action_open, onSample)
            }
            Row(
                Modifier.fillMaxWidth().padding(vertical = EchoTokens.Space.s4),
                verticalAlignment = Alignment.CenterVertically,
                horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
            ) {
                Icon(
                    if (done) EchoIcons.Check else EchoIcons.Todo,
                    null,
                    Modifier.size(EchoTokens.Icon.md),
                    tint = if (done) c.success else c.textSecondary
                )
                Text(
                    stringResource(title),
                    style = EchoV2.type.body,
                    color = if (done) c.textSecondary else c.textPrimary,
                    modifier = Modifier.weight(1f)
                )
                if (!done) {
                    EchoButton(
                        stringResource(action),
                        run,
                        Modifier.then(actionWidth?.let { Modifier.widthIn(min = it) } ?: Modifier),
                        kind = EchoButtonKind.Secondary
                    )
                } else if (item == ChecklistItem.Sample) {
                    // The sample can be opened again while the card shows.
                    EchoButton(stringResource(action), run, kind = EchoButtonKind.Quiet)
                }
            }
        }
    }
}
