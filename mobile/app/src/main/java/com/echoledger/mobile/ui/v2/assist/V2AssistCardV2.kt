package com.echoledger.mobile.ui.v2.assist

import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.LocalIndication
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.combinedClickable
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.offset
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.layout.wrapContentHeight
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.selection.selectable
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.InlineTextContent
import androidx.compose.foundation.text.appendInlineContent
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.derivedStateOf
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.setValue
import androidx.compose.runtime.withFrameNanos
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.geometry.CornerRadius
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Rect
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.layout.Layout
import androidx.compose.ui.layout.onPlaced
import androidx.compose.ui.layout.onSizeChanged
import androidx.compose.ui.layout.positionInParent
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.platform.LocalView
import androidx.compose.ui.platform.LocalWindowInfo
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.pluralStringResource
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.disabled
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.selected
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.semantics.text
import androidx.compose.ui.text.AnnotatedString
import androidx.compose.ui.text.Placeholder
import androidx.compose.ui.text.PlaceholderVerticalAlign
import androidx.compose.ui.text.SpanStyle
import androidx.compose.ui.text.TextLayoutResult
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.buildAnnotatedString
import androidx.compose.ui.text.rememberTextMeasurer
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextDirection
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.text.withStyle
import androidx.compose.ui.unit.Constraints
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.IntOffset
import androidx.compose.ui.unit.LayoutDirection
import androidx.compose.ui.unit.constrainWidth
import com.echoledger.mobile.R
import com.echoledger.mobile.core.AiFeedback
import com.echoledger.mobile.recording.PillMachine
import com.echoledger.mobile.ui.design.DropdownMenu
import com.echoledger.mobile.ui.v2.components.EchoAnswerFeedback
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoIconButton
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.ShareCapture
import com.echoledger.mobile.ui.v2.components.ShareCaptureButton
import com.echoledger.mobile.ui.v2.components.ShareCaptureLine
import com.echoledger.mobile.ui.v2.components.scrollFade
import com.echoledger.mobile.ui.v2.components.shareCaptureBorder
import com.echoledger.mobile.ui.v2.shell.sourceName
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.EchoV2Colors
import com.echoledger.mobile.ui.v2.theme.LocalEchoV2Colors
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import kotlinx.coroutines.delay

/**
 * Call Assistant's card v2 on the phone (CA-A2, V23-10, behind `ca_card_v2`), as the desktop's AssistCardV2: Natural
 * first, the header (the live dot, its name, the window's Private or Visible switch, ⋯, make it small), the question in
 * one small grey line and the whole answer in large text, its key words (`⟦ ⟧` from the relay) tinted, never bracketed.
 * Under it the chips the relay takes (Shorter · More detail · Go deeper) and Help me now, always in the same place.
 * Everything else is in ⋯: New answer, Style, Explain the question in, Copy answer, Copy recording notice, and the
 * minutes left. No interview reminder (D9). Older answers fold under "Earlier answers (n)". It floats over the call, so it
 * uses the dark roles.
 *
 * Part 2 (V23-10): a one-click start asks the kind of call (Interview · Client meeting, the last one picked selected;
 * Client meeting brings the recording notice to say, with Copy). Under the chips, where nothing above moves: "New
 * question" or "Better answer ready" with Show (the answer being read is never swapped), and the plan's one line from
 * [HintCodes] (a Go deeper on Free says what it needs, with See plans and Keep fast answers), in captions-only too.
 * TalkBack says "New answer" and the answer once it is finished ([CardV2Speech]); focus on it reads only the answer.
 *
 * Screen help (V23-28, behind `ca_screen_help`): ⋯ turns it on for this call (the first time, its sheet first); then
 * [ScreenHelpPanel] sits under the chips, and the recording notice says it can read what's shared on screen. After the
 * call, its answers stay with Copy all ([ScreenHelpAfterCall]) until the card is closed.
 */
@Composable
fun V2AssistCardV2(
    state: CardState,
    onExpand: (Boolean) -> Unit,
    onSend: (SendKind) -> Unit,
    onCopyConsent: () -> Unit,
    onCopyAnswer: (String) -> Unit,
    onHint: (HintLevel) -> Unit,
    modifier: Modifier = Modifier,
    onFeedback: (suspend (AiFeedback.Report) -> AiFeedback.Outcome)? = null,
    onReporting: (Boolean) -> Unit = {},
    closeReport: Int = 0,
    share: ShareCapture? = null,
    /** The card's first use on this phone: each chip's line shows until one is pressed ([onHelpSeen]). */
    firstUse: Boolean = false,
    onHelpSeen: () -> Unit = {},
    /** The kind of call picked on a one-click start's card. */
    onMeetingType: (MeetingType) -> Unit = {},
    /** Show on "New question" or "Better answer ready". */
    onShowWaiting: () -> Unit = {},
    /** Keep fast answers on the plan's line: it goes (the host also puts it away after its time). */
    onHintSeen: () -> Unit = {},
    /** See plans on the plan's line: the app's Plan page. */
    onSeePlans: () -> Unit = {},
    /** Screen help (V23-28, `ca_screen_help`): null while its flag is off, and then nothing of it shows. */
    screenHelp: ScreenHelpUi? = null,
    /** Screen help on or off for this call, from ⋯. */
    onScreenHelpSwitch: () -> Unit = {},
    /**
     * The recording under the card while it runs, read each second (only the header's time draws again): the header says
     * "● 12:04 · WhatsApp" as the desktop's "● 5:55 · the call's name"; null when nothing records.
     */
    call: () -> CardCall? = { null },
    /** Fix it on "I can't hear the other person yet" (V23-27): call capture's Setup. */
    onFixAudio: () -> Unit = {}
) {
    CompositionLocalProvider(LocalEchoV2Colors provides EchoV2Colors.Dark) {
        CardV2Body(
            state,
            onExpand,
            onSend,
            onCopyConsent,
            onCopyAnswer,
            onHint,
            modifier,
            onFeedback,
            onReporting,
            closeReport,
            share,
            firstUse,
            onHelpSeen,
            CardV2Calls(onMeetingType, onShowWaiting, onHintSeen, onSeePlans, screenHelp, onScreenHelpSwitch, call, onFixAudio)
        )
    }
}

/** Card v2's part 2 answers (V23-10), together so the body's list stays short. */
private class CardV2Calls(
    val onMeetingType: (MeetingType) -> Unit,
    val onShowWaiting: () -> Unit,
    val onHintSeen: () -> Unit,
    val onSeePlans: () -> Unit,
    val screenHelp: ScreenHelpUi? = null,
    val onScreenHelpSwitch: () -> Unit = {},
    val call: () -> CardCall? = { null },
    val onFixAudio: () -> Unit = {}
)

/** The recording under Call Assistant's card: its time, who the call is with and its app, when the phone knows them. */
data class CardCall(val elapsedMs: Long, val who: String? = null, val source: String? = null)

@Composable
private fun CardV2Body(
    state: CardState,
    onExpand: (Boolean) -> Unit,
    onSend: (SendKind) -> Unit,
    onCopyConsent: () -> Unit,
    onCopyAnswer: (String) -> Unit,
    onHint: (HintLevel) -> Unit,
    modifier: Modifier,
    onFeedback: (suspend (AiFeedback.Report) -> AiFeedback.Outcome)?,
    onReporting: (Boolean) -> Unit,
    closeReport: Int,
    share: ShareCapture?,
    firstUse: Boolean,
    onHelpSeen: () -> Unit,
    calls: CardV2Calls
) {
    val c = EchoV2.colors
    // One line inside the card for each chip and Help me now: all of them on first use (until one is pressed), and
    // the one held on a long-press, for a few seconds. Never a tooltip (tooltips show in screen shares).
    var allHelp by remember { mutableStateOf(firstUse) }
    var held by remember { mutableStateOf<Int?>(null) }
    LaunchedEffect(held) {
        if (held != null) {
            delay(CardV2.HELP_MS)
            held = null
        }
    }
    val shape = RoundedCornerShape(EchoTokens.Component.cardRadius)
    // A rewrite tapped waits for the relay's answer (its start or an error), at most 1.5 s, so a double tap sends one.
    var pendingAt by remember(state.sessionId) { mutableStateOf<Int?>(null) }
    LaunchedEffect(pendingAt) {
        if (pendingAt != null) {
            delay(CardV2.REWRITE_WAIT_MS)
            pendingAt = null
        }
    }
    var earlier by remember(state.sessionId) { mutableStateOf(false) }
    var reporting by remember { mutableStateOf(false) }
    val s = state.shown
    val writing = s?.status == SuggestionStatus.Streaming
    val hasAnswer = s != null && s.text.isNotBlank() && !writing && state.rewriteOpen(pendingAt)
    val chips = CardV2.chipsShown(state.rewrites, state.controls, state.upgradeHint)
    // Newest first, each question once (its latest answer) and not the one on the card.
    val older = CardV2.latestByTurn(
        state.suggestions.filter { it.id != state.shownId && it.text.isNotBlank() && it.status == SuggestionStatus.Done }.reversed(),
        s?.turnId
    )
    // One row of chips on the card (D3): while screen help's answer is the newest (after the card's own answer) and
    // offers its chips, the card's three go, Help me now stays; the card's next answer brings them back.
    val screenNewest = state.screenNewest
    val screenChips = screenNewest && calls.screenHelp?.answerChips() == true
    val send = { kind: SendKind ->
        if (kind.rewrite) pendingAt = state.replies
        if (allHelp) {
            allHelp = false
            onHelpSeen()
        }
        onSend(kind)
    }
    Surface(
        shape = shape,
        color = c.bgOverlay,
        contentColor = c.textPrimary,
        border = if (share == null) BorderStroke(EchoTokens.Border.hairline, c.borderDefault) else null,
        shadowElevation = EchoTokens.Space.s8,
        modifier = modifier
            .widthIn(max = EchoTokens.Space.s64 * 6)
            .fillMaxWidth()
            .then(if (share != null) Modifier.shareCaptureBorder(share.hidden, shape) else Modifier)
            .testTag(CARD_V2_TAG)
    ) {
        Column(Modifier.padding(bottom = EchoTokens.Space.s8)) {
            Header(
                state,
                onExpand,
                send,
                onCopyConsent,
                { s?.let { onCopyAnswer(CardV2.plainAnswer(it.text)) } },
                onHint,
                hasAnswer,
                share,
                calls.onMeetingType,
                calls.screenHelp?.looks?.on,
                calls.onScreenHelpSwitch,
                calls.call
            )
            // A one-click start asks what kind of call it is until the first answer, once; then ⋯ keeps the question.
            val asking = state.oneClick && !state.typeAsked && !state.ended && !state.captionsOnly
            // The question's room stays when it goes, so the chips under it don't jump up as the first answer comes.
            var room by remember(state.sessionId) { mutableIntStateOf(0) }
            val roomDp = with(LocalDensity.current) { room.toDp() }
            // The least the answer keeps when the card is short of room: what is above the answer (the question) and
            // its first [lines] lines (two, else one) clear of the fade at the foot, so they are read without scrolling;
            // measured where it is laid out (Nastaliq's lines are taller than its type's line height says).
            var saidTop by remember(state.sessionId) { mutableIntStateOf(0) }
            var saidTwo by remember(state.sessionId) { mutableIntStateOf(0) }
            val said = s != null && s.text.isNotBlank()
            val twoLines = with(LocalDensity.current) { EchoV2.type.body.lineHeight.toPx().toInt() * 2 }
            val clear = with(LocalDensity.current) { (EchoTokens.Space.s24 + EchoTokens.Space.s8).roundToPx() }
            // While it asks, the call's type and its consent sentence keep their whole height too (V23-21): at large text
            // on a small phone the body then scrolls as one, and neither is ever cut. Measured unbounded, as it would
            // be laid out with room.
            var chooser by remember(state.sessionId) { mutableIntStateOf(0) }
            val least = { lines: Int ->
                val two = if (said) maxOf(saidTwo, twoLines) else twoLines
                (if (asking) chooser else 0) + (if (said) saidTop else 0) + two * lines / 2 + clear
            }
            CardBody(least, answer = {
                Column(
                    Modifier
                        .onSizeChanged { if (asking) room = it.height }
                        .then(if (asking) Modifier else Modifier.heightIn(min = roomDp))
                ) {
                    if (asking) {
                        Box(
                            Modifier
                                .wrapContentHeight(Alignment.Top, unbounded = true)
                                .onSizeChanged { chooser = it.height }
                        ) {
                            TypeChooser(
                                state.meetingType,
                                calls.onMeetingType,
                                onCopyConsent,
                                screenOn = calls.screenHelp?.looks?.on == true
                            )
                        }
                    }
                    val large = com.echoledger.mobile.ui.v2.theme.largeText()
                    // About one line of the answer (its body type), and the gap above it.
                    val answerLine = with(LocalDensity.current) {
                        EchoV2.type.body.lineHeight.toPx().toInt() + EchoTokens.Space.s4.roundToPx()
                    }
                    // An open report gets the room it needs (the card grows while the person writes it), and comes into view
                    // with the reported answer's last line still above it, so it is clear which answer it is about.
                    val scroll = rememberScrollState()
                    var lastLine by remember { mutableIntStateOf(0) }
                    LaunchedEffect(reporting) {
                        if (reporting) {
                            withFrameNanos { }
                            scroll.animateScrollTo(minOf(scroll.maxValue, lastLine))
                        }
                    }
                    val answerRoom = when {
                        reporting -> EchoTokens.Space.s64 * 8
                        large -> EchoTokens.Space.s64 * 6
                        else -> EchoTokens.Space.s64 * 4
                    }
                    val inset = with(LocalDensity.current) { EchoTokens.Space.s4.roundToPx() }
                    // Opening the earlier answers brings them into view: their fold row just under the top's fade, so the
                    // first one never sits under the bottom's fade (as much as the column can scroll).
                    var foldTop by remember { mutableIntStateOf(0) }
                    val fade = with(LocalDensity.current) { EchoTokens.Space.s24.roundToPx() }
                    LaunchedEffect(earlier) {
                        if (earlier) {
                            withFrameNanos { }
                            scroll.animateScrollTo(minOf(scroll.maxValue, (foldTop - fade).coerceAtLeast(0)))
                        }
                    }
                    Column(
                        Modifier
                            .heightIn(max = answerRoom)
                            .scrollFade(scroll)
                            .verticalScroll(scroll)
                            .padding(horizontal = EchoTokens.Space.s16, vertical = EchoTokens.Space.s4)
                            .testTag(CARD_V2_ANSWER_TAG),
                        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)
                    ) {
                        // The plan's line says it already (a V23-21 relay sends both): the mode's own note stays away.
                        state.modeChange?.takeUnless { HintCodes.coversModeChange(state.hint) }?.let { change ->
                            modeNote(change)?.let { Text(it, style = EchoV2.type.meta, color = c.textSecondary) }
                        }
                        // Only the person's voice (a mono recording): one line says what to do, and nothing says to wait.
                        val paused = state.autoPaused && s == null && !state.ended && !state.captionsOnly
                        if (paused) {
                            Text(
                                stringResource(R.string.cv2_paused),
                                style = EchoV2.type.meta,
                                color = c.textSecondary,
                                modifier = Modifier.testTag(CARD_V2_PAUSED_TAG)
                            )
                        }
                        val question = s?.turnId?.let { state.turns[it] }
                        question?.let {
                            val words = CardV2.plainAnswer(it)
                            Text(words, style = EchoV2.type.content(words, EchoV2.type.caption), color = c.textSecondary)
                        }
                        // As the desktop's: the last answer stays when the call ends (the end said under it), and captions
                        // only shows none.
                        when {
                            state.captionsOnly -> Unit

                            // TalkBack says each answer once, when it is finished ("New answer: …", [SaysNewAnswer]), never word
                            // by word as it comes and never the notes around it; focus on it reads the answer alone.
                            s != null && s.text.isNotBlank() -> {
                                SaysNewAnswer(s)
                                Column(
                                    Modifier
                                        .testTag(CARD_V2_SAID_TAG)
                                        .semantics(mergeDescendants = true) {}
                                        .onPlaced { place ->
                                            // Where the answer's last line starts, in the scrolled column (its top padding too),
                                            // and where the answer starts.
                                            val top = inset + place.positionInParent().y.toInt()
                                            lastLine = top + place.size.height - answerLine
                                            saidTop = top
                                        }
                                ) { Answer(s.text) { saidTwo = it } }
                            }

                            state.ended -> Unit

                            writing -> Text(stringResource(R.string.cv2_writing), style = EchoV2.type.meta, color = c.textSecondary)

                            state.skipped -> Text(stringResource(R.string.cv2_no_reply), style = EchoV2.type.meta, color = c.textSecondary)

                            paused -> Unit

                            // As the desktop's: "Listening…" as a heading with its dot, then what comes here.
                            state.problem == null -> {
                                if (state.turns.isEmpty()) Listening()
                                Text(stringResource(R.string.cv2_waiting), style = EchoV2.type.meta, color = c.textSecondary)
                            }
                        }
                        if (state.ended) Text(stringResource(R.string.v2_assist_ended), style = EchoV2.type.meta, color = c.textSecondary)
                        problemLine(state)?.let { Text(it, style = EchoV2.type.meta, color = c.warning) }
                        // Under the answer shown: how it was (thumbs and Report), then the earlier answers, folded.
                        if (onFeedback != null && !state.captionsOnly && s != null && s.status == SuggestionStatus.Done &&
                            s.text.isNotBlank()
                        ) {
                            EchoAnswerFeedback(
                                s.id,
                                onSend = { onFeedback(assistReport(state, s, it)) },
                                reportInset = EchoTokens.Space.s0,
                                tightReasons = true,
                                closeRequests = closeReport,
                                onReporting = {
                                    reporting = it
                                    onReporting(it)
                                }
                            )
                        }
                        if (older.isNotEmpty()) {
                            val words = stringResource(R.string.cv2_earlier, older.size)
                            val foldState = stringResource(if (earlier) R.string.cv2_open else R.string.cv2_closed)
                            Row(
                                Modifier
                                    .onPlaced { foldTop = inset + it.positionInParent().y.toInt() }
                                    .heightIn(min = EchoTokens.Layout.controlTouchMin)
                                    .clickable(role = Role.Button) { earlier = !earlier }
                                    .semantics(mergeDescendants = true) { stateDescription = foldState },
                                verticalAlignment = Alignment.CenterVertically,
                                horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)
                            ) {
                                // The arrow points along the reading direction (it mirrors in Urdu), down while open.
                                Icon(
                                    if (earlier) EchoIcons.Expand else EchoIcons.Unfold,
                                    null,
                                    Modifier.size(EchoTokens.Icon.sm),
                                    tint = c.textSecondary
                                )
                                Text(words, style = EchoV2.type.label, color = c.textSecondary)
                            }
                            if (earlier) {
                                // As the desktop's, by the question each answered: its words over its latest answer.
                                older.forEach { o ->
                                    Column(
                                        Modifier.padding(bottom = EchoTokens.Space.s8).testTag(CARD_V2_EARLIER_GROUP_TAG),
                                        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)
                                    ) {
                                        val asked = o.turnId?.let { state.turns[it] }?.let(CardV2::plainAnswer)
                                        if (!asked.isNullOrBlank()) {
                                            Text(asked, style = EchoV2.type.content(asked, EchoV2.type.caption), color = c.textSecondary)
                                        }
                                        val words = CardV2.answerLines(o.text).joinToString(" ") { it.text }
                                        KeyedText(
                                            keyed(words),
                                            style = EchoV2.type.content(words, EchoV2.type.meta),
                                            color = c.textSecondary
                                        )
                                    }
                                }
                            }
                        }
                    }
                }
            }) {
                val live = !state.captionsOnly && !state.ended
                if (live) {
                    // One row with Help me now at its end when they fit; else the chips share one row in equal widths and Help
                    // me now takes the whole width under them. Help me now is there in every state. While only the person's
                    // voice is recorded the chips come with the first answer: all the relay takes, or none.
                    val chipsShown = !(state.autoPaused && s == null) && !screenChips
                    // Go deeper on a plan without it: its lock says so before the press brings the plan's line.
                    val deeperLocked = state.upgradeHint && state.rewrites?.contains("deeper") != true
                    ChipsAndHelp(
                        Modifier.padding(start = EchoTokens.Space.s8, top = EchoTokens.Space.s4, end = EchoTokens.Space.s8).fillMaxWidth()
                    ) {
                        if (chipsShown && chips.shorter) {
                            CardChip(stringResource(R.string.v2_assist_shorter), hasAnswer, {
                                held = R.string.cv2_help_shorter
                            }) {
                                send(SendKind.Shorter)
                            }
                        }
                        if (chipsShown && chips.detailed) {
                            CardChip(stringResource(R.string.cv2_more_detail), hasAnswer, {
                                held = R.string.cv2_help_detail
                            }) {
                                send(SendKind.Detailed)
                            }
                        }
                        if (chipsShown && chips.deeper) {
                            CardChip(
                                stringResource(R.string.cv2_go_deeper),
                                hasAnswer,
                                { held = R.string.cv2_help_deeper },
                                locked = deeperLocked
                            ) { send(SendKind.Deeper) }
                        }
                        CardChip(
                            stringResource(R.string.v2_assist_help_now),
                            enabled = true,
                            onLongClick = { held = R.string.cv2_help_now },
                            primary = true,
                            modifier = Modifier.testTag(CARD_V2_HELP_TAG)
                        ) { send(SendKind.HelpNow) }
                    }
                    // Under the chips, so nothing above them moves: the waiting answer's bar, then the plan's line.
                    WaitingBar(state, calls.onShowWaiting)
                }
                // The call's own lines (V23-27), in captions only too: the other side unheard, the connection down.
                CallLines(state, calls.onFixAudio)
                // In captions-only too: the minutes line comes just before it, and is the card's reason for it.
                PlanLine(state.hint, calls.onHintSeen, calls.onSeePlans)
                if (live) {
                    val lines = when {
                        held != null -> listOf(held!!)

                        allHelp -> listOfNotNull(
                            R.string.cv2_help_shorter.takeIf { chips.shorter && !screenChips },
                            R.string.cv2_help_detail.takeIf { chips.detailed && !screenChips },
                            R.string.cv2_help_deeper.takeIf { chips.deeper && !screenChips },
                            R.string.cv2_help_now
                        )

                        else -> emptyList()
                    }
                    // Always there (empty when no line shows), so TalkBack says a line that comes as it comes.
                    Column(
                        Modifier
                            .then(
                                if (lines.isNotEmpty()) {
                                    Modifier.padding(
                                        horizontal = EchoTokens.Space.s16,
                                        vertical = EchoTokens.Space.s4
                                    ).testTag(CARD_V2_CHIP_HELP_TAG)
                                } else {
                                    Modifier
                                }
                            )
                            .semantics { liveRegion = LiveRegionMode.Polite },
                        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s2)
                    ) {
                        lines.forEach { Text(stringResource(it), style = EchoV2.type.meta, color = c.textSecondary) }
                    }
                    // Screen help under the chips (V23-28): only while it is on for this call (or its first-time sheet shows).
                    calls.screenHelp?.let { ScreenHelpPanel(it, closeReport, newest = screenNewest) }
                }
                // After the call: this call's screen help answers, with Copy all, until the card is closed.
                if (state.ended) calls.screenHelp?.let { ScreenHelpAfterCall(state.screen.finished, it.actions) }
                // The header's switch says Private already: the line only when it has something to say (Visible, a window
                // that couldn't be kept private, the account's switch).
                if (share != null) {
                    ShareCaptureLine(
                        share.hidden,
                        Modifier.padding(horizontal = EchoTokens.Space.s16, vertical = EchoTokens.Space.s4),
                        style = EchoV2.type.meta,
                        privateColor = c.success,
                        visibleColor = c.warning,
                        window = share.window,
                        failedColor = c.danger,
                        actionColor = c.accentText,
                        quiet = true
                    )
                }
            }
        }
    }
}

/**
 * The card under its header: [answer], then [rest] (the chips, Help me now, the plan's line and what comes under them).
 * Where the card's height is bounded (its window), [rest] keeps its whole height and the answer takes the room it leaves
 * (scrolling in it), at least [least] of two lines, or of one where two would push [rest] past the card's foot (Urdu at
 * the largest text on a small phone): the foot then never cuts through Help me now's words. When even one line doesn't
 * fit, the body scrolls as one, its edges faded: the plan's line and its buttons are never cut off.
 */
@Composable
private fun CardBody(least: (lines: Int) -> Int, answer: @Composable () -> Unit, rest: @Composable () -> Unit) {
    BoxWithConstraints {
        val bounded = constraints.hasBoundedHeight
        val viewport = constraints.maxHeight
        val scroll = rememberScrollState()
        Layout(
            content = {
                Column { answer() }
                Column { rest() }
            },
            modifier = if (bounded) Modifier.scrollFade(scroll).verticalScroll(scroll) else Modifier
        ) { measurables, c ->
            val under = measurables[1].measure(c.copy(minHeight = 0, maxHeight = Constraints.Infinity))
            val left = viewport - under.height
            val room = when {
                !bounded -> Constraints.Infinity
                left >= least(1) -> left
                else -> least(2)
            }
            val above = measurables[0].measure(c.copy(minHeight = 0, maxHeight = room))
            layout(c.constrainWidth(maxOf(above.width, under.width)), above.height + under.height) {
                above.placeRelative(0, 0)
                under.placeRelative(0, above.height)
            }
        }
    }
}

/** The header: ● and the name, the window's switch, ⋯ (its menu inside the card's window) and make it small. */
@Composable
private fun Header(
    state: CardState,
    onExpand: (Boolean) -> Unit,
    send: (SendKind) -> Unit,
    onCopyConsent: () -> Unit,
    onCopyAnswer: () -> Unit,
    onHint: (HintLevel) -> Unit,
    hasAnswer: Boolean,
    share: ShareCapture?,
    onMeetingType: (MeetingType) -> Unit,
    /** Screen help's switch for this call; null while its flag is off. */
    screenOn: Boolean? = null,
    onScreenHelpSwitch: () -> Unit = {},
    call: () -> CardCall? = { null }
) {
    val c = EchoV2.colors
    var menu by remember { mutableStateOf<String?>(null) }
    val title = stringResource(R.string.v2_assist_title)
    // While a recording runs: its time, then who the call is with or its app (else the card's name), as the desktop's
    // "● 5:55 · the call's name". Only a change of name draws the header again; the time draws on its own.
    val res = LocalContext.current.resources
    val recording by rememberUpdatedState(call)
    val name by remember(state.ended, title, res) {
        derivedStateOf {
            if (state.ended) null else recording()?.let { CardV2.callName(it.who, it.source) { wire -> sourceName(res, wire) } ?: title }
        }
    }
    val running = name != null
    // Past an hour the time is "1:02:33": its room is measured again once, on the hour, never each second.
    val long by remember { derivedStateOf { (recording()?.elapsedMs ?: 0L) >= CardV2.HOUR_MS } }
    // The switch shows its icon alone when its word would push the name out (large text, a narrow phone), when it would
    // stand taller than the header's row (Urdu's taller letters), and always for Urdu at large text: the name is never
    // cut to its first word, and the switch never reaches the card's top edge.
    val rtl = LocalLayoutDirection.current == LayoutDirection.Rtl
    // The header's own width (the card is narrower than the phone where the window is): 0 until it is laid out.
    var width by remember { mutableIntStateOf(0) }
    val compact = share != null && (
        (rtl && com.echoledger.mobile.ui.v2.theme.largeText()) ||
            headerTight(
                if (running) (if (long) CardV2.TIME_ROOM_LONG else CardV2.TIME_ROOM) + name else title,
                stringResource(if (share.hidden) R.string.share_private else R.string.share_visible),
                width
            )
        )
    Row(
        Modifier
            .onSizeChanged { width = it.width }
            .padding(start = EchoTokens.Space.s16, top = EchoTokens.Space.s4, bottom = EchoTokens.Space.s4),
        verticalAlignment = Alignment.CenterVertically
    ) {
        // The dot by the name's first line: centred on it when the name takes two lines too.
        var firstLine by remember { mutableIntStateOf(0) }
        val dot = with(LocalDensity.current) { EchoTokens.Component.statusDotSize.roundToPx() }
        Row(Modifier.weight(1f)) {
            Box(
                Modifier
                    .offset { IntOffset(0, ((firstLine - dot) / 2).coerceAtLeast(0)) }
                    .size(EchoTokens.Component.statusDotSize)
                    .background(if (state.ended) c.borderStrong else c.success, CircleShape)
            )
            SessionLine(
                call.takeIf { running },
                name ?: title,
                { firstLine = it },
                Modifier
                    .weight(1f)
                    .padding(start = EchoTokens.Space.s8, end = EchoTokens.Space.s8)
                    .semantics { heading() }
                    .testTag(CARD_V2_SESSION_TAG)
            )
        }
        if (share != null) ShareCaptureButton(share, textStyle = EchoV2.type.caption, compact = compact)
        Box {
            EchoIconButton(EchoIcons.More, stringResource(R.string.cv2_more), { menu = "main" }, tint = c.textSecondary)
            // Raised over the card: its own surface and shadow, the card's hairline and corners.
            DropdownMenu(
                expanded = menu != null,
                onDismissRequest = { menu = null },
                shape = RoundedCornerShape(EchoTokens.Component.cardRadius),
                containerColor = c.bgOverlay,
                shadowElevation = EchoTokens.Space.s8,
                border = BorderStroke(EchoTokens.Border.hairline, c.borderDefault)
            ) {
                val pick = { run: () -> Unit ->
                    menu = null
                    run()
                }
                when (menu) {
                    "style" -> {
                        CardV2.STYLES.forEach { (level, words) ->
                            val chosen = state.hintLevel == level
                            DropdownMenuItem(
                                text = { Text(stringResource(words)) },
                                onClick = { pick { onHint(level) } },
                                leadingIcon = {
                                    if (chosen) {
                                        Icon(EchoIcons.Check, null, Modifier.size(EchoTokens.Icon.md))
                                    } else {
                                        Box(Modifier.size(EchoTokens.Icon.md))
                                    }
                                },
                                modifier = Modifier.semantics { selected = chosen }
                            )
                        }
                    }

                    "type" -> {
                        CardV2.TYPES.forEach { (type, words) ->
                            val chosen = state.meetingType == type
                            DropdownMenuItem(
                                text = { Text(stringResource(words)) },
                                onClick = { pick { onMeetingType(type) } },
                                leadingIcon = {
                                    if (chosen) {
                                        Icon(EchoIcons.Check, null, Modifier.size(EchoTokens.Icon.md))
                                    } else {
                                        Box(Modifier.size(EchoTokens.Icon.md))
                                    }
                                },
                                modifier = Modifier.semantics { selected = chosen }
                            )
                        }
                    }

                    "explain" -> {
                        listOf(
                            SendKind.Translate to R.string.cv2_urdu,
                            SendKind.TranslateRomanUrdu to R.string.cv2_roman_urdu,
                            SendKind.TranslateArabic to R.string.cv2_arabic
                        ).forEach { (kind, words) ->
                            DropdownMenuItem(text = { Text(stringResource(words)) }, onClick = { pick { send(kind) } })
                        }
                    }

                    else -> {
                        val live = !state.captionsOnly && !state.ended
                        DropdownMenuItem(
                            text = { Text(stringResource(R.string.cv2_new_answer)) },
                            enabled = hasAnswer && live,
                            onClick = { pick { send(SendKind.Regenerate) } }
                        )
                        DropdownMenuItem(
                            text = { Text(stringResource(R.string.cv2_style)) },
                            trailingIcon = { Icon(EchoIcons.Next, null, Modifier.size(EchoTokens.Icon.md)) },
                            enabled = live,
                            onClick = { menu = "style" }
                        )
                        // A one-click start's kind of call, changed after its first answer.
                        if (state.oneClick && live) {
                            DropdownMenuItem(
                                text = { Text(stringResource(R.string.cv2_type_label)) },
                                trailingIcon = { Icon(EchoIcons.Next, null, Modifier.size(EchoTokens.Icon.md)) },
                                onClick = { menu = "type" }
                            )
                        }
                        DropdownMenuItem(
                            text = { Text(stringResource(R.string.cv2_explain)) },
                            trailingIcon = { Icon(EchoIcons.Next, null, Modifier.size(EchoTokens.Icon.md)) },
                            enabled = live && state.turns.isNotEmpty(),
                            onClick = { menu = "explain" }
                        )
                        DropdownMenuItem(
                            text = { Text(stringResource(R.string.cv2_copy_answer)) },
                            enabled = hasAnswer,
                            onClick = { pick(onCopyAnswer) }
                        )
                        DropdownMenuItem(text = { Text(stringResource(R.string.cv2_copy_notice)) }, onClick = { pick(onCopyConsent) })
                        // Screen help for this call: off by default, on only when the person turns it on (V23-28).
                        if (screenOn != null && live) {
                            DropdownMenuItem(
                                text = { Text(stringResource(if (screenOn) R.string.sh_menu_on else R.string.sh_menu_off)) },
                                onClick = { pick(onScreenHelpSwitch) },
                                modifier = Modifier.testTag(CARD_V2_SCREEN_SWITCH_TAG).semantics { selected = screenOn }
                            )
                        }
                        // Information only: never a button. The phone never names a model's maker (P-001).
                        val minutes = state.secondsLeft?.let { (it / 60).toInt() }
                        if (minutes != null) HorizontalDivider()
                        minutes?.let {
                            Text(
                                pluralStringResource(R.plurals.cv2_minutes_left, it, it),
                                style = EchoV2.type.meta,
                                color = c.textSecondary,
                                modifier = Modifier.padding(horizontal = EchoTokens.Space.s12, vertical = EchoTokens.Space.s4)
                            )
                        }
                    }
                }
            }
        }
        EchoIconButton(EchoIcons.Expand, stringResource(R.string.v2_assist_collapse), { onExpand(false) }, tint = c.textSecondary)
    }
}

/**
 * A chip (or, [primary], Help me now): a press does it, a long-press shows its one line inside the card (TalkBack offers
 * it as "Show what it does").
 */
@OptIn(androidx.compose.foundation.ExperimentalFoundationApi::class)
@Composable
internal fun CardChip(
    words: String,
    enabled: Boolean,
    /** Shows the chip's line; null for a chip with none (TalkBack then offers no "Show what it does"). */
    onLongClick: (() -> Unit)?,
    primary: Boolean = false,
    modifier: Modifier = Modifier,
    /** Its sides, kept wherever it is laid out: its words never touch its edge. */
    sidePadding: Dp = EchoTokens.Space.s8,
    /** Not in the person's plan: a lock before its words (the press brings the plan's line). */
    locked: Boolean = false,
    onClick: () -> Unit
) {
    val c = EchoV2.colors
    val shape = RoundedCornerShape(EchoTokens.Component.cardRadius / 2)
    val notInPlan = stringResource(R.string.cv2_not_in_plan)
    // Nastaliq's strokes reach past a word's measured width: in Urdu each side is s4 wider, so they never touch the edge.
    val overhang = if (LocalLayoutDirection.current == LayoutDirection.Rtl) EchoTokens.Space.s4 else EchoTokens.Space.s0
    // A chip waiting for an answer still says what it does on a long-press: only its press is off (and it says so).
    Box(
        modifier
            .heightIn(min = EchoTokens.Layout.controlTouchMin)
            .clip(shape)
            .then(
                if (primary) {
                    Modifier.background(if (enabled) c.accent else c.bgSubtle, shape)
                } else {
                    Modifier.border(EchoTokens.Border.hairline, c.borderDefault, shape)
                }
            )
            .combinedClickable(
                interactionSource = remember { MutableInteractionSource() },
                indication = if (enabled) LocalIndication.current else null,
                role = Role.Button,
                onLongClickLabel = if (onLongClick != null) stringResource(R.string.cv2_show_help) else null,
                onLongClick = onLongClick,
                onClick = { if (enabled) onClick() }
            )
            .semantics {
                if (!enabled) disabled()
                if (locked) stateDescription = notInPlan
            }
            // Above and below its words too: a chip whose words take two lines never has them touch its border.
            .padding(horizontal = sidePadding + overhang, vertical = EchoTokens.Space.s8),
        contentAlignment = Alignment.Center
    ) {
        val colour = when {
            !enabled -> c.textDisabled
            primary -> c.textOnAccent
            else -> c.textPrimary
        }
        if (locked) {
            // The lock is part of the words' first line, so it stays beside them when they wrap at large text.
            val icon = with(LocalDensity.current) { EchoTokens.Icon.sm.toSp() }
            val rtl = LocalLayoutDirection.current == LayoutDirection.Rtl
            Text(
                buildAnnotatedString {
                    appendInlineContent(LOCK, LOCK)
                    append(" ")
                    append(words)
                },
                style = EchoV2.type.label,
                color = colour,
                textAlign = TextAlign.Center,
                inlineContent = mapOf(
                    // On Nastaliq's tall lines the middle of the line is above its letters: there it sits on the baseline.
                    LOCK to
                        InlineTextContent(
                            Placeholder(
                                icon,
                                icon,
                                if (rtl) PlaceholderVerticalAlign.AboveBaseline else PlaceholderVerticalAlign.TextCenter
                            )
                        ) {
                            Icon(EchoIcons.Lock, null, Modifier.fillMaxSize(), tint = colour)
                        }
                ),
                modifier = Modifier.clearAndSetSemantics { text = AnnotatedString(words) }
            )
        } else {
            Text(words, style = EchoV2.type.label, color = colour, textAlign = TextAlign.Center)
        }
    }
}

/** The lock's place in a locked chip's words. */
private const val LOCK = "lock"

/**
 * The card's chips and Help me now (the last child): in one row, Help me now at its end, when they fit with roomy sides
 * (s12, else s8); else the chips share one row in equal widths (a long name wraps inside its chip, never cut) and Help me
 * now takes the whole width under them. Each child keeps its own sides (s8), so stacked its words never touch its edge.
 * At large text they are always stacked: a word's measured width leaves out how far Nastaliq's strokes reach past it.
 * Where a chip's longest word wouldn't fit its share of the row, the chips go one under another, each the whole width:
 * a word is never broken. At large text, in English and Urdu alike, they go one under another as soon as a chip's words
 * would take a second line in its share: a row of tall two-line chips is harder to read than one chip a line.
 */
@Composable
private fun ChipsAndHelp(modifier: Modifier, content: @Composable () -> Unit) {
    val stack = com.echoledger.mobile.ui.v2.theme.largeText()
    val gap = EchoTokens.Space.s4
    val roomy = EchoTokens.Space.s12
    val tight = EchoTokens.Space.s8
    // Each chip keeps its own sides (s8) in either layout: in one row only what goes beyond them is added.
    val own = EchoTokens.Space.s8
    Layout(content, modifier.testTag(CARD_V2_CHIPS_TAG)) { measurables, constraints ->
        val max = constraints.maxWidth
        val gapPx = gap.roundToPx()
        val ownPx = own.roundToPx()
        val natural = measurables.map { it.maxIntrinsicWidth(Constraints.Infinity) }
        val extra = if (stack) {
            null
        } else {
            listOf(roomy, tight).map { it.roundToPx() - ownPx }.firstOrNull { more ->
                natural.sumOf { it + 2 * more } + gapPx * (measurables.size - 1) <= max
            }
        }
        val chips = measurables.dropLast(1)
        val help = measurables.last()
        if (extra != null) {
            // Each as wide as its words and its sides, all of one height.
            val widths = natural.map { it + 2 * extra }
            val height = measurables.mapIndexed { i, m -> m.minIntrinsicHeight(widths[i]) }.max()
            val placed = measurables.mapIndexed { i, m -> m.measure(Constraints.fixed(widths[i], height)) }
            layout(max, height) {
                var x = 0
                placed.dropLast(1).forEach {
                    it.placeRelative(x, 0)
                    x += it.width + gapPx
                }
                placed.last().let { it.placeRelative(max - it.width, 0) }
            }
        } else {
            val shared = if (chips.isEmpty()) 0 else (max - gapPx * (chips.size - 1)) / chips.size
            // A chip's min intrinsic width is its longest word and its sides; its max, all its words on one line.
            val fits = chips.all {
                (if (stack) it.maxIntrinsicWidth(Constraints.Infinity) else it.minIntrinsicWidth(Constraints.Infinity)) <= shared
            }
            val perRow = if (fits) chips.size.coerceAtLeast(1) else 1
            val each = if (perRow == 1) max else shared
            val chipHeight = chips.maxOfOrNull { it.minIntrinsicHeight(each) } ?: 0
            val placedChips = chips.map { it.measure(Constraints.fixed(each, chipHeight)) }
            val placedHelp = help.measure(Constraints.fixed(max, help.minIntrinsicHeight(max)))
            val rows = (chips.size + perRow - 1) / perRow
            val top = rows * (chipHeight + gapPx)
            layout(max, top + placedHelp.height) {
                placedChips.forEachIndexed { i, it -> it.placeRelative((i % perRow) * (each + gapPx), (i / perRow) * (chipHeight + gapPx)) }
                placedHelp.placeRelative(0, top)
            }
        }
    }
}

/**
 * The header's name: while a recording runs its time first, as the desktop's "● 5:55 · the call's name", in one line
 * that wraps as words do (up to two lines rather than cut, at any text size). The time is read here each second, so only
 * this line draws again. [onFirstLine] hears its first line's height, for the dot beside it.
 */
@Composable
private fun SessionLine(call: (() -> CardCall?)?, words: String, onFirstLine: (Int) -> Unit, modifier: Modifier) {
    val at = call?.invoke()
    val line = buildAnnotatedString {
        if (at != null) {
            // Digits of one width, so the name doesn't move as the seconds go.
            withStyle(SpanStyle(fontFamily = EchoV2.type.latin, fontFeatureSettings = "tnum")) { append(PillMachine.timer(at.elapsedMs)) }
            // In the Latin face too: Nastaliq's spaces are a hair wide, so in Urdu the dot touched the name.
            withStyle(SpanStyle(fontFamily = EchoV2.type.latin)) { append(CardV2.SEPARATOR) }
        }
        append(EchoV2.type.latinRuns(words))
    }
    Text(
        line,
        style = EchoV2.type.label,
        color = EchoV2.colors.textSecondary,
        maxLines = 2,
        overflow = TextOverflow.Ellipsis,
        onTextLayout = { if (it.lineCount > 0) onFirstLine(it.getLineBottom(0).toInt()) },
        modifier = modifier
    )
}

/**
 * Whether the card's header is tight for the name and the switch's word together, or the switch with its word would
 * stand taller than the header's row (then the switch shows its icon).
 */
@Composable
private fun headerTight(title: String, state: String, header: Int): Boolean {
    val measurer = rememberTextMeasurer()
    val label = EchoV2.type.label
    val caption = EchoV2.type.caption
    val density = LocalDensity.current
    val width = LocalWindowInfo.current.containerSize.width
    val (words, tall) = remember(title, state, label, caption, density) {
        val name = measurer.measure(title, label, maxLines = 1).size
        val word = measurer.measure(state, caption, maxLines = 1).size
        // The row is as tall as its buttons (or the name, if taller); the switch is its word and its ring's sides.
        val row = maxOf(name.height, with(density) { EchoTokens.Layout.controlTouchMin.roundToPx() })
        val pill = word.height + with(density) { (EchoTokens.Space.s4 * 2).roundToPx() }
        (name.width + word.width) to (pill > row)
    }
    if (tall) return true
    // Around them: the card's sides, the dot, the switch's icon and ring, ⋯ and make it small.
    val around = with(density) {
        (
            EchoTokens.Space.s16 + EchoTokens.Component.statusDotSize + EchoTokens.Space.s8 + EchoTokens.Icon.sm +
                EchoTokens.Space.s4 * 2 + EchoTokens.Space.s12 * 2 + EchoTokens.Layout.controlTouchMin * 2 + EchoTokens.Space.s24 +
                EchoTokens.Space.s8
            ).roundToPx()
    }
    val card = minOf(if (header > 0) header else width, with(density) { (EchoTokens.Space.s64 * 6).roundToPx() })
    return words + around > card
}

/** "Listening…" as the desktop says it: a heading with its dot, until the first question. */
@Composable
private fun Listening() {
    val c = EchoV2.colors
    Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
        Box(Modifier.size(EchoTokens.Component.statusDotSize).background(c.success, CircleShape))
        Text(
            stringResource(R.string.cv2_listening),
            style = EchoV2.type.bodyStrong,
            color = c.textPrimary,
            modifier = Modifier.semantics { heading() }
        )
    }
}

/**
 * A one-click start's question (V23-10): Interview · Client meeting, the last one picked selected. Client meeting brings
 * the recording notice to say, with Copy; Interview has no line (D9).
 */
@Composable
private fun TypeChooser(chosen: MeetingType?, onPick: (MeetingType) -> Unit, onCopyConsent: () -> Unit, screenOn: Boolean = false) {
    val c = EchoV2.colors
    val label = stringResource(R.string.cv2_type_label)
    Column(
        Modifier.padding(horizontal = EchoTokens.Space.s16, vertical = EchoTokens.Space.s4).testTag(CARD_V2_TYPE_TAG),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)
    ) {
        Text(label, style = EchoV2.type.caption, color = c.textSecondary)
        val shape = RoundedCornerShape(EchoTokens.Component.cardRadius / 2)
        // The label above names the group: the row itself says nothing more.
        Row(Modifier.fillMaxWidth().selectableGroup(), horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)) {
            CardV2.TYPES.forEach { (type, words) ->
                val on = chosen == type
                Box(
                    Modifier
                        .weight(1f)
                        .heightIn(min = EchoTokens.Layout.controlTouchMin)
                        .clip(shape)
                        .background(if (on) c.accentSoft else c.clear, shape)
                        .border(EchoTokens.Border.hairline, if (on) c.accent else c.borderDefault, shape)
                        .selectable(selected = on, role = Role.RadioButton) { onPick(type) }
                        // A long name wraps to two lines at large text, never shortened (D4's names).
                        .padding(horizontal = EchoTokens.Space.s8, vertical = EchoTokens.Space.s4),
                    contentAlignment = Alignment.Center
                ) {
                    Text(
                        stringResource(words),
                        style = EchoV2.type.label,
                        color = if (on) c.accentText else c.textPrimary,
                        textAlign = TextAlign.Center
                    )
                }
            }
        }
        if (chosen != null && chosen != MeetingType.Interview) {
            Row(Modifier.fillMaxWidth(), verticalAlignment = Alignment.CenterVertically) {
                Text(
                    stringResource(R.string.v2_assist_consent_label),
                    style = EchoV2.type.caption,
                    color = c.textSecondary,
                    modifier = Modifier.weight(1f)
                )
                EchoButton(stringResource(R.string.v2_assist_copy), onCopyConsent, kind = EchoButtonKind.Quiet)
            }
            // The sentence to say is English in every language: laid out left to right as a whole, so on an Urdu
            // screen its "?" stays at the end of the last line.
            CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Ltr) {
                Text(
                    // While screen help is on, the notice also says it can read what's shared on screen (V23-28).
                    com.echoledger.mobile.assist.ScreenHelp.consentLine(stringResource(R.string.v2_assist_consent), screenOn),
                    style = EchoV2.type.metaLatin.copy(textDirection = TextDirection.Ltr),
                    color = c.textPrimary,
                    textAlign = TextAlign.Left,
                    modifier = Modifier.fillMaxWidth().testTag(CARD_V2_CONSENT_TAG)
                )
            }
        }
    }
}

/**
 * "New question: …" or "Better answer ready", with Show: the answer being read stays until the person asks for the
 * other (a new question's wins when both wait; Show on it leaves the better answer of the old one behind).
 */
@Composable
private fun WaitingBar(state: CardState, onShow: () -> Unit) {
    val c = EchoV2.colors
    val asked = state.newQuestion
    val words = when {
        asked != null -> (asked.turnId ?: state.waitingTurn)?.let { state.turns[it] }?.let(CardV2::plainAnswer)?.takeIf { it.isNotBlank() }
            ?.let { stringResource(R.string.cv2_new_question, it.replace('\n', ' ')) }
            ?: stringResource(R.string.cv2_new_question_plain)

        state.betterOffer != null -> stringResource(R.string.cv2_better_ready)

        else -> return
    }
    val shape = RoundedCornerShape(EchoTokens.Component.cardRadius / 2)
    Row(
        Modifier
            .padding(horizontal = EchoTokens.Space.s8, vertical = EchoTokens.Space.s4)
            .fillMaxWidth()
            .heightIn(min = EchoTokens.Layout.controlTouchMin)
            .background(c.accentSoft, shape)
            .testTag(CARD_V2_WAITING_TAG),
        verticalAlignment = Alignment.CenterVertically
    ) {
        // In the label style, as Show beside it, so both sit on one line's middle (Urdu's taller letters too).
        Text(
            EchoV2.type.latinRuns(words),
            style = EchoV2.type.label.copy(textDirection = TextDirection.Content),
            color = c.textPrimary,
            maxLines = 1,
            overflow = TextOverflow.Ellipsis,
            modifier = Modifier
                .weight(1f)
                .padding(start = EchoTokens.Space.s12)
                .semantics { liveRegion = LiveRegionMode.Polite }
        )
        EchoButton(stringResource(R.string.cv2_show), onShow, kind = EchoButtonKind.Quiet)
    }
}

/**
 * The plan's one line (V23-10, [HintCodes]): plain words in the card's quiet colour, never a warning (D9), until the
 * host puts it away ([HintCodes.LINE_MS] from when it came); See plans when a bigger plan is the answer, and Keep fast
 * answers on Go deeper's upgrade line ([onSeen]: it goes). An unknown code shows nothing.
 */
@Composable
private fun PlanLine(hint: CardHint?, onSeen: () -> Unit, onSeePlans: () -> Unit) {
    val c = EchoV2.colors
    val words = hint?.let { HintCodes.words(it) }
    Row(
        Modifier
            .then(
                if (words != null) {
                    // space.12 under the buttons above it, so it reads as its own line, not the button's caption.
                    Modifier
                        .padding(start = EchoTokens.Space.s16, end = EchoTokens.Space.s8, top = EchoTokens.Space.s12)
                        .fillMaxWidth()
                        .testTag(CARD_V2_PLAN_TAG)
                } else {
                    Modifier
                }
            )
            .semantics(mergeDescendants = true) { liveRegion = LiveRegionMode.Polite },
        verticalAlignment = Alignment.CenterVertically
    ) {
        if (hint == null || words == null) return@Row
        if (HintCodes.keepFast(hint)) {
            // Go deeper's upgrade line: its words, then [See plans] [Keep fast answers] at the end (7.8).
            Column(Modifier.weight(1f)) {
                Text(stringResource(words), style = EchoV2.type.meta, color = c.textSecondary)
                // Side by side at the end; one under the other when they don't fit (large text, a narrow phone).
                FlowRow(Modifier.fillMaxWidth().testTag(CARD_V2_PLAN_BUTTONS_TAG), horizontalArrangement = Arrangement.End) {
                    EchoButton(stringResource(R.string.cv2_see_plans), onSeePlans, kind = EchoButtonKind.Quiet)
                    EchoButton(stringResource(R.string.cv2_keep_fast), onSeen, kind = EchoButtonKind.Quiet)
                }
            }
        } else {
            Text(stringResource(words), style = EchoV2.type.meta, color = c.textSecondary, modifier = Modifier.weight(1f))
            if (HintCodes.seePlans(hint)) EchoButton(stringResource(R.string.cv2_see_plans), onSeePlans, kind = EchoButtonKind.Quiet)
        }
    }
}

/**
 * Says "New answer: …" once when the answer on the card is finished (never word by word as it comes). An answer already
 * finished when the card opens is not said again.
 */
@Composable
private fun SaysNewAnswer(s: Suggestion) {
    val view = LocalView.current
    val done = s.status == SuggestionStatus.Done
    val words = stringResource(R.string.cv2_new_answer_said, CardV2.plainAnswer(s.text).replace('\n', ' '))
    var said by remember { mutableStateOf(s.id.takeIf { done }) }
    LaunchedEffect(s.id, done) {
        if (done && said != s.id) {
            said = s.id
            CardV2Speech.say(view, words)
        }
    }
}

/** How card v2 speaks to TalkBack (a test listens in). */
object CardV2Speech {
    @androidx.annotation.VisibleForTesting
    var say: (android.view.View, String) -> Unit = { view, words ->
        @Suppress("DEPRECATION")
        view.announceForAccessibility(words)
    }
}

/**
 * The whole answer: every line said, then key points, "Say next" and the language line, each in its own direction.
 * [onTwoLines] hears how tall its first two lines are as drawn, from its top.
 */
@Composable
private fun Answer(text: String, onTwoLines: (Int) -> Unit = {}) {
    val c = EchoV2.colors
    CardV2.answerLines(text).forEachIndexed { at, line ->
        val first: ((TextLayoutResult) -> Unit)? = if (at == 0) { drawn -> onTwoLines(twoLinesOf(drawn)) } else null
        when (line.kind) {
            // In regular weight, as the desktop's; the face follows the words (Latin, or Nastaliq for Urdu in any screen).
            // A paragraph after another stands space.8 apart: its lines' own leading is trimmed at its edges, so without
            // it two paragraphs sat closer than two lines of one.
            CardV2.LineKind.Said -> KeyedText(
                keyed(line.text),
                style = EchoV2.type.content(line.text, EchoV2.type.body),
                color = c.textPrimary,
                modifier = Modifier.fillMaxWidth().then(if (at > 0) Modifier.padding(top = EchoTokens.Space.s8) else Modifier),
                onLayout = first
            )

            CardV2.LineKind.Bullet -> KeyedText(
                keyed(line.text),
                style = EchoV2.type.content(line.text, EchoV2.type.meta),
                color = c.textPrimary,
                modifier = Modifier.fillMaxWidth(),
                onLayout = first
            )

            CardV2.LineKind.Next -> KeyedText(
                buildAnnotatedString {
                    withStyle(SpanStyle(color = c.textSecondary)) { append(stringResource(R.string.cv2_say_next) + " ") }
                    append(keyed(line.text))
                },
                style = EchoV2.type.meta.copy(textDirection = TextDirection.Content),
                color = c.textPrimary
            )

            CardV2.LineKind.Language -> Text(
                CardV2.plainAnswer(line.text),
                style = (
                    if (line.label ==
                        "Roman Urdu"
                    ) {
                        EchoV2.type.metaLatin
                    } else {
                        EchoV2.type.urduBody
                    }
                    ).copy(textDirection = TextDirection.Content),
                color = c.textSecondary
            )
        }
    }
}

/** How tall a text's first two lines are from its top; one line and one more like it where it has one line. */
private fun twoLinesOf(drawn: TextLayoutResult): Int = if (drawn.lineCount >= 2) {
    drawn.getLineBottom(1).toInt()
} else {
    drawn.size.height + (drawn.getLineBottom(0) - drawn.getLineTop(0)).toInt()
}

/** [text] with its key words marked ([KEY_MARK]); [KeyedText] draws the marks. */
private fun keyed(text: String): AnnotatedString = buildAnnotatedString {
    CardV2.keyParts(text).forEach { (part, key) ->
        if (key) {
            pushStringAnnotation(KEY_MARK, part)
            append(part)
            pop()
        } else {
            append(part)
        }
    }
}

/** A key word's mark in [keyed] words. */
private const val KEY_MARK = "key"

/**
 * [text] with its key words on a soft accent with rounded ends, as the desktop marks them (the words keep their colour
 * and weight). A key word that wraps gets a mark on each of its lines.
 */
@Composable
private fun KeyedText(
    text: AnnotatedString,
    style: TextStyle,
    color: androidx.compose.ui.graphics.Color,
    modifier: Modifier = Modifier,
    onLayout: ((TextLayoutResult) -> Unit)? = null
) {
    val mark = keyBackground()
    val radius = with(LocalDensity.current) { (EchoTokens.Component.cardRadius / 2).toPx() }
    val side = with(LocalDensity.current) { EchoTokens.Space.s2.toPx() }
    val keys = remember(text) { text.getStringAnnotations(KEY_MARK, 0, text.length) }
    // Around the letters (a little above their tops, a little below the baseline), not the whole line: Nastaliq's lines
    // are much taller than its letters.
    val em = with(LocalDensity.current) { style.fontSize.toPx() }
    var layout by remember { mutableStateOf<TextLayoutResult?>(null) }
    Text(
        text,
        style = style,
        color = color,
        onTextLayout = {
            layout = it
            onLayout?.invoke(it)
        },
        modifier = modifier.drawBehind {
            val drawn = layout ?: return@drawBehind
            keys.forEach { key ->
                CardV2.keyBoxes(drawn, text.text, key.start, key.end, em).forEach { box ->
                    drawRoundRect(
                        mark,
                        topLeft = Offset(box.left - side, box.top),
                        size = Size(box.width + 2 * side, box.height),
                        cornerRadius = CornerRadius(radius)
                    )
                }
            }
        }
    )
}

/** A key word's background: the accent at 22 % over the card, the desktop's mark. */
@Composable
private fun keyBackground(): androidx.compose.ui.graphics.Color =
    androidx.compose.ui.graphics.lerp(EchoV2.colors.bgOverlay, EchoV2.colors.accent, 0.22f)

/** The card's problem in words, or null. */
@Composable
private fun problemLine(state: CardState): String? = state.problem?.let { problemWords(state) }

/** Card v2's pure rules, the same as the desktop's (AssistCardV2.tsx). */
object CardV2 {
    /** How long a tapped rewrite waits for the relay's answer before the chips open again. */
    const val REWRITE_WAIT_MS = 1_500L

    /** How long a held chip's line stays. */
    const val HELP_MS = 4_000L

    /** Where the phone keeps that the chips' lines were seen (first use). */
    const val PREFS = "card_v2"
    const val HELP_SEEN = "help_seen"

    /** The kind of call last picked on the card (a one-click start begins with it). */
    const val LAST_TYPE = "last_meeting_type"

    /** Screen help's first-time sheet was answered with Turn on on this phone (V23-28): it never shows again. */
    const val SCREEN_INTRO = "screen_help_intro"

    /** Between the recording's time and the call's name in the header. */
    const val SEPARATOR = " · "

    /** The header's room for the time, measured once (not each second): the widest minutes and seconds. */
    const val TIME_ROOM = "00:00$SEPARATOR"

    /** The same past an hour ("1:02:33"). */
    const val TIME_ROOM_LONG = "0:00:00$SEPARATOR"

    /** An hour, in milliseconds: from it on the header's time has hours. */
    const val HOUR_MS = 3_600_000L

    /**
     * The call's name in the header: who it is with, else its app ([appName] of its [source] wire), never "Other" or a
     * voice note; null when the phone knows neither (the card's own name stays).
     */
    fun callName(who: String?, source: String?, appName: (String) -> String): String? {
        who?.trim()?.takeIf { it.isNotEmpty() }?.let { return it }
        val app = com.echoledger.mobile.core.SourceApp.from(source)
        if (source == null || app == com.echoledger.mobile.core.SourceApp.OTHER || app == com.echoledger.mobile.core.SourceApp.VOICE_NOTE) {
            return null
        }
        return appName(source)
    }

    /**
     * Earlier answers by the question they answered (the desktop's `groupByTurn`), newest first, each question once with
     * its latest answer: a rewrite (Shorter, More detail) stands for the answer it rewrote, and the question the card
     * shows ([shownTurn]) has its answer there already. An answer to no known question stands on its own.
     */
    fun latestByTurn(older: List<Suggestion>, shownTurn: String?): List<Suggestion> {
        val seen = mutableSetOf<String>()
        shownTurn?.let { seen += it }
        return older.filter { answer -> answer.turnId?.let { seen.add(it) } ?: true }
    }

    /** Card v2's three styles, as the relay names them: Professional is the full answer. */
    val STYLES: List<Pair<HintLevel, Int>> = listOf(
        HintLevel.Natural to R.string.cv2_style_natural,
        HintLevel.Keywords to R.string.cv2_style_keywords,
        HintLevel.Full to R.string.cv2_style_professional
    )

    /** The kinds of call a one-click start asks about, as the owner's D4 and the Assistant page name and order them. */
    val TYPES: List<Pair<MeetingType, Int>> = listOf(
        MeetingType.ExistingClient to R.string.cv2_type_client,
        MeetingType.Interview to R.string.cv2_type_interview
    )

    data class Chips(val shorter: Boolean, val detailed: Boolean, val deeper: Boolean)

    /**
     * Which of the three chips the relay takes: the ones its `ready.rewrites` lists; from an older relay, Shorter, and
     * More detail with the answer controls (1.9.0-s). Go deeper only when listed.
     */
    fun chipsShown(rewrites: List<String>?, controls: Boolean, upgradeHint: Boolean = false): Chips = if (rewrites != null) {
        // A relay of 1.10.1 lists no Go deeper on Free: where it holds the plan's limits (outside HTTP mode and practice)
        // the card keeps it, and its press brings the upgrade line (CA-A10: Go deeper on Free is the upgrade line).
        Chips("shorter" in rewrites, "detailed" in rewrites, "deeper" in rewrites || upgradeHint)
    } else {
        Chips(shorter = true, detailed = controls, deeper = false)
    }

    private val KEY = Regex("""(⟦[^⟦⟧]+⟧|\*\*[^*]+\*\*)""")

    /**
     * The boxes of [text]'s characters [start] to [end] in [layout], one per line they are on (a key word that wraps
     * has one on each line), without the spaces at a line's ends: from an [em] above each line's baseline to a third of
     * one below it, inside the line.
     */
    fun keyBoxes(layout: TextLayoutResult, text: String, start: Int, end: Int, em: Float): List<Rect> {
        if (start >= end || end > text.length) return emptyList()
        return (layout.getLineForOffset(start)..layout.getLineForOffset(end - 1)).mapNotNull { line ->
            var from = maxOf(start, layout.getLineStart(line))
            var to = minOf(end, layout.getLineEnd(line))
            while (from < to && text[from].isWhitespace()) from++
            while (to > from && text[to - 1].isWhitespace()) to--
            if (from >= to) return@mapNotNull null
            val boxes = (from until to).map { layout.getBoundingBox(it) }
            val baseline = layout.getLineBaseline(line)
            Rect(
                boxes.minOf { it.left },
                maxOf(layout.getLineTop(line), baseline - em),
                boxes.maxOf { it.right },
                minOf(layout.getLineBottom(line), baseline + em / 3)
            )
        }
    }

    /** A line's parts: its key words marked (`⟦ ⟧`, or `**` from an older relay), every mark gone (one still streaming too). */
    fun keyParts(line: String): List<Pair<String, Boolean>> {
        val parts = mutableListOf<Pair<String, Boolean>>()
        var at = 0
        KEY.findAll(line).forEach { m ->
            if (m.range.first > at) parts += clean(line.substring(at, m.range.first)) to false
            parts += m.value.removePrefix("⟦").removePrefix("**").removeSuffix("⟧").removeSuffix("**") to true
            at = m.range.last + 1
        }
        if (at < line.length) parts += clean(line.substring(at)) to false
        return parts.filter { it.first.isNotEmpty() }
    }

    private fun clean(text: String) = text.replace("⟦", "").replace("⟧", "").replace("**", "")

    /** The answer as Copy answer puts it on the clipboard: its words, without the key words' marks. */
    fun plainAnswer(text: String): String =
        text.replace("⟦", "").replace("⟧", "").replace("**", "").lines().map { it.trim() }.filter { it.isNotEmpty() }.joinToString("\n")

    enum class LineKind { Said, Bullet, Next, Language }

    data class Line(val kind: LineKind, val text: String, val label: String? = null)

    private val LANGUAGE = Regex("""^(Urdu|Roman Urdu|Arabic):\s*(.*)$""")
    private val BULLET = Regex("""^[-•*]\s+""")
    private val SAY_NEXT = Regex("""^say next:\s*""", RegexOption.IGNORE_CASE)

    /** An answer's lines: what to say (every line, none dropped), bullets, "Say next" and the language line. */
    fun answerLines(text: String): List<Line> = text.lines().map { it.trim() }.filter { it.isNotEmpty() }.map { line ->
        LANGUAGE.find(line)?.let { return@map Line(LineKind.Language, it.groupValues[2], it.groupValues[1]) }
        when {
            SAY_NEXT.containsMatchIn(line) -> Line(LineKind.Next, line.replace(SAY_NEXT, ""))
            BULLET.containsMatchIn(line) -> Line(LineKind.Bullet, line.replace(BULLET, ""))
            else -> Line(LineKind.Said, line)
        }
    }
}

/** Card v2, for tests. */
const val CARD_V2_TAG = "assist-card-v2"
const val CARD_V2_SESSION_TAG = "assist-card-v2-session"
const val CARD_V2_EARLIER_GROUP_TAG = "assist-card-v2-earlier-group"
const val CARD_V2_CHIPS_TAG = "assist-card-v2-chips"
const val CARD_V2_PAUSED_TAG = "assist-card-v2-paused"
const val CARD_V2_ANSWER_TAG = "assist-card-v2-answer"
const val CARD_V2_HELP_TAG = "assist-card-v2-help"
const val CARD_V2_CHIP_HELP_TAG = "assist-card-v2-chip-help"
const val CARD_V2_SAID_TAG = "assist-card-v2-said"
const val CARD_V2_TYPE_TAG = "assist-card-v2-type"
const val CARD_V2_CONSENT_TAG = "assist-card-v2-consent"
const val CARD_V2_WAITING_TAG = "assist-card-v2-waiting"
const val CARD_V2_PLAN_TAG = "assist-card-v2-plan"
const val CARD_V2_PLAN_BUTTONS_TAG = "assist-card-v2-plan-buttons"
const val CARD_V2_SCREEN_SWITCH_TAG = "assist-card-v2-screen-switch"
