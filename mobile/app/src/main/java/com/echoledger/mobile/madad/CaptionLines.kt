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
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.material3.Icon
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.SideEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.alpha
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.semantics.CustomAccessibilityAction
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.customActions
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.style.TextAlign
import com.echoledger.mobile.ui.reduceMotion
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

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
    names: NameAdds? = null
) {
    val list = rememberLazyListState()
    // While a name is written the list ends at the line it ended at: one that comes under it would push the field away.
    var until by remember { mutableStateOf<String?>(null) }
    val shown = remember(lines, until) { lines.take(lines.indexOfLast { it.line.id == until } + 1).ifEmpty { lines }.asReversed() }
    val newest = shown.firstOrNull()?.line?.id
    val seen = remember { Newest() }
    SideEffect {
        // The list keeps the line it was at when a new one comes under it. Here the new one is what is read.
        val wasAtNewest = list.firstVisibleItemIndex == 0 && list.firstVisibleItemScrollOffset == 0
        if (newest != seen.id && wasAtNewest && !seen.waits) list.requestScrollToItem(0)
        seen.id = newest
    }
    // After it the newest line is read again.
    val writes = { on: Boolean ->
        if (on) seen.wasRead = list.firstVisibleItemIndex == 0 && list.firstVisibleItemScrollOffset == 0
        if (!on && seen.waits && seen.wasRead) list.requestScrollToItem(0)
        seen.waits = on
        until = if (on) newest else null
    }
    LazyColumn(
        modifier,
        state = list,
        reverseLayout = true,
        contentPadding = PaddingValues(horizontal = EchoTokens.Space.s16, vertical = EchoTokens.Space.s8),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Phone.callLineGap, Alignment.Bottom)
    ) {
        items(shown, key = { it.line.id }) {
            CaptionLine(it, call, newest = it.line.id == newest, says = says, names = names, writes = writes)
        }
    }
}

private class Newest {
    var id: String? = null

    /** A name is being written under one of the lines, and whether the newest line was read when that began. */
    var waits = false
    var wasRead = false
}

/**
 * One sentence. Theirs: their words small, yours below them big. Yours the other way round, moved in from the side. A tap on one
 * that was cut off and has a grey value opens what our user can say about it ([SayRight]); the whole line takes it, a number alone
 * is smaller than a finger. A tap on a word that is no value offers to add it as a name ([AddName]).
 */
@Composable
internal fun CaptionLine(
    stored: StoredLine,
    call: CallState?,
    newest: Boolean,
    modifier: Modifier = Modifier,
    says: LineSays? = null,
    names: NameAdds? = null,
    /** A name is being written under this line, or that is over. */
    writes: (Boolean) -> Unit = {}
) {
    val words = CallLook.words
    val line = remember(stored, words, call?.checks, call?.sides, newest) { paintLine(stored, words.code, call, old = !newest) }
    val rights = remember(stored, call, words) { rightsOf(stored, call, words) }
    var open by remember(line.id) { mutableStateOf(false) }
    val adds = names?.takeIf { canAddName(stored, call) }
    var named by remember(line.id) { mutableStateOf<String?>(null) }
    var writing by remember(line.id) { mutableStateOf(false) }
    val write = { on: Boolean ->
        writing = on
        writes(on)
    }
    // Scrolled away, or the call is over: nobody writes under it any more.
    DisposableEffect(line.id, adds == null) { onDispose { if (writing) write(false) } }
    val seen = if (line.gone) {
        Modifier.graphicsLayer { alpha = 0f }.clearAndSetSemantics { }
    } else {
        Modifier.semantics(mergeDescendants = true) {
            // A finger finds a word by its place. Who listens to the screen has no place, and writes the name.
            if (adds != null) {
                customActions = listOf(
                    CustomAccessibilityAction(words.word("names.empty")) {
                        named = ""
                        open = true
                        write(true)
                        true
                    }
                )
            }
        }
    }
    val offers = says != null && rights.isNotEmpty()
    val opens = if (offers) Modifier.clickable(onClickLabel = words.word("after.whatIsRight")) { open = !open } else Modifier
    val press: ((Boolean, Int?) -> Unit)? = if (adds == null) {
        null
    } else {
        { inTranslation, place ->
            val word = place?.let { stored.nameAt(inTranslation, it) }
            if (!writing) {
                open = word?.let { it != named || !open } ?: !open
                named = word
            }
        }
    }
    Column(modifier.fillMaxWidth().padding(start = if (line.mine) EchoTokens.Phone.callOwnIndent else EchoTokens.Space.s0)) {
        LineWords(line, stored, call, newest, seen.then(opens), press)
        val name = named.takeIf { adds != null }
        if (says != null && open && (offers || name != null) && !writing) SayRight(stored, rights, call, says) { open = false }
        if (adds != null && open && name != null) {
            AddName(name, adds, listens = call?.checks == "on", writes = writing, write = { write(true) }) {
                write(false)
                open = false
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
    press: ((Boolean, Int?) -> Unit)?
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
        if (newest) NoteRow(line.note)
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

/**
 * The small words under the newest line. Their place is always there, so they come and go without moving a word. With the
 * largest letters a question may need a second row: it is read whole, never cut.
 */
@Composable
private fun NoteRow(note: LineNote?) {
    Box(Modifier.fillMaxWidth().heightIn(min = EchoTokens.Phone.callNoteRoom), contentAlignment = Alignment.CenterStart) {
        Word("", EchoTokens.Phone.callNote, Color.Transparent)
        if (note != null) {
            FlowRow(
                horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8),
                itemVerticalAlignment = Alignment.CenterVertically
            ) {
                NoteWords(note)
            }
        }
    }
}

@Composable
private fun NoteWords(note: LineNote) {
    val words = CallLook.words
    val app = CallLook.colors.app
    when (note) {
        is LineNote.Ask -> {
            Sign(SayThis, app.accentText)
            NoteWord(words.word("line.ask"), app.accentText)
            NoteWord(note.question, app.textPrimary)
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
            NoteWord(own(note.value), app.textPrimary)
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
private const val DOTS = 3
private const val FAINT = 0.35f
