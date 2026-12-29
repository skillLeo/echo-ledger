package com.echoledger.mobile.madad

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.runtime.Composable
import androidx.compose.runtime.Immutable
import androidx.compose.ui.Modifier
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import kotlinx.serialization.json.JsonNull

/*
 * What our user can say about a line that was cut off: which of its grey values are right. Nobody else can make one clear there,
 * and hearing it again never does. In every other line the record refuses the tap (docs/MADAD_CONTRACT.md section 5). The same
 * rules as in the window on the computer (desktop/src/madad/again/right.ts and rule.ts).
 */

/** One tap: the fact that is tapped, and all that gets clear with it, as a person reads it. */
internal data class Right(val factId: String, val text: String)

/** What a line needs for it: how a tap goes out, and the time of the call. */
@Immutable
internal class LineSays(val send: (CallCommand) -> Unit, val nowMs: () -> Long?)

/** The relay keeps the last 90 seconds of sound. A line that began longer ago than this is not offered to be heard again. */
internal const val STILL_HEARD_MS = 80_000L

internal fun rightsOf(stored: StoredLine, call: CallState?, words: CallLanguage): List<Right> {
    val line = stored.line
    if (stored.gone || !stored.wasCut || line.moving || call == null || call.state == "ended") return emptyList()
    // While nobody checks, a value is grey only as long as the line says itself that it was cut (CallPaint.kt).
    if (!line.cut && call.checks != "on") return emptyList()
    val named = HashSet<String>()
    return line.facts.mapNotNull { fact ->
        if (fact.look != FactState.NOT_CHECKED || fact.only == null || fact.id in named) return@mapNotNull null
        // Whoever taps one end of a range reads the other one with it, so the record makes both clear, and both are named.
        val other = line.facts.firstOrNull { it.id == fact.range?.with && it.only != null && it.look in WITH_IT }
        if (other == null) {
            Right(fact.id, words.textOf(fact))
        } else {
            named += other.id
            Right(fact.id, if (fact.range?.end == "high") words.range(other, fact) else words.range(fact, other))
        }
    }
}

/** Whether the relay can still hear the line again. */
internal fun canHearAgain(stored: StoredLine, call: CallState?, nowMs: Long?): Boolean {
    val line = stored.line
    if (stored.gone || line.moving || line.facts.any { it.look == FactState.CHECKING }) return false
    return call?.state == "live" && call.checks == "on" && nowMs != null && nowMs - line.startMs <= STILL_HEARD_MS
}

private val WITH_IT = setOf(FactState.NOT_CHECKED, FactState.HELD)

/** Its one reading, when that can be read. */
private val Fact.only: Fact.Reading?
    get() = readings.singleOrNull()?.takeIf { it.value != JsonNull && it.value !== UNREADABLE }

private fun CallLanguage.textOf(fact: Fact): String {
    val one = fact.readings.single()
    return value(CallValue(one.kind ?: fact.kind, one.value, one.unit, fact.per)) ?: one.text
}

/** "4,000 – 5,000 SAR": the unit stands once when both ends have the same. */
private fun CallLanguage.range(low: Fact, high: Fact): String {
    val same = low.kind == "amount" && high.kind == "amount" && low.readings.single().unit == high.readings.single().unit
    val from = if (same) value(CallValue("number", low.readings.single().value)) else null
    return "${from ?: textOf(low)} – ${textOf(high)}"
}

/** Under the line, after a tap on it: each grey value with one tap for it, and beside them that the line is heard again. */
@Composable
internal fun SayRight(
    stored: StoredLine,
    rights: List<Right>,
    call: CallState?,
    says: LineSays,
    /** Sends the wish to hear the line again, and the same one never twice. */
    hearOnce: () -> Unit,
    /** "Ask again", where the line has a sentence for it. */
    ask: (() -> Unit)? = null,
    close: () -> Unit
) {
    val words = CallLook.words
    val line = stored.line.id
    val gap = Arrangement.spacedBy(EchoTokens.Space.s8)
    FlowRow(Modifier.fillMaxWidth().padding(vertical = EchoTokens.Space.s4), horizontalArrangement = gap, verticalArrangement = gap) {
        for (right in rights) {
            CallButton(words.word("again.right", "value" to own(right.text)), EchoIcons.Check, ButtonLook.LINED) {
                says.send(CallCommand.right(line, right.factId))
            }
        }
        if (canHearAgain(stored, call, says.nowMs())) {
            CallButton(words.word("again.ask"), EchoIcons.Refresh, ButtonLook.QUIET) {
                // Asked at the moment of the tap: the sound may have gone since the line was drawn.
                if (canHearAgain(stored, call, says.nowMs())) hearOnce()
                close()
            }
        }
        if (ask != null) CallButton(words.word("again.askThem"), SayThis, ButtonLook.QUIET, onClick = ask)
    }
}
