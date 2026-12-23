package com.echoledger.mobile.ui.v2.assist

import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.IntrinsicSize
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.alpha
import androidx.compose.ui.draw.drawWithContent
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.pluralStringResource
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.AnnotatedString
import androidx.compose.ui.text.SpanStyle
import androidx.compose.ui.text.buildAnnotatedString
import androidx.compose.ui.text.font.FontFamily
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardCapitalization
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextDirection
import androidx.compose.ui.text.withStyle
import androidx.compose.ui.unit.LayoutDirection
import com.echoledger.mobile.R
import com.echoledger.mobile.assist.ScreenHelp
import com.echoledger.mobile.assist.ScreenLooks
import com.echoledger.mobile.ui.design.DropdownMenu
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoIconButton
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoSegmented
import com.echoledger.mobile.ui.v2.components.EchoTextField
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/**
 * Screen help on card v2 (V23-28, behind `ca_screen_help`; the desktop's ScreenHelpPanel, wireframe 7.7), drawn from its
 * state only so the pictures and tests draw it as the card does. Only while screen help is on for this call: [Look at
 * screen] (its place and width never change, whatever it says) and [Ask] for a question with or without a picture; a
 * press shows at once the line to say while it looks, then the last look's line (when, Not kept, Keep, Look closer) and
 * the answer: Say in large type with its key words tinted, Code in monospace blocks (left to right, Copy, 14 lines then
 * Show all, a line to check it before running it), a change laid out as steps for the person, and the chips that ask
 * again about the same picture or question. Before a request goes, the card may ask whether to send it anyway. Off,
 * nothing of it is on the card.
 */
class ScreenHelpUi(
    val looks: ScreenLooks.State,
    val screen: ScreenState,
    /** The session's connection carries screen help (HTTP mode doesn't). */
    val available: Boolean = true,
    /** The first-time sheet shows (screen help was turned on for the first time on this phone). */
    val sheet: Boolean = false,
    /** The card's plan line says the error already ([HintCodes.planLineSays]): the panel doesn't say it again. */
    val planLineSays: Boolean = false,
    val actions: ScreenHelpActions = ScreenHelpActions()
)

/** What the person does in screen help; the host wires them to [com.echoledger.mobile.assist.ScreenLooks]. */
class ScreenHelpActions(
    /** The first-time sheet answered: Turn on, or Not now. */
    val onSheetDone: (Boolean) -> Unit = {},
    /** Look at screen, with the typed question (may be empty). */
    val onLook: (String) -> Unit = {},
    /** A question without a picture. */
    val onAsk: (String) -> Unit = {},
    val onLookCloser: () -> Unit = {},
    /** A chip, or Go deeper, on answer `of`. */
    val onAgain: (ScreenHelp.Again, String) -> Unit = { _, _ -> },
    val onKeep: () -> Unit = {},
    val onSendAnyway: () -> Unit = {},
    val onDropLook: () -> Unit = {},
    val onCopy: (String) -> Unit = {},
    val onPlans: () -> Unit = {},
    /** The question field opened or closed: the card's window takes the keyboard only while it is open. */
    val onTyping: (Boolean) -> Unit = {},
    /** After the call: the card closes, and this call's answers with it. */
    val onClose: () -> Unit = {}
)

/**
 * Whether the latest screen answer offers its chips now: its look is still kept (five minutes) and nothing new is being
 * looked at. The card shows one row of chips: while these show (and this answer is the newest on the card) its own go.
 */
internal fun ScreenHelpUi.answerChips(): Boolean {
    if (sheet || !looks.on) return false
    val latest = screen.latest ?: return false
    return !lookingNow() && looks.canAgain && (latest.atMs ?: 0) >= (looks.lastAtMs ?: Long.MAX_VALUE)
}

/** A new request: the line to say shows at once, until its own answer's first words come (a chip keeps the answer). */
private fun ScreenHelpUi.lookingNow(): Boolean {
    val asked = screen.asked
    val wordsCame = screen.answering?.let { id -> screen.answers.any { it.suggestionId == id } } == true
    return looks.capturing || (asked != null && !asked.again && !wordsCame)
}

/**
 * The panel under the card's chips; [closeAsk] closes the question field on each new count (Back, a touch outside).
 * [newest]: its answer came after the card's own, so its chips are the card's one row (else they wait).
 */
@Composable
fun ScreenHelpPanel(ui: ScreenHelpUi, closeAsk: Int = 0, modifier: Modifier = Modifier, newest: Boolean = true) {
    if (ui.sheet) {
        ScreenHelpSheet(ui.actions.onSheetDone, modifier)
        return
    }
    if (!ui.looks.on) return
    val c = EchoV2.colors
    val screen = ui.screen
    val looks = ui.looks
    // Over HTTP no request can go: the card says so instead of a button that can't work.
    val code = screen.error?.code ?: HTTP_CODE.takeIf { !ui.available }
    val error = code?.let { HintCodes.screenLine(it) }
    val hideAll = !ui.available || error?.hideAll == true
    val hideLook = hideAll || error?.hide == true
    var asking by rememberSaveable { mutableStateOf(false) }
    var question by rememberSaveable { mutableStateOf("") }
    val typing = { open: Boolean ->
        asking = open
        ui.actions.onTyping(open)
    }
    LaunchedEffect(closeAsk) { if (closeAsk > 0 && asking) typing(false) }
    val busy = looks.capturing || screen.waiting || looks.ask != null
    Column(
        modifier.padding(horizontal = EchoTokens.Space.s16, vertical = EchoTokens.Space.s4).fillMaxWidth().testTag(SCREEN_HELP_TAG),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)
    ) {
        if (!hideAll) {
            Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
                if (!hideLook) {
                    LookButton(looking = looks.capturing || (screen.waiting && screen.asked?.looked == true), enabled = !busy) {
                        ui.actions.onLook(question.trim())
                        question = ""
                        if (asking) typing(false)
                    }
                }
                EchoButton(
                    stringResource(R.string.sh_ask),
                    { typing(!asking) },
                    kind = if (asking) EchoButtonKind.Secondary else EchoButtonKind.Quiet,
                    modifier = Modifier.testTag(SCREEN_HELP_ASK_TAG)
                )
            }
            if (asking) {
                val focus = remember { FocusRequester() }
                val send = {
                    if (question.isNotBlank() && !busy) {
                        ui.actions.onAsk(question.trim())
                        question = ""
                        typing(false)
                    }
                }
                Row(verticalAlignment = Alignment.Bottom) {
                    EchoTextField(
                        value = question,
                        onValueChange = { question = it.take(ScreenHelp.MAX_QUESTION) },
                        label = stringResource(R.string.sh_ask_label),
                        modifier = Modifier.weight(1f).focusRequester(focus).testTag(SCREEN_HELP_FIELD_TAG),
                        keyboardOptions = KeyboardOptions(capitalization = KeyboardCapitalization.Sentences, imeAction = ImeAction.Send),
                        keyboardActions = KeyboardActions(onSend = { send() })
                    )
                    EchoIconButton(EchoIcons.Send, stringResource(R.string.sh_ask_send), send, enabled = question.isNotBlank() && !busy)
                }
                LaunchedEffect(Unit) { runCatching { focus.requestFocus() } }
            }
        }
        looks.ask?.let { AskFirst(it, ui.actions) }
        val line = looks.line?.let { lineWords(it) }
        line?.let {
            Text(
                it,
                style = EchoV2.type.meta,
                color = c.textSecondary,
                modifier = Modifier.semantics {
                    liveRegion =
                        LiveRegionMode.Polite
                }
            )
        }
        // The relay's error, unless the card's plan line says it already.
        if (error != null && !(error.plans && ui.planLineSays)) {
            Row(Modifier.fillMaxWidth().testTag(SCREEN_HELP_ERROR_TAG), verticalAlignment = Alignment.CenterVertically) {
                Text(
                    stringResource(error.words),
                    style = EchoV2.type.meta,
                    color = c.textSecondary,
                    modifier = Modifier.weight(1f).semantics { liveRegion = LiveRegionMode.Polite }
                )
                if (error.plans) EchoButton(stringResource(R.string.cv2_see_plans), ui.actions.onPlans, kind = EchoButtonKind.Quiet)
            }
        }
        val left = screen.latest?.looksLeft?.takeIf { it <= ScreenHelp.FEW_LOOKS }
        left?.let { Text(pluralStringResource(R.plurals.sh_looks_left, it, it), style = EchoV2.type.meta, color = c.textSecondary) }
        val latest = screen.latest
        if (latest == null && looks.looked == null && !busy && !hideAll) {
            Text(
                stringResource(R.string.sh_one_line, stringResource(R.string.v2_assist_title)),
                style = EchoV2.type.meta,
                color = c.textSecondary,
                modifier = Modifier.testTag(SCREEN_HELP_ONE_LINE_TAG)
            )
        }
        looks.looked?.let { LookedLine(it, busy, ui.actions) }
        // A new request: the line to say at once, until its own answer's first words come. A chip or Go deeper keeps
        // the answer it asks about, and says a better one is coming.
        val asked = screen.asked
        if (ui.lookingNow()) {
            CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Ltr) {
                Text(
                    stringResource(R.string.sh_quick_look),
                    style = EchoV2.type.contentStrong.copy(textDirection = TextDirection.Ltr),
                    color = c.textPrimary,
                    textAlign = TextAlign.Left,
                    modifier = Modifier.fillMaxWidth().testTag(SCREEN_HELP_QUICK_TAG).semantics { liveRegion = LiveRegionMode.Polite }
                )
            }
        } else if (latest != null) {
            AnswerView(latest, newest && ui.answerChips(), chipsOpen = !busy && !latest.partial, working = asked?.again == true, ui.actions)
        }
    }
}

/** Look at screen: its width is the widest of its words, so it never moves or changes size under the finger. */
@Composable
private fun LookButton(looking: Boolean, enabled: Boolean, onClick: () -> Unit) {
    val look = stringResource(R.string.sh_look)
    val busy = stringResource(R.string.sh_looking)
    // As wide as the wider of its two labels: both are measured, only the one shown is seen and read.
    Box(Modifier.width(IntrinsicSize.Max), contentAlignment = Alignment.Center) {
        Box(Modifier.alpha(0f).clearAndSetSemantics { }) {
            EchoButton(look, {}, kind = EchoButtonKind.Secondary, enabled = false)
            EchoButton(busy, {}, kind = EchoButtonKind.Secondary, enabled = false)
        }
        // Tonal, not filled: Help me now is the card's one filled button.
        EchoButton(
            look,
            onClick,
            kind = EchoButtonKind.Secondary,
            enabled = enabled,
            loading = looking,
            loadingText = busy,
            modifier = Modifier.fillMaxWidth().testTag(SCREEN_HELP_LOOK_TAG)
        )
    }
}

/** "Send it anyway?" before a request goes: the typed question's secret, or a picture the phone couldn't check. */
@Composable
private fun AskFirst(ask: ScreenLooks.Ask, actions: ScreenHelpActions) {
    val c = EchoV2.colors
    val shape = RoundedCornerShape(EchoTokens.Component.cardRadius / 2)
    Column(
        Modifier.fillMaxWidth().background(c.accentSoft, shape).padding(EchoTokens.Space.s8).testTag(SCREEN_HELP_ASK_FIRST_TAG),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)
    ) {
        Text(
            stringResource(if (ask == ScreenLooks.Ask.Secret) R.string.sh_question_secret else R.string.sh_unread),
            style = EchoV2.type.meta,
            color = c.textPrimary,
            modifier = Modifier.semantics { liveRegion = LiveRegionMode.Assertive }
        )
        // The main button last, as every question of the app.
        Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8, Alignment.End)) {
            EchoButton(stringResource(R.string.sh_dont_send), actions.onDropLook, kind = EchoButtonKind.Quiet)
            EchoButton(
                stringResource(R.string.sh_send_anyway),
                actions.onSendAnyway,
                modifier = Modifier.testTag(SCREEN_HELP_SEND_ANYWAY_TAG)
            )
        }
    }
}

/** The last look: when, Not kept or Kept, Keep while its recording runs, Look closer (greyed while a look runs). */
@Composable
private fun LookedLine(looked: ScreenLooks.Looked, busy: Boolean, actions: ScreenHelpActions) {
    val c = EchoV2.colors
    val context = LocalContext.current
    val time = ScreenHelpWords.time(looked.atMs, android.text.format.DateFormat.is24HourFormat(context))
    Row(Modifier.fillMaxWidth().testTag(SCREEN_HELP_LOOKED_TAG), verticalAlignment = Alignment.CenterVertically) {
        // The time kept whole and left to right in an Urdu line ("9:05 AM", never "AM 9:05").
        val words =
            stringResource(R.string.sh_looked, "\u2066$time\u2069") + if (looked.kept) "" else " · " + stringResource(R.string.sh_not_kept)
        Text(words, style = EchoV2.type.caption, color = c.textSecondary, modifier = Modifier.weight(1f))
        when {
            looked.kept -> Text(stringResource(R.string.sh_kept), style = EchoV2.type.caption, color = c.success)

            looked.canKeep || looked.keeping -> EchoButton(
                stringResource(R.string.sh_keep),
                actions.onKeep,
                kind = EchoButtonKind.Quiet,
                loading = looked.keeping
            )
        }
        EchoButton(stringResource(R.string.sh_look_closer), actions.onLookCloser, kind = EchoButtonKind.Quiet, enabled = !busy)
    }
}

/** The answer: Say, or Code laid out for the person; its chips under it, in the same place while one works. */
@Composable
private fun AnswerView(answer: ScreenAnswer, asksAgain: Boolean, chipsOpen: Boolean, working: Boolean, actions: ScreenHelpActions) {
    val c = EchoV2.colors
    var view by rememberSaveable(answer.suggestionId) { mutableStateOf(0) }
    val code = answer.hasCode && view == 1
    Column(Modifier.fillMaxWidth().testTag(SCREEN_HELP_ANSWER_TAG), verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            if (answer.hasCode) {
                EchoSegmented(
                    listOf(stringResource(R.string.sh_say), stringResource(R.string.sh_code)),
                    view,
                    { view = it },
                    Modifier.weight(1f),
                    label = stringResource(R.string.sh_answer)
                )
            } else {
                Spacer(Modifier.weight(1f))
            }
            EchoIconButton(
                EchoIcons.Copy,
                stringResource(R.string.sh_copy_say),
                { actions.onCopy(ScreenHelp.stripMarks(answer.say)) },
                enabled = !answer.partial,
                tint = c.textSecondary
            )
            // As the card's (D3): Explain in Urdu in ⋯, beside the three chips' one row.
            if (asksAgain) AnswerMore(chipsOpen) { actions.onAgain(ScreenHelp.Again.Urdu, answer.suggestionId) }
        }
        Column(Modifier.answerScroll(), verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
            when {
                !code -> Say(answer.say)

                answer.laidOut -> {
                    Text(stringResource(R.string.sh_steps), style = EchoV2.type.caption, color = c.textSecondary)
                    // The code first, so it shows without scrolling; where it goes and the files come under it.
                    answer.code.forEach { CodeBox(it, actions.onCopy) }
                    if (answer.truncated) Text(stringResource(R.string.sh_cut), style = EchoV2.type.caption, color = c.textSecondary)
                    answer.where?.let {
                        Text(
                            stringResource(R.string.sh_where),
                            style = EchoV2.type.captionStrong,
                            color = c.textSecondary,
                            modifier = Modifier.semantics {
                                heading()
                            }
                        )
                        Text(it, style = EchoV2.type.content(it, EchoV2.type.meta), color = c.textPrimary)
                    }
                    Text(
                        stringResource(R.string.sh_change),
                        style = EchoV2.type.captionStrong,
                        color = c.textSecondary,
                        modifier = Modifier.semantics {
                            heading()
                        }
                    )
                    if (answer.plan.isNotEmpty()) PlanList(answer.plan)
                    Text(
                        stringResource(R.string.sh_what_to_say),
                        style = EchoV2.type.captionStrong,
                        color = c.textSecondary,
                        modifier = Modifier.semantics {
                            heading()
                        }
                    )
                    Say(answer.say)
                }

                else -> {
                    answer.code.forEach { CodeBox(it, actions.onCopy) }
                    if (answer.truncated) Text(stringResource(R.string.sh_cut), style = EchoV2.type.caption, color = c.textSecondary)
                }
            }
        }
        // Only while the request it answered is kept (five minutes): the chips ask about exactly that one.
        if (asksAgain) {
            val group = stringResource(R.string.sh_again_group)
            FlowRow(
                Modifier.semantics { contentDescription = group },
                horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4),
                verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)
            ) {
                listOf(
                    ScreenHelp.Again.Shorter to R.string.v2_assist_shorter,
                    ScreenHelp.Again.Detailed to R.string.cv2_more_detail,
                    ScreenHelp.Again.Deeper to R.string.cv2_go_deeper
                ).forEach { (kind, words) ->
                    // The card's own chips: the same look and place, greyed while an answer is coming.
                    CardChip(stringResource(words), enabled = chipsOpen, onLongClick = null) { actions.onAgain(kind, answer.suggestionId) }
                }
            }
        }
        // Under the chips, so nothing above them moves while a chip's answer is coming.
        if (working) {
            Text(
                stringResource(R.string.sh_working),
                style = EchoV2.type.meta,
                color = c.textSecondary,
                modifier = Modifier.semantics { liveRegion = LiveRegionMode.Polite }
            )
        }
    }
}

/** The answer's ⋯: Explain in Urdu (the same picture asked again), in a menu raised over the card as the card's own. */
@Composable
private fun AnswerMore(enabled: Boolean, onUrdu: () -> Unit) {
    val c = EchoV2.colors
    var open by remember { mutableStateOf(false) }
    Box {
        EchoIconButton(
            EchoIcons.More,
            // Its own name: the card's ⋯ on the same screen is More.
            stringResource(R.string.sh_answer_more),
            { open = true },
            modifier = Modifier.testTag(SCREEN_HELP_MORE_TAG),
            tint = c.textSecondary
        )
        DropdownMenu(
            expanded = open,
            onDismissRequest = { open = false },
            shape = RoundedCornerShape(EchoTokens.Component.cardRadius),
            containerColor = c.bgOverlay,
            shadowElevation = EchoTokens.Space.s8,
            border = BorderStroke(EchoTokens.Border.hairline, c.borderDefault)
        ) {
            DropdownMenuItem(
                text = { Text(stringResource(R.string.sh_urdu)) },
                enabled = enabled,
                onClick = {
                    open = false
                    onUrdu()
                }
            )
        }
    }
}

/**
 * An answer's own scroll, as high as the card's answer (more at large text), fading out at its foot while more is
 * below it, so a cut line reads as "scroll for more".
 */
@Composable
private fun Modifier.answerScroll(): Modifier {
    val scroll = rememberScrollState()
    val fadeTo = EchoV2.colors.bgOverlay
    val large = com.echoledger.mobile.ui.v2.theme.largeText()
    return heightIn(max = if (large) EchoTokens.Space.s64 * 6 else EchoTokens.Space.s64 * 4)
        .drawWithContent {
            drawContent()
            if (scroll.canScrollForward) {
                val h = EchoTokens.Space.s32.toPx()
                drawRect(
                    Brush.verticalGradient(listOf(fadeTo.copy(alpha = 0f), fadeTo), startY = size.height - h, endY = size.height),
                    topLeft = Offset(0f, size.height - h),
                    size = Size(size.width, h)
                )
            }
        }
        .verticalScroll(scroll)
}

/** What to say, in large type, its key words tinted (never bracketed), in its own direction. */
@Composable
private fun Say(text: String, small: Boolean = false) {
    val c = EchoV2.colors
    val plain = ScreenHelp.stripMarks(text)
    Text(
        keyWords(text, c.accentText),
        style = EchoV2.type.content(plain, if (small) EchoV2.type.meta else EchoV2.type.bodyStrong),
        color = c.textPrimary,
        modifier = Modifier.fillMaxWidth().testTag(SCREEN_HELP_SAY_TAG)
    )
}

/** [text] with its `⟦ ⟧` key words tinted and a little stronger, their marks gone. */
private fun keyWords(text: String, tint: androidx.compose.ui.graphics.Color): AnnotatedString = buildAnnotatedString {
    CardV2.keyParts(text).forEach { (part, key) ->
        if (key) withStyle(SpanStyle(color = tint, fontWeight = FontWeight.SemiBold)) { append(part) } else append(part)
    }
}

/** The files a change touches, each with what it does to it. */
@Composable
private fun PlanList(plan: List<PlanItem>) {
    val c = EchoV2.colors
    val label = stringResource(R.string.sh_files)
    val newWords = stringResource(R.string.sh_new)
    val editWords = stringResource(R.string.sh_edit)
    Column(Modifier.semantics { contentDescription = label }, verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s2)) {
        plan.forEach { item ->
            CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Ltr) {
                Text(
                    buildAnnotatedString {
                        append(item.file)
                        append("  ")
                        withStyle(SpanStyle(color = c.textSecondary)) { append(ScreenHelpWords.change(item.change, newWords, editWords)) }
                    },
                    style = EchoV2.type.metaLatin.copy(textDirection = TextDirection.Ltr),
                    color = c.textPrimary,
                    modifier = Modifier.fillMaxWidth()
                )
            }
        }
    }
}

/**
 * A code block: its file (or language), Copy (always the whole code), the code left to right and never wrapped, its
 * first 14 lines then Show all, and the line to check it before running it (amber when it changes data).
 */
@Composable
private fun CodeBox(block: CodeBlock, onCopy: (String) -> Unit) {
    val c = EchoV2.colors
    var all by rememberSaveable(block.code) { mutableStateOf(false) }
    val (shown, total) = ScreenHelp.codeLines(block.code, all)
    val data = ScreenHelp.changesData(block.code)
    val shape = RoundedCornerShape(EchoTokens.Component.cardRadius / 2)
    Column(
        Modifier.fillMaxWidth().border(
            EchoTokens.Border.hairline,
            c.borderDefault,
            shape
        ).padding(EchoTokens.Space.s8).testTag(SCREEN_HELP_CODE_TAG),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)
    ) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Ltr) {
                Text(
                    block.title + if (block.language.isNotBlank() && block.language != block.title) "  ·  ${block.language}" else "",
                    style = EchoV2.type.metaLatin.copy(textDirection = TextDirection.Ltr),
                    color = c.textSecondary,
                    maxLines = 1,
                    modifier = Modifier.weight(1f)
                )
            }
            EchoButton(stringResource(R.string.v2_assist_copy), { onCopy(block.code) }, kind = EchoButtonKind.Quiet, icon = EchoIcons.Copy)
        }
        block.note?.takeIf { it.isNotBlank() }?.let {
            Text(it, style = EchoV2.type.content(it, EchoV2.type.caption), color = c.textSecondary)
        }
        CompositionLocalProvider(LocalLayoutDirection provides LayoutDirection.Ltr) {
            Text(
                shown,
                style = EchoV2.type.metaLatin.copy(fontFamily = FontFamily.Monospace, textDirection = TextDirection.Ltr),
                color = c.textPrimary,
                softWrap = false,
                modifier = Modifier.fillMaxWidth().background(
                    c.bgSubtle,
                    shape
                ).horizontalScroll(rememberScrollState()).padding(EchoTokens.Space.s8)
            )
        }
        if (!all && total > ScreenHelp.CODE_LINES) {
            EchoButton(stringResource(R.string.sh_show_all, total), { all = true }, kind = EchoButtonKind.Quiet)
        }
        Text(
            stringResource(if (data) R.string.sh_check_data else R.string.sh_check),
            style = EchoV2.type.caption,
            color = if (data) c.warning else c.textSecondary
        )
    }
}

/** The first time screen help is turned on: what it does in three lines, then Not now or Turn on. No warning line (D9). */
@Composable
fun ScreenHelpSheet(onDone: (Boolean) -> Unit, modifier: Modifier = Modifier) {
    val c = EchoV2.colors
    Column(
        modifier.padding(horizontal = EchoTokens.Space.s16, vertical = EchoTokens.Space.s8).fillMaxWidth().testTag(SCREEN_HELP_SHEET_TAG),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
    ) {
        Text(
            stringResource(R.string.sh_sheet_title),
            style = EchoV2.type.bodyStrong,
            color = c.textPrimary,
            modifier = Modifier.semantics {
                heading()
            }
        )
        listOf(R.string.sh_sheet_line1, R.string.sh_sheet_line2, R.string.sh_sheet_line3).forEach {
            Text(stringResource(it), style = EchoV2.type.meta, color = c.textSecondary)
        }
        // The main button last, as every dialog of the app.
        Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8, Alignment.End)) {
            EchoButton(stringResource(R.string.sh_not_now), { onDone(false) }, kind = EchoButtonKind.Quiet)
            EchoButton(stringResource(R.string.sh_turn_on), { onDone(true) }, modifier = Modifier.testTag(SCREEN_HELP_TURN_ON_TAG))
        }
    }
}

/** After the call: this call's answers (when, what to say and the code), Copy all, and Close. On this phone only. */
@Composable
fun ScreenHelpAfterCall(answers: List<ScreenAnswer>, actions: ScreenHelpActions, modifier: Modifier = Modifier) {
    val c = EchoV2.colors
    val list = answers.filter { !it.partial }
    if (list.isEmpty()) return
    val context = LocalContext.current
    val is24 = android.text.format.DateFormat.is24HourFormat(context)
    Column(
        modifier.padding(horizontal = EchoTokens.Space.s16, vertical = EchoTokens.Space.s4).fillMaxWidth().testTag(SCREEN_HELP_AFTER_TAG),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)
    ) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Text(
                stringResource(R.string.sh_after_title, list.size),
                style = EchoV2.type.label,
                color = c.textPrimary,
                modifier = Modifier.weight(1f).semantics { heading() }
            )
            EchoButton(stringResource(R.string.sh_copy_all), {
                actions.onCopy(ScreenAnswers.copyAll(list))
            }, kind = EchoButtonKind.Quiet, icon = EchoIcons.Copy)
        }
        Text(stringResource(R.string.sh_after_line), style = EchoV2.type.caption, color = c.textSecondary)
        Column(Modifier.answerScroll(), verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
            list.forEach { a ->
                // The clock's own order in Urdu too ("9:05 AM", never "AM 9:05").
                a.atMs?.let { Text("\u2066${ScreenHelpWords.time(it, is24)}\u2069", style = EchoV2.type.caption, color = c.textSecondary) }
                Say(a.say, small = true)
                a.code.forEach { CodeBox(it, actions.onCopy) }
            }
        }
        Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.End) {
            EchoButton(
                stringResource(R.string.sh_close),
                actions.onClose,
                kind = EchoButtonKind.Secondary,
                modifier = Modifier.testTag(SCREEN_HELP_CLOSE_TAG)
            )
        }
    }
}

/** The words of a look's own line. */
@Composable
private fun lineWords(line: ScreenLooks.Line): String = stringResource(
    when (line) {
        ScreenLooks.Line.TestPage -> R.string.sh_test_page
        ScreenLooks.Line.PrivateApp -> R.string.sh_private_app
        ScreenLooks.Line.CaptureFailed -> R.string.sh_capture_failed
        ScreenLooks.Line.Busy -> R.string.sh_busy
        ScreenLooks.Line.KeepFailed -> R.string.sh_keep_failed
    }
)

/** The core's code for a connection without screen help ([com.echoledger.mobile.assist.PhoneAssist.HTTP_UNAVAILABLE]). */
private const val HTTP_CODE = "screen_http_unavailable"

/** Screen help's small words, pure. */
object ScreenHelpWords {
    /** A time of day as the phone shows clocks: "14:05", or "2:05 PM". */
    fun time(atMs: Long, is24: Boolean, zone: java.time.ZoneId = java.time.ZoneId.systemDefault()): String =
        java.time.format.DateTimeFormatter.ofPattern(if (is24) "HH:mm" else "h:mm a", java.util.Locale.US)
            .format(java.time.Instant.ofEpochMilli(atMs).atZone(zone))

    /** A plan's change as the card says it: "(new)", "(edit)", "+3"; anything else as it came. */
    fun change(change: String, newWords: String, editWords: String): String {
        val c = change.trim().lowercase()
        return when {
            c == "new" -> newWords
            c == "edit" -> editWords
            else -> Regex("""^\+(\d+) lines?$""").find(c)?.let { "+${it.groupValues[1]}" } ?: change
        }
    }
}

/** Screen help, for tests. */
const val SCREEN_HELP_TAG = "screen-help"
const val SCREEN_HELP_LOOK_TAG = "screen-help-look"
const val SCREEN_HELP_ASK_TAG = "screen-help-ask"
const val SCREEN_HELP_FIELD_TAG = "screen-help-field"
const val SCREEN_HELP_ASK_FIRST_TAG = "screen-help-ask-first"
const val SCREEN_HELP_SEND_ANYWAY_TAG = "screen-help-send-anyway"
const val SCREEN_HELP_ERROR_TAG = "screen-help-error"
const val SCREEN_HELP_ONE_LINE_TAG = "screen-help-one-line"
const val SCREEN_HELP_LOOKED_TAG = "screen-help-looked"
const val SCREEN_HELP_QUICK_TAG = "screen-help-quick"
const val SCREEN_HELP_ANSWER_TAG = "screen-help-answer"
const val SCREEN_HELP_MORE_TAG = "screen-help-more"
const val SCREEN_HELP_SAY_TAG = "screen-help-say"
const val SCREEN_HELP_CODE_TAG = "screen-help-code"
const val SCREEN_HELP_SHEET_TAG = "screen-help-sheet"
const val SCREEN_HELP_TURN_ON_TAG = "screen-help-turn-on"
const val SCREEN_HELP_AFTER_TAG = "screen-help-after"
const val SCREEN_HELP_CLOSE_TAG = "screen-help-close"
