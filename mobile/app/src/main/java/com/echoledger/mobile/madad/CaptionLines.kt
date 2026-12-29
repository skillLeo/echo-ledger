package com.echoledger.mobile.madad

import androidx.compose.animation.core.RepeatMode
import androidx.compose.animation.core.StartOffset
import androidx.compose.animation.core.animateFloat
import androidx.compose.animation.core.infiniteRepeatable
import androidx.compose.animation.core.rememberInfiniteTransition
import androidx.compose.animation.core.tween
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.ime
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.material3.Icon
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.SideEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.alpha
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.layout.boundsInRoot
import androidx.compose.ui.layout.findRootCoordinates
import androidx.compose.ui.layout.onGloballyPositioned
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.semantics.CustomAccessibilityAction
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.customActions
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.rememberTextMeasurer
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import com.echoledger.mobile.ui.reduceMotion
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import kotlin.math.roundToInt
import kotlinx.coroutines.delay

/**
 * What both sides said, the newest at the bottom and big. It stays at the newest line, unless the person has gone back to
 * read an older one: then nothing moves under their finger.
 */
@Composable
internal fun CaptionLines(
    lines: List<StoredLine>,
    call: CallState?,
    modifier: Modifier = Modifier,
    says: LineSays? = null,
    names: NameAdds? = null,
    /** Whether this window has a place for the sentence that asks the other side again. */
    asks: Boolean = true
) {
    val list = rememberLazyListState()
    val newest = lines.lastOrNull()?.line?.id
    val shown = remember(lines) { lines.asReversed() }
    val seen = remember { Newest() }
    // The word whose name is written now. Its field has its own place under the lines: they go on, and nothing pushes it away.
    var said by remember { mutableStateOf<String?>(null) }
    // The sentence for the other side has the same place, one at a time. It keeps its words: whoever reads it out sees no change.
    var asked by remember { mutableStateOf<AskThem?>(null) }
    val goesOn = call?.state == "live" || call?.state == "paused"
    LaunchedEffect(goesOn) { if (!goesOn) asked = null }
    val theirNewest = remember(lines) { lines.lastOrNull { it.line.side == "them" && !it.gone }?.line?.id }
    val adds = names?.takeIf { call?.state == "live" || call?.state == "paused" }
    LaunchedEffect(adds == null) { if (adds == null) said = null }
    SideEffect {
        // The list keeps the line it was at when a new one comes under it. Here the new one is what is read.
        val wasAtNewest = list.firstVisibleItemIndex == 0 && list.firstVisibleItemScrollOffset == 0
        if (newest != seen.id && wasAtNewest) list.requestScrollToItem(0)
        seen.id = newest
    }
    // Android does not make this window smaller for the keyboard. It covers what stands under the captions first, then the field.
    val density = LocalDensity.current
    var under by remember { mutableIntStateOf(0) }
    val covered = if (adds != null && said != null) (WindowInsets.ime.getBottom(density) - under).coerceAtLeast(0) else 0
    var high by remember { mutableIntStateOf(0) }
    val place = Modifier.onGloballyPositioned {
        under = it.findRootCoordinates().size.height - it.boundsInRoot().bottom.roundToInt()
        high = it.size.height
    }
    // With the phone on its side there is hardly a place for the lines. An open sentence waits until there is one again.
    val hasRoom = asks && high >= with(density) { ROOM_TO_ASK.roundToPx() }
    Column(modifier.then(place).padding(bottom = with(density) { covered.toDp() })) {
        LazyColumn(
            Modifier.weight(1f).fillMaxWidth(),
            state = list,
            reverseLayout = true,
            contentPadding = PaddingValues(horizontal = EchoTokens.Space.s16, vertical = EchoTokens.Space.s8),
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Phone.callLineGap, Alignment.Bottom)
        ) {
            items(shown, key = { it.line.id }) {
                CaptionLine(
                    it,
                    call,
                    newest = it.line.id == newest,
                    says = says,
                    names = names,
                    theirNewest = it.line.id == theirNewest,
                    ask = { sentence: AskThem ->
                        said = null
                        asked = sentence
                    }.takeIf { hasRoom }
                ) { word ->
                    asked = null
                    said = word
                }
            }
        }
        asked?.takeIf { goesOn && hasRoom }?.let { AskSentence(it, Modifier.padding(horizontal = EchoTokens.Space.s16)) { asked = null } }
        val word = said
        if (adds != null && word != null) {
            key(word) {
                AddName(word, adds, listens = call?.checks == "on", Modifier.padding(horizontal = EchoTokens.Space.s16)) { said = null }
            }
        }
    }
}

private class Newest {
    var id: String? = null
}

/**
 * One sentence. Theirs: their words small, yours below them big. Yours the other way round, moved in from the side. A tap on one
 * that was cut off and has a grey value opens what our user can say about it ([SayRight]); the whole line takes it, a number alone
 * is smaller than a finger. A tap on a word that is no value offers to add it as a name ([AddName]).
 *
 * A line that stays unclear can be heard again, and one of theirs has a ready sentence to ask for it ([AskThem]): quiet, beside the
 * note of the newest line, and after a tap on an older one.
 */
@Composable
internal fun CaptionLine(
    stored: StoredLine,
    call: CallState?,
    newest: Boolean,
    modifier: Modifier = Modifier,
    says: LineSays? = null,
    names: NameAdds? = null,
    /** It is the last thing the other side said, whatever our user said after it. */
    theirNewest: Boolean = false,
    /** Shows the sentence for the other side. */
    ask: ((AskThem) -> Unit)? = null,
    /** Our user wants to write this word as a name; empty when they reached it without a finger. */
    write: (String) -> Unit = {}
) {
    val words = CallLook.words
    val line = remember(stored, words, call?.checks, call?.sides, newest) { paintLine(stored, words.code, call, old = !newest) }
    val rights = remember(stored, call, words) { rightsOf(stored, call, words) }
    var open by remember(line.id) { mutableStateOf(false) }
    val sentence = remember(stored, call, theirNewest, words) { askThem(stored, call, theirNewest, words) }
    val hears = hearsUnclear(stored, call, says)
    // Two taps are one wish, wherever they are: until the line says that it listens, or for a while when nothing answers.
    var wished by remember(line.id) { mutableStateOf(false) }
    val listens = stored.line.facts.any { it.look == FactState.CHECKING }
    LaunchedEffect(wished, listens) {
        if (wished && !listens) delay(PRESS_AGAIN_MS)
        wished = false
    }
    val hearOnce = {
        if (!wished) {
            wished = true
            says?.send?.invoke(CallCommand.hearAgain(line.id))
        }
    }
    val acts = UnclearActs(
        hear = if (hears && says != null) {
            {
                // Asked at the moment of the tap: the sound may have gone since the line was drawn.
                if (canHearUnclear(stored, call, says.nowMs())) hearOnce()
                open = false
            }
        } else {
            null
        },
        ask = if (sentence != null && ask != null) {
            {
                open = false
                ask(sentence)
            }
        } else {
            null
        }
    )
    val adds = names?.takeIf { canAddName(stored, call) }
    var named by remember(line.id) { mutableStateOf<String?>(null) }
    val seen = if (line.gone) {
        Modifier.graphicsLayer { alpha = 0f }.clearAndSetSemantics { }
    } else {
        Modifier.semantics(mergeDescendants = true) {
            // A finger finds a word by its place. Who listens to the screen has no place, and writes the name.
            if (adds != null) {
                customActions = listOf(
                    CustomAccessibilityAction(words.word("names.empty")) {
                        write("")
                        true
                    }
                )
            }
        }
    }
    // Where a tap opens what is right, the two stand there with it. Else the newest line has them beside its note.
    val opensActs = !newest && rights.isEmpty() && acts.any
    val offers = (says != null && rights.isNotEmpty()) || opensActs
    val opensWhat = when {
        !opensActs -> "after.whatIsRight"
        acts.hear != null -> "again.ask"
        else -> "again.askThem"
    }
    val opens = if (offers) Modifier.clickable(onClickLabel = words.word(opensWhat)) { open = !open } else Modifier
    val press: ((Boolean, Int?) -> Unit)? = if (adds == null) {
        null
    } else {
        { inTranslation, place ->
            val word = place?.let { stored.nameAt(inTranslation, it) }
            open = word?.let { it != named || !open } ?: !open
            named = word
        }
    }
    Column(modifier.fillMaxWidth().padding(start = if (line.mine) EchoTokens.Phone.callOwnIndent else EchoTokens.Space.s0)) {
        val name = named.takeIf { adds != null }
        // After a tap on a word they stand under the line with it, and never twice.
        val beside = acts.takeIf { it.any && line.note.takesActs() && rights.isEmpty() && !line.gone && !(open && name != null) }
        LineWords(line, stored, call, newest, seen.then(opens), press, beside)
        if (open && opensActs) {
            OpenActs(acts)
        } else if (says != null && open && (offers || name != null)) {
            SayRight(stored, rights, call, says, hearOnce, acts.ask) { open = false }
        }
        if (open && name != null) {
            OfferName(name) {
                open = false
                write(name)
            }
        }
    }
}

@Composable
private fun LineWords(
    line: PaintedLine,
    stored: StoredLine,
    call: CallState?,
    newest: Boolean,
    modifier: Modifier,
    /** A tap on the words: in the translation or in what was said, and the letter. */
    press: ((Boolean, Int?) -> Unit)?,
    /** Beside the note of the newest line. */
    acts: UnclearActs?
) {
    val colors = CallLook.colors
    val words = CallLook.words
    // Theirs is read in the translation, unless there is none; the other row has the other text.
    val spokenIsBig = line.big.text == stored.line.shown.text
    val onBig: ((Int?) -> Unit)? = press?.let { { place -> it(!spokenIsBig, place) } }
    val onSmall: ((Int?) -> Unit)? = press?.let { { place -> it(spokenIsBig, place) } }
    Column(modifier.fillMaxWidth()) {
        // One microphone for everybody does not say who speaks.
        if (stored.line.side != BOTH) {
            val who = if (line.mine) words.word("L.you") else call?.sides?.them?.name ?: words.word("before.they")
            Word(who, EchoTokens.Phone.callStatus, if (line.mine) colors.me else colors.them, maxLines = 1)
        }
        if (line.mine) {
            BigRow(line, onBig)
            SmallRow(line, onSmall)
        } else {
            SmallRow(line, onSmall)
            // The long strokes of Nastaliq go up over their own row, into the plain letters above it.
            if (line.small != null && Letters.of(line.big.lang) == Letters.URDU && Letters.of(line.small.lang) != Letters.URDU) {
                Spacer(Modifier.height(EchoTokens.Space.s4))
            }
            BigRow(line, onBig)
        }
        if (newest) NoteRow(line.note, acts)
    }
}

@Composable
private fun BigRow(line: PaintedLine, onPress: ((Int?) -> Unit)?) {
    val style = when {
        line.old -> EchoTokens.Phone.callOlder
        line.mine -> EchoTokens.Phone.callOwn
        else -> EchoTokens.Phone.callNewest
    }
    // Only the big words of an older line are dimmer: the small ones are grey already, and have to stay readable.
    val dim = if (line.old) Modifier.alpha(EchoTokens.Phone.callOlderStrength) else Modifier
    Said(line.big, style, CallLook.colors.app.textPrimary, Modifier.fillMaxWidth().then(dim), fine = line.old, onPress = onPress)
}

@Composable
private fun SmallRow(line: PaintedLine, onPress: ((Int?) -> Unit)?) {
    val row = line.small ?: return
    val style = if (line.old || line.mine) EchoTokens.Phone.callOlderOriginal else EchoTokens.Phone.callOriginal
    // It stands on the side of the big words, whichever way it is read itself.
    val side = if (Letters.of(line.big.lang).rtl) TextAlign.Right else TextAlign.Left
    Said(row, style, CallLook.colors.app.textSecondary, Modifier.fillMaxWidth(), align = side, fine = true, onPress = onPress)
}

/** How the note and the two buttons stand in one row. */
private class NoteFit(
    /** The buttons have their words. Else they are signs, as in a narrow window of the computer. */
    val inWords: Boolean,
    /** The room for the word that was not heard clearly. It stands whole in the line above. Null: as much as it wants. */
    val word: Dp?
)

@Composable
private fun noteFit(note: LineNote?, acts: UnclearActs?, room: Dp): NoteFit {
    val words = CallLook.words
    val measurer = rememberTextMeasurer()
    val density = LocalDensity.current
    val labels = listOfNotNull("again.ask".takeIf { acts?.hear != null }, "again.askThem".takeIf { acts?.ask != null })
    return remember(note, labels, room, words, density) {
        if (note == null || labels.isEmpty()) return@remember NoteFit(inWords = true, word = null)
        val letters = Letters.plain(words.code)
        val style = letters.of(EchoTokens.Phone.callNote, words.code)
        fun wide(text: String): Dp {
            val drawn = drawnRow(text, letters.rtl).inItsLetters(letters)
            return with(density) { measurer.measure(drawn, style, softWrap = false, maxLines = 1).size.width.toDp() }
        }
        val gap = EchoTokens.Space.s8
        val sign = EchoTokens.Icon.md
        val finger = EchoTokens.Layout.controlTouchMin
        val said = when (note) {
            is LineNote.Ask -> sign + gap + wide(words.word("line.ask")) + gap + wide(own(note.question)) + gap
            is LineNote.NotHeard -> wide(words.word("line.notHeard")) + gap
            else -> wide(words.word("line.notChecked")) + gap
        }
        val value = if (note is LineNote.NotHeard) wide(own(note.value)) + gap else EchoTokens.Space.s0
        val between = gap * (labels.size - 1)
        val inWords = labels.fold(between) { all, label -> all + maxOf(finger, sign + EchoTokens.Space.s4 + wide(words.word(label))) }
        // Each width is rounded up to whole points when it is drawn.
        val free = room - EchoTokens.Space.s4 - said
        if (value + inWords <= free) return@remember NoteFit(inWords = true, word = null)
        val left = free - gap - between - finger * labels.size
        NoteFit(inWords = false, word = left.takeIf { note is LineNote.NotHeard && it >= EchoTokens.Space.s32 })
    }
}

/**
 * The small words under the newest line. Their place is always there, so they come and go without moving a word. With the
 * largest letters a question may need a second row: it is read whole, never cut.
 */
@Composable
private fun NoteRow(note: LineNote?, acts: UnclearActs?) {
    BoxWithConstraints(Modifier.fillMaxWidth().heightIn(min = EchoTokens.Phone.callNoteRoom), contentAlignment = Alignment.CenterStart) {
        val fit = noteFit(note, acts, maxWidth)
        Word("", EchoTokens.Phone.callNote, Color.Transparent)
        if (note != null || acts != null) {
            FlowRow(
                horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8),
                itemVerticalAlignment = Alignment.CenterVertically
            ) {
                note?.let { NoteWords(it, fit.word) }
                acts?.let { QuietActs(it, fit.inWords) }
            }
        }
    }
}

@Composable
private fun NoteWords(note: LineNote, room: Dp?) {
    val words = CallLook.words
    val app = CallLook.colors.app
    when (note) {
        is LineNote.Ask -> {
            Sign(SayThis, app.accentText)
            NoteWord(words.word("line.ask"), app.accentText)
            NoteWord(own(note.question), app.textPrimary)
        }

        LineNote.Listening -> {
            Dots(app.danger)
            NoteWord(words.word("line.listening"), app.danger)
        }

        is LineNote.Translation -> NoteWord(
            note.value?.let { words.word("line.translationDoubt", "value" to own(it)) } ?: words.word("line.translationUnsure"),
            app.danger
        )

        is LineNote.NotHeard -> {
            NoteWord(words.word("line.notHeard"), app.danger)
            if (room == null) {
                NoteWord(own(note.value), app.textPrimary)
            } else {
                Word(own(note.value), EchoTokens.Phone.callNote, app.textPrimary, Modifier.widthIn(max = room), maxLines = 1)
            }
        }

        LineNote.NotChecked -> NoteWord(words.word("line.notChecked"), app.textSecondary)

        is LineNote.Clear -> {
            Sign(EchoIcons.Check, app.success)
            NoteWord(note.value?.let { words.word("line.clearNow", "value" to own(it)) } ?: words.word("line.clear"), app.success)
        }
    }
}

@Composable
private fun NoteWord(text: String, color: Color) = Word(text, EchoTokens.Phone.callNote, color)

/** A small picture before words that say the same. */
@Composable
internal fun Sign(icon: ImageVector, tint: Color, modifier: Modifier = Modifier) =
    Icon(icon, contentDescription = null, modifier = modifier.size(EchoTokens.Icon.md), tint = tint)

/** Three dots while it listens again. Only their strength changes, and not even that with Remove animations on. */
@Composable
private fun Dots(color: Color) {
    val still = reduceMotion()
    Row(horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)) {
        repeat(DOTS) { n ->
            val strength = if (still) {
                1f
            } else {
                val beat = EchoTokens.Component.recordingDotPulseMs / 2
                rememberInfiniteTransition(label = "listening again").animateFloat(
                    initialValue = 1f,
                    targetValue = FAINT,
                    animationSpec = infiniteRepeatable(tween(beat), RepeatMode.Reverse, StartOffset(beat * n / DOTS)),
                    label = "dot"
                ).value
            }
            Box(Modifier.size(EchoTokens.Component.statusDotSize).alpha(strength).background(color, CircleShape))
        }
    }
}

private const val BOTH = "both"

/** So long nothing has answered a tap: then it can be tapped again, as on the computer. */
private const val PRESS_AGAIN_MS = 5_000L

/** Lower than this the lines and the sentence that asks again do not both fit. */
private val ROOM_TO_ASK = 160.dp
private const val DOTS = 3
private const val FAINT = 0.35f
