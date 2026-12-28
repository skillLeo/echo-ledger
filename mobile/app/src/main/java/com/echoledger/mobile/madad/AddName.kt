package com.echoledger.mobile.madad

import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.BasicTextField
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.Immutable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.graphics.SolidColor
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.TextRange
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.input.TextFieldValue
import androidx.compose.ui.text.style.TextDirection
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch

/*
 * "Add this name" on a word of the captions (docs/MADAD_API.md, MX-44), as in the window on the computer
 * (desktop/src/madad/again/AddName.tsx): the word as it was heard, so the person can write it right, and one tap puts it on the
 * list of the person or project the call is with. A line that is there already is never written anew.
 */

/** What became of a name. */
internal sealed interface NameAdded {
    /** [name]: as the list has it. [inCall]: the call that runs reads that list, so it is known from the next line on. */
    data class Known(val name: String, val inCall: Boolean) : NameAdded

    /** [why]: the key of the words that say why it is not on the list. */
    data class Not(val why: String) : NameAdded
}

@Immutable
internal class NameAdds(
    /** Whose list it goes to: the file the call is with now. Null: nobody was picked, so there is no list. */
    val to: String?,
    val add: suspend (file: String, name: String) -> NameAdded,
    /** Somebody writes a name now: the keyboard comes to this window. Else it stays with the call's app. */
    val typing: (Boolean) -> Unit = {}
)

/** From every finished line while the call goes on: the name is for the lines that come, so the age of this one does not matter. */
internal fun canAddName(stored: StoredLine, call: CallState?): Boolean =
    !stored.gone && !stored.line.moving && (call?.state == "live" || call?.state == "paused")

/** The word at a place of a text, without the signs around it. Null: there is none that can be a name. */
internal fun nameAt(text: String, place: Int): String? {
    val word = SPOKEN_WORD.findAll(text).firstOrNull { place in it.range }?.value ?: return null
    return word.trim { !it.isLetterOrDigit() && it.category !in MARKS }.takeIf { it.any(Char::isLetter) && it.none(Char::isDigit) }
}

/** The word of the line that was tapped. A value is none, and neither is a name that is on the list already. */
internal fun StoredLine.nameAt(inTranslation: Boolean, place: Int): String? {
    val isValue = line.facts.any { fact ->
        val at = if (inTranslation) fact.inTranslation else fact.inShown
        !fact.neverSaid && at != null && at.size == 2 && place in at[0] until at[1]
    }
    val text = if (inTranslation) line.translation?.text.orEmpty() else line.shown.text
    return if (isValue) null else nameAt(text, place)
}

private val SPOKEN_WORD = Regex("\\S+")

/** The vowel signs over and under Arabic letters belong to the word. */
private val MARKS = setOf(CharCategory.NON_SPACING_MARK, CharCategory.COMBINING_SPACING_MARK)

/** So long it says that the name is on the list. */
internal const val KNOWN_MS = 3_000L

/** A name is no sentence. */
private const val LETTERS = 100

/** Under the line: the button for the tapped word. */
@Composable
internal fun OfferName(said: String, write: () -> Unit) = Box(Modifier.padding(vertical = EchoTokens.Space.s4)) {
    CallButton(CallLook.words.word("names.offer", "name" to own(said)), EchoIcons.Person, ButtonLook.SOFT, onClick = write)
}

/** Under all lines, where nothing moves it: the field after a tap on that button. [listens]: something hears the names now. */
@Composable
internal fun AddName(said: String, adds: NameAdds, listens: Boolean, modifier: Modifier = Modifier, close: () -> Unit) {
    val words = CallLook.words
    val gap = Arrangement.spacedBy(EchoTokens.Space.s8)
    Column(modifier.fillMaxWidth().padding(vertical = EchoTokens.Space.s8), verticalArrangement = gap) {
        if (adds.to == null) {
            Says(words.word("names.person"))
            CallButton(words.word("after.cancel"), null, ButtonLook.LINED, onClick = close)
        } else {
            NameField(said, adds.to, adds, listens, close)
        }
    }
}

@Composable
private fun NameField(said: String, to: String, adds: NameAdds, listens: Boolean, close: () -> Unit) {
    val words = CallLook.words
    val scope = rememberCoroutineScope()
    val field = remember { FocusRequester() }
    // Whoever is picked while it is written: the name was meant for the person it began with.
    val file = remember { to }
    var typed by remember { mutableStateOf(TextFieldValue(said, TextRange(0, said.length))) }
    var going by remember { mutableStateOf(false) }
    var state by remember { mutableStateOf<NameAdded?>(null) }
    DisposableEffect(Unit) {
        adds.typing(true)
        onDispose { adds.typing(false) }
    }
    LaunchedEffect(Unit) { field.requestFocus() }
    val known = state as? NameAdded.Known
    if (known != null) {
        LaunchedEffect(known) {
            delay(KNOWN_MS)
            close()
        }
        Row(horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8), verticalAlignment = Alignment.CenterVertically) {
            Sign(EchoIcons.Check, CallLook.colors.app.success)
            Says(words.word(if (listens && known.inCall) "names.known" else "names.listed", "name" to own(known.name)))
        }
        return
    }

    fun add() {
        val name = typed.text.trim()
        if (going) return
        if (name.isEmpty()) {
            state = NameAdded.Not("pick.typeName")
            return
        }
        going = true
        scope.launch {
            state = adds.add(file, name)
            going = false
        }
    }
    Written(typed, Modifier.focusRequester(field), ::add) {
        // It is told too when only the cursor moves, or when the field leaves the screen because the name is on the list.
        // That is no other name, so the answer stays.
        if (it.text != typed.text) state = null
        typed = if (it.text.length <= LETTERS) it else it.copy(it.text.take(LETTERS))
    }
    (state as? NameAdded.Not)?.let { Says(words.word(it.why), warns = true) }
    val gap = Arrangement.spacedBy(EchoTokens.Space.s8)
    FlowRow(horizontalArrangement = gap, verticalArrangement = gap) {
        CallButton(words.word("names.add"), EchoIcons.Add, ButtonLook.SOFT, onClick = ::add)
        CallButton(words.word("after.cancel"), null, ButtonLook.LINED, onClick = close)
    }
}

@Composable
private fun Written(typed: TextFieldValue, modifier: Modifier, done: () -> Unit, onTyped: (TextFieldValue) -> Unit) {
    val words = CallLook.words
    val app = CallLook.colors.app
    val letters = Letters.plain(words.code).of(EchoTokens.Phone.callBody, words.code)
    val asks = words.word("names.write")
    val shape = RoundedCornerShape(EchoTokens.Phone.controlRadius)
    Word(asks, EchoTokens.Phone.callNote, app.textSecondary)
    BasicTextField(
        typed,
        onTyped,
        modifier.fillMaxWidth().semantics { contentDescription = asks },
        // A name is read in its own direction, whatever the screen's is.
        textStyle = letters.copy(
            app.textPrimary,
            textDirection = if (typed.text.isEmpty()) letters.textDirection else TextDirection.Content
        ),
        singleLine = true,
        cursorBrush = SolidColor(app.accent),
        // The keyboard must not write another word in the place of a name.
        keyboardOptions = KeyboardOptions(autoCorrectEnabled = false, keyboardType = KeyboardType.Text, imeAction = ImeAction.Done),
        keyboardActions = KeyboardActions(onDone = { done() }),
        decorationBox = { field ->
            Box(
                Modifier
                    .fillMaxWidth()
                    .heightIn(min = EchoTokens.Layout.controlTouchMin)
                    .background(app.bgSurface, shape)
                    .border(EchoTokens.Border.hairline, app.borderStrong, shape)
                    .padding(horizontal = EchoTokens.Space.s12, vertical = EchoTokens.Space.s4),
                contentAlignment = Alignment.CenterStart
            ) {
                field()
            }
        }
    )
}

@Composable
private fun Says(text: String, warns: Boolean = false) = Word(
    text,
    EchoTokens.Phone.callNote,
    if (warns) CallLook.colors.app.warning else CallLook.colors.app.textPrimary,
    Modifier.semantics { liveRegion = LiveRegionMode.Polite }
)
