package com.echoledger.mobile.madad.agreed

import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.ui.Modifier
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import com.echoledger.mobile.madad.BothYes
import com.echoledger.mobile.madad.ButtonLook
import com.echoledger.mobile.madad.CHECK_BOTH_YES
import com.echoledger.mobile.madad.CallActions
import com.echoledger.mobile.madad.CallButton
import com.echoledger.mobile.madad.CallLook
import com.echoledger.mobile.madad.CallNow
import com.echoledger.mobile.madad.Part
import com.echoledger.mobile.madad.PartTitle
import com.echoledger.mobile.madad.Said
import com.echoledger.mobile.madad.Word
import com.echoledger.mobile.madad.guess
import com.echoledger.mobile.madad.plainTone
import com.echoledger.mobile.madad.toneOf
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/** The card of the call that is on the screen, for as long as it is. Null: there is none to send. */
@Composable
internal fun cardOnScreen(cards: CardSender?, call: CallNow, language: String): CardNow? {
    cards ?: return null
    val them = call.state?.sides?.them
    val deal = remember(call.agreed, language, them) {
        if (them != null && call.agreed.state == "agreed") DealNow(call.agreed, language, them.lang, them.name) else null
    }
    // Asked of the server only while the green card is open: nowhere else does the button stand.
    val stands = deal != null && call.card?.check == CHECK_BOTH_YES
    LaunchedEffect(cards, deal, stands) {
        cards.shows(deal)
        if (stands) cards.follow()
    }
    DisposableEffect(cards) { onDispose { cards.shows(null) } }
    return cards.state.collectAsState().value
}

/**
 * Opens the card for the other side. Nothing goes out by itself. Until the server has what the screen says, the reason
 * stands in the button's place.
 */
@Composable
internal fun SendCard(actions: CallActions) {
    val words = CallLook.words
    val card = actions.card
    val high = EchoTokens.Phone.callMainHeight
    val send = actions.sendCard
    if (send == null) {
        if (card?.note == CardNote.SAVING) {
            CallButton(words.word(CardNote.SAVING.word), icon = null, ButtonLook.QUIET, Modifier.fillMaxWidth(), high)
        }
        return
    }
    if (card?.busy == true) {
        CallButton(words.word("phone.sendCard"), EchoIcons.WhatsApp, ButtonLook.QUIET, Modifier.fillMaxWidth(), high)
    } else {
        CallButton(words.word("phone.sendCard"), EchoIcons.WhatsApp, ButtonLook.MAIN, Modifier.fillMaxWidth(), high, send)
    }
    card?.note?.let {
        val ink = CallLook.colors.app.run { if (it == CardNote.FAILED) warning else textSecondary }
        Word(words.word(it.word), EchoTokens.Phone.callNote, ink, Modifier.fillMaxWidth().semantics { liveRegion = LiveRegionMode.Polite })
    }
}

/**
 * What came back from the client's page. It says only what is known: somebody who had the link pressed (security D-15).
 * What was written there is text and nothing else, without the signs that turn the words behind them round (D-29).
 */
@Composable
internal fun ClientAnswer(news: PageNews) {
    val words = CallLook.words
    val app = CallLook.colors.app
    val title = words.word(news.kind.word)
    if (title.isEmpty()) return
    val tone = when (news.kind) {
        PageNews.Kind.YES -> toneOf("green")
        PageNews.Kind.DIFFERENT -> toneOf("amber")
        else -> plainTone()
    }
    val sign = when (news.kind) {
        PageNews.Kind.YES -> BothYes
        PageNews.Kind.DIFFERENT -> EchoIcons.Warning
        else -> EchoIcons.Link
    }
    Part(tone) {
        PartTitle(sign, title, tone.ink, Modifier.semantics { liveRegion = LiveRegionMode.Polite })
        if (news.kind == PageNews.Kind.DIFFERENT) {
            val wrote = plainWords(news.words.orEmpty()).trim()
            // Whoever wrote it chose the language, so the letters decide.
            if (wrote.isNotEmpty()) Said(wrote, guess(wrote), EchoTokens.Phone.callBody, app.textPrimary, Modifier.fillMaxWidth())
            Word(words.word("agreed.pageWrote"), EchoTokens.Phone.callStatus, app.textSecondary)
        }
        val version = news.version?.let { words.word("agreed.pageVersion", "n" to "$it") }
        val at = onThisClock(news.at)?.let { words.texts.values.stampOf(it, words.code) }
        listOfNotNull(version, at).takeIf { it.isNotEmpty() }?.let {
            Word(it.joinToString(" · "), EchoTokens.Phone.callStatus, app.textSecondary)
        }
    }
}
