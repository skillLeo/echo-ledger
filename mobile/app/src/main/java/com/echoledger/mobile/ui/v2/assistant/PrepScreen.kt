package com.echoledger.mobile.ui.v2.assistant

import androidx.activity.compose.BackHandler
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.focus.onFocusChanged
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import com.echoledger.mobile.R
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoCard
import com.echoledger.mobile.ui.v2.components.EchoChip
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoRadio
import com.echoledger.mobile.ui.v2.components.EchoSegmented
import com.echoledger.mobile.ui.v2.components.EchoSettingRow
import com.echoledger.mobile.ui.v2.components.EchoStatus
import com.echoledger.mobile.ui.v2.components.EchoStatusKind
import com.echoledger.mobile.ui.v2.components.EchoSwitch
import com.echoledger.mobile.ui.v2.components.EchoTextField
import com.echoledger.mobile.ui.v2.components.EchoTopBar
import com.echoledger.mobile.ui.v2.settings.hintLine
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import kotlinx.serialization.json.JsonPrimitive

/** What the prep page asks of the tab around it: leaving, starting, practising, the microphone for a quick answer. */
interface PrepHost {
    fun back()

    /** Start: a call recording now gets it at once; otherwise the prep waits for the call. */
    fun start(endOther: Boolean = false)

    /** Practice first, Practice this ([question]: its place among the questions with words), Start practice: the one way to practise. */
    fun practise(question: Int? = null)

    /** A quick question answered by voice (the microphone is asked for first). */
    fun speak(key: String)

    /** Pick a time: the phone's date and time pickers. */
    fun pickTime()

    fun copyConsent()

    /** A session runs elsewhere: end it and do again what was asked (start or practise). */
    fun replace()
}

/** A start under way, the session running elsewhere, or why it didn't happen. */
data class StartUi(val starting: Boolean = false, val busy: Boolean = false, val problem: String? = null)

/**
 * Get ready for one call (V23-24, the desktop's PrepForm, CA-B2/CA-B3): the kind's boxes, then under them the name,
 * when, the answer language and the plan's tiers (with `ca_tiers`); More options holds the old brief's fields; the
 * consent line to say at the start of a meeting; Get ready shows its progress, then "Here's what I understood". Start
 * arms the prep until the call begins ("Ready for your call"); a call already recording gets it at once.
 */
@Composable
fun PrepScreen(
    page: PrepPage,
    session: PrepSession,
    box: BoxActions,
    host: PrepHost,
    modifier: Modifier = Modifier,
    /** A call records now. */
    onCall: Boolean = false,
    start: StartUi = StartUi(),
    projects: List<Pair<String, String>> = emptyList(),
    now: () -> Long = System::currentTimeMillis
) {
    val c = EchoV2.colors
    BackHandler {
        if (page.view == PrepView.Result && page.prep != null && PrepRules.readyState(page.prep) == ReadyState.None) {
            session.show(PrepView.Boxes)
        } else {
            host.back()
        }
    }
    Column(modifier.fillMaxSize().background(c.bgCanvas).testTag(PREP_TAG)) {
        EchoTopBar(stringResource(page.kind.nameRes), onBack = host::back) {
            if (page.prep != null) {
                EchoStatus(stringResource(R.string.ca_saved), EchoStatusKind.Neutral, Modifier.padding(end = EchoTokens.Space.s16))
            }
        }
        val scroll = rememberScrollState()
        LaunchedEffect(page.view) { scroll.scrollTo(0) }
        Column(
            Modifier
                .weight(1f)
                .verticalScroll(scroll)
                .padding(horizontal = EchoTokens.Layout.pagePaddingMobile)
                .padding(bottom = EchoTokens.Space.s24),
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s16)
        ) {
            if (page.view == PrepView.Result && page.prep != null) {
                Understood(page, session, host, onCall, start, now)
            } else {
                Boxes(page, session, box, projects, now)
                Under(page, session, host)
                Actions(page, session, host, onCall, start)
            }
        }
    }
}

/** The kind's boxes, Who for a client or boss meeting, and the project for a meeting. */
@Composable
private fun Boxes(page: PrepPage, session: PrepSession, box: BoxActions, projects: List<Pair<String, String>>, now: () -> Long) {
    val res = LocalContext.current.resources
    val boxes = remember(page.kind) { PrepRules.boxesOf(page.kind) }
    if (page.kind == CallKind.Client) {
        Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
            Text(stringResource(R.string.ca_who), style = EchoV2.type.label, color = EchoV2.colors.textSecondary)
            Row(horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
                Who.entries.forEach { who -> EchoChip(stringResource(who.nameRes), page.who == who, { session.chooseWho(who) }) }
            }
        }
    }
    if (!page.kind.interview) ProjectRow(page, session, projects)
    val limits = session.limits
    boxes.forEachIndexed { i, spec ->
        BoxComposer(
            spec = spec,
            items = PrepRules.itemsOf(page.items, spec.section),
            boxes = boxes,
            actions = box,
            recording = page.recording?.takeIf { it.section == spec.section && it.quick == null },
            otherRecording = page.recording != null && page.recording.section != spec.section,
            error = page.errors[spec.section],
            busy = page.busy == spec.section,
            savedCvs = if (spec.section == "cv") page.library else emptyList(),
            footer = if (i == boxes.lastIndex) PrepRules.limitsLine(res, page.items, limits) else null,
            longest = limits?.voiceSeconds,
            now = now
        )
    }
    page.cvOffer?.let { name -> CvOffer(name, page.busy == PrepSession.CV_SAVE, session) }
    page.errors[PrepSession.CV_SAVE]?.let { Problem(it) }
}

/** "Save this CV for next time?" with its name: Save keeps it in the saved CVs, Not now lets it go (as the desktop's). */
@Composable
private fun CvOffer(name: String, busy: Boolean, session: PrepSession) {
    EchoCard(Modifier.testTag(CV_OFFER_TAG)) {
        Text(stringResource(R.string.ca_cv_offer), style = EchoV2.type.bodyStrong, color = EchoV2.colors.textPrimary)
        Words(name, EchoV2.type.meta)
        Row(horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
            EchoButton(
                stringResource(R.string.ca_save),
                session::saveCv,
                Modifier.testTag(CV_SAVE_TAG),
                loading = busy
            )
            EchoButton(stringResource(R.string.ca_not_now), session::notNowCv, kind = EchoButtonKind.Quiet, enabled = !busy)
        }
    }
}

/** Project (optional), and whether its brief and past calls are used. */
@Composable
private fun ProjectRow(page: PrepPage, session: PrepSession, projects: List<Pair<String, String>>) {
    if (projects.isEmpty() && page.prep?.projectId == null) return
    var choosing by remember { mutableStateOf(false) }
    val chosen = page.prep?.projectId
    val name = projects.firstOrNull { it.first == chosen }?.second
    EchoCard {
        EchoSettingRow(
            stringResource(R.string.ca_project),
            value = name ?: stringResource(R.string.ca_project_none),
            icon = EchoIcons.Projects,
            onClick = { choosing = true }
        )
        if (chosen != null) {
            EchoSwitch(
                checked = page.prep.useProject != false,
                onCheckedChange = session::setUseProject,
                label = stringResource(R.string.ca_use_project),
                supporting = stringResource(R.string.ca_use_project_help)
            )
        }
    }
    if (choosing) {
        EchoBottomSheet(onDismiss = { choosing = false }, title = stringResource(R.string.ca_project)) {
            EchoRadio(chosen == null, {
                choosing = false
                session.setProject(null)
            }, stringResource(R.string.ca_project_none))
            projects.forEach { (id, label) ->
                EchoRadio(chosen == id, {
                    choosing = false
                    session.setProject(id)
                }, label)
            }
        }
    }
}

/** Under the boxes: the name, when, the answer language, the tiers; the level for practice; More options. */
@Composable
private fun Under(page: PrepPage, session: PrepSession, host: PrepHost) {
    val c = EchoV2.colors
    if (page.kind == CallKind.Practice) {
        EchoCard {
            Text(stringResource(R.string.ca_level), style = EchoV2.type.bodyStrong, color = c.textPrimary)
            PracticeLevel.entries.forEach { level ->
                EchoRadio(page.level == level, {
                    session.chooseLevel(level)
                }, stringResource(level.nameRes), supporting = stringResource(level.lineRes))
            }
        }
        return
    }
    EchoCard(Modifier.testTag(UNDER_TAG)) {
        EchoTextField(
            value = page.name,
            onValueChange = session::setName,
            label = stringResource(R.string.ca_your_name),
            supportingText = hintLine(page.name) ?: stringResource(R.string.ca_your_name_hint),
            error = page.errors[PrepSession.NAME],
            modifier = Modifier.fillMaxWidth().onFocusChanged { if (!it.isFocused) session.saveName() }
        )
        Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
            Text(stringResource(R.string.ca_when), style = EchoV2.type.label, color = c.textSecondary)
            EchoSegmented(
                listOf(stringResource(R.string.ca_now), stringResource(R.string.ca_pick_time)),
                if (page.later) 1 else 0,
                { session.setLater(it == 1) },
                label = stringResource(R.string.ca_when)
            )
            if (page.later) {
                val at = page.atMs?.let { isolated(AssistantWordsAt(it)) }
                EchoSettingRow(
                    stringResource(R.string.ca_date_time),
                    value = at ?: stringResource(R.string.ca_choose_date_time),
                    icon = AssistantIcons.Clock,
                    onClick = host::pickTime
                )
            }
        }
        LanguageRow(page.answerLanguage, session::chooseLanguage)
        val tiers = page.tiers
        if (tiers != null && page.tier != null) {
            Column {
                Text(stringResource(R.string.ca_tier_legend), style = EchoV2.type.label, color = c.textSecondary)
                tiers.forEach { tier ->
                    EchoRadio(page.tier == tier, {
                        session.chooseTier(tier)
                    }, stringResource(tier.nameRes), supporting = stringResource(tier.lineRes))
                }
            }
        }
    }
    if (!page.kind.interview) Consent(host)
    MoreOptions(page, session)
}

@Composable
private fun AssistantWordsAt(ms: Long): String {
    val context = LocalContext.current
    return AssistantWords.whenOf(
        ms,
        com.echoledger.mobile.ui.v2.theme.screenLocale(),
        android.text.format.DateFormat.is24HourFormat(context)
    )
}

/** Answers in: English, Roman Urdu, Urdu, Arabic. */
@Composable
private fun LanguageRow(chosen: AnswerLanguage, onChoose: (AnswerLanguage) -> Unit) {
    var open by remember { mutableStateOf(false) }
    EchoSettingRow(stringResource(R.string.ca_answers_in), value = stringResource(chosen.nameRes), icon = EchoIcons.Language, onClick = {
        open =
            true
    })
    if (open) {
        EchoBottomSheet(onDismiss = { open = false }, title = stringResource(R.string.ca_answers_in)) {
            AnswerLanguage.entries.forEach { language ->
                EchoRadio(chosen == language, {
                    open = false
                    onChoose(language)
                }, stringResource(language.nameRes))
            }
        }
    }
}

/** "Say this at the start", in English as it is said, with Copy (meetings; never for an interview). */
@Composable
private fun Consent(host: PrepHost) {
    val c = EchoV2.colors
    EchoCard(Modifier.testTag(CONSENT_TAG)) {
        Text(stringResource(R.string.ca_say_this), style = EchoV2.type.bodyStrong, color = c.textPrimary)
        Text(stringResource(R.string.v2_assist_consent), style = EchoV2.type.body, color = c.textSecondary)
        EchoButton(stringResource(R.string.ca_copy), host::copyConsent, kind = EchoButtonKind.Quiet, icon = EchoIcons.Copy)
    }
}

/** More options (folded): instructions, language help, and the old brief's fields, each kept when left. */
@Composable
private fun MoreOptions(page: PrepPage, session: PrepSession) {
    var open by rememberSaveable { mutableStateOf(false) }
    EchoSettingRow(
        stringResource(R.string.ca_more_options),
        icon = if (open) EchoIcons.Collapse else EchoIcons.Expand,
        onClick = { open = !open },
        modifier = Modifier.testTag(MORE_TAG)
    )
    if (!open) return
    val p = page.prep
    SavedField(
        stringResource(R.string.ca_instructions),
        p?.instructions.orEmpty(),
        "instructions",
        session,
        long = true,
        hint = stringResource(R.string.ca_instructions_hint)
    )
    LanguageHelpRow(p?.languageHelp ?: "off") { session.saveField("language_help", JsonPrimitive(it)) }
    SavedField(stringResource(R.string.ca_field_title), p?.title.orEmpty(), "title", session)
    SavedField(stringResource(R.string.ca_field_with), p?.counterpart.orEmpty(), "counterpart", session, name = true)
    SavedField(stringResource(R.string.ca_field_company), p?.company.orEmpty(), "company", session, name = true)
    SavedField(stringResource(R.string.ca_field_goals), p?.goals.orEmpty(), "goals", session, long = true)
    SavedField(stringResource(R.string.ca_field_done), p?.done.orEmpty(), "done", session, long = true)
    SavedField(stringResource(R.string.ca_field_not_done), p?.notDone.orEmpty(), "not_done", session, long = true)
    SavedField(stringResource(R.string.ca_field_to_discuss), p?.toDiscuss.orEmpty(), "to_discuss", session, long = true)
    page.errors[PrepSession.MORE]?.let { Problem(it) }
}

/** A field of the brief: kept when the person leaves it, when it changed. A [name] is listened for, never its number. */
@Composable
private fun SavedField(
    label: String,
    saved: String,
    key: String,
    session: PrepSession,
    long: Boolean = false,
    hint: String? = null,
    name: Boolean = false
) {
    var value by rememberSaveable(key) { mutableStateOf(saved) }
    EchoTextField(
        value = value,
        onValueChange = { value = it.take(MAX_FIELD) },
        label = label,
        supportingText = if (name) hintLine(value) else hint,
        singleLine = !long,
        modifier = Modifier.fillMaxWidth().onFocusChanged {
            if (!it.isFocused &&
                value != saved
            ) {
                session.saveField(key, JsonPrimitive(value))
            }
        }
    )
}

@Composable
private fun LanguageHelpRow(chosen: String, onChoose: (String) -> Unit) {
    var open by remember { mutableStateOf(false) }
    val options = listOf(
        "off" to R.string.ca_lang_off,
        "urdu" to R.string.ca_lang_urdu,
        "roman_urdu" to R.string.ca_lang_roman_urdu,
        "arabic" to R.string.ca_lang_arabic
    )
    val name = options.firstOrNull { it.first == chosen }?.second ?: R.string.ca_lang_off
    EchoSettingRow(stringResource(R.string.ca_language_help), value = stringResource(name), icon = EchoIcons.Translate, onClick = {
        open =
            true
    })
    if (open) {
        EchoBottomSheet(onDismiss = { open = false }, title = stringResource(R.string.ca_language_help)) {
            options.forEach { (wire, words) ->
                EchoRadio(chosen == wire, {
                    open = false
                    onChoose(wire)
                }, stringResource(words))
            }
        }
    }
}

/** Get ready and Start (Start practice and Get ready for a practice), side by side; the armed line under them. */
@Composable
private fun Actions(page: PrepPage, session: PrepSession, host: PrepHost, onCall: Boolean, start: StartUi) {
    page.errors[PrepSession.GO]?.let { Problem(it) }
    page.errors[PrepSession.RESULT]?.let { Problem(it) }
    start.problem?.let { Problem(it) }
    if (start.busy) Busy(host)
    val going = page.busy == PrepSession.GO
    Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
        if (page.kind == CallKind.Practice) {
            EchoButton(
                stringResource(R.string.ca_start_practice),
                host::practise,
                Modifier.weight(1f).testTag(START_TAG),
                icon = AssistantIcons.Practice,
                loading = start.starting,
                loadingText = stringResource(R.string.ca_starting)
            )
            if (page.items.isNotEmpty()) {
                EchoButton(
                    stringResource(R.string.ca_get_ready),
                    session::prepare,
                    Modifier.weight(1f).testTag(GET_READY_TAG),
                    kind = EchoButtonKind.Secondary,
                    loading = going,
                    loadingText = stringResource(R.string.ca_getting_ready)
                )
            }
        } else {
            EchoButton(
                stringResource(R.string.ca_get_ready),
                session::prepare,
                Modifier.weight(1f).testTag(GET_READY_TAG),
                loading = going,
                loadingText = stringResource(R.string.ca_getting_ready)
            )
            StartButton(page, host, onCall, start, Modifier.weight(1f))
        }
    }
    if (page.armed) Armed()
}

/** Start the call / Start on this call / Start at that time / Ready for your call (done). */
@Composable
internal fun StartButton(
    page: PrepPage,
    host: PrepHost,
    onCall: Boolean,
    start: StartUi,
    modifier: Modifier = Modifier,
    primary: Boolean = false
) {
    val label = when {
        page.armed && !onCall -> R.string.ca_ready_for_call
        onCall -> R.string.ca_start_on_call
        page.later -> R.string.ca_start_at_time
        else -> R.string.ca_start_call
    }
    EchoButton(
        stringResource(label),
        { host.start() },
        modifier.testTag(START_TAG),
        kind = if (primary) EchoButtonKind.Primary else EchoButtonKind.Secondary,
        enabled = !(page.armed && !onCall) && !(page.later && page.atMs == null && !onCall),
        loading = start.starting || page.busy == PrepSession.RESULT,
        loadingText = stringResource(R.string.ca_starting),
        icon = if (page.armed && !onCall) EchoIcons.Check else EchoIcons.Assist
    )
}

@Composable
internal fun Armed() {
    Text(
        stringResource(R.string.ca_armed_line),
        style = EchoV2.type.meta,
        color = EchoV2.colors.success,
        modifier = Modifier.testTag(ARMED_TAG).semantics { liveRegion = LiveRegionMode.Polite }
    )
}

/** A session runs elsewhere: End it and start here. */
@Composable
internal fun Busy(host: PrepHost) {
    EchoCard {
        Text(stringResource(R.string.v2_assist_start_busy), style = EchoV2.type.body, color = EchoV2.colors.textPrimary)
        EchoButton(stringResource(R.string.v2_assist_start_end_other), host::replace, Modifier.fillMaxWidth())
    }
}

/** A brief field's longest (docs/API_ASSIST.md: text fields at most 4,000 characters). */
private const val MAX_FIELD = 4_000

const val PREP_TAG = "assistant-prep"
const val UNDER_TAG = "assistant-under"
const val CONSENT_TAG = "assistant-consent"
const val MORE_TAG = "assistant-more"
const val START_TAG = "assistant-start"
const val GET_READY_TAG = "assistant-get-ready"
const val ARMED_TAG = "assistant-armed"
const val CV_OFFER_TAG = "assistant-cv-offer"
const val CV_SAVE_TAG = "assistant-cv-save"
