package com.echoledger.mobile.ui.v2.assist

import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.combinedClickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.DropdownMenu
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.pluralStringResource
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.selected
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.text.AnnotatedString
import androidx.compose.ui.text.SpanStyle
import androidx.compose.ui.text.buildAnnotatedString
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextDirection
import androidx.compose.ui.text.withStyle
import com.echoledger.mobile.R
import com.echoledger.mobile.core.AiFeedback
import com.echoledger.mobile.ui.v2.components.EchoAnswerFeedback
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoIconButton
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.ShareCapture
import com.echoledger.mobile.ui.v2.components.ShareCaptureButton
import com.echoledger.mobile.ui.v2.components.ShareCaptureLine
import com.echoledger.mobile.ui.v2.components.shareCaptureBorder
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
    onHelpSeen: () -> Unit = {}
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
            onHelpSeen
        )
    }
}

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
    onHelpSeen: () -> Unit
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
    val s = state.shown
    val writing = s?.status == SuggestionStatus.Streaming
    val hasAnswer = s != null && s.text.isNotBlank() && !writing && state.rewriteOpen(pendingAt)
    val chips = CardV2.chipsShown(state.rewrites, state.controls)
    val older = state.suggestions.filter { it.id != state.shownId && it.text.isNotBlank() && it.status == SuggestionStatus.Done }.reversed()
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
            Header(state, onExpand, send, onCopyConsent, { s?.let { onCopyAnswer(CardV2.plainAnswer(it.text)) } }, onHint, hasAnswer, share)
            val large = com.echoledger.mobile.ui.v2.theme.largeText()
            Column(
                Modifier
                    .heightIn(max = if (large) EchoTokens.Space.s64 * 6 else EchoTokens.Space.s64 * 4)
                    .verticalScroll(rememberScrollState())
                    .padding(horizontal = EchoTokens.Space.s16, vertical = EchoTokens.Space.s4)
                    .testTag(CARD_V2_ANSWER_TAG),
                verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)
            ) {
                state.modeChange?.let { change -> modeNote(change)?.let { Text(it, style = EchoV2.type.meta, color = c.textSecondary) } }
                if (state.autoPaused) {
                    Text(
                        stringResource(R.string.v2_assist_auto_paused),
                        style = EchoV2.type.meta,
                        color = c.textSecondary
                    )
                }
                val question = s?.turnId?.let { state.turns[it] }
                question?.let {
                    Text(it, style = EchoV2.type.contentCaption.copy(textDirection = TextDirection.Content), color = c.textSecondary)
                }
                when {
                    state.ended -> Text(stringResource(R.string.v2_assist_ended), style = EchoV2.type.meta, color = c.textSecondary)

                    state.captionsOnly -> Unit

                    // Only the answer is a live region: TalkBack says a new answer, never the notes around it.
                    s != null && s.text.isNotBlank() -> Column(Modifier.semantics { liveRegion = LiveRegionMode.Polite }) { Answer(s.text) }

                    writing -> Text(stringResource(R.string.cv2_writing), style = EchoV2.type.meta, color = c.textSecondary)

                    state.skipped -> Text(stringResource(R.string.cv2_no_reply), style = EchoV2.type.meta, color = c.textSecondary)

                    state.problem == null -> {
                        if (state.turns.isEmpty()) {
                            Text(stringResource(R.string.cv2_listening), style = EchoV2.type.meta, color = c.textSecondary)
                        }
                        Text(stringResource(R.string.cv2_waiting), style = EchoV2.type.meta, color = c.textSecondary)
                    }
                }
                problemLine(state)?.let { Text(it, style = EchoV2.type.meta, color = c.warning) }
                // Under the answer: how it was (thumbs and Report), then the earlier answers, folded.
                if (onFeedback != null && s != null && s.status == SuggestionStatus.Done && s.text.isNotBlank()) {
                    EchoAnswerFeedback(
                        s.id,
                        onSend = { onFeedback(assistReport(state, s, it)) },
                        reportInset = EchoTokens.Space.s8,
                        closeRequests = closeReport,
                        onReporting = onReporting
                    )
                }
                if (older.isNotEmpty()) {
                    val words = stringResource(R.string.cv2_earlier, older.size)
                    val foldState = stringResource(if (earlier) R.string.cv2_open else R.string.cv2_closed)
                    Row(
                        Modifier
                            .clickable(role = Role.Button) { earlier = !earlier }
                            .padding(vertical = EchoTokens.Space.s8)
                            .semantics(mergeDescendants = true) { stateDescription = foldState },
                        verticalAlignment = Alignment.CenterVertically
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
                        older.forEach { o ->
                            Text(
                                keyed(CardV2.answerLines(o.text).joinToString(" ") { it.text }, c.accentText),
                                style = EchoV2.type.meta.copy(textDirection = TextDirection.Content),
                                color = c.textSecondary
                            )
                        }
                    }
                }
            }
            if (!state.captionsOnly && !state.ended) {
                // The chips wrap on a narrow phone; Help me now keeps its own slot at the end, in every state.
                Row(Modifier.padding(horizontal = EchoTokens.Space.s8).fillMaxWidth(), verticalAlignment = Alignment.CenterVertically) {
                    FlowRow(
                        Modifier.weight(1f),
                        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4),
                        verticalArrangement = Arrangement.Center
                    ) {
                        // Only the rewrites this relay takes (its ready.rewrites); each waits for an answer.
                        if (chips.shorter) {
                            CardChip(stringResource(R.string.v2_assist_shorter), hasAnswer, { held = R.string.cv2_help_shorter }) {
                                send(SendKind.Shorter)
                            }
                        }
                        if (chips.detailed) {
                            CardChip(stringResource(R.string.cv2_more_detail), hasAnswer, { held = R.string.cv2_help_detail }) {
                                send(SendKind.Detailed)
                            }
                        }
                        if (chips.deeper) {
                            CardChip(stringResource(R.string.cv2_go_deeper), hasAnswer, { held = R.string.cv2_help_deeper }) {
                                send(SendKind.Deeper)
                            }
                        }
                    }
                    CardChip(
                        stringResource(R.string.v2_assist_help_now),
                        enabled = true,
                        onLongClick = { held = R.string.cv2_help_now },
                        primary = true,
                        modifier = Modifier.testTag(CARD_V2_HELP_TAG)
                    ) { send(SendKind.HelpNow) }
                }
                val lines = when {
                    held != null -> listOf(held!!)

                    allHelp -> listOfNotNull(
                        R.string.cv2_help_shorter.takeIf { chips.shorter },
                        R.string.cv2_help_detail.takeIf { chips.detailed },
                        R.string.cv2_help_deeper.takeIf { chips.deeper },
                        R.string.cv2_help_now
                    )

                    else -> emptyList()
                }
                if (lines.isNotEmpty()) {
                    Column(
                        Modifier.padding(horizontal = EchoTokens.Space.s16, vertical = EchoTokens.Space.s4).testTag(CARD_V2_CHIP_HELP_TAG),
                        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s2)
                    ) {
                        lines.forEach { Text(stringResource(it), style = EchoV2.type.meta, color = c.textSecondary) }
                    }
                }
            }
            if (share != null) {
                ShareCaptureLine(
                    share.hidden,
                    Modifier.padding(horizontal = EchoTokens.Space.s16, vertical = EchoTokens.Space.s4),
                    style = EchoV2.type.meta,
                    privateColor = c.success,
                    visibleColor = c.warning,
                    window = share.window,
                    failedColor = c.danger
                )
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
    share: ShareCapture?
) {
    val c = EchoV2.colors
    var menu by remember { mutableStateOf<String?>(null) }
    Row(Modifier.padding(start = EchoTokens.Space.s16), verticalAlignment = Alignment.CenterVertically) {
        Box(
            Modifier
                .size(EchoTokens.Component.statusDotSize)
                .background(if (state.ended) c.borderStrong else c.success, CircleShape)
        )
        Text(
            stringResource(R.string.v2_assist_title),
            style = EchoV2.type.label,
            color = c.textSecondary,
            maxLines = 1,
            modifier = Modifier.weight(1f).padding(start = EchoTokens.Space.s8).semantics { heading() }
        )
        if (share != null) ShareCaptureButton(share, textStyle = EchoV2.type.caption)
        Box {
            EchoIconButton(EchoIcons.More, stringResource(R.string.cv2_more), { menu = "main" }, tint = c.textSecondary)
            DropdownMenu(expanded = menu != null, onDismissRequest = { menu = null }) {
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
private fun CardChip(
    words: String,
    enabled: Boolean,
    onLongClick: () -> Unit,
    primary: Boolean = false,
    modifier: Modifier = Modifier,
    onClick: () -> Unit
) {
    val c = EchoV2.colors
    val shape = RoundedCornerShape(EchoTokens.Component.cardRadius / 2)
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
                enabled = enabled,
                role = Role.Button,
                onLongClickLabel = stringResource(R.string.cv2_show_help),
                onLongClick = onLongClick,
                onClick = onClick
            )
            .padding(horizontal = EchoTokens.Space.s16),
        contentAlignment = Alignment.Center
    ) {
        Text(
            words,
            style = EchoV2.type.label,
            color = when {
                !enabled -> c.textDisabled
                primary -> c.textOnAccent
                else -> c.textPrimary
            }
        )
    }
}

/** The whole answer: every line said, then key points, "Say next" and the language line, each in its own direction. */
@Composable
private fun Answer(text: String) {
    val c = EchoV2.colors
    CardV2.answerLines(text).forEach { line ->
        when (line.kind) {
            CardV2.LineKind.Said -> Text(
                keyed(line.text, c.accentText),
                style = EchoV2.type.contentStrong.copy(textDirection = TextDirection.Content),
                modifier = Modifier.fillMaxWidth()
            )

            CardV2.LineKind.Bullet -> Text(
                keyed(line.text, c.accentText),
                style = EchoV2.type.metaLatin.copy(textDirection = TextDirection.Content),
                modifier = Modifier.fillMaxWidth()
            )

            CardV2.LineKind.Next -> Text(
                buildAnnotatedString {
                    withStyle(SpanStyle(color = c.textSecondary)) { append(stringResource(R.string.cv2_say_next) + " ") }
                    append(keyed(line.text, c.accentText))
                },
                style = EchoV2.type.meta.copy(textDirection = TextDirection.Content)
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

/** [text] with its key words tinted and a little stronger, their marks gone. */
private fun keyed(text: String, tint: androidx.compose.ui.graphics.Color): AnnotatedString = buildAnnotatedString {
    CardV2.keyParts(text).forEach { (part, key) ->
        if (key) withStyle(SpanStyle(color = tint, fontWeight = FontWeight.SemiBold)) { append(part) } else append(part)
    }
}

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

    /** Card v2's three styles, as the relay names them: Professional is the full answer. */
    val STYLES: List<Pair<HintLevel, Int>> = listOf(
        HintLevel.Natural to R.string.cv2_style_natural,
        HintLevel.Keywords to R.string.cv2_style_keywords,
        HintLevel.Full to R.string.cv2_style_professional
    )

    data class Chips(val shorter: Boolean, val detailed: Boolean, val deeper: Boolean)

    /**
     * Which of the three chips the relay takes: the ones its `ready.rewrites` lists; from an older relay, Shorter, and
     * More detail with the answer controls (1.9.0-s). Go deeper only when listed.
     */
    fun chipsShown(rewrites: List<String>?, controls: Boolean): Chips = if (rewrites != null) {
        Chips("shorter" in rewrites, "detailed" in rewrites, "deeper" in rewrites)
    } else {
        Chips(shorter = true, detailed = controls, deeper = false)
    }

    private val KEY = Regex("""(⟦[^⟦⟧]+⟧|\*\*[^*]+\*\*)""")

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
const val CARD_V2_ANSWER_TAG = "assist-card-v2-answer"
const val CARD_V2_HELP_TAG = "assist-card-v2-help"
const val CARD_V2_CHIP_HELP_TAG = "assist-card-v2-chip-help"
