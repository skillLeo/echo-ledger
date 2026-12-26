package com.echoledger.mobile.madad

import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.defaultMinSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.outlined.Chat
import androidx.compose.material.icons.automirrored.outlined.VolumeUp
import androidx.compose.material.icons.outlined.DoneAll
import androidx.compose.material.icons.outlined.Event
import androidx.compose.runtime.Composable
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import com.echoledger.mobile.madad.agreed.SendCard
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.theme.largeText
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

/** What to say: one bubble with its words, as on the computer. */
internal val SayThis: ImageVector get() = Icons.AutoMirrored.Outlined.Chat

/** The other side's voice, as it comes out of the phone. */
internal val TheirVoice: ImageVector get() = Icons.AutoMirrored.Outlined.VolumeUp

/**
 * One card: its title, its values side by side, and what it stands on. A screen reader says it when it comes. [says]: how our
 * user answers a warning. Without its [foot] that part stands somewhere else (CardFoot).
 */
@Composable
internal fun CheckCard(
    card: CallCard,
    text: CardText,
    actions: CallActions,
    modifier: Modifier = Modifier,
    says: ((CallCommand) -> Unit)? = answers(card, actions),
    foot: Boolean = true
) {
    val tone = toneOf(card.level)
    Part(tone, modifier, closes = true) {
        PartTitle(signOf(card.check), text.title, tone.ink, Modifier.semantics { liveRegion = LiveRegionMode.Polite }) {
            if (says == null) {
                Cross { actions.send(CallCommand.closeCard(card.id)) }
            } else {
                Cross("L.notImp") { says(CallCommand.notImportant(card.id)) }
            }
        }
        if (text.boxes.isNotEmpty()) SideBySide(text.boxes) { box, place -> ValueBox(box, tone, place) }
        val why = card.why
        if (why?.factId != null && text.choices.isNotEmpty()) {
            SideBySide(text.choices) { choice, place ->
                CallButton(choice.text, icon = null, ButtonLook.LINED, place) { actions.send(CallCommand.pick(why, choice.place)) }
            }
        }
        if (foot) {
            card.shownProof.forEach { ProofRow(it, actions) }
            if (says != null) Wrong(card, says, Modifier.align(Alignment.End))
        }
        if (card.check == CHECK_BOTH_YES) SendCard(actions)
    }
}

/**
 * The end of a card whose sentence is needed first: what the card stands on, and that it is wrong. It comes after the
 * sentence, in the card's own colours and with its title.
 */
@Composable
internal fun CardFoot(card: CallCard, text: CardText, actions: CallActions, says: ((CallCommand) -> Unit)?) {
    if (says == null && card.shownProof.isEmpty()) return
    val tone = toneOf(card.level)
    Part(tone, closes = says != null) {
        Row(
            Modifier.fillMaxWidth(),
            horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8),
            verticalAlignment = Alignment.CenterVertically
        ) {
            Word(text.title, EchoTokens.Phone.callStatus, tone.ink, Modifier.weight(1f))
            if (says != null && !largeText()) Wrong(card, says)
        }
        card.shownProof.forEach { ProofRow(it, actions) }
        // Beside the title there is no room for it with large letters.
        if (says != null && largeText()) Wrong(card, says)
    }
}

/** A card about a private rule says nothing more than its text does. */
private val CallCard.shownProof get() = if (ofRule) emptyList() else proof.take(PROOFS)

/** Only a warning can be wrong or not important, and one press answers it. Null: the card is no warning. */
@Composable
internal fun answers(card: CallCard, actions: CallActions): ((CallCommand) -> Unit)? {
    val answered = remember(card.id) { mutableStateOf(false) }
    if (card.level != "amber" && card.level != "red") return null
    return { says ->
        if (!answered.value) {
            answered.value = true
            actions.send(says)
        }
    }
}

/** The card itself is a mistake. */
@Composable
private fun Wrong(card: CallCard, says: (CallCommand) -> Unit, modifier: Modifier = Modifier) = Box(
    (if (largeText()) Modifier.fillMaxWidth() else modifier)
        .defaultMinSize(minWidth = EchoTokens.Layout.controlTouchMin, minHeight = EchoTokens.Layout.controlTouchMin)
        .clip(RoundedCornerShape(EchoTokens.Phone.rowRadius))
        .clickable(role = Role.Button) { says(CallCommand.wrong(card.id)) }
        .padding(horizontal = EchoTokens.Space.s8),
    contentAlignment = Alignment.Center
) { Word(CallLook.words.word("card.wrong"), EchoTokens.Phone.callNote, CallLook.colors.app.textSecondary) }

/** The way to put a part away. [says]: what it stands for, for who hears the screen. */
@Composable
internal fun Cross(says: String = "phone.closeCard", onClick: () -> Unit) =
    SignButton(EchoIcons.Close, CallLook.words.word(says), CallLook.colors.app.textSecondary, onClick)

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
    val from = proofWords(proof, words)?.shortPartsWhole() ?: return
    val hear = actions.hear?.takeIf { proof.playable }
    val shape = RoundedCornerShape(EchoTokens.Phone.rowRadius)
    val tap = if (hear == null) Modifier.semantics(mergeDescendants = true) { } else Modifier.clickable(role = Role.Button) { hear(proof) }
    val under = largeLetters()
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
            if (hear != null && under) HearIt()
        }
        if (hear != null && !under) HearIt()
    }
}

@Composable
private fun HearIt() = Row(
    horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8),
    verticalAlignment = Alignment.CenterVertically
) {
    Sign(EchoIcons.Play, CallLook.colors.app.accentText)
    Word(CallLook.words.word("L.hear"), EchoTokens.Phone.callNote, CallLook.colors.app.accentText)
}

/**
 * Where it stands. What our user said by hand is told in the screen's words: its text is English, for older readers. The
 * time of day is enough during that call; before another one ([withDay]) it needs its day.
 */
internal fun proofWords(proof: Proof, words: CallLanguage, withDay: Boolean = false): String? {
    if (proof.kind != "user") return words.texts.values.proof(proof, words.code)
    val who = when (proof.saidBy) {
        "me" -> "phone.youReadIt"
        "them" -> "agreed.heardByYou"
        else -> "proof.you"
    }
    val at = proof.at?.let { words.texts.values.run { if (withDay) stampOf(it, words.code) else timeOf(it, words.code) } }
    return listOfNotNull(words.word(who), at).joinToString(" · ")
}

private fun Proof.sign(): ImageVector = when (kind) {
    "document" -> EchoIcons.SettingsTranscription
    "web" -> EchoIcons.Language
    "user" -> EchoIcons.Person
    "voice_note" -> EchoIcons.VoiceNote
    else -> EchoIcons.PhoneCall
}

/** What was missed, each point with who said it and when. One whose line is gone is not told. */
internal fun Say.missed(lines: List<StoredLine>): List<Pair<CallLine, String>> =
    points.mapNotNull { point -> lines.lastOrNull { it.line.id == point.lineId && !it.gone }?.let { it.line to point.text } }

/** One sentence to say, whole and already checked, with its meaning. Or a short hint for our user, or what was missed. */
@Composable
internal fun SayPart(say: Say, now: CallNow, actions: CallActions, modifier: Modifier = Modifier) {
    val words = CallLook.words
    val app = CallLook.colors.app
    val sentence = say.text
    val missed = say.missed(now.lines)
    val readsBack = say.purpose == "read_back"
    val title = when {
        readsBack -> "card.readBack"
        missed.isNotEmpty() -> "phone.missed"
        sentence == null -> "L.whatT"
        else -> "L.sayT"
    }
    Part(plainTone(), modifier, closes = true) {
        PartTitle(SayThis, words.word(title), app.accentText, Modifier.semantics { liveRegion = LiveRegionMode.Polite }) {
            Cross { actions.send(CallCommand.closeSay(say.id)) }
        }
        say.note?.let { Said(it.text, it.lang, EchoTokens.Phone.callBody, app.textPrimary) }
        for ((line, text) in missed) {
            Column(Modifier.fillMaxWidth().semantics(mergeDescendants = true) { }) {
                val who = if (line.side == "me") words.word("L.you") else now.state?.sides?.them?.name ?: words.word("before.they")
                Word("${own(who)} · ${minute(line.startMs)}", EchoTokens.Phone.callStatus, app.textSecondary)
                Said(text, say.lang ?: words.code, EchoTokens.Phone.callBody, app.textPrimary)
            }
        }
        if (sentence != null) {
            Said(sentence, say.lang ?: guess(sentence), EchoTokens.Phone.callSay, app.textPrimary, Modifier.fillMaxWidth())
            say.meaning?.let { Said(it.text, it.lang, EchoTokens.Phone.callMeaning, app.textSecondary, Modifier.fillMaxWidth()) }
        }
        say.sources.take(PROOFS).forEach { ProofRow(it, actions) }
        when {
            // Reading it aloud is our user's own yes; the line can be missed, so a tap says it too.
            readsBack && now.agreed.state == "reading_back" -> ReadBackButtons(actions)

            sentence != null && !readsBack && now.state?.noneCome == true -> NoneCome(now.state, Modifier.fillMaxWidth())

            sentence != null && !readsBack && now.state.writesSentences -> {
                CallButton(words.word("L.another"), EchoIcons.Refresh, ButtonLook.LINED, Modifier.fillMaxWidth()) {
                    actions.send(CallCommand.another(say.id))
                }
            }
        }
    }
}

/** Suggested answers do not come, and our user is told why in the place where they ask for one. */
internal val CallState.noneCome get() = usedUp || resting

/**
 * In the place of the button that asks for a sentence, and no higher than it: this call has had all its suggested answers, or
 * nobody gets one for now. What goes on stands there only while it does: with answers that are paused not every check runs
 * either. [tells]: a screen reader says it by itself.
 */
@Composable
internal fun NoneCome(state: CallState, modifier: Modifier = Modifier, tells: Boolean = false) {
    val words = CallLook.words
    val captions = state.state == "live" && state.captions != "off"
    val keys = if (state.resting) {
        listOfNotNull("strip.resting", "strip.captionsGoOn".takeIf { captions })
    } else {
        listOfNotNull("strip.usedUp", "strip.goOn".takeIf { captions && state.checks == "on" })
    }
    val text = keys.joinToString(" ") { words.word(it) }
    Box(modifier.heightIn(min = EchoTokens.Phone.callRowHeight), contentAlignment = Alignment.CenterStart) {
        val told = if (tells) Modifier.semantics { liveRegion = LiveRegionMode.Polite } else Modifier
        Word(text, EchoTokens.Phone.callStatus, CallLook.colors.app.textSecondary, told)
    }
}

/** While the deal is read back and its sentence is closed or gone: it can still be said, and still be stopped. */
@Composable
internal fun ReadBackPart(actions: CallActions) = Part(plainTone()) {
    PartTitle(BothYes, CallLook.words.word("card.readBack"), CallLook.colors.app.accentText)
    ReadBackButtons(actions)
}

@Composable
private fun ReadBackButtons(actions: CallActions) {
    CallButton(CallLook.words.word("bar.13"), EchoIcons.Check, ButtonLook.MAIN, Modifier.fillMaxWidth()) {
        actions.send(CallCommand.I_SAID_IT)
    }
    StopReading(actions)
}

/** The other side read it back, and our user has not said yes. */
@Composable
internal fun YourYesPart(actions: CallActions) = Part(plainTone()) {
    PartTitle(BothYes, CallLook.words.word("phone.yourYes"), CallLook.colors.app.accentText)
    StopReading(actions)
}

/** Ends the read back; nothing is agreed. */
@Composable
private fun StopReading(actions: CallActions) = CallButton(
    CallLook.words.word("agreed.stop"),
    EchoIcons.Close,
    ButtonLook.LINED,
    Modifier.fillMaxWidth()
) { actions.send(CallCommand.STOP_READING) }

/**
 * Between our user's yes and theirs. Nobody but the second listener may hear a yes; only while it is off, our user can say
 * that it was said.
 */
@Composable
internal fun WaitingPart(state: CallState?, assistant: String, actions: CallActions) {
    val words = CallLook.words
    val app = CallLook.colors.app
    val name = state?.sides?.them?.name
    Part(plainTone()) {
        PartTitle(BothYes, name?.let { words.word("agreed.waiting", "name" to own(it)) } ?: words.word("W.wait"), app.accentText)
        if (state != null && state.checks != "on") {
            val other = own(name ?: words.word("before.they"))
            Word(words.word("agreed.cannotHear", "assistant" to assistant, "name" to other), EchoTokens.Phone.callBody, app.textSecondary)
            CallButton(words.word("agreed.iHeardYes"), EchoIcons.Check, ButtonLook.MAIN, Modifier.fillMaxWidth()) {
                actions.send(CallCommand.THEY_SAID_YES)
            }
        }
        StopReading(actions)
    }
}
