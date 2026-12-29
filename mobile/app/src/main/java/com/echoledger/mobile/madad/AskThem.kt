package com.echoledger.mobile.madad

import android.content.ClipData
import android.content.ClipboardManager
import androidx.compose.foundation.ScrollState
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.sizeIn
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.layout.layout
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import com.echoledger.mobile.ui.asHighAsNote
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import kotlinx.coroutines.delay
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive

/*
 * "Ask again": the ready sentence with which our user asks the other side for what stays unclear, in the language they speak. The
 * same rules, texts and cases as in the window on the computer (desktop/src/madad/again/askThem.ts, tokens/words/ask_again.json).
 * No word in it is written by an AI, and every value in it was heard by an ear. It is only shown and copied: nothing is sent.
 */

/** [meaning]: what it says, in our user's own language. Null when that is theirs too. */
internal data class AskThem(val lang: String, val text: String, val meaning: Said? = null) {
    data class Said(val lang: String, val text: String)
}

/** Reads tokens/words/ask_again.json. */
class AskAgainTexts(file: String) {
    private val all: JsonObject = CallJson.parseToJsonElement(file).jsonObject
    private val sentences = all.getValue("sentences").jsonObject
    private val digits = all.getValue("digit").jsonObject
    private val between = all.getValue("between_digits").jsonObject

    /** The languages it can ask in. */
    val languages: Set<String> get() = digits.keys

    fun last(lang: String): String = sentence("last", lang)

    fun either(lang: String, a: String, b: String): String = sentence("either", lang).with(a, b)

    /** "One-five or five-zero?" */
    fun digits(lang: String, a: String, b: String): String {
        fun String.spelled() = map { (digits.getValue(lang) as JsonArray)[it.digitToInt()].jsonPrimitive.content }
            .joinToString(between.getValue(lang).jsonPrimitive.content)
        return sentence("digits", lang).with(a.spelled(), b.spelled()).replaceFirstChar(Char::uppercaseChar)
    }

    private fun sentence(name: String, lang: String) = sentences.getValue(name).jsonObject.getValue(lang).jsonPrimitive.content

    /** Both places at once, so that a word that was heard never fills the second one. */
    private fun String.with(a: String, b: String) = PLACE.replace(this) { if (it.groupValues[1] == "a") a else b }

    private companion object {
        val PLACE = Regex("\\{([ab])\\}")
    }
}

/**
 * Fifteen and fifty, 4:13 and 4:30, 118,000 and 180,000: said aloud they sound almost the same. The two numbers that differ, when the
 * two texts differ in nothing but such a pair; 150 and 500 are none, and neither are 1.15 and 1.50.
 */
internal fun alikeDigits(a: String, b: String): Pair<String, String>? {
    val from = a.commonPrefixWith(b).length
    val end = a.drop(from).commonSuffixWith(b.drop(from)).length
    val one = a.substring(from, a.length - end)
    val two = b.substring(from, b.length - end)
    val (low, high) = listOf(one, two).sorted()
    val alike = low.length == 2 && low[0] == '1' && low[1] in '3'..'9' && high == "${low[1]}0"
    val whole = !POINT.containsMatchIn(a.take(from)) && a.getOrNull(a.length - end)?.let { it in '0'..'9' } != true
    return if (alike && whole) one to two else null
}

private val POINT = Regex("[0-9]\\.$")

/** [newest]: it is the last thing that side said. Only then "the last part" is this line. */
internal fun askThem(stored: StoredLine, call: CallState?, newest: Boolean, words: CallLanguage): AskThem? {
    val line = stored.line
    if (stored.gone || line.moving || line.side != "them" || (call?.state != "live" && call?.state != "paused")) return null
    val texts = words.texts.asks
    val spoken = line.lang ?: line.sideLang ?: call.sides?.them?.lang
    val lang = spoken?.substringBefore('-')?.takeIf { it in texts.languages } ?: return null
    val facts = line.facts.filter { !it.neverSaid }
    fun has(state: FactState) = facts.any { it.look == state }
    // While it is listened to again, the answer may come by itself.
    if (has(FactState.CHECKING)) return null
    fun says(behind: String = "", make: (String) -> String) =
        AskThem(lang, make(lang) + behind, if (lang == words.code) null else AskThem.Said(words.code, make(words.code)))

    // The note under the newest line can name one fact, and the button beside it asks for that one and for no other.
    val inOrder = facts.filter { it.look == FactState.ASK } + facts.filter { it.look == FactState.UNSURE }
    val named = if (newest) paintLine(stored, words.code, call, old = false).named else null
    for (fact in if (named != null) inOrder.filter { it.id == named } else inOrder) {
        val (a, b) = fact.pair() ?: continue
        fun Fact.Reading.inWords(to: String): String? {
            if (value === UNREADABLE || value is JsonNull) return null
            return words.texts.values.of(CallValue(kind ?: fact.kind, value, unit), to)
        }
        fun Fact.Reading.said(to: String) = (if (to == lang) null else inWords(to)) ?: text.trim()
        val alike = a.inWords("en")?.let { one -> b.inWords("en")?.let { two -> alikeDigits(one, two) } }
        val behind = alike?.let { (one, two) -> " " + texts.digits(lang, one, two) }.orEmpty()
        return says(behind) { texts.either(it, a.said(it), b.said(it)) }
    }
    // Grey is painted white while nobody checks, unless the line says itself that it was cut (CallPaint.kt).
    val isGrey = line.cut || (has(FactState.NOT_CHECKED) && call.checks == "on")
    return if (newest && (has(FactState.ASK) || has(FactState.UNSURE) || isGrey)) says { texts.last(it) } else null
}

/**
 * The two values that were heard, when there are exactly two. A value that an ear did not hear is no word to say, but of a lost "not"
 * both are: "can" and "can't".
 */
private fun Fact.pair(): Pair<Fact.Reading, Fact.Reading>? {
    val heard = readings
        .filter { it.ears > 0 && it.text.isNotBlank() && (it.value !is JsonNull || kind == "not") }
        .distinctBy { it.text.trim() }
    return if (heard.size == 2) heard[0] to heard[1] else null
}

/** The line stays unclear, and the relay can still hear it again. Both readings of an open question stand there already. */
internal fun canHearUnclear(stored: StoredLine, call: CallState?, nowMs: Long?): Boolean {
    val looks = stored.line.facts.filter { !it.neverSaid }.map { it.look }
    if (FactState.ASK in looks || (FactState.UNSURE !in looks && FactState.NOT_CHECKED !in looks)) return false
    return canHearAgain(stored, call, nowMs)
}

/** Whether "Listen again" is offered now. It goes by itself when the sound is gone, also while nobody speaks. */
@Composable
internal fun hearsUnclear(stored: StoredLine, call: CallState?, says: LineSays?): Boolean {
    var can by remember(stored, call, says) { mutableStateOf(says != null && canHearUnclear(stored, call, says.nowMs())) }
    LaunchedEffect(stored, call, says) {
        while (can && says != null) {
            delay((stored.line.startMs + STILL_HEARD_MS - (says.nowMs() ?: 0L)).coerceIn(0L, STILL_HEARD_MS) + A_MOMENT)
            can = canHearUnclear(stored, call, says.nowMs())
        }
    }
    return can
}

/** What a tap under an unclear line does. One that is null is not offered. */
internal class UnclearActs(val hear: (() -> Unit)?, val ask: (() -> Unit)?) {
    val any: Boolean get() = hear != null || ask != null
}

/** As on the computer (rule.ts). A note about the translation, or that something is clear now, is about another word than they are. */
internal fun LineNote?.takesActs() = this == null || this is LineNote.Ask || this is LineNote.NotHeard || this == LineNote.NotChecked

/**
 * Beside the note under the newest line, or together in the row under it. They look as small as the note, and grey as on the computer:
 * the note's "Ask" has the same sign, and is no button. Without [inWords] they are signs, as in a narrow window of the computer.
 */
@Composable
internal fun QuietActs(acts: UnclearActs, inWords: Boolean = true) {
    val words = CallLook.words
    val note = Letters.plain(words.code).of(EchoTokens.Phone.callNote, words.code)
    // A sign has room enough around it already.
    val gap = if (inWords) EchoTokens.Space.s8 else EchoTokens.Space.s0
    FlowRow(Modifier.asHighAsNote(note), horizontalArrangement = Arrangement.spacedBy(gap)) {
        acts.hear?.let { QuietAct(words.word("again.ask"), EchoIcons.Refresh, inWords, it) }
        acts.ask?.let { QuietAct(words.word("again.askThem"), SayThis, inWords, it) }
    }
}

@Composable
private fun QuietAct(text: String, icon: ImageVector, inWords: Boolean, onClick: () -> Unit) = Row(
    Modifier
        .sizeIn(minWidth = EchoTokens.Layout.controlTouchMin, minHeight = EchoTokens.Layout.controlTouchMin)
        .clickable(role = Role.Button, onClick = onClick)
        .semantics { if (!inWords) contentDescription = text },
    horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4, Alignment.CenterHorizontally),
    verticalAlignment = Alignment.CenterVertically
) {
    Sign(icon, CallLook.colors.app.textSecondary)
    if (inWords) Word(text, EchoTokens.Phone.callNote, CallLook.colors.app.textSecondary)
}

/** Under an older line, after a tap on it. */
@Composable
internal fun OpenActs(acts: UnclearActs) {
    val gap = Arrangement.spacedBy(EchoTokens.Space.s8)
    FlowRow(Modifier.fillMaxWidth().padding(vertical = EchoTokens.Space.s4), horizontalArrangement = gap, verticalArrangement = gap) {
        acts.hear?.let { CallButton(CallLook.words.word("again.ask"), EchoIcons.Refresh, ButtonLook.QUIET, onClick = it) }
        acts.ask?.let { CallButton(CallLook.words.word("again.askThem"), SayThis, ButtonLook.QUIET, onClick = it) }
    }
}

/** At most this part of the place that it has together with the help, so that a warning there is still seen, also with large letters. */
private fun Modifier.leavesRoom() = layout { measurable, constraints ->
    val most = if (constraints.hasBoundedHeight) (constraints.maxHeight * OF_THE_PLACE).toInt() else constraints.maxHeight
    val placeable = measurable.measure(constraints.copy(minHeight = 0, maxHeight = most))
    layout(placeable.width, placeable.height) { placeable.place(0, 0) }
}

/** Under all lines, where nothing moves it: the sentence to read out or to copy. A swipe shows what does not fit, both buttons stay. */
@Composable
internal fun AskSentence(says: AskThem, modifier: Modifier = Modifier, close: () -> Unit) {
    val words = CallLook.words
    val app = CallLook.colors.app
    val context = LocalContext.current
    var copied by remember(says) { mutableStateOf(false) }
    LaunchedEffect(copied) {
        if (!copied) return@LaunchedEffect
        delay(COPIED_MS)
        copied = false
    }
    val gap = Arrangement.spacedBy(EchoTokens.Space.s8)
    val scroll = remember(says) { ScrollState(0) }
    Column(modifier.leavesRoom().fillMaxWidth().padding(vertical = EchoTokens.Space.s8), verticalArrangement = gap) {
        Column(Modifier.weight(1f, fill = false).verticalScroll(scroll), verticalArrangement = gap) {
            val read = Modifier.fillMaxWidth().semantics { liveRegion = LiveRegionMode.Polite }
            Said(says.text, says.lang, EchoTokens.Phone.callAction, app.textPrimary, read)
            says.meaning?.let { Said(it.text, it.lang, EchoTokens.Phone.callOriginal, app.textSecondary, Modifier.fillMaxWidth()) }
        }
        FlowRow(horizontalArrangement = gap, verticalArrangement = gap) {
            CallButton(words.word(if (copied) "strip.copied" else "strip.copy"), if (copied) EchoIcons.Check else null, ButtonLook.SOFT) {
                context.getSystemService(ClipboardManager::class.java)?.setPrimaryClip(ClipData.newPlainText(null, says.text))
                copied = true
            }
            CallButton(words.word("again.close"), null, ButtonLook.LINED, onClick = close)
        }
    }
}

private const val A_MOMENT = 50L
private const val OF_THE_PLACE = 0.6f
private const val COPIED_MS = 1_500L
