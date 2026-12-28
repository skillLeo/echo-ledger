package com.echoledger.mobile.madad

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.MicNone
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.style.TextAlign
import com.echoledger.mobile.madad.agreed.ClientAnswer
import com.echoledger.mobile.madad.agreed.SendCard
import com.echoledger.mobile.madad.agreed.cardLanguage
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/** The languages the call's own words are written in. */
private val WRITTEN = listOf("en", "ar", "ur")

private fun writtenIn(language: String?): String = language?.substringBefore('-')?.takeIf { it in WRITTEN } ?: "en"

/** What stands between two people from the last time, what to say first, and whether both voices are heard. */
@Composable
internal fun Before(now: CallNow, around: CallAround, modifier: Modifier = Modifier) {
    val words = CallLook.words
    val app = CallLook.colors.app
    val sides = now.state?.sides
    val name = own(sides?.them?.name ?: words.word("before.they"))
    Column(
        modifier.fillMaxWidth().verticalScroll(rememberScrollState()).padding(EchoTokens.Space.s16),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s16)
    ) {
        sides?.them?.name?.let {
            Word(words.word("L.brief", "name" to name), EchoTokens.Phone.callPageTitle, app.textPrimary, Modifier.semantics { heading() })
        }
        // Only for somebody who was picked: without a person there is no list.
        around.person?.let { Word(words.word("before.names", "name" to own(it)), EchoTokens.Phone.callMeaning, app.textSecondary) }
        LastAgreed(now.agreed)
        Part(plainTone()) {
            PartTitle(SayThis, words.word("phone.sayFirst"), app.accentText)
            val theirs = writtenIn(sides?.them?.lang)
            Said(words.texts.words.of("phone.consent", theirs), theirs, EchoTokens.Phone.callSay, app.textPrimary, Modifier.fillMaxWidth())
            if (theirs != words.code) {
                Said(words.word("phone.consent"), words.code, EchoTokens.Phone.callMeaning, app.textSecondary, Modifier.fillMaxWidth())
            }
        }
        val rows = listOfNotNull(
            around.myVoice?.let { ReadyRow(Icons.Outlined.MicNone, words.word("bar.0"), heardWord(it), it) },
            around.theirVoice?.let { ReadyRow(TheirVoice, words.word("bar.1", "name" to name), heardWord(it), it) },
            sides?.let {
                val language = words.texts.words.language(it.them.lang, words.code)
                ReadyRow(EchoIcons.Translate, words.word("phone.speaks", "name" to name), language, true)
            }
        )
        if (rows.isNotEmpty()) RowsPart(rows) { ReadyLine(it) }
    }
}

/** The points both sides agreed before this call, each with where it stands. */
@Composable
private fun LastAgreed(agreed: Agreed) {
    val words = CallLook.words
    val app = CallLook.colors.app
    val known = agreed.items.mapNotNull { item ->
        val deal = item.deal ?: return@mapNotNull null
        words.value(deal.value)?.let { Triple(item.topic, it, deal.proof.firstOrNull()) }
    }
    if (known.isEmpty()) return
    val tone = toneOf("green")
    Part(tone) {
        PartTitle(BothYes, words.word("before.lastAgreed"), tone.ink)
        for ((topic, value, proof) in known) {
            Column(Modifier.fillMaxWidth().semantics(mergeDescendants = true) { }) {
                val point = "${own(topic.names.of(words.code))}: ${own(value)}"
                Said(point, words.code, EchoTokens.Phone.callLastAgreed, app.textPrimary)
                val from = proof?.let { proofWords(it, words, withDay = true) }?.shortPartsWhole()
                from?.let { Word(it, EchoTokens.Phone.callStatus, app.textSecondary) }
            }
        }
    }
}

private class ReadyRow(val icon: ImageVector, val name: String, val value: String, val ready: Boolean)

@Composable
private fun heardWord(heard: Boolean): String = CallLook.words.word(if (heard) "phone.good" else "phone.notHeardYet")

@Composable
private fun ReadyLine(row: ReadyRow) = Row(
    Modifier
        .fillMaxWidth()
        .heightIn(min = EchoTokens.Phone.callRowHeight)
        .semantics(mergeDescendants = true) { }
        .padding(horizontal = EchoTokens.Space.s16, vertical = EchoTokens.Space.s4),
    horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12),
    verticalAlignment = Alignment.CenterVertically
) {
    val app = CallLook.colors.app
    Sign(row.icon, app.textSecondary)
    // With large letters there may be no room for both: then the value has a row of its own, and no word is cut.
    FlowRow(Modifier.weight(1f), Arrangement.spacedBy(EchoTokens.Space.s12), itemVerticalAlignment = Alignment.CenterVertically) {
        Word(row.name, EchoTokens.Phone.callBody, app.textSecondary, Modifier.weight(1f))
        Word(row.value, EchoTokens.Phone.callAction, app.textPrimary)
    }
    if (row.ready) Sign(EchoIcons.Check, app.success)
}

@Composable
internal fun OpenAndCall(state: CallState, actions: CallActions) {
    val open = actions.openAndCall ?: return
    val name = state.app ?: return
    Edge()
    Box(Modifier.fillMaxWidth().background(CallLook.colors.panel).padding(EchoTokens.Space.s16)) {
        CallButton(
            CallLook.words.word("phone.openAndCall", "app" to own(name)),
            EchoIcons.PhoneCall,
            ButtonLook.MAIN,
            Modifier.fillMaxWidth(),
            height = EchoTokens.Phone.callMainHeight,
            onClick = open
        )
    }
}

/** Both said yes: the points in both languages, the yes itself, and the card for the other side. */
@Composable
internal fun BothSaidYes(card: CallCard, now: CallNow, actions: CallActions, modifier: Modifier = Modifier) {
    val words = CallLook.words
    val app = CallLook.colors.app
    val tone = toneOf("green")
    val sides = now.state?.sides
    val theirs = sides?.them?.lang?.let(::cardLanguage)?.takeIf { it != words.code }
    Column(
        modifier.fillMaxWidth().verticalScroll(rememberScrollState()).padding(EchoTokens.Space.s16),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s16, Alignment.CenterVertically)
    ) {
        Part(tone) {
            Row(horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8), verticalAlignment = Alignment.CenterVertically) {
                Sign(BothYes, tone.ink)
                val title = Modifier.weight(1f).semantics {
                    heading()
                    liveRegion = LiveRegionMode.Polite
                }
                Said(words.word("W.agreed"), words.code, EchoTokens.Phone.callAgreed, tone.ink, title)
                Cross { actions.send(CallCommand.closeCard(card.id)) }
            }
            now.agreed.agreedAt?.let { words.texts.values.timeOf(it, words.code) }?.let {
                Word(words.word("phone.bothYesAt", "time" to it), EchoTokens.Phone.callBody, app.textSecondary)
            }
            for (item in now.agreed.items) {
                val deal = item.deal ?: continue
                Edge()
                SideBySide(listOfNotNull(words.code, theirs)) { language, place -> Point(item.topic, deal.value, language, place) }
            }
            // Their yes as this card has it, in their own words; or that our user heard it, while nobody else could. The
            // deal's proof also holds the line with the value, and that is no yes.
            card.proof.lastOrNull { it.saidBy == "them" }?.let { ProofRow(it, actions, quote = true) }
        }
        SendCard(actions)
        val name = sides?.them?.name
        if (actions.sendCard != null && name != null && theirs != null) {
            val language = { code: String -> words.texts.words.language(code, words.code) }
            Word(
                words.word("phone.cardNote", "mine" to language(words.code), "theirs" to language(theirs), "name" to own(name)),
                EchoTokens.Phone.callMeaning,
                app.textSecondary,
                Modifier.fillMaxWidth(),
                align = TextAlign.Center
            )
        }
        actions.card?.news?.let { ClientAnswer(it) }
    }
}

/** One point in one language. */
@Composable
private fun Point(topic: Topic, value: CallValue, language: String, modifier: Modifier) = Column(modifier) {
    val app = CallLook.colors.app
    Word(topic.names.of(language), EchoTokens.Phone.callStatus, app.textSecondary, language = language)
    Word(CallLook.words.texts.values.of(value, language).orEmpty(), EchoTokens.Phone.callTitle, app.textPrimary, language = language)
}
