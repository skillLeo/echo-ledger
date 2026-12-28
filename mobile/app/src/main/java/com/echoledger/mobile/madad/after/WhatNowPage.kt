package com.echoledger.mobile.madad.after

import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.DoneAll
import androidx.compose.material.icons.outlined.Draw
import androidx.compose.material.icons.outlined.Schedule
import androidx.compose.material3.Icon
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import com.echoledger.mobile.madad.SideBySide
import com.echoledger.mobile.madad.people.CardBox
import com.echoledger.mobile.madad.people.Line
import com.echoledger.mobile.madad.people.Marked
import com.echoledger.mobile.madad.people.shownLanguage
import com.echoledger.mobile.ui.v2.components.EchoBanner
import com.echoledger.mobile.ui.v2.components.EchoBannerKind
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

private const val CONFIRM = "confirm"
private const val KEEP = "keep"

/** Whether "Check and send" can go anywhere now. */
internal val CallPage.canCheck: Boolean get() = check != null || canWant || state == "waiting"

/**
 * "What now?" (picture 65): what goes out by itself, nothing; the two ways, what Madad heard, and three buttons. The best way
 * is marked by the server's rule. With one side recorded nothing is marked, because every line needs our user's own look.
 */
@Composable
internal fun ColumnScope.WhatNow(page: CallPage, desk: CallDesk) {
    val c = EchoV2.colors
    val words = page.words
    PageTitle(words.say("now"), words.say("now_text"))
    Refused(desk)
    if (page.note.isNotBlank()) {
        val failed = page.state == "failed" && page.check == null
        EchoBanner(page.note, if (failed) EchoBannerKind.Warning else EchoBannerKind.Info)
    }
    // Why "Keep it for me" is marked, in the words of the web. After it went out that helps nobody.
    if (page.marked == KEEP && page.state != "sent" && page.because.isNotBlank()) EchoBanner(page.because, EchoBannerKind.Info)
    when {
        page.state == "who" -> Voices(page, desk)
        page.state == "waiting" -> Making(page)
        page.state == "sent" -> Marked(EchoIcons.Check, words.say("sent"), c.success)
        else -> Confirm(page, desk)
    }
    if (page.state !in setOf("who", "waiting", "sent")) ToSign(page)
    if (page.heard.isNotEmpty()) {
        CardBox(null) {
            Marked(EchoIcons.Assist, words.say("heard"), c.accentText)
            if (page.heardNote.isNotBlank()) Line(page.heardNote, EchoV2.type.meta, color = c.textSecondary)
            Column { ToldRows(page.heard, words.say("has_question")) }
        }
    }
}

/** The buttons under "What now?". */
@Composable
internal fun ColumnScope.WhatNowButtons(page: CallPage, desk: CallDesk, onKeep: () -> Unit, onAnswer: (String) -> Unit) {
    val words = page.words
    if (page.state == "sent" && page.page != null) {
        WideButton(words.say("see_send"), { onAnswer(page.page) }, main = true)
        return
    }
    val best = page.marked == CONFIRM
    WideButton(
        words.say("check_and_send"),
        { desk.check() },
        main = true,
        kind = if (best) EchoButtonKind.Primary else EchoButtonKind.Secondary,
        enabled = page.canCheck,
        loading = desk.busy == "want" || (desk.going && page.state == "waiting"),
        icon = EchoIcons.Send
    )
    SideBySide(listOf(true, false)) { copy, place ->
        if (copy) {
            WideButton(words.say("copy"), { desk.check(onlyCopy = true) }, place, enabled = page.canCheck && desk.busy == null)
        } else {
            val kept = page.marked == KEEP
            WideButton(words.say("keep"), onKeep, place, kind = if (kept) EchoButtonKind.Primary else EchoButtonKind.Secondary)
        }
    }
}

/** "Summary to confirm", with a mark where it is the best way for this call. */
@Composable
private fun Confirm(page: CallPage, desk: CallDesk) {
    val c = EchoV2.colors
    val words = page.words
    val best = page.marked == CONFIRM
    val shape = RoundedCornerShape(EchoTokens.Phone.cardRadius)
    Column(
        Modifier
            .fillMaxWidth()
            .clip(shape)
            .background(if (best) c.accentSoft else c.bgSurface)
            .border(if (best) EchoTokens.Border.strong else EchoTokens.Border.hairline, if (best) c.accent else c.borderDefault, shape)
            .clickable(enabled = page.canCheck && desk.busy == null, role = Role.Button) { desk.check() }
            .padding(EchoTokens.Space.s16),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
    ) {
        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)) {
            Sign(Icons.Outlined.DoneAll, if (best) c.accent else c.bgSubtle, if (best) c.textOnAccent else c.textPrimary)
            Line(words.say(CONFIRM), EchoV2.type.titleS, Modifier.weight(1f))
            if (best) Badge(words.say("better"), c.accent, c.textOnAccent)
        }
        Line(page.confirmText, EchoV2.type.meta, color = c.textSecondary)
    }
}

/** "Agreement to sign" is there to be seen, and says that it is not ready. */
@Composable
private fun ToSign(page: CallPage) {
    val c = EchoV2.colors
    val words = page.words
    CardBox(null) {
        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)) {
            Sign(Icons.Outlined.Draw, c.bgSubtle, c.textSecondary)
            Column(Modifier.weight(1f)) {
                Line(words.say("sign"), EchoV2.type.bodyStrong, color = c.textSecondary)
                Line(words.say("sign_for"), EchoV2.type.meta, color = c.textSecondary)
            }
        }
        Marked(Icons.Outlined.Schedule, words.say("soon"), c.textSecondary)
    }
}

/** The three steps while the page is made. Our user can leave, and it waits here. */
@Composable
private fun Making(page: CallPage) {
    val c = EchoV2.colors
    val words = page.words
    val now = page.step ?: 1
    CardBox(null, Modifier.semantics { liveRegion = LiveRegionMode.Polite }) {
        Line(words.say("making"), EchoV2.type.titleS)
        for (step in 1..STEPS) {
            val (icon, ink) = when {
                step < now -> EchoIcons.Check to c.success
                step == now -> Icons.Outlined.Schedule to c.accentText
                else -> Icons.Outlined.Schedule to c.textSecondary
            }
            Row(horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8), verticalAlignment = Alignment.CenterVertically) {
                Icon(icon, null, Modifier.size(EchoTokens.Icon.md), tint = ink)
                Line(
                    words.say("making_$step"),
                    if (step == now) EchoV2.type.bodyStrong else EchoV2.type.body,
                    color = if (step > now) c.textSecondary else c.textPrimary
                )
            }
        }
        Line(words.say("leave"), EchoV2.type.meta, color = c.textSecondary)
    }
}

/** Both voices are on one track: our user says which one is theirs. */
@Composable
private fun Voices(page: CallPage, desk: CallDesk) {
    val c = EchoV2.colors
    val words = page.words
    CardBox(null) {
        Line(words.say("whose"), EchoV2.type.titleS)
        Line(words.say("whose_text"), EchoV2.type.meta, color = c.textSecondary)
    }
    for (voice in page.voices) {
        CardBox(null) {
            for (line in voice.lines) {
                Column {
                    if (line.at.isNotBlank()) Line(line.at, EchoV2.type.meta, color = c.textSecondary)
                    Line(line.words, EchoV2.type.body, saidIn = shownLanguage(line.words))
                }
            }
            EchoButton(
                words.say("my_voice"),
                { desk.mine(voice.voice) },
                kind = EchoButtonKind.Secondary,
                loading = desk.busy == "voice${voice.voice}",
                enabled = desk.busy == null
            )
        }
    }
}

private const val STEPS = 3
