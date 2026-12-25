package com.echoledger.mobile.madad

import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.DoneAll
import androidx.compose.material.icons.outlined.Event
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/** Where a card and a sentence show what they stand on, there is room for two. */
private const val PROOFS = 2

@Composable
internal fun toneOf(level: String): Tone = CallLook.colors.run {
    when (level) {
        "red" -> Tone(app.dangerSoft, doubtLine, app.danger)
        "teal" -> Tone(app.accentSoft, app.borderDefault, app.accentText)
        "green" -> Tone(app.successSoft, agreedLine, app.success)
        else -> Tone(app.warningSoft, warnLine, app.warning)
    }
}

private fun signOf(check: Int): ImageVector = when (check) {
    4 -> Icons.Outlined.Event
    7 -> EchoIcons.Help
    8 -> EchoIcons.Info
    CHECK_BOTH_YES -> BothYes
    else -> EchoIcons.Warning
}

/** The double tick: both said yes. */
internal val BothYes: ImageVector get() = Icons.Outlined.DoneAll

/** One card: its title, its values side by side, and what it stands on. A screen reader says it when it comes. */
@Composable
internal fun CheckCard(card: CallCard, text: CardText, actions: CallActions, modifier: Modifier = Modifier) {
    val tone = toneOf(card.level)
    Part(tone, modifier) {
        PartTitle(signOf(card.check), text.title, tone.ink, Modifier.semantics { liveRegion = LiveRegionMode.Polite }) {
            Cross { actions.send(CallCommand.closeCard(card.id)) }
        }
        if (text.boxes.isNotEmpty()) SideBySide(text.boxes) { box, place -> ValueBox(box, tone, place) }
        val why = card.why
        if (why?.factId != null && text.choices.isNotEmpty()) {
            SideBySide(text.choices) { choice, place ->
                CallButton(choice.text, icon = null, ButtonLook.LINED, place) { actions.send(CallCommand.pick(why, choice.place)) }
            }
        }
        // A card about a private rule says nothing more than its text does.
        if (!card.isPrivate) card.proof.take(PROOFS).forEach { ProofRow(it, actions) }
        if (card.check == CHECK_BOTH_YES) SendCard(actions)
    }
}

@Composable
internal fun Cross(onClick: () -> Unit) =
    SignButton(EchoIcons.Close, CallLook.words.word("phone.closeCard"), CallLook.colors.app.textSecondary, onClick)

@Composable
private fun ValueBox(box: CardBox, tone: Tone, modifier: Modifier) {
    val app = CallLook.colors.app
    Column(
        modifier
            .background(app.bgSurface, RoundedCornerShape(EchoTokens.Phone.rowRadius))
            .padding(horizontal = EchoTokens.Space.s12, vertical = EchoTokens.Space.s8)
            .semantics(mergeDescendants = true) { }
    ) {
        if (box.label.isNotEmpty()) Word(box.label, EchoTokens.Phone.callStatus, app.textSecondary)
        val ink = if (box.marked) tone.ink else app.textPrimary
        if (box.language != null) {
            Said(box.text, box.language, EchoTokens.Phone.callValue, ink)
        } else {
            Word(box.text, EchoTokens.Phone.callValue, ink)
        }
        if (box.under != null) Word(box.under, EchoTokens.Phone.callStatus, app.textSecondary)
    }
}

/** What it stands on: where and when it was said or written. One with a sound can be heard. */
@Composable
internal fun ProofRow(proof: Proof, actions: CallActions, quote: Boolean = false) {
    val words = CallLook.words
    val app = CallLook.colors.app
    val from = words.texts.values.proof(proof, words.code) ?: return
    val hear = actions.hear?.takeIf { proof.playable }
    val shape = RoundedCornerShape(EchoTokens.Phone.rowRadius)
    val tap = if (hear == null) Modifier.semantics(mergeDescendants = true) { } else Modifier.clickable(role = Role.Button) { hear(proof) }
    Row(
        Modifier
            .fillMaxWidth()
            .heightIn(min = EchoTokens.Layout.controlTouchMin)
            .clip(shape)
            .background(app.bgSurface, shape)
            .then(tap)
            .padding(horizontal = EchoTokens.Space.s12, vertical = EchoTokens.Space.s4),
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8),
        verticalAlignment = Alignment.CenterVertically
    ) {
        Sign(proof.sign(), app.textSecondary)
        Column(Modifier.weight(1f)) {
            proof.quote?.takeIf { quote }?.let {
                Said("«$it»", proof.quoteLang ?: guess(it), EchoTokens.Phone.callBody, app.textPrimary)
            }
            Word(from, EchoTokens.Phone.callStatus, app.textSecondary)
        }
        if (hear != null) {
            Sign(EchoIcons.Play, app.accentText)
            Word(words.word("L.hear"), EchoTokens.Phone.callNote, app.accentText)
        }
    }
}

private fun Proof.sign(): ImageVector = when (kind) {
    "document" -> EchoIcons.SettingsTranscription
    "web" -> EchoIcons.Language
    "user" -> EchoIcons.Person
    "voice_note" -> EchoIcons.VoiceNote
    else -> EchoIcons.PhoneCall
}

/** One sentence to say, whole and already checked, with its meaning. Or only a short hint for our user. */
@Composable
internal fun SayPart(say: Say, agreed: Agreed, actions: CallActions, modifier: Modifier = Modifier) {
    val words = CallLook.words
    val app = CallLook.colors.app
    val sentence = say.text
    if (sentence == null && say.note == null) return
    val readsBack = say.purpose == "read_back"
    val title = when {
        readsBack -> "card.readBack"
        sentence == null -> "L.whatT"
        else -> "L.sayT"
    }
    Part(plainTone(), modifier) {
        PartTitle(EchoIcons.Ask, words.word(title), app.accentText, Modifier.semantics { liveRegion = LiveRegionMode.Polite }) {
            Cross { actions.send(CallCommand.closeSay(say.id)) }
        }
        say.note?.let { Said(it.text, it.lang, EchoTokens.Phone.callBody, app.textPrimary) }
        if (sentence != null) {
            Said(sentence, say.lang ?: guess(sentence), EchoTokens.Phone.callSay, app.textPrimary, Modifier.fillMaxWidth())
            say.meaning?.let { Said(it.text, it.lang, EchoTokens.Phone.callMeaning, app.textSecondary, Modifier.fillMaxWidth()) }
        }
        say.sources.take(PROOFS).forEach { ProofRow(it, actions) }
        when {
            // Reading it aloud is our user's own yes; the line can be missed, so a tap says it too.
            readsBack && agreed.state == "reading_back" -> {
                CallButton(words.word("bar.13"), EchoIcons.Check, ButtonLook.MAIN, Modifier.fillMaxWidth()) {
                    actions.send(CallCommand.I_SAID_IT)
                }
            }

            sentence != null && !readsBack -> {
                CallButton(words.word("L.another"), EchoIcons.Refresh, ButtonLook.LINED, Modifier.fillMaxWidth()) {
                    actions.send(CallCommand.another(say.id))
                }
            }
        }
    }
}

/** Opens the card for the other side. Nothing goes out by itself. */
@Composable
internal fun SendCard(actions: CallActions) = CallButton(
    CallLook.words.word("phone.sendCard"),
    EchoIcons.WhatsApp,
    ButtonLook.MAIN,
    Modifier.fillMaxWidth(),
    height = EchoTokens.Phone.callMainHeight
) { actions.send(CallCommand.SEND_CARD) }
