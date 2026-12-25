package com.echoledger.mobile.ui.v2.ask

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
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalResources
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import com.echoledger.mobile.R
import com.echoledger.mobile.core.AiFeedback
import com.echoledger.mobile.core.Problems
import com.echoledger.mobile.data.AskAnswerDto
import com.echoledger.mobile.data.CitationDto
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.ui.AskOutcome
import com.echoledger.mobile.ui.AskScope
import com.echoledger.mobile.ui.MainViewModel
import com.echoledger.mobile.ui.v2.components.AnswerVerdict
import com.echoledger.mobile.ui.v2.components.EchoAnswerFeedback
import com.echoledger.mobile.ui.v2.components.EchoBanner
import com.echoledger.mobile.ui.v2.components.EchoBannerKind
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoEmptyState
import com.echoledger.mobile.ui.v2.components.EchoIconButton
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoSectionHeader
import com.echoledger.mobile.ui.v2.components.EchoSegmented
import com.echoledger.mobile.ui.v2.components.EchoSelect
import com.echoledger.mobile.ui.v2.components.EchoSettingRow
import com.echoledger.mobile.ui.v2.components.EchoSkeletonList
import com.echoledger.mobile.ui.v2.components.EchoTextField
import com.echoledger.mobile.ui.v2.components.EchoTopBar
import com.echoledger.mobile.ui.v2.components.formatClock
import com.echoledger.mobile.ui.v2.library.copyToClipboard
import com.echoledger.mobile.ui.v2.shell.VmMessages
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import kotlinx.coroutines.launch

/** Where an Ask stands: nothing asked yet, waiting, an answer, or it couldn't be made. */
sealed interface AskState {
    data object Idle : AskState
    data object Asking : AskState
    data class Answer(val answer: AskAnswerDto) : AskState

    /** [offline]: the phone had no connection; else the server's plain [words], when it gave any. */
    data class Failed(val offline: Boolean = false, val words: String? = null) : AskState
}

/** The core's catch-all failures: the screen says its own "The answer couldn't be made. Try again." instead. */
private val GENERIC = setOf(MainViewModel.ASK_FAILED, Problems.SERVER)

/** The answer's language (`language` on `POST /api/clients/{id}/ask`: en or roman_urdu). */
enum class AskLanguage(val wire: String) {
    English("en"),
    RomanUrdu("roman_urdu");

    companion object {
        /** From the phone's language: Roman Urdu on an Urdu phone (the server writes no Urdu script yet), else English. */
        fun from(language: EchoLanguage) = if (language == EchoLanguage.Urdu) RomanUrdu else English
    }
}

/** The words for a failed Ask: offline, nothing transcribed yet (409 no_transcript), the server's own, or ours. */
private fun failure(res: android.content.res.Resources, outcome: AskOutcome.Failed): AskState.Failed = AskState.Failed(
    offline = outcome.offline,
    words = when {
        outcome.code == "no_transcript" -> res.getString(R.string.v2_ask_nothing_yet)
        outcome.words in GENERIC -> null
        else -> VmMessages.localize(res, outcome.words)
    }
)

/**
 * A thumb or a report on Ask's [answer] (`surface: ask`): a report carries the answer's text (never the question or a
 * transcript), a thumb none.
 */
internal fun askReport(answer: AskAnswerDto, verdict: AnswerVerdict) = AiFeedback.Report(
    surface = AiFeedback.Surface.Ask,
    rating = verdict.rating,
    reason = verdict.reason,
    note = verdict.note,
    excerpt = answer.answer.takeIf { verdict.reason != null }
)

/** The scope "All my recordings" in the picker (`POST /api/ask`, since 2.0.0-o). */
const val EVERYWHERE = ""

/**
 * Ask v2 (behind `ui_v2.ask`, docs/v2/IA.md 4): pick what to ask about (all my recordings, or a project), ask in your own
 * words, get the answer with the recordings it comes from (each opens at its moment). `POST /api/ask` across all of the
 * person's recordings (since 2.0.0-o), `POST /api/clients/{id}/ask` for a project. On the view model's Ask and projects.
 */
@Composable
fun V2AskScreen(
    vm: MainViewModel,
    onOpenAt: (sessionId: String, atMs: Long) -> Unit,
    modifier: Modifier = Modifier,
    /** Ask inside a project's page: the scope is that project, with no picker and no page title. */
    fixedProject: ClientDto? = null,
    /** A file source opens the project it was asked about (its Files); none where no project is known. */
    onOpenFile: ((projectId: String) -> Unit)? = null,
    /** Search's "Ask about “…”": the question to start from, written in and not yet asked (as on the computer). */
    start: String? = null,
    /** [start] is in the field: the shell forgets it, so coming back to Ask later starts empty again. */
    onStarted: () -> Unit = {},
    /** A project's Overview Ask box: [start] is asked at once, in the [fixedProject] (the web's and the desktop's). */
    askAtStart: Boolean = false
) {
    val all by vm.clients.collectAsState()
    val projects = fixedProject?.let { listOf(it) } ?: all
    // Ask across every recording first; a project's page asks that project.
    var selected by rememberSaveable { mutableStateOf(if (fixedProject == null) EVERYWHERE else fixedProject.id) }
    var question by rememberSaveable { mutableStateOf(start.orEmpty()) }
    var state by remember { mutableStateOf<AskState>(AskState.Idle) }
    // The language the app speaks (the account's while signed in), never the phone's own.
    val appLanguage = if (com.echoledger.mobile.ui.v2.account.appLocale().language == "ur") EchoLanguage.Urdu else EchoLanguage.English
    var answerIn by rememberSaveable { mutableStateOf(AskLanguage.from(appLanguage)) }
    val scope = rememberCoroutineScope()
    val res = LocalResources.current
    val ask: (String) -> Unit = { id ->
        state = AskState.Asking
        scope.launch {
            val target = if (id == EVERYWHERE) AskScope.Everywhere else AskScope.Project(id)
            when (val outcome = vm.askOutcome(target, question.trim(), answerIn.wire)) {
                is AskOutcome.Answer -> state = AskState.Answer(outcome.answer)

                // The connection sentence only when offline; else the core's plain words, or ours when they're generic.
                is AskOutcome.Failed -> state = failure(res, outcome)
            }
        }
    }
    LaunchedEffect(start) {
        if (start != null) {
            question = start
            state = AskState.Idle
            onStarted()
            if (askAtStart && fixedProject != null && start.isNotBlank()) ask(fixedProject.id)
        }
    }
    // Whether the server has AI set up (one answer for every project), read from a project's workspace and said before
    // anything is asked, as on the desktop; unknown (no project, or it could not be read) asks as before.
    val probe = selected.takeIf { it != EVERYWHERE } ?: projects.firstOrNull()?.id
    var aiReady by remember { mutableStateOf<Boolean?>(null) }
    LaunchedEffect(probe) { aiReady = probe?.let { vm.aiConfigured(it) } }
    V2AskContent(
        projects = projects,
        selectedId = selected,
        onSelect = {
            // Another project: the answer on screen was about the last one.
            if (it != selected) state = AskState.Idle
            selected = it
        },
        question = question,
        onQuestion = { question = it },
        state = state,
        onAsk = ask,
        everywhere = fixedProject == null,
        onOpenAt = onOpenAt,
        answerIn = answerIn,
        onAnswerIn = { answerIn = it },
        modifier = modifier,
        inProject = fixedProject != null,
        onFeedback = { answer, verdict -> vm.sendAiFeedback(askReport(answer, verdict)) },
        onClear = { state = AskState.Idle },
        onOpenFile = onOpenFile,
        aiReady = aiReady
    )
}

/** Ask without the view model (tests and screenshots). */
@Composable
fun V2AskContent(
    projects: List<ClientDto>,
    selectedId: String?,
    onSelect: (String) -> Unit,
    question: String,
    onQuestion: (String) -> Unit,
    state: AskState,
    onAsk: (projectId: String) -> Unit,
    onOpenAt: (sessionId: String, atMs: Long) -> Unit,
    answerIn: AskLanguage = AskLanguage.English,
    onAnswerIn: (AskLanguage) -> Unit = {},
    modifier: Modifier = Modifier,
    /** Inside a project's page: no title, no scope picker (the project is the scope), and what answers use. */
    inProject: Boolean = false,
    /** "All my recordings" is the picker's first choice ([EVERYWHERE]; since 2.0.0-o). */
    everywhere: Boolean = false,
    /** Thumbs and Report under the answer, and how sending went; none without it. */
    onFeedback: (suspend (AskAnswerDto, AnswerVerdict) -> AiFeedback.Outcome)? = null,
    /** Clear the answer: back to the empty page, the question kept. */
    onClear: () -> Unit = {},
    /** A file source opens the project asked about; across all recordings no one project is known, so it doesn't. */
    onOpenFile: ((projectId: String) -> Unit)? = null,
    /** False: the server has no AI set up, so Ask waits and says why; null: not known, Ask as usual. */
    aiReady: Boolean? = null
) {
    val c = EchoV2.colors
    val fileProject = selectedId?.takeIf { it != EVERYWHERE }
    Column(modifier.fillMaxSize().background(c.bgCanvas)) {
        if (!inProject) {
            EchoTopBar(stringResource(R.string.v2_ask_title), large = true) {
                com.echoledger.mobile.ui.v2.shell.AccountButton()
            }
        }
        if (projects.isEmpty() && !everywhere) {
            EchoEmptyState(
                stringResource(R.string.v2_ask_no_projects_title),
                stringResource(R.string.v2_ask_no_projects_body),
                icon = EchoIcons.Folder
            )
            return@Column
        }
        Column(Modifier.weight(1f).verticalScroll(rememberScrollState())) {
            Column(
                Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile),
                verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
            ) {
                val all = ClientDto(EVERYWHERE, stringResource(R.string.v2_ask_everywhere))
                val choices = if (everywhere) listOf(all) + projects else projects
                val chosen = choices.firstOrNull { it.id == selectedId } ?: choices.first()
                if (inProject) {
                    Text(
                        stringResource(R.string.v2_ws_ask_footer, chosen.name),
                        style = EchoV2.type.caption,
                        color = c.textSecondary,
                        modifier = Modifier.padding(top = EchoTokens.Space.s12)
                    )
                } else {
                    EchoSelect(
                        label = stringResource(R.string.v2_ask_scope),
                        options = choices,
                        selected = chosen,
                        onSelect = { onSelect(it.id) },
                        optionLabel = { it.name }
                    )
                }
                EchoTextField(
                    value = question,
                    onValueChange = onQuestion,
                    label = stringResource(R.string.v2_ask_question),
                    placeholder = stringResource(R.string.v2_ask_question_hint),
                    singleLine = false
                )
                Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)) {
                    Text(stringResource(R.string.v2_ask_answer_in), style = EchoV2.type.label, color = c.textPrimary)
                    EchoSegmented(
                        options = listOf(stringResource(R.string.v2_ask_lang_en), stringResource(R.string.v2_ask_lang_roman_urdu)),
                        selectedIndex = answerIn.ordinal,
                        onSelect = { onAnswerIn(AskLanguage.entries[it]) }
                    )
                }
                EchoButton(
                    stringResource(R.string.v2_ask_ask_button),
                    { onAsk(chosen.id) },
                    Modifier.fillMaxWidth(),
                    enabled = question.isNotBlank() && aiReady != false,
                    loading = state == AskState.Asking,
                    loadingText = stringResource(R.string.v2_ask_asking)
                )
                if (aiReady == false) EchoBanner(stringResource(R.string.v2_ask_no_ai), EchoBannerKind.Warning)
            }
            when (state) {
                AskState.Idle -> EchoEmptyState(
                    stringResource(R.string.v2_ask_empty_title),
                    stringResource(if (everywhere) R.string.v2_ask_empty_body_all else R.string.v2_ask_empty_body),
                    icon = EchoIcons.Ask
                )

                AskState.Asking -> EchoSkeletonList(3, avatar = false)

                is AskState.Failed -> EchoBanner(
                    when {
                        state.offline -> stringResource(R.string.v2_ask_offline)
                        state.words != null -> state.words
                        else -> stringResource(R.string.v2_ask_error)
                    },
                    EchoBannerKind.Error,
                    Modifier.padding(EchoTokens.Layout.pagePaddingMobile),
                    actionLabel = stringResource(R.string.v2_ask_ask_button),
                    onAction = { onAsk(selectedId ?: if (everywhere) EVERYWHERE else projects.first().id) }
                )

                is AskState.Answer -> AnswerPart(
                    state.answer,
                    onOpenAt,
                    onFeedback,
                    onClear,
                    onOpenFile = fileProject?.let { id -> onOpenFile?.let { open -> { open(id) } } }
                )
            }
        }
    }
}

@Composable
private fun AnswerPart(
    answer: AskAnswerDto,
    onOpenAt: (String, Long) -> Unit,
    onFeedback: (suspend (AskAnswerDto, AnswerVerdict) -> AiFeedback.Outcome)? = null,
    onClear: () -> Unit = {},
    onOpenFile: (() -> Unit)? = null
) {
    val c = EchoV2.colors
    val context = LocalContext.current
    // "Copied" until another answer comes, as on the computer.
    var copied by remember(answer.answer) { mutableStateOf(false) }
    // Only the answer is announced when it arrives: the thumbs, Report and the sources below are not read out with it.
    Column {
        Text(
            answer.answer,
            style = EchoV2.type.content(answer.answer, EchoV2.type.body),
            color = c.textPrimary,
            modifier = Modifier
                .padding(horizontal = EchoTokens.Layout.pagePaddingMobile)
                .padding(top = EchoTokens.Space.s16, bottom = if (onFeedback == null) EchoTokens.Space.s16 else EchoTokens.Space.s4)
                .semantics { liveRegion = LiveRegionMode.Polite }
        )
        // Copy answer and Clear the answer, as the computer's Ask has them.
        Row(
            Modifier.padding(horizontal = EchoTokens.Space.s4),
            verticalAlignment = Alignment.CenterVertically
        ) {
            EchoButton(
                stringResource(if (copied) R.string.v2_ask_copied else R.string.v2_ask_copy),
                {
                    copyToClipboard(context, "EchoLedger answer", answer.answer)
                    copied = true
                },
                kind = EchoButtonKind.Quiet,
                icon = EchoIcons.Copy
            )
            EchoIconButton(EchoIcons.Close, stringResource(R.string.v2_ask_clear), onClear)
        }
        onFeedback?.let { send ->
            EchoAnswerFeedback(
                answer,
                onSend = { send(answer, it) },
                modifier = Modifier.padding(horizontal = EchoTokens.Space.s4).padding(bottom = EchoTokens.Space.s8)
            )
        }
        if (answer.citations.isNotEmpty()) {
            EchoSectionHeader(stringResource(R.string.v2_ask_sources))
            answer.citations.forEach { CitationRow(it, onOpenAt, onOpenFile) }
        }
    }
}

@Composable
private fun CitationRow(citation: CitationDto, onOpenAt: (String, Long) -> Unit, onOpenFile: (() -> Unit)? = null) {
    val session = citation.sessionId
    val file = citation.type == "file"
    EchoSettingRow(
        citation.title,
        // A recording's moment ("12:40"), a file's page ("Page 3"), as on the computer.
        value = if (file) citation.page?.let { stringResource(R.string.v2_ask_page, it) } else citation.atMs?.let { formatClock(it) },
        subtitle = citation.quote.takeIf { it.isNotBlank() },
        icon = if (file) EchoIcons.Folder else EchoIcons.Play,
        content = true,
        onClick = if (file) onOpenFile else session?.let { { onOpenAt(it, citation.atMs ?: 0) } }
    )
}

/**
 * A recording's Ask tab (`POST /api/sessions/{id}/ask`, since 2.0.0-o): ask about this recording in your own words; the
 * answer with the moments it comes from, each playing from there ([onPlayFrom]); what the plan, the budget or a missing
 * transcript stops, said plainly.
 */
@Composable
fun V2AskRecording(
    vm: MainViewModel,
    sessionId: String,
    onPlayFrom: (Long) -> Unit,
    modifier: Modifier = Modifier,
    /** The question's start, from words selected in the transcript (UX-23's Ask about this); the person writes the rest. */
    about: String? = null
) {
    var question by rememberSaveable(sessionId) { mutableStateOf("") }
    LaunchedEffect(about) { about?.let { question = it.take(500) } }
    var state by remember(sessionId) { mutableStateOf<AskState>(AskState.Idle) }
    // The language the app speaks (the account's while signed in), never the phone's own.
    val appLanguage = if (com.echoledger.mobile.ui.v2.account.appLocale().language == "ur") EchoLanguage.Urdu else EchoLanguage.English
    var answerIn by rememberSaveable { mutableStateOf(AskLanguage.from(appLanguage)) }
    val scope = rememberCoroutineScope()
    val res = LocalResources.current
    val c = EchoV2.colors
    fun ask() {
        state = AskState.Asking
        scope.launch {
            when (val outcome = vm.askOutcome(AskScope.Recording(sessionId), question.trim(), answerIn.wire)) {
                is AskOutcome.Answer -> state = AskState.Answer(outcome.answer)
                is AskOutcome.Failed -> state = failure(res, outcome)
            }
        }
    }
    Column(modifier.fillMaxWidth()) {
        Column(
            Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s12),
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
        ) {
            Text(stringResource(R.string.v2_ask_recording_help), style = EchoV2.type.meta, color = c.textSecondary)
            EchoTextField(
                value = question,
                onValueChange = { question = it.take(500) },
                label = stringResource(R.string.v2_ask_question),
                placeholder = stringResource(R.string.v2_ask_recording_hint),
                singleLine = false
            )
            Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)) {
                Text(stringResource(R.string.v2_ask_answer_in), style = EchoV2.type.label, color = c.textPrimary)
                EchoSegmented(
                    options = listOf(stringResource(R.string.v2_ask_lang_en), stringResource(R.string.v2_ask_lang_roman_urdu)),
                    selectedIndex = answerIn.ordinal,
                    onSelect = { answerIn = AskLanguage.entries[it] }
                )
            }
            EchoButton(
                stringResource(R.string.v2_ask_ask_button),
                ::ask,
                Modifier.fillMaxWidth(),
                enabled = question.trim().length >= 3,
                loading = state == AskState.Asking,
                loadingText = stringResource(R.string.v2_ask_asking)
            )
        }
        when (val st = state) {
            AskState.Idle -> Unit

            AskState.Asking -> EchoSkeletonList(2, avatar = false)

            is AskState.Failed -> EchoBanner(
                when {
                    st.offline -> stringResource(R.string.v2_ask_offline)
                    st.words != null -> st.words
                    else -> stringResource(R.string.v2_ask_error)
                },
                EchoBannerKind.Error,
                Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile),
                actionLabel = stringResource(R.string.v2_ask_ask_button),
                onAction = ::ask
            )

            // A source in this recording plays from its moment.
            is AskState.Answer -> AnswerPart(
                st.answer,
                { _, at -> onPlayFrom(at) },
                { answer, verdict -> vm.sendAiFeedback(askReport(answer, verdict)) },
                onClear = { state = AskState.Idle }
            )
        }
    }
}
