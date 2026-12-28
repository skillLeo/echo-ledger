package com.echoledger.mobile.madad.people

import android.view.WindowManager
import androidx.activity.compose.LocalActivity
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.Schedule
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalSoftwareKeyboardController
import androidx.compose.ui.text.input.ImeAction
import com.echoledger.mobile.R
import com.echoledger.mobile.madad.CallCard
import com.echoledger.mobile.madad.CallLanguage
import com.echoledger.mobile.madad.CallTexts
import com.echoledger.mobile.madad.CardBox as CallBox
import com.echoledger.mobile.madad.CardText
import com.echoledger.mobile.madad.SideBySide
import com.echoledger.mobile.madad.cardText
import com.echoledger.mobile.madad.own
import com.echoledger.mobile.ui.SecureWhileShown
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoIconButton
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoTextField
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import java.io.IOException

/** What came of a sentence. */
internal sealed interface Tryout {
    data object None : Tryout

    data object Looking : Tryout

    class Failed(val why: WhyNot) : Tryout

    /** Looked at, and a call would show nothing. */
    class Quiet(val words: String) : Tryout

    class Card(val words: String, val card: CallCard) : Tryout
}

/** One sentence at a time: a slow older answer never takes the place of a newer one. Nothing of it is kept. */
internal class Trial(private val ask: suspend (String) -> Tried) {
    /** What stands in the field; it stays while the page is scrolled, and goes with it. */
    var draft by mutableStateOf("")
        private set

    var now: Tryout by mutableStateOf(Tryout.None)
        private set

    private var turn = 0
    private var facts: List<String>? = null

    fun type(text: String) {
        draft = if (text.length <= LONGEST_SENTENCE) text else text.take(LONGEST_SENTENCE).dropLastWhile { it.isHighSurrogate() }
    }

    suspend fun go() = draft.trim().let { if (it.isNotEmpty()) look(it) }

    /** What was just confirmed counts in the answer that stands here too, so its sentence is looked at once more. */
    suspend fun counts(waiting: List<String>) {
        val before = facts
        facts = waiting
        if (before == null || before == waiting) return
        when (val shown = now) {
            is Tryout.Quiet -> look(shown.words)
            is Tryout.Card -> look(shown.words)
            else -> Unit
        }
    }

    private suspend fun look(words: String) {
        val mine = ++turn
        now = Tryout.Looking
        val next = try {
            val tried = ask(words)
            when {
                tried.answer == "quiet" -> Tryout.Quiet(words)

                tried.answer == "card" && tried.card?.known == true -> Tryout.Card(words, tried.card)

                // Only a kind of warning that is turned off had something to say: that is not "nothing" either.
                tried.answer == "off" -> Tryout.Failed(WhyNot.KindOff)

                // Nobody could look, or this version cannot say what they saw: that is not "nothing".
                else -> Tryout.Failed(WhyNot.NotChecked)
            }
        } catch (e: IOException) {
            Tryout.Failed(WhyNot.of(e))
        }
        if (turn == mine) now = next
    }
}

/** A sentence that the other side could say, and what a call would show then. */
@Composable
internal fun TryIt(trial: Trial, name: String, onTry: () -> Unit) {
    val words = LocalPeopleWords.current
    val keys = LocalSoftwareKeyboardController.current
    val ready = trial.draft.isNotBlank() && trial.now != Tryout.Looking
    val go = {
        if (ready) {
            // The answer comes under the field, where the keyboard would lie over it.
            keys?.hide()
            onTry()
        }
    }
    Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
        Row(verticalAlignment = Alignment.Bottom, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)) {
            EchoTextField(
                trial.draft,
                trial::type,
                words.drawn(words.of(R.string.md_pe_could_say, name)),
                Modifier.weight(1f),
                keyboardOptions = KeyboardOptions(imeAction = ImeAction.Send),
                keyboardActions = KeyboardActions(onSend = { go() })
            )
            EchoIconButton(EchoIcons.Send, words.of(R.string.md_pe_step_try), go, enabled = ready, tint = EchoV2.colors.accentText)
        }
        TryAnswer(trial.now, name)
    }
}

/** Looking, why nobody could look, that Madad stays quiet, or the card with its reason. */
@Composable
internal fun TryAnswer(now: Tryout, name: String) {
    val words = LocalPeopleWords.current
    val c = EchoV2.colors
    when (now) {
        Tryout.None -> Unit

        Tryout.Looking -> Plain { Titled(Icons.Outlined.Schedule, words.of(R.string.md_pe_looking), c.textSecondary) }

        is Tryout.Failed -> Plain {
            val line = when (now.why) {
                WhyNot.Offline -> R.string.md_pe_offline
                WhyNot.Failed -> R.string.md_pe_failed
                else -> now.why.line
            }
            Titled(EchoIcons.Warning, words.of(line), c.warning)
            if (line != now.why.line) Line(words.of(R.string.md_pe_failed_about), EchoV2.type.meta, color = c.textSecondary)
        }

        is Tryout.Quiet -> Plain {
            Titled(EchoIcons.Check, words.of(R.string.md_pe_quiet), c.success)
            Line(words.of(R.string.md_pe_quiet_about, own("“${now.words}”")), EchoV2.type.body)
        }

        is Tryout.Card -> if (now.card.ofRule) RuleAnswer(now.card, name) else CardAnswer(now.card, name, hidden = false)
    }
}

@Composable
private fun Plain(content: @Composable () -> Unit) = ToneBox(EchoV2.colors.bgSurface, EchoV2.colors.borderDefault, content = content)

/** An answer from a private rule stands behind one press, as the rule does. */
@Composable
private fun RuleAnswer(card: CallCard, name: String) {
    val words = LocalPeopleWords.current
    var open by remember(card) { mutableStateOf(false) }
    if (open) {
        CardAnswer(card, name, hidden = keptOut())
    } else {
        ToneBox(EchoV2.colors.warningSoft, EchoV2.colors.warning) {
            Titled(EchoIcons.Lock, words.of(R.string.md_pe_private_rule), EchoV2.colors.warning)
            EchoButton(words.of(R.string.md_pe_show), { open = true }, kind = EchoButtonKind.Secondary)
        }
    }
}

/**
 * Keeps this window out of screen shares while it is asked, and says whether that holds: read back from the window, not
 * believed. Until then, and where it does not hold, the words of a rule are not written (security demand D-25).
 */
@Composable
private fun keptOut(): Boolean {
    SecureWhileShown()
    val window = LocalActivity.current?.window
    var holds by remember { mutableStateOf(false) }
    LaunchedEffect(window) {
        holds = window != null && (window.attributes.flags and WindowManager.LayoutParams.FLAG_SECURE) != 0
    }
    return holds
}

private class Look(val icon: ImageVector, val ink: Color, val ground: Color, val line: Color)

@Composable
private fun CardAnswer(card: CallCard, name: String, hidden: Boolean) {
    val words = LocalPeopleWords.current
    val c = EchoV2.colors
    val texts = CallTexts.of(LocalContext.current.applicationContext)
    val text: CardText = cardText(card, CallLanguage(words.language, texts), name, null, hidden) ?: return
    val look = if (card.ofRule || card.level in WARNS) {
        Look(EchoIcons.Warning, c.warning, c.warningSoft, c.warning)
    } else {
        Look(EchoIcons.Info, c.accentText, c.bgSurface, c.borderDefault)
    }
    ToneBox(look.ground, look.line) {
        Titled(look.icon, text.title, look.ink)
        SideBySide(text.boxes) { box, place -> Value(box, look.ink, place) }
        // What it rests on tells of the rule too, so it stands there only with the rule's own words.
        val reason = card.proof.firstOrNull { !it.quote.isNullOrBlank() || words.proof(it) != null }
        if (reason != null && (hidden || !card.ofRule)) ProofWords(reason)
    }
}

@Composable
private fun Value(box: CallBox, ink: Color, modifier: Modifier) {
    val c = EchoV2.colors
    Column(modifier, verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s2)) {
        if (box.label.isNotEmpty()) Line(box.label, EchoV2.type.meta, color = c.textSecondary)
        Line(box.text, EchoV2.type.bodyStrong, color = if (box.marked) ink else c.textPrimary, saidIn = box.language)
        box.under?.let { Line(it, EchoV2.type.meta, color = c.textSecondary) }
    }
}

private val WARNS = setOf("amber", "red")

/** As the server takes it. */
private const val LONGEST_SENTENCE = 300
