package com.echoledger.mobile.madad.people

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.input.ImeAction
import com.echoledger.mobile.R
import com.echoledger.mobile.madad.Proof
import com.echoledger.mobile.ui.v2.components.EchoBanner
import com.echoledger.mobile.ui.v2.components.EchoBannerKind
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoTextField
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/** What the open sheet asks: to read the proof, to type what is right, or whether the fact may really go. */
internal enum class Step { Proof, Fix, NotImportant }

/** The fact whose sheet is open; [trouble]: why its last answer was not taken. */
internal data class Sheet(val fact: Fact, val step: Step = Step.Proof, val trouble: Trouble? = null)

/** Our user's answer to a fact. */
internal typealias Answer = (Fact, Verdict, String?) -> Unit

/** Which of two readings is right, or that neither is. */
internal typealias Heard = (TwoWays, Verdict) -> Unit

/** One fact with everything it rests on, and the three answers. */
@Composable
internal fun FactSheet(sheet: Sheet, name: String, busy: Boolean, around: PeopleAround, answer: Answer?, onSheet: (Sheet?) -> Unit) =
    EchoBottomSheet({ onSheet(null) }) { FactSheetContent(sheet, name, busy, around, answer, onSheet) }

@Composable
internal fun FactSheetContent(sheet: Sheet, name: String, busy: Boolean, around: PeopleAround, answer: Answer?, onSheet: (Sheet?) -> Unit) =
    Column(
        Modifier.fillMaxWidth().verticalScroll(rememberScrollState()).padding(horizontal = EchoTokens.Layout.pagePaddingMobile),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s16)
    ) {
        val words = LocalPeopleWords.current
        val fact = sheet.fact
        Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)) { FactBody(fact, name, whole = true) }
        fact.shownProofs.forEach { proof ->
            Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
                ProofWords(proof)
                Hear(proof, around) { id, at ->
                    onSheet(null)
                    around.onHear(id, at)
                }
            }
        }
        sheet.trouble?.takeIf { !it.inTheField }?.let { EchoBanner(words.trouble(it), EchoBannerKind.Error) }
        if (answer != null) {
            when (sheet.step) {
                Step.Proof -> Answers(
                    fact,
                    busy,
                    onRight = { answer(fact, Verdict.Right, null) },
                    onStep = { onSheet(Sheet(fact, it)) }
                )

                Step.Fix -> Fixing(sheet, busy, answer, onSheet)

                Step.NotImportant -> {
                    Line(words.of(R.string.md_pe_sure), EchoV2.type.body)
                    Buttons {
                        EchoButton(words.of(R.string.md_pe_not_important), { answer(fact, Verdict.NotImportant, null) }, enabled = !busy)
                        EchoButton(words.of(R.string.md_pe_cancel), { onSheet(Sheet(fact)) }, kind = EchoButtonKind.Quiet, enabled = !busy)
                    }
                }
            }
        }
    }

/** Right, Fix and Not important. A deal that is sure and our user's own words need no "Right" any more. */
@Composable
internal fun Answers(fact: Fact, busy: Boolean, onRight: () -> Unit, onStep: (Step) -> Unit) {
    val words = LocalPeopleWords.current
    Buttons {
        if (fact.asksRight) EchoButton(words.of(R.string.md_pe_right), onRight, enabled = !busy, icon = EchoIcons.Check)
        EchoButton(words.of(R.string.md_pe_fix), { onStep(Step.Fix) }, kind = EchoButtonKind.Secondary, enabled = !busy)
        EchoButton(words.of(R.string.md_pe_not_important), { onStep(Step.NotImportant) }, kind = EchoButtonKind.Quiet, enabled = !busy)
    }
}

/** One field for the right value. What is typed is kept nowhere: with the sheet it is gone. */
@Composable
private fun Fixing(sheet: Sheet, busy: Boolean, answer: Answer, onSheet: (Sheet?) -> Unit) {
    val words = LocalPeopleWords.current
    var typed by remember { mutableStateOf("") }
    val save = { if (typed.isNotBlank() && !busy) answer(sheet.fact, Verdict.Fix, typed.trim()) }
    EchoTextField(
        typed,
        {
            typed = it.take(LONGEST)
            if (sheet.trouble != null) onSheet(sheet.copy(trouble = null))
        },
        words.of(R.string.md_pe_fix_value),
        error = sheet.trouble?.takeIf { it.inTheField }?.let(words::trouble),
        enabled = !busy,
        keyboardOptions = KeyboardOptions(imeAction = ImeAction.Done),
        keyboardActions = KeyboardActions(onDone = { save() })
    )
    Buttons {
        EchoButton(words.of(R.string.md_pe_save), save, enabled = !busy && typed.isNotBlank())
        EchoButton(words.of(R.string.md_pe_cancel), { onSheet(Sheet(sheet.fact)) }, kind = EchoButtonKind.Quiet, enabled = !busy)
    }
}

/** What was said or written, in its own language and direction, and where and when. */
@Composable
internal fun ProofWords(proof: Proof, short: Boolean = false) {
    val words = LocalPeopleWords.current
    val c = EchoV2.colors
    Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s2)) {
        proof.quote?.takeIf { it.isNotBlank() }?.let {
            val language = proof.quoteLang?.ifBlank { null } ?: shownLanguage(it)
            Line("“$it”", EchoV2.type.body, Modifier.fillMaxWidth(), maxLines = if (short) 2 else Int.MAX_VALUE, saidIn = language)
        }
        words.proof(proof)?.let { Line(it, EchoV2.type.meta, color = c.textSecondary) }
    }
}

/** The way to the second where it was said, or why there is none. A paper and our user's own words have no sound. */
@Composable
internal fun Hear(proof: Proof, around: PeopleAround, onHear: (String, Long) -> Unit) {
    if (proof.kind != "call" && proof.kind != "voice_note") return
    val recording = proof.recordingId ?: return
    val at = proof.startMs ?: return
    val words = LocalPeopleWords.current
    val quiet = EchoV2.colors.textSecondary
    when {
        !proof.playable -> Line(words.of(R.string.md_pe_no_sound), EchoV2.type.meta, color = quiet)

        !around.hears(recording) -> Line(words.of(R.string.md_pe_not_here), EchoV2.type.meta, color = quiet)

        else -> {
            val which = words.of(R.string.md_pe_hear_of, words.proof(proof).orEmpty())
            EchoButton(
                words.of(R.string.md_pe_hear),
                { onHear(recording, at) },
                Modifier.semantics { contentDescription = which },
                kind = EchoButtonKind.Secondary,
                icon = EchoIcons.Play
            )
        }
    }
}

/** Buttons side by side, and under each other where they do not fit. */
@OptIn(ExperimentalLayoutApi::class)
@Composable
internal fun Buttons(content: @Composable () -> Unit) = FlowRow(
    horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8),
    verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
) { content() }

/** As the server takes it. */
private const val LONGEST = 200
