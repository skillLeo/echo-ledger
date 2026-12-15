package com.echoledger.mobile.ui.v2.settings

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material3.Icon
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.pluralStringResource
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.input.KeyboardType
import com.echoledger.mobile.R
import com.echoledger.mobile.account.AccountProblem
import com.echoledger.mobile.account.AccountResult
import com.echoledger.mobile.core.PlanState
import com.echoledger.mobile.data.RetentionDto
import com.echoledger.mobile.data.RetentionOptionDto
import com.echoledger.mobile.data.RetentionPreviewDto
import com.echoledger.mobile.ui.FlowStart
import com.echoledger.mobile.ui.v2.account.AccountWords
import com.echoledger.mobile.ui.v2.account.accountActions
import com.echoledger.mobile.ui.v2.account.rememberSay
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoDialog
import com.echoledger.mobile.ui.v2.components.EchoGroupCard
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoRadio
import com.echoledger.mobile.ui.v2.components.EchoSettingRow
import com.echoledger.mobile.ui.v2.components.EchoTextField
import com.echoledger.mobile.ui.v2.library.LibraryModel
import com.echoledger.mobile.ui.v2.library.daysWords
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import kotlinx.coroutines.launch

/**
 * Keep recordings for and What to delete (STO-A): the account's, the same on the phone, the computer and the website.
 * A choice is a number of days, 0 for Never delete, or null for the plan's default. The server keeps the least of the
 * choice, the plan's longest and the admin's limit ([RetentionDto.effectiveDays], null when nothing is deleted).
 */
object Retention {
    /** How many days before anything moves to Trash the server tells the person (RET-01, the website's RetentionPolicy). */
    const val WARN_DAYS = 3

    /** Search ids of the two rows. */
    const val KEEP_ID = "storage.retention"
    const val SCOPE_ID = "storage.retention_scope"

    /** Never delete, in the server's list of choices. */
    const val NEVER = 0

    /** What the sheet shows as chosen. */
    sealed interface Choice {
        data object PlanDefault : Choice
        data object Never : Choice
        data class Days(val days: Int) : Choice
        data class Custom(val days: Int) : Choice
    }

    /** "Plan default (N days)" is offered (first) whenever the plan's default is none of the fixed days: so people can go back. */
    fun planDefaultShown(r: RetentionDto): Boolean = r.defaultDays.let { it != null && it > 0 && it !in fixedDays(r) }

    /** The choice shown as chosen: the person's, else the days in use, else the plan's default. */
    fun selected(r: RetentionDto): Choice {
        val days = r.days
        val fixed = fixedDays(r)
        return when {
            days == NEVER -> Choice.Never
            days != null -> if (days in fixed) Choice.Days(days) else Choice.Custom(days)
            r.effectiveDays == null -> Choice.Never
            r.effectiveDays in fixed -> Choice.Days(r.effectiveDays)
            planDefaultShown(r) -> Choice.PlanDefault
            else -> Choice.Custom(r.effectiveDays)
        }
    }

    /** The days a choice keeps recordings for, as the server would work it out; null: never deleted. */
    fun effectiveAfter(choice: Int?, r: RetentionDto): Int? = when (choice) {
        null -> r.defaultDays?.takeIf { it > 0 }
        NEVER -> null
        else -> r.maxDays?.let { minOf(choice, it) } ?: choice
    }

    /** A choice that keeps recordings for less time than now: what it deletes is shown first. */
    fun shortens(choice: Int?, r: RetentionDto): Boolean {
        val after = effectiveAfter(choice, r) ?: return false
        return r.effectiveDays.let { it == null || after < it }
    }

    /**
     * The choice of [days] exactly as the server's list has it (Never delete is days 0): whether it is open and which plan
     * has it come only from there; one the server doesn't list is not shown.
     */
    fun option(r: RetentionDto, days: Int): RetentionOptionDto? = r.options.firstOrNull { it.days == days }

    /** The fixed days the server offers, in its order. */
    fun fixedDays(r: RetentionDto): List<Int> = r.options.map { it.days }.filter { it != NEVER }

    /** The days Custom… allows now. */
    fun customRange(r: RetentionDto): IntRange {
        val min = r.custom?.min ?: 1
        val max = r.custom?.max ?: r.maxDays ?: 3650
        return min..maxOf(min, max)
    }

    /** The name of the plan the server names for a choice ("pro" → "Pro"): its name in the server's plans, else the key capitalised. */
    fun planName(plan: PlanState, lowestPlan: String): String =
        plan.offers.firstOrNull { it.key == lowestPlan }?.name?.trim()?.ifBlank { null }
            ?: lowestPlan.trim().lowercase().replaceFirstChar { it.titlecase() }
}

/** A change waiting for Delete: new [days] (when [scope] is null) or a new [scope], with what it deletes now. */
private data class RetentionAsk(val days: Int?, val scope: String?, val shownDays: Int, val preview: RetentionPreviewDto)

/**
 * The two rows, in one card, and the line under them: Keep recordings for (the days in use; opens the choices, where a
 * choice the plan lacks shows "Available on Pro" and opens the plans) and What to delete (Audio only or Everything). A
 * change that deletes something now shows how much first ([RetentionAsk]); [onSaved] gets the retention the server holds.
 */
@Composable
fun RetentionSetting(
    retention: RetentionDto,
    plan: PlanState,
    onSaved: (RetentionDto) -> Unit,
    onLocked: (FlowStart) -> Unit,
    highlight: String?,
    modifier: Modifier = Modifier
) {
    val res = LocalContext.current.resources
    val actions = accountActions()
    val say = rememberSay()
    val scope = rememberCoroutineScope()
    var choosing by remember { mutableStateOf(false) }
    var choosingScope by remember { mutableStateOf(false) }
    var custom by remember { mutableStateOf(false) }
    var asking by remember { mutableStateOf<RetentionAsk?>(null) }
    var busy by remember { mutableStateOf(false) }
    val title = stringResource(R.string.v2_sto_keep_title)
    val featureName = plan.features["retention"]?.name?.ifBlank { null } ?: title
    val selected = Retention.selected(retention)
    val audio = retention.scope != RetentionDto.SCOPE_ALL

    fun failed(problem: AccountProblem) {
        if (problem is AccountProblem.NotInPlan && !problem.lowestPlan.isNullOrBlank()) {
            onLocked(FlowStart(problem.lowestPlan, featureName))
        } else {
            say(AccountWords.problem(res, problem))
        }
    }

    fun busyWith(block: suspend () -> Unit) {
        if (busy) return
        busy = true
        scope.launch {
            try {
                block()
            } finally {
                busy = false
            }
        }
    }

    suspend fun save(days: Int?, newScope: String?) {
        val result = if (newScope != null) actions.setRetentionScope(newScope) else actions.setRetentionDays(days)
        when (result) {
            is AccountResult.Done -> {
                val now = result.value
                onSaved(now)
                if (newScope == null) {
                    say(
                        now.effectiveDays?.let { res.getString(R.string.v2_sto_saved, it) }
                            ?: res.getString(R.string.v2_sto_saved_never)
                    )
                }
            }

            is AccountResult.Failed -> failed(result.problem)
        }
    }

    fun write(days: Int?, newScope: String?) = busyWith { save(days, newScope) }

    /** Asks the server what [shownDays] and [newScope] would delete now; nothing: saved at once, else asked first. */
    fun previewThen(days: Int?, newScope: String?, shownDays: Int) = busyWith {
        when (val p = actions.retentionPreview(shownDays, newScope ?: retention.scope)) {
            is AccountResult.Done -> if (p.value.recordings <= 0) {
                save(days, newScope)
            } else {
                asking = RetentionAsk(days, newScope, shownDays, p.value)
            }

            is AccountResult.Failed -> failed(p.problem)
        }
    }

    fun pick(days: Int?, choice: Retention.Choice) {
        choosing = false
        custom = false
        if (choice == selected) return
        val after = Retention.effectiveAfter(days, retention)
        if (after != null && Retention.shortens(days, retention)) previewThen(days, null, after) else write(days, null)
    }

    fun pickScope(newScope: String) {
        choosingScope = false
        if (newScope == retention.scope) return
        val days = retention.effectiveDays
        if (newScope == RetentionDto.SCOPE_ALL && days != null) previewThen(null, newScope, days) else write(null, newScope)
    }

    fun locked(option: RetentionOptionDto) {
        choosing = false
        option.lowestPlan?.takeIf { it.isNotBlank() }?.let { onLocked(FlowStart(it, featureName)) }
    }

    Column(modifier) {
        EchoGroupCard {
            EchoSettingRow(
                title,
                value = retention.effectiveDays?.let { daysWords(res, it) } ?: stringResource(R.string.v2_sto_never),
                onClick = { if (!busy) choosing = true },
                modifier = Modifier.highlightedIf(highlight == "storage.retention")
            )
            EchoSettingRow(
                stringResource(R.string.v2_sto_what),
                value = stringResource(if (audio) R.string.v2_sto_audio_only else R.string.v2_sto_everything),
                onClick = { if (!busy) choosingScope = true },
                modifier = Modifier.highlightedIf(highlight == "storage.retention_scope")
            )
        }
        // As on the website: what is never deleted, and that we tell you before anything moves.
        Text(
            stringResource(R.string.v2_sto_footer) + " " + stringResource(R.string.v2_sto_warn, Retention.WARN_DAYS),
            style = EchoV2.type.meta,
            color = EchoV2.colors.textSecondary,
            modifier = Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s4)
        )
    }

    if (choosing) {
        EchoBottomSheet(onDismiss = { choosing = false }, title = title) {
            Column(Modifier.padding(horizontal = EchoTokens.Space.s8).padding(bottom = EchoTokens.Space.s16)) {
                if (Retention.planDefaultShown(retention)) {
                    EchoRadio(
                        selected == Retention.Choice.PlanDefault,
                        { pick(null, Retention.Choice.PlanDefault) },
                        stringResource(R.string.v2_sto_plan_default, retention.defaultDays ?: 0)
                    )
                }
                Retention.fixedDays(retention).forEach { days ->
                    ChoiceRow(
                        Retention.option(retention, days) ?: return@forEach,
                        daysWords(res, days),
                        selected == Retention.Choice.Days(days),
                        plan,
                        ::locked
                    ) {
                        pick(days, Retention.Choice.Days(days))
                    }
                }
                val customDays = (selected as? Retention.Choice.Custom)?.days
                EchoRadio(
                    customDays != null,
                    {
                        choosing = false
                        custom = true
                    },
                    stringResource(R.string.v2_sto_custom),
                    supporting = customDays?.let { daysWords(res, it) }
                )
                Retention.option(retention, Retention.NEVER)?.let { never ->
                    ChoiceRow(
                        never,
                        stringResource(R.string.v2_sto_never),
                        selected == Retention.Choice.Never,
                        plan,
                        ::locked
                    ) { pick(Retention.NEVER, Retention.Choice.Never) }
                }
            }
        }
    }
    if (custom) {
        CustomDaysSheet(
            retention,
            plan,
            start = (selected as? Retention.Choice.Custom)?.days ?: retention.effectiveDays,
            onDismiss = { custom = false }
        ) { days -> pick(days, if (days in Retention.fixedDays(retention)) Retention.Choice.Days(days) else Retention.Choice.Custom(days)) }
    }
    if (choosingScope) {
        EchoBottomSheet(onDismiss = { choosingScope = false }, title = stringResource(R.string.v2_sto_what)) {
            Column(Modifier.padding(horizontal = EchoTokens.Space.s8).padding(bottom = EchoTokens.Space.s16)) {
                EchoRadio(
                    audio,
                    { pickScope(RetentionDto.SCOPE_AUDIO) },
                    stringResource(R.string.v2_sto_audio_only),
                    supporting = stringResource(R.string.v2_sto_audio_only_line)
                )
                EchoRadio(!audio, { pickScope(RetentionDto.SCOPE_ALL) }, stringResource(R.string.v2_sto_everything))
            }
        }
    }
    asking?.let { ask ->
        val everything = (ask.scope ?: retention.scope) == RetentionDto.SCOPE_ALL
        EchoDialog(
            title = stringResource(R.string.v2_sto_confirm_title, ask.shownDays),
            text = pluralStringResource(
                if (everything) R.plurals.v2_sto_confirm_all else R.plurals.v2_sto_confirm_audio,
                ask.preview.recordings,
                ask.preview.recordings,
                com.echoledger.mobile.core.StorageRules.size(ask.preview.bytes),
                daysWords(res, ask.preview.trashDays)
            ),
            confirmLabel = stringResource(R.string.v2_sto_move_to_trash),
            onConfirm = {
                asking = null
                write(ask.days, ask.scope)
            },
            dismissLabel = stringResource(R.string.v2_lib_cancel),
            onDismiss = { asking = null },
            destructive = true
        )
    }
}

/** A fixed choice: chosen or not; one the plan lacks says which plan has it, with a lock, and opens the plans; else disabled. */
@Composable
private fun ChoiceRow(
    option: RetentionOptionDto,
    label: String,
    selected: Boolean,
    plan: PlanState,
    onLocked: (RetentionOptionDto) -> Unit,
    onPick: () -> Unit
) {
    val lowest = option.lowestPlan?.takeIf { !option.available && it.isNotBlank() }
    when {
        option.available -> EchoRadio(selected, onPick, label)

        lowest != null -> EchoRadio(
            selected,
            { onLocked(option) },
            label,
            supporting = stringResource(R.string.v2_sto_available_on, Retention.planName(plan, lowest)),
            trailing = { Icon(EchoIcons.Lock, null, Modifier.size(EchoTokens.Icon.md), tint = EchoV2.colors.textSecondary) }
        )

        else -> EchoRadio(selected, {}, label, supporting = stringResource(R.string.v2_sto_not_available), enabled = false)
    }
}

/** Custom…: a number of days within what the plan allows, with what it would delete said live under it. */
@Composable
private fun CustomDaysSheet(retention: RetentionDto, plan: PlanState, start: Int?, onDismiss: () -> Unit, onSave: (Int) -> Unit) {
    val range = Retention.customRange(retention)
    var text by remember { mutableStateOf(start?.takeIf { it in range }?.toString().orEmpty()) }
    val days = text.toIntOrNull()
    val over = days != null && days > range.last
    val error = when {
        over -> stringResource(R.string.v2_sto_up_to, range.last)
        else -> null
    }
    val line = days?.takeIf { it in range }?.let {
        stringResource(if (retention.scope == RetentionDto.SCOPE_ALL) R.string.v2_sto_custom_all else R.string.v2_sto_custom_audio, it)
    }
    // A longer time a higher plan allows: the plan the server names for the first locked choice that long, else for Never delete.
    val higher = if (over) {
        val locked = retention.options.filter { !it.available && !it.lowestPlan.isNullOrBlank() }
        (locked.firstOrNull { it.days != Retention.NEVER && it.days >= (days ?: 0) } ?: locked.firstOrNull { it.days == Retention.NEVER })
            ?.lowestPlan
            ?.let { Retention.planName(plan, it) }
    } else {
        null
    }
    EchoBottomSheet(onDismiss = onDismiss, title = stringResource(R.string.v2_sto_custom)) {
        Column(
            Modifier.fillMaxWidth().padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8),
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
        ) {
            EchoTextField(
                text,
                { typed -> text = typed.filter(Char::isDigit).take(4) },
                stringResource(R.string.v2_sto_keep_title),
                supportingText = line ?: higher?.let { stringResource(R.string.v2_sto_available_on, it) },
                error = error,
                keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Number)
            )
            EchoButton(
                stringResource(R.string.v2_acct_save),
                { days?.let(onSave) },
                Modifier.fillMaxWidth(),
                enabled = days != null && days in range
            )
        }
    }
}
