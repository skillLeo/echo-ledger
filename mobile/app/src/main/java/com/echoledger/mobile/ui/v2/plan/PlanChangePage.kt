package com.echoledger.mobile.ui.v2.plan

import android.content.res.Resources
import androidx.activity.compose.BackHandler
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Icon
import androidx.compose.material3.Surface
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
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.style.TextAlign
import com.echoledger.mobile.R
import com.echoledger.mobile.core.PlanAsk
import com.echoledger.mobile.core.PlanChangeRules
import com.echoledger.mobile.core.PlanChangeRules.Row as ChangeRow
import com.echoledger.mobile.core.PlanFormat
import com.echoledger.mobile.core.PlanState
import com.echoledger.mobile.core.StorageRules
import com.echoledger.mobile.data.PlanChangeDto
import com.echoledger.mobile.data.PlanOfferDto
import com.echoledger.mobile.data.UpgradeRequestDto
import com.echoledger.mobile.ui.MainViewModel.PlanPreview
import com.echoledger.mobile.ui.nameOf
import com.echoledger.mobile.ui.v2.components.EchoBanner
import com.echoledger.mobile.ui.v2.components.EchoBannerKind
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoCard
import com.echoledger.mobile.ui.v2.components.EchoCheckbox
import com.echoledger.mobile.ui.v2.components.EchoDivider
import com.echoledger.mobile.ui.v2.components.EchoGroupCard
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoSectionHeader
import com.echoledger.mobile.ui.v2.components.EchoSettingRow
import com.echoledger.mobile.ui.v2.components.EchoSkeletonList
import com.echoledger.mobile.ui.v2.shell.VmMessages
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.screenLocale
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import java.util.Locale
import kotlinx.coroutines.launch

/** "1 Feb 2027" in the screen's language with 0-9 digits; null for no date. */
internal fun planChangeDay(iso: String?, locale: Locale): String? = PlanFormat.dateWithYear(iso, locale = locale)

/** "1 February 2027" in the screen's language with 0-9 digits (the web's long date in its sentences); null for no date. */
fun planChangeLongDay(iso: String?, locale: Locale): String? = PlanFormat.longDate(iso, locale = locale)

/** The words for an answer that is not a request (contract 2.0.0-ap): never the server's English on an Urdu screen. */
internal fun planAskWords(res: Resources, plan: PlanState, answer: PlanAsk, locale: Locale): String? = when (answer) {
    is PlanAsk.Asked -> null

    PlanAsk.NotAllowed -> res.getString(R.string.v2_chp_not_allowed)

    is PlanAsk.Waiting -> {
        val name = plan.nameOf(answer.plan)
        planChangeLongDay(answer.startsAt, locale)?.let { res.getString(R.string.v2_chp_waiting, name, it) }
            ?: res.getString(R.string.v2_chp_waiting_no_date, name)
    }

    is PlanAsk.NeedsConfirm -> res.getString(R.string.v2_chp_confirm_needed)

    is PlanAsk.Failed -> when (answer.text) {
        "That didn't work. Try again." -> res.getString(R.string.v2_chp_failed)
        "You have asked a few times today. Try again tomorrow." -> res.getString(R.string.v2_chp_too_many)
        else -> VmMessages.localize(res, answer.text)
    }
}

/**
 * "I understand that older recordings will move to Trash." on the soft warning fill, under the server's sentence of
 * what would move ([message], shown as it is). The ask button stays off until it is ticked.
 */
@Composable
internal fun RetentionConfirm(checked: Boolean, onChange: (Boolean) -> Unit, modifier: Modifier = Modifier) {
    val c = EchoV2.colors
    Surface(
        modifier = modifier.fillMaxWidth().padding(horizontal = EchoTokens.Layout.pagePaddingMobile),
        shape = RoundedCornerShape(EchoTokens.Phone.cardRadius),
        color = c.warningSoft,
        contentColor = c.textPrimary
    ) {
        EchoCheckbox(checked, onChange, stringResource(R.string.v2_chp_confirm), Modifier.padding(horizontal = EchoTokens.Space.s4))
    }
}

/** Where the preview stands: being read, read ([PlanPreview]), or done (a plan that costs nothing, approved at once). */
private sealed interface Shown {
    data object Loading : Shown

    data class Read(val preview: PlanPreview) : Shown

    data class Done(val request: UpgradeRequestDto) : Shown
}

/**
 * Change plan to a lower plan (contract 2.0.0-ap), before anything is asked: the plan, then What changes with the
 * web's rows in the web's order (when it starts, storage, transcription minutes, devices, team members, how long
 * recordings are kept with the server's own sentence, what the plan does not have), and, for a shorter keeping, the box
 * to tick. "Request Pro" goes on to the payment details; "Move to Free" has nothing to pay and is done at once. The
 * server's refusals (`not_allowed`, `plan_change_waiting`, `needs_confirm`) are said in the screen's language; someone
 * who may not change the plan is told so and has no ask button. An older server has no preview: the plan and the
 * button only.
 */
@Composable
fun PlanChangePage(
    plan: PlanState,
    offer: PlanOfferDto,
    load: suspend (String) -> PlanPreview,
    ask: suspend (key: String, confirmRetention: Boolean) -> PlanAsk,
    onPay: (UpgradeRequestDto) -> Unit,
    onClose: () -> Unit,
    modifier: Modifier = Modifier
) {
    val c = EchoV2.colors
    val res = LocalContext.current.resources
    val locale = screenLocale()
    val scope = rememberCoroutineScope()
    var attempt by remember { mutableIntStateOf(0) }
    var shown by remember { mutableStateOf<Shown>(Shown.Loading) }
    var ticked by remember { mutableStateOf(false) }
    var forcedConfirm by remember { mutableStateOf(false) }
    var sending by remember { mutableStateOf(false) }
    var error by remember { mutableStateOf<String?>(null) }
    LaunchedEffect(offer.key, attempt) {
        shown = Shown.Loading
        shown = Shown.Read(load(offer.key))
    }
    BackHandler(onBack = onClose)
    Column(modifier.fillMaxSize().background(c.bgCanvas).navigationBarsPadding()) {
        com.echoledger.mobile.ui.v2.components.EchoTopBar(stringResource(R.string.v2_chp_title), onBack = onClose)
        val now = shown
        if (now is Shown.Done) {
            Done(plan, now.request, onClose)
        } else {
            Asking(plan, offer, now, ticked, forcedConfirm, sending, error, onTick = {
                ticked = it
                error = null
            }, onRetry = { attempt++ }, onClose = onClose) {
                sending = true
                error = null
                scope.launch {
                    val answer = ask(offer.key, it && ticked)
                    sending = false
                    when {
                        answer is PlanAsk.Asked && answer.request.status == "approved" -> shown = Shown.Done(answer.request)

                        answer is PlanAsk.Asked -> onPay(answer.request)

                        else -> {
                            if (answer is PlanAsk.NeedsConfirm) forcedConfirm = true
                            error = planAskWords(res, plan, answer, locale)
                        }
                    }
                }
            }
        }
    }
}

/** The preview and the pinned buttons; [onAsk] gets whether the box to tick is shown. */
@Composable
private fun androidx.compose.foundation.layout.ColumnScope.Asking(
    plan: PlanState,
    offer: PlanOfferDto,
    now: Shown,
    ticked: Boolean,
    forcedConfirm: Boolean,
    sending: Boolean,
    error: String?,
    onTick: (Boolean) -> Unit,
    onRetry: () -> Unit,
    onClose: () -> Unit,
    onAsk: (Boolean) -> Unit
) {
    val c = EchoV2.colors
    val pad = Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile)
    val preview = ((now as? Shown.Read)?.preview as? PlanPreview.Ready)?.change
    val failed = (now as? Shown.Read)?.preview as? PlanPreview.Failed
    val needsConfirm = preview?.needsConfirm == true || forcedConfirm
    val payment = preview?.payment ?: ((offer.pricePkr ?: 0) > 0 || !offer.priceText.isNullOrBlank())
    Column(
        Modifier.weight(1f).verticalScroll(rememberScrollState()).padding(vertical = EchoTokens.Space.s8),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
    ) {
        Text(stringResource(R.string.v2_up_you_are_on, plan.displayName), style = EchoV2.type.body, color = c.textSecondary, modifier = pad)
        EchoCard(pad, radius = EchoTokens.Radius.group) {
            Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)) {
                Text(offer.name, style = EchoV2.type.bodyStrong, color = c.textPrimary)
                (PlanFormat.price(offer.priceText, offer.pricePkr, offer.price) ?: offer.description?.takeIf { it.isNotBlank() })
                    // The server's own words (English until it sends them in Urdu): their own direction, so the full stop stays at the end.
                    ?.let { Text(it, style = EchoV2.type.content(it, EchoV2.type.body), color = c.textSecondary) }
            }
        }
        when {
            now is Shown.Loading -> EchoSkeletonList(rows = 4, avatar = false)

            failed != null -> EchoBanner(
                stringResource(R.string.v2_chp_load_failed),
                EchoBannerKind.Error,
                pad,
                actionLabel = stringResource(R.string.v2_try_again),
                onAction = onRetry
            )

            preview != null -> Preview(plan, offer, preview, pad)
        }
        if (needsConfirm) RetentionConfirm(ticked, onTick)
    }
    if (now is Shown.Loading || failed != null) return
    val allowed = preview?.allowed != false
    val waiting = preview?.waiting != null
    Column(Modifier.fillMaxWidth().background(c.bgSurface)) {
        EchoDivider()
        Column(
            Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s12),
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
        ) {
            error?.let { EchoBanner(it, EchoBannerKind.Error) }
            Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
                Column(Modifier.weight(1f)) {
                    Text(stringResource(R.string.v2_chp_to_pay), style = EchoV2.type.meta, color = c.textSecondary)
                    Text(
                        if (payment) {
                            offer.pricePkr?.let { PlanFormat.rupees(it) } ?: PlanFormat.price(offer.priceText, null, offer.price).orEmpty()
                        } else {
                            stringResource(R.string.v2_chp_nothing)
                        },
                        style = EchoV2.type.titleS,
                        color = c.textPrimary
                    )
                }
                EchoButton(stringResource(R.string.v2_cancel), onClose, kind = EchoButtonKind.Quiet)
                // Someone who may not change the plan has no ask button: the sentence above says who can.
                if (allowed) {
                    EchoButton(
                        stringResource(if (payment) R.string.v2_up_request else R.string.v2_chp_move, offer.name),
                        { onAsk(needsConfirm) },
                        enabled = !waiting && (!needsConfirm || ticked),
                        loading = sending
                    )
                }
            }
            if (payment && allowed &&
                !waiting
            ) {
                Text(stringResource(R.string.v2_up_bank_next), style = EchoV2.type.meta, color = c.textSecondary)
            }
        }
    }
}

/** The preview's own part: who may ask, a change already waiting, then What changes as the web has it. */
@Composable
private fun Preview(plan: PlanState, offer: PlanOfferDto, p: PlanChangeDto, pad: Modifier) {
    val c = EchoV2.colors
    val res = LocalContext.current.resources
    val locale = screenLocale()
    if (!p.allowed) EchoBanner(stringResource(R.string.v2_chp_not_allowed), EchoBannerKind.Info, pad, live = false)
    p.waiting?.let { w ->
        EchoBanner(
            planAskWords(res, plan, PlanAsk.Waiting(w.key.ifBlank { null }, w.startsAt), locale).orEmpty(),
            EchoBannerKind.Info,
            pad,
            live = false
        )
    }
    val names = plan.features.mapValues { it.value.name }
    val rows = PlanChangeRules.rows(p, names)
    Column {
        EchoSectionHeader(stringResource(R.string.v2_chp_what_changes))
        EchoGroupCard {
            rows.forEach { row -> RowOf(res, plan, offer, row, locale) }
        }
        // Call Assistant's counts and features on this plan, and the chosen plan's own count (V23-24, `ca_tiers`).
        com.echoledger.mobile.ui.v2.assistant.AssistantPlanSection(
            plan,
            on = com.echoledger.mobile.ui.v2.assistant.AssistantFlags.tiers(),
            chosen = offer
        )
    }
}

@Composable
private fun RowOf(res: Resources, plan: PlanState, offer: PlanOfferDto, row: ChangeRow, locale: Locale) {
    val c = EchoV2.colors
    val number = { v: Long -> "%,d".format(Locale.ENGLISH, v) }

    @Composable
    fun line(title: String, value: String?, sub: String?, over: Boolean) = EchoSettingRow(
        title,
        subtitle = sub,
        trailing = value?.let { { Text(it, style = EchoV2.type.body, color = if (over) c.warning else c.textSecondary) } }
    )
    when (row) {
        is ChangeRow.Starts -> line(
            stringResource(R.string.v2_chp_starts),
            planChangeDay(row.at, locale) ?: stringResource(if (row.payment) R.string.v2_chp_once_approved else R.string.v2_chp_now),
            row.at?.let { stringResource(R.string.v2_chp_keep_until, plan.displayName) },
            false
        )

        is ChangeRow.Storage -> line(
            stringResource(R.string.v2_pl_storage),
            stringResource(R.string.v2_pl_of, StorageRules.size(row.used), StorageRules.size(row.total)),
            if (row.over) stringResource(R.string.v2_chp_storage_sub) else null,
            row.over
        )

        is ChangeRow.Minutes -> line(
            stringResource(R.string.v2_chp_minutes),
            stringResource(R.string.v2_chp_min_of, number(row.used), number(row.limit)),
            if (row.over) stringResource(R.string.v2_chp_minutes_over) else null,
            row.over
        )

        is ChangeRow.Devices -> line(
            stringResource(R.string.v2_pl_devices),
            stringResource(R.string.v2_pl_of, number(row.used), number(row.limit)),
            if (row.over) stringResource(R.string.v2_chp_devices_over) else null,
            row.over
        )

        is ChangeRow.Seats -> line(
            stringResource(R.string.v2_chp_team),
            stringResource(R.string.v2_pl_of, number(row.used), number(row.limit)),
            if (row.over) stringResource(R.string.v2_chp_seats_over) else null,
            row.over
        )

        is ChangeRow.Keep -> line(
            stringResource(R.string.v2_sto_keep_title),
            stringResource(R.string.v2_chp_days, number(row.days)),
            row.message,
            true
        )

        is ChangeRow.Lost -> line(
            stringResource(R.string.v2_chp_lost, offer.name),
            null,
            (row.names + listOfNotNull(stringResource(R.string.v2_chp_addons_lost).takeIf { row.addons }))
                .joinToString(stringResource(R.string.v2_chp_list_sep)),
            false
        )
    }
}

/** A plan that costs nothing, approved at once: when it starts, and that nothing is deleted. */
@Composable
private fun Done(plan: PlanState, request: UpgradeRequestDto, onClose: () -> Unit) {
    val c = EchoV2.colors
    val locale = screenLocale()
    val name = plan.nameOf(request.approvedPlan ?: request.plan)
    val later = PlanFormat.daysUntil(request.startsAt)?.let { it > 0 } == true
    Column(
        Modifier.fillMaxSize().padding(EchoTokens.Space.s24),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12),
        horizontalAlignment = Alignment.CenterHorizontally
    ) {
        Icon(EchoIcons.Check, null, Modifier.size(EchoTokens.Space.s48), tint = c.success)
        Text(
            if (later) {
                stringResource(R.string.v2_chp_moves_to, name, planChangeLongDay(request.startsAt, locale).orEmpty())
            } else {
                stringResource(R.string.v2_chp_done_now, name)
            },
            style = EchoV2.type.titleS,
            color = c.textPrimary,
            textAlign = TextAlign.Center
        )
        if (later) {
            Text(
                stringResource(R.string.v2_chp_done_body),
                style = EchoV2.type.body,
                color = c.textSecondary,
                textAlign = TextAlign.Center
            )
        }
        Box(Modifier.fillMaxWidth()) { EchoButton(stringResource(R.string.v2_up_done), onClose, modifier = Modifier.fillMaxWidth()) }
    }
}
