package com.echoledger.mobile.madad

import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.selection.selectable
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.BasicTextField
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.Groups
import androidx.compose.runtime.Composable
import androidx.compose.runtime.Immutable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.graphics.SolidColor
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.style.TextDirection
import com.echoledger.mobile.madad.people.PeopleRules
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import kotlinx.coroutines.launch

/** Somebody the call can be with. [why]: the word for the server's reason to name them first; it is a question, no answer. */
@Immutable
internal class CallPerson(val id: String, val name: String, val team: Boolean = false, val why: String? = null)

/** What came of a new name. */
internal enum class Added { DONE, TAKEN, FAILED }

/** "Who is this call with?" (design picture 18): the person or project whose file is read during the call. */
@Immutable
internal class CallPicker(
    /** Null: the list is on its way, or it did not come ([failed]). */
    val people: List<CallPerson>?,
    val failed: Boolean,
    /** The one of this call; null for nobody. */
    val picked: String?,
    val pick: (String?) -> Unit,
    /** Somebody new with this name, who is picked with it. */
    val add: suspend (String) -> Added,
    val again: () -> Unit,
    val close: () -> Unit
)

/** The longest name the server takes. */
private const val LONGEST = 120

private enum class Adds { NO, NAME, GOING, TAKEN, FAILED }

@Composable
internal fun PickPage(picker: CallPicker, assistant: String, modifier: Modifier = Modifier) {
    val words = CallLook.words
    val app = CallLook.colors.app
    val scope = rememberCoroutineScope()
    val search = remember { FocusRequester() }
    var typed by remember { mutableStateOf("") }
    var adds by remember { mutableStateOf(Adds.NO) }
    val name = typed.trim()
    val people = picker.people.orEmpty()
    val isThere = people.any { PeopleRules.same(it.name, name) }
    val found = people.filter { one ->
        val why = one.why?.let { words.word(it) }
        PeopleRules.matches(listOfNotNull(one.name, why).joinToString(" "), typed)
    }

    // Whoever has to type is where that is done.
    fun back(to: Adds) {
        adds = to
        search.requestFocus()
    }

    fun add() {
        if (adds == Adds.GOING) return
        if (name.isEmpty()) return back(Adds.NAME)
        if (isThere) return back(Adds.TAKEN)
        adds = Adds.GOING
        scope.launch {
            when (picker.add(name)) {
                Added.DONE -> adds = Adds.NO
                Added.TAKEN -> back(Adds.TAKEN)
                Added.FAILED -> adds = Adds.FAILED
            }
        }
    }
    Column(modifier.fillMaxWidth().imePadding()) {
        Column(
            Modifier.fillMaxWidth().padding(EchoTokens.Space.s16),
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
        ) {
            Word(words.word("L.pickT"), EchoTokens.Phone.callPageTitle, app.textPrimary, Modifier.semantics { heading() })
            Word(words.word("L.pickS", "assistant" to assistant), EchoTokens.Phone.callMeaning, app.textSecondary)
            Search(typed, Modifier.focusRequester(search)) {
                typed = it.take(LONGEST)
                adds = Adds.NO
            }
        }
        LazyColumn(Modifier.weight(1f).fillMaxWidth().selectableGroup().padding(horizontal = EchoTokens.Space.s8)) {
            items(found, key = { it.id }) { one -> PersonRow(one, one.id == picker.picked) { picker.pick(one.id) } }
            if (picker.people == null) {
                item { if (picker.failed) NoList(picker.again) else Quiet(words.word("pick.loading")) }
            } else if (found.isEmpty()) {
                val isEmpty = name.isEmpty()
                val none = if (isEmpty) words.word("pick.empty", "assistant" to assistant) else words.word("pick.nobody", "name" to own(name))
                item { Quiet(none) }
            }
        }
        Edge()
        Column(
            Modifier.fillMaxWidth().background(CallLook.colors.panel).padding(EchoTokens.Space.s16),
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
        ) {
            val says = when (adds) {
                Adds.NAME -> words.word("pick.typeName")
                Adds.TAKEN -> words.word("pick.taken", "name" to own(name))
                Adds.FAILED -> words.word("after.notSaved")
                Adds.NO, Adds.GOING -> null
            }
            says?.let { Warns(it) }
            val new = if (name.isEmpty() || isThere) words.word("L.newFile") else words.word("pick.add", "name" to own(name))
            SideBySide(listOf(true, false)) { isNew, place ->
                if (isNew) {
                    CallButton(new, EchoIcons.Add, ButtonLook.SOFT, place, onClick = ::add)
                } else {
                    // Its sign says that this is how the call stands now.
                    val sign = EchoIcons.Check.takeIf { picker.picked == null }
                    CallButton(words.word("L.noFile"), sign, ButtonLook.LINED, place) { picker.pick(null) }
                }
            }
        }
    }
}

@Composable
private fun Search(typed: String, modifier: Modifier, onTyped: (String) -> Unit) {
    val words = CallLook.words
    val app = CallLook.colors.app
    val letters = Letters.plain(words.code).of(EchoTokens.Phone.callBody, words.code)
    val asks = words.word("L.search")
    val shape = RoundedCornerShape(EchoTokens.Phone.controlRadius)
    BasicTextField(
        typed,
        onTyped,
        modifier.fillMaxWidth().semantics { contentDescription = asks },
        // A name is read in its own direction, whatever the screen's is.
        textStyle = letters.copy(app.textPrimary, textDirection = if (typed.isEmpty()) letters.textDirection else TextDirection.Content),
        singleLine = true,
        cursorBrush = SolidColor(app.accent),
        keyboardOptions = KeyboardOptions(imeAction = ImeAction.Search),
        decorationBox = { field ->
            Row(
                Modifier
                    .heightIn(min = EchoTokens.Layout.controlTouchMin)
                    .background(app.bgSurface, shape)
                    .border(EchoTokens.Border.hairline, app.borderDefault, shape)
                    .padding(horizontal = EchoTokens.Space.s12, vertical = EchoTokens.Space.s4),
                horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8),
                verticalAlignment = Alignment.CenterVertically
            ) {
                Sign(EchoIcons.Search, app.textSecondary)
                Box(Modifier.weight(1f), contentAlignment = Alignment.CenterStart) {
                    if (typed.isEmpty()) Word(asks, EchoTokens.Phone.callBody, app.textSecondary)
                    field()
                }
            }
        }
    )
}

@Composable
private fun PersonRow(one: CallPerson, picked: Boolean, onPick: () -> Unit) {
    val app = CallLook.colors.app
    val shape = RoundedCornerShape(EchoTokens.Phone.rowRadius)
    Row(
        Modifier
            .fillMaxWidth()
            .heightIn(min = EchoTokens.Phone.callRowHeight)
            .clip(shape)
            .background(if (picked) app.accentSoft else app.clear, shape)
            .selectable(picked, role = Role.RadioButton, onClick = onPick)
            .padding(horizontal = EchoTokens.Space.s8, vertical = EchoTokens.Space.s8),
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12),
        verticalAlignment = Alignment.CenterVertically
    ) {
        Sign(if (one.team) Icons.Outlined.Groups else EchoIcons.Folder, app.textSecondary)
        Column(Modifier.weight(1f)) {
            Word(own(one.name), EchoTokens.Phone.callAction, app.textPrimary)
            one.why?.let { Word(CallLook.words.word(it), EchoTokens.Phone.callStatus, app.textSecondary) }
        }
        if (picked) Sign(EchoIcons.Check, app.accentText)
    }
}

@Composable
private fun Quiet(text: String) = Word(
    text,
    EchoTokens.Phone.callMeaning,
    CallLook.colors.app.textSecondary,
    Modifier.fillMaxWidth().padding(EchoTokens.Space.s8).semantics { liveRegion = LiveRegionMode.Polite }
)

@Composable
private fun Warns(text: String) = Word(
    text,
    EchoTokens.Phone.callNote,
    CallLook.colors.app.warning,
    Modifier.fillMaxWidth().semantics { liveRegion = LiveRegionMode.Polite }
)

@Composable
private fun NoList(again: () -> Unit) = Column(
    Modifier.fillMaxWidth().padding(EchoTokens.Space.s8),
    verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
) {
    Warns(CallLook.words.word("pick.failed"))
    CallButton(CallLook.words.word("pick.again"), null, ButtonLook.LINED, onClick = again)
}
