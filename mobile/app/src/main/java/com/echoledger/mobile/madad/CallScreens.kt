package com.echoledger.mobile.madad

import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.selection.selectable
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.Tune
import androidx.compose.material3.Icon
import androidx.compose.runtime.Composable
import androidx.compose.runtime.Immutable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.MutableState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.geometry.CornerRadius
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.PathEffect
import androidx.compose.ui.graphics.SolidColor
import androidx.compose.ui.graphics.StrokeCap
import androidx.compose.ui.graphics.StrokeJoin
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.graphics.vector.addPathNodes
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.rememberTextMeasurer
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.theme.largeText
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/*
 * The call on the phone: before it, in it, with a warning, and when both said yes (design pictures 26 to 29). The captions
 * stay in sight through all of a call: a card stands under them, and the green screen steps aside when somebody speaks.
 */

/** What the screen cannot know from the messages. */
@Immutable
internal class CallAround(
    /** Read back from the system: this screen is left out of screen shares and recordings of the screen. */
    val hidden: Boolean,
    /** The name of the help. */
    val assistant: String,
    /** The recording's clock in milliseconds, read while drawing the clock only. */
    val elapsedMs: () -> Long?,
    /** Whether each voice was heard in the check before the call; null: not checked, so nothing is said about it. */
    val myVoice: Boolean? = null,
    val theirVoice: Boolean? = null,
    /** The name of the file our user picked; null: nobody's, or this app doesn't know it. */
    val person: String? = null
)

@Composable
internal fun CallScreen(
    call: CallNow,
    around: CallAround,
    actions: CallActions,
    modifier: Modifier = Modifier,
    /** The question who the call is with, in place of the captions until it is answered or closed. */
    picker: CallPicker? = null,
    /** "Add this name" on a word of the captions; null: it is not offered. */
    names: NameAdds? = null
) {
    // "Agreed" stands nowhere, not on its small card either, while one side has said something else since.
    val now = if (call.card?.check == CHECK_BOTH_YES && call.agreed.state != "agreed") call.copy(card = null) else call
    val app = CallLook.colors.app
    val state = now.state
    Column(modifier.fillMaxSize().background(app.bgCanvas)) {
        CallHead(state, around, actions, back = picker?.close ?: actions.back)
        Notice(state)
        if (picker != null) {
            PickPage(picker, around.assistant, Modifier.weight(1f))
        } else if (state?.state == "before") {
            Before(now, around, Modifier.weight(1f))
            OpenAndCall(state, actions)
        } else {
            val yes = now.card?.takeIf { it.check == CHECK_BOTH_YES && it.known }
            val newest = now.lines.lastOrNull()?.line?.id
            val since = remember(yes?.id) { newest }
            if (yes != null && newest == since && now.agreed.items.any { it.deal != null }) {
                BothSaidYes(yes, now, actions, Modifier.weight(1f))
            } else {
                BoxWithConstraints(Modifier.weight(1f)) {
                    val room = when {
                        largeLetters() -> maxHeight * HELP_SHARE_LARGE
                        now.saysUnderCard -> maxOf(maxHeight * HELP_SHARE_UNDER_CARD, maxHeight - newestRoom())
                        else -> maxHeight * HELP_SHARE
                    }
                    val says = remember(actions, around) { LineSays(actions.send, around.elapsedMs) }
                    LinesAndHelp(now.lines, state, says, names, room, Modifier.fillMaxSize()) { Help(now, around, actions, it) }
                }
            }
            // Nothing records any more: there is nothing to pause, stop or read back.
            if (state?.isOver != true) CallBar(now, actions)
        }
    }
}

/**
 * The lines, and under them the help in at most [room]. The sentence that asks the other side again stands between them, in the same
 * [room]: where the help fills it, that scrolls and the lines keep their place. It keeps its words: whoever reads it out sees no change.
 */
@Composable
internal fun LinesAndHelp(
    lines: List<StoredLine>,
    call: CallState?,
    says: LineSays?,
    names: NameAdds?,
    room: Dp,
    modifier: Modifier = Modifier,
    help: @Composable (Modifier) -> Unit
) {
    var asked by remember { mutableStateOf<AskThem?>(null) }
    val goesOn = call?.state == "live" || call?.state == "paused"
    LaunchedEffect(goesOn) { if (!goesOn) asked = null }
    // With the phone on its side there is no place for it. An open one waits until there is.
    val canAsk = room >= ROOM_TO_ASK
    Column(modifier) {
        val ask = { sentence: AskThem? -> asked = sentence }.takeIf { canAsk }
        CaptionLines(lines, call, Modifier.weight(1f).fillMaxWidth(), says, names, ask)
        Column(Modifier.heightIn(max = room + EchoTokens.Border.hairline)) {
            val open = asked
            if (open != null && goesOn && canAsk) AskSentence(open, Modifier.padding(horizontal = EchoTokens.Space.s16)) { asked = null }
            help(Modifier.weight(1f, fill = false))
        }
    }
}

/** In less than this a row of the sentence, its two buttons and something of the help do not all fit. */
private val ROOM_TO_ASK = 200.dp

// The head and the bar

@Composable
private fun CallHead(state: CallState?, around: CallAround, actions: CallActions, back: (() -> Unit)?) {
    val words = CallLook.words
    val app = CallLook.colors.app
    Row(
        Modifier
            .fillMaxWidth()
            .background(CallLook.colors.panel)
            .padding(horizontal = EchoTokens.Space.s12, vertical = EchoTokens.Space.s8),
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8),
        verticalAlignment = Alignment.CenterVertically
    ) {
        back?.let { SignButton(EchoIcons.Back, words.word("phone.back"), app.textPrimary, it) }
        Column(Modifier.weight(1f).asksWho(actions)) {
            WithWhom(state, around, actions, EchoTokens.Phone.callTitle, nobody = "L.win")
            Row(horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
                val live = state?.state == "live"
                // Beside the first row of the words, however many there are.
                val style = Letters.plain(words.code).of(EchoTokens.Phone.callStatus, words.code)
                val row = with(LocalDensity.current) {
                    if (style.lineHeight.isEm) style.fontSize.toDp() * style.lineHeight.value else style.lineHeight.toDp()
                }
                Box(Modifier.height(row), contentAlignment = Alignment.Center) {
                    val dot = if (live) app.record else app.textSecondary
                    Box(Modifier.size(EchoTokens.Component.statusDotSize).background(dot, CircleShape))
                }
                StatusWords(state, around)
            }
        }
        if (around.hidden) {
            OnlyYou()
        } else {
            Icon(EchoIcons.VisibleWindow, words.word("L.vis"), Modifier.size(EchoTokens.Icon.md), tint = app.textSecondary)
        }
        actions.adjust?.let { SignButton(Icons.Outlined.Tune, words.word("L.adjust"), app.textSecondary, it) }
    }
    Edge()
}

/** A tap on the name asks who the call is with. */
@Composable
internal fun Modifier.asksWho(actions: CallActions): Modifier {
    val ask = actions.person ?: return this
    val shape = RoundedCornerShape(EchoTokens.Phone.rowRadius)
    val room = heightIn(min = EchoTokens.Layout.controlTouchMin).clip(shape)
    return room.clickable(onClickLabel = CallLook.words.word("L.pickT"), role = Role.Button, onClick = ask)
}

/** Who the call is with: the picked file, else the name the call's app shows. The arrow: it can be chosen here. */
@Composable
internal fun WithWhom(state: CallState?, around: CallAround, actions: CallActions, style: TextStyle, nobody: String) = Row(
    horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4),
    verticalAlignment = Alignment.CenterVertically
) {
    val app = CallLook.colors.app
    val name = around.person?.let(::own) ?: state?.sides?.them?.name
    val title = name ?: CallLook.words.word(if (actions.person != null) "L.noFile" else nobody)
    Word(title, style, app.textPrimary, Modifier.weight(1f, fill = false).semantics { heading() }, maxLines = 1)
    if (actions.person != null) Icon(EchoIcons.Expand, null, Modifier.size(EchoTokens.Icon.sm), tint = app.textSecondary)
}

/**
 * Alone, so only this small text is drawn again each second. The app's name stands there whole or not at all: "Goo…" says
 * nothing, and the clock is what is read.
 */
@Composable
private fun StatusWords(state: CallState?, around: CallAround) {
    val words = CallLook.words
    val key = when (state?.state) {
        null, "before" -> "L.none"
        "live" -> "phone.recording"
        "paused" -> "L.paused"
        else -> "L.ended"
    }
    val clock = if (key == "L.none") null else around.elapsedMs()?.let(::minute)
    val text = listOfNotNull(words.word(key), clock).joinToString(" ")
    val whole = listOfNotNull(text, state?.app?.takeIf { key != "L.none" }?.let(::own)).joinToString(" · ")
    val style = EchoTokens.Phone.callStatus
    BoxWithConstraints {
        val letters = Letters.plain(words.code)
        val drawn = drawnRow(whole, letters.rtl).inItsLetters(letters)
        val wide = rememberTextMeasurer().measure(drawn, letters.of(style, words.code), softWrap = false).size.width
        val lines = if (largeText()) 2 else 1
        Word(if (wide <= constraints.maxWidth) whole else text, style, CallLook.colors.app.textSecondary, maxLines = lines)
    }
}

/** Drawn only while the system really hides this screen. */
@Composable
private fun OnlyYou() {
    val ink = CallLook.colors.app.success
    val line = CallLook.colors.agreedLine
    Row(
        Modifier
            .heightIn(min = EchoTokens.Space.s32)
            .drawBehind {
                val dash = PathEffect.dashPathEffect(floatArrayOf(EchoTokens.Space.s4.toPx(), EchoTokens.Space.s4.toPx()))
                drawRoundRect(
                    line,
                    cornerRadius = CornerRadius(EchoTokens.Phone.controlRadius.toPx()),
                    style = Stroke(EchoTokens.Phone.callDash.toPx(), pathEffect = dash)
                )
            }
            .padding(horizontal = EchoTokens.Space.s8),
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4),
        verticalAlignment = Alignment.CenterVertically
    ) {
        // With large letters the lock stands alone, so the words beside it are not cut: that it records, and how long.
        val words = CallLook.words.word("phone.onlyYou")
        val alone = largeText()
        Icon(EchoIcons.PrivateWindow, words.takeIf { alone }, Modifier.size(EchoTokens.Icon.sm), tint = ink)
        if (!alone) Word(words, EchoTokens.Phone.callStatus, ink, maxLines = 1)
    }
}

/** What is different right now, and that the recording goes on. */
@Composable
private fun Notice(state: CallState?) {
    val words = CallLook.words
    val text = when {
        state?.state == "paused" -> words.word("window.pausedStrip")
        state?.state == "live" && state.captions == "reconnecting" -> words.word("window.crashed")
        state?.state == "live" && state.captions == "off" -> words.word("phone.captionsOff")
        state?.state == "live" && state.checks != "on" -> noChecksText(state)
        else -> return
    }
    val app = CallLook.colors.app
    Word(
        text,
        EchoTokens.Phone.callNote,
        app.warning,
        Modifier.fillMaxWidth().background(app.warningSoft).padding(horizontal = EchoTokens.Space.s16, vertical = EchoTokens.Space.s8)
    )
}

/**
 * Why nothing is checked while the captions go on. A pause for a moment ends by itself; checks that are used up do not, nor
 * those of a language that is not open. Nobody listens for the language on the phone, so nothing is said about which one it is.
 */
@Composable
internal fun noChecksText(state: CallState): String {
    val words = CallLook.words
    val keys = when {
        state.checksUsedUp -> listOf("strip.checksUsedUp", "strip.captionsGoOn")
        state.notReady -> listOf("phone.notReady", "strip.restGoesOn")
        else -> listOf("strip.noChecks")
    }
    return keys.joinToString(" ") { words.word(it) }
}

/** One place of the bar. One with a ground of its own has the stronger words too. */
private class BarItem(val icon: ImageVector, val word: String, val ground: Color?, val ink: Color, val tap: (() -> Unit)?)

@Composable
private fun CallBar(now: CallNow, actions: CallActions) {
    val app = CallLook.colors.app
    val ink = app.textPrimary
    val isPaused = now.state?.state == "paused"
    // Nothing can be paused or ended before a call and after it.
    val runs = isPaused || now.state?.state == "live"
    // There is something to read back only once a value was said, and only while the call runs.
    val isDraft = now.state?.state == "live" && now.agreed.state == "draft"
    val canReadBack = isDraft && now.agreed.items.any { it.deal != null || it.offer != null }
    val items = listOfNotNull(
        actions.languages?.let { BarItem(EchoIcons.Translate, "bar.2", null, ink, it) },
        if (canReadBack) {
            BarItem(BothYes, "bar.7", app.accent, app.textOnAccent) { actions.send(CallCommand.READ_BACK) }
        } else {
            BarItem(BothYes, "bar.7", app.bgSubtle, app.textSecondary, null)
        },
        if (!runs) {
            null
        } else if (isPaused) {
            actions.resume?.let { BarItem(EchoIcons.Play, "bar.11", null, ink, it) }
        } else {
            actions.pause?.let { BarItem(EchoIcons.Pause, "bar.8", null, ink, it) }
        },
        actions.stop?.takeIf { runs }?.let { BarItem(EchoIcons.Stop, "bar.9", app.recordSoft, app.record, it) }
    )
    Edge()
    Column(
        Modifier
            .fillMaxWidth()
            .background(CallLook.colors.panel)
            .padding(horizontal = EchoTokens.Space.s8, vertical = EchoTokens.Space.s8),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)
    ) {
        // Two and two with large letters: a word that is cut off names nothing.
        for (row in items.chunked(if (largeText()) 2 else items.size)) {
            Row(horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)) {
                for (item in row) BarButton(item, Modifier.weight(1f))
            }
        }
    }
}

@Composable
private fun BarButton(item: BarItem, modifier: Modifier) {
    val shape = RoundedCornerShape(EchoTokens.Phone.rowRadius)
    Column(
        modifier
            .heightIn(min = EchoTokens.Phone.callBarHeight)
            .clip(shape)
            .background(item.ground ?: CallLook.colors.app.clear, shape)
            .clickable(enabled = item.tap != null, role = Role.Button) { item.tap?.invoke() }
            .padding(vertical = EchoTokens.Space.s4),
        verticalArrangement = Arrangement.Center,
        horizontalAlignment = Alignment.CenterHorizontally
    ) {
        Sign(item.icon, item.ink)
        val style = strong(item.tap != null && item.ground != null)
        Word(CallLook.words.word(item.word), style, item.ink, align = TextAlign.Center, maxLines = 1)
    }
}

/** Small words; stronger where they are what is chosen or what to press. */
private fun strong(on: Boolean): TextStyle = EchoTokens.Phone.callStatus.run { if (on) copy(fontWeight = FontWeight.SemiBold) else this }

// The help under the captions

@Composable
private fun Help(now: CallNow, around: CallAround, actions: CallActions, modifier: Modifier) {
    val words = CallLook.words
    val card = now.card
    val name = now.state?.sides?.them?.name
    val about = card?.why?.let { why -> now.lines.lastOrNull { it.line.id == why.lineId }?.line }
    val told = remember(now.state?.usedUp) { mutableStateOf(false) }
    val text = remember(card, words, name, about, around.hidden) { card?.let { cardText(it, words, name, about, around.hidden) } }
    Edge()
    Column(
        modifier
            .fillMaxWidth()
            .background(CallLook.colors.panel)
            .verticalScroll(rememberScrollState())
            .padding(horizontal = EchoTokens.Space.s12, vertical = EchoTokens.Space.s12),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
    ) {
        val say = now.say?.takeIf { it.text != null || it.note != null || it.missed(now.lines).isNotEmpty() }
        val deal = now.agreed.state
        val reads = deal == "reading_back" && say?.purpose != "read_back"
        val waits = deal == "waiting_them"
        val yours = deal == "waiting_me"
        // The sentence is what is needed now, so what the card stands on comes after it.
        val says = card?.let { answers(it, actions) }
        if (card != null && text != null) CheckCard(card, text, actions, says = says, foot = !now.saysUnderCard)
        if (say != null) SayPart(say, now, actions)
        if (card != null && text != null && now.saysUnderCard) CardFoot(card, text, actions, says)
        if (reads) ReadBackPart(actions)
        if (waits) WaitingPart(now.state, around.assistant, actions)
        if (yours) YourYesPart(actions)
        if (text == null && say == null && !reads && !waits && !yours) {
            HelpHead(now, around)
            val isOver = now.state?.isOver == true
            if (!isOver) LevelSwitch(now.state?.level, actions)
            // A question needs something that was said.
            val canAsk = now.state?.state == "live" && now.state.writesSentences && now.lines.any { !it.gone }
            val canMark = actions.mark != null && !isOver
            if (now.state?.usedUp == true) {
                UsedUpRow(now.state, told, actions)
            } else {
                SideBySide(listOfNotNull("ask".takeIf { canAsk }, "mark".takeIf { canMark })) { item, place ->
                    if (item == "ask") {
                        CallButton(words.word("L.whatT"), SayThis, ButtonLook.SOFT, place) { actions.send(CallCommand.ASK) }
                    } else {
                        MarkButton(actions, place)
                    }
                }
            }
        }
    }
}

@Composable
private fun MarkButton(actions: CallActions, modifier: Modifier) =
    CallButton(CallLook.words.word("bar.6"), EchoIcons.Moment, ButtonLook.LINED, modifier) { actions.mark?.invoke() }

/** The words get all the room the mark leaves, so they need no more height than the two buttons did. */
@Composable
private fun UsedUpRow(state: CallState, told: MutableState<Boolean>, actions: CallActions) {
    // It comes back after each card: a screen reader says it by itself only the first time.
    val first = remember { !told.value }
    LaunchedEffect(Unit) { told.value = true }
    val gap = Arrangement.spacedBy(EchoTokens.Space.s8)
    if (largeText()) {
        Column(Modifier.fillMaxWidth(), verticalArrangement = gap) {
            UsedUp(state, Modifier.fillMaxWidth(), first)
            if (actions.mark != null) MarkButton(actions, Modifier.fillMaxWidth())
        }
    } else {
        Row(Modifier.fillMaxWidth(), horizontalArrangement = gap, verticalAlignment = Alignment.CenterVertically) {
            UsedUp(state, Modifier.weight(1f), first)
            if (actions.mark != null) MarkButton(actions, Modifier)
        }
    }
}

@Composable
private fun HelpHead(now: CallNow, around: CallAround) {
    val words = CallLook.words
    val app = CallLook.colors.app
    Row(horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8), verticalAlignment = Alignment.CenterVertically) {
        Box(
            Modifier.size(EchoTokens.Phone.callSign).background(app.accent, RoundedCornerShape(EchoTokens.Phone.controlRadius)),
            contentAlignment = Alignment.Center
        ) { Sign(HelpSign, app.textOnAccent, Modifier.size(EchoTokens.Icon.lg)) }
        Word(words.word("L.madad", "assistant" to around.assistant), EchoTokens.Phone.callAction, app.textPrimary, Modifier.weight(1f))
        if (now.nothingToFix) {
            Sign(EchoIcons.Check, app.success)
            Word(words.word("L.okQuiet"), EchoTokens.Phone.callNote, app.success)
        }
    }
    now.state?.notChecked?.let { Word(words.word(it), EchoTokens.Phone.callNote, app.textSecondary) }
}

/**
 * What is not checked now, while the call runs and the checks are on: that stands there, and never "nothing to fix".
 */
private val CallState.notChecked: String?
    get() = when {
        state != "live" || checks != "on" || level == "captions" -> null
        pack?.state != "ready" -> if (fileId == null) "strip.noFile" else "strip.fileNotRead"
        looks == "off" -> "strip.notAll"
        else -> null
    }

/**
 * Said only when the checks have the person's file, the captions come and every check runs, and nothing is open: no red word in the
 * newest line, no card this version cannot show. Silence alone is no promise.
 */
private val CallNow.nothingToFix: Boolean
    get() {
        val state = state ?: return false
        val runs = state.state == "live" && state.captions == "on" && state.checks == "on" && state.level != "captions"
        val newest = lines.lastOrNull { !it.gone }?.line
        val doubted = newest != null && (newest.facts.any { it.look.red } || newest.translation?.doubt.orEmpty().isNotEmpty())
        return runs && state.notChecked == null && !unknownCard && !doubted
    }

private val CallState.isOver: Boolean get() = state == "after" || state == "ended"

/** Every new sentence comes from the relay: without it, or while nobody can write one, it would be asked for in vain. */
internal val CallState?.writesSentences: Boolean
    get() = this != null && !isOver && checks == "on" && sentences != "off"

private val LEVELS = listOf("captions" to "level.captionsOnly", "needed" to "level.whenNeeded", "every_line" to "level.everyLine")

/** How often the help speaks. */
@Composable
private fun LevelSwitch(level: String?, actions: CallActions) {
    val app = CallLook.colors.app
    val shape = RoundedCornerShape(EchoTokens.Phone.rowRadius)
    SideBySide(
        LEVELS,
        Modifier
            .border(EchoTokens.Border.hairline, app.borderDefault, shape)
            .background(app.bgCanvas, shape)
            .padding(EchoTokens.Space.s2)
            .selectableGroup()
    ) { (value, word), place ->
        val on = value == level
        val inner = RoundedCornerShape(EchoTokens.Phone.controlRadius)
        Box(
            place
                .heightIn(min = EchoTokens.Layout.controlTouchMin)
                .clip(inner)
                .background(if (on) app.bgSubtle else app.clear, inner)
                .selectable(on, role = Role.RadioButton) { actions.send(CallCommand.level(value)) },
            contentAlignment = Alignment.Center
        ) {
            Word(CallLook.words.word(word), strong(on), if (on) app.textPrimary else app.textSecondary, align = TextAlign.Center)
        }
    }
}

/** The help's own sign, as in the design. */
private val HelpSign: ImageVector by lazy {
    ImageVector.Builder("Help", EchoTokens.Icon.lg, EchoTokens.Icon.lg, 24f, 24f).addPath(
        addPathNodes("M15.5 9.2a3.4 3.4 0 1 0-3.2 4.9c2.2 0 3.5-1.7 3.5-4M12.3 14.1H8.7c-1.5 0-2.2 1-2.2 2.6V19"),
        stroke = SolidColor(Color.Black),
        strokeLineWidth = 2.4f,
        strokeLineCap = StrokeCap.Round,
        strokeLineJoin = StrokeJoin.Round
    ).build()
}

/** The most of the room between the head and the bar for the help: a third stays for the captions, whatever comes. */
private const val HELP_SHARE = 0.66f

/** A warning and what to say about it: the sentence is seen without a scroll, and the captions keep the newest line. */
private val CallNow.saysUnderCard get() = card?.known == true && say?.text != null

/**
 * The big words of the newest line, three rows of them in our user's letters, with the place of its note and the edge under
 * it. The rows are measured, with something in them: over its first word and under its last one Nastaliq needs more room than
 * its lines are high.
 */
@Composable
private fun newestRoom(): Dp {
    val code = CallLook.words.code
    val style = Letters.of(code).of(EchoTokens.Phone.callNewest, code)
    val rows = rememberTextMeasurer().measure(List(NEWEST_ROWS) { "0" }.joinToString("\n"), style).size.height
    return with(LocalDensity.current) { rows.toDp() } + EchoTokens.Phone.callNoteRoom + EchoTokens.Space.s8 + EchoTokens.Border.hairline
}

private const val NEWEST_ROWS = 3

/** Under a warning the newest line keeps its three rows, also in Nastaliq: only on a low screen the help takes some of them. */
private const val HELP_SHARE_UNDER_CARD = 0.65f

/** With the largest letters one sentence needs half of the room, and it is what the call is about. */
private const val HELP_SHARE_LARGE = 0.5f
