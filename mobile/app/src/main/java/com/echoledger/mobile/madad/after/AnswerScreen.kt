package com.echoledger.mobile.madad.after

import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.DoneAll
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.style.TextDecoration
import com.echoledger.mobile.madad.SideBySide
import com.echoledger.mobile.madad.own
import com.echoledger.mobile.madad.people.CardBox
import com.echoledger.mobile.madad.people.Line
import com.echoledger.mobile.madad.people.Marked
import com.echoledger.mobile.madad.people.ToneBox
import com.echoledger.mobile.madad.people.shownLanguage
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoTextField
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/** What the answer page leads to. */
internal class AnswerWays(
    val onHear: ((recording: String, atMs: Long) -> Unit)?,
    /** The project, to plan a call. */
    val onProject: ((String) -> Unit)?,
    /** A short message about the page, by WhatsApp or another app. */
    val onTell: () -> Unit
)

/**
 * The answer of the other person (picture 66). One change stands on the screen at a time: before in red, new in green under
 * it, what was really said in the call, and three answers. After the last one our user reads their whole answer once.
 */
@Composable
internal fun ColumnScope.Answer(page: AnswerPage, desk: AnswerDesk, ways: AnswerWays) {
    val words = page.words
    val change = desk.now
    if (page.screen == "changes" && desk.last) {
        YourAnswer(page, desk)
        return
    }
    PageTitle(page.title, page.text)
    if (!desk.offering) Broken(desk)
    if (page.screen == "changes" && change != null) {
        if (page.changes.size > 1) Line(own("${desk.at + 1} / ${page.changes.size}"), EchoV2.type.meta, color = EchoV2.colors.textSecondary)
        if (change.voice.isNotBlank()) CardBox(null) { Marked(EchoIcons.VoiceNote, change.voice, EchoV2.colors.accentText) }
        OneChange(change, page, desk, ways)
        return
    }
    if (page.lines.isNotEmpty()) CardBox(null) { Column { ToldRows(page.lines) } }
    if (page.screen == "agreed") Marked(EchoIcons.Lock, words.say("locked"), EchoV2.colors.textSecondary)
}

@Composable
private fun OneChange(change: AnswerPage.Change, page: AnswerPage, desk: AnswerDesk, ways: AnswerWays) {
    val c = EchoV2.colors
    val words = page.words
    CardBox(null) {
        Column {
            Line(own(change.about), EchoV2.type.titleS)
            if (change.why.isNotBlank()) Line(own(change.why), EchoV2.type.meta, color = c.textSecondary)
        }
        if (change.old.isNotBlank()) {
            val struck = EchoV2.type.body.copy(textDecoration = TextDecoration.LineThrough)
            Side("− ${words.say("before")}", change.old, c.danger, c.dangerSoft, struck)
        }
        Side("+ ${words.say("after")}", change.new, c.success, c.successSoft, EchoV2.type.titleM)
        if (change.also.isNotEmpty()) {
            Column {
                Line(words.say("also_says"), EchoV2.type.meta, color = c.textSecondary)
                for (one in change.also) Line(one, EchoV2.type.body, saidIn = shownLanguage(one))
            }
        }
        for (one in change.does) Line(own(one), EchoV2.type.meta, color = c.textSecondary)
        for (rule in change.rules) Marked(EchoIcons.Warning, rule.text, if (rule.breaks) c.danger else c.warning)
        if (change.call.isNotEmpty() || change.rules.isNotEmpty()) InTheCall(change, page, ways)
    }
    if (desk.offering) Offer(change, page, desk)
}

/** Before or after, on its own colour, with its sign and its word: never by colour alone. */
@Composable
private fun Side(name: String, value: String, ink: Color, ground: Color, style: TextStyle) {
    val shape = RoundedCornerShape(EchoTokens.Phone.rowRadius)
    Column(
        Modifier
            .fillMaxWidth()
            .background(ground, shape)
            .border(EchoTokens.Border.hairline, ink, shape)
            .padding(horizontal = EchoTokens.Space.s12, vertical = EchoTokens.Space.s8),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s2)
    ) {
        Line(name, EchoV2.type.label, color = ink)
        Line(own(value), style)
    }
}

/** What was said in the call, for our user alone: the other person gets no quote, no minute and no rule. */
@Composable
private fun InTheCall(change: AnswerPage.Change, page: AnswerPage, ways: AnswerWays) {
    val c = EchoV2.colors
    val words = page.words
    for (place in change.call) {
        Column {
            Line(place.text, EchoV2.type.meta, color = c.textSecondary)
            if (place.quote.isNotBlank()) Line("“${place.quote}”", EchoV2.type.meta, saidIn = shownLanguage(place.quote))
            if (place.startMs != null && page.recording != null && ways.onHear != null) {
                EchoButton(
                    words.say("listen"),
                    { ways.onHear.invoke(page.recording, place.startMs) },
                    kind = EchoButtonKind.Quiet,
                    icon = EchoIcons.Play
                )
            }
        }
    }
    Marked(EchoIcons.Lock, words.say("only_you_see"), c.success)
}

/** Something else than was asked for: an amount, a percentage, a day or a time. */
@Composable
private fun Offer(change: AnswerPage.Change, page: AnswerPage, desk: AnswerDesk) {
    val words = page.words
    var typed by desk.fields.typed(AnswerDesk.offerOf(change.id)) {
        desk.typed[change.id] ?: change.fields.associate { it.part to it.now }
    }
    CardBox(null, strong = true) {
        Line(words.say("your_offer"), EchoV2.type.titleS)
        Broken(desk)
        for (field in change.fields) {
            val now = typed[field.part].orEmpty()
            if (field.part == "date") {
                DayField(now, field.name, words) { typed = typed + (field.part to it) }
            } else {
                EchoTextField(
                    now,
                    { typed = typed + (field.part to it) },
                    field.name,
                    keyboardOptions = KeyboardOptions(keyboardType = if (field.part == "time") KeyboardType.Text else KeyboardType.Decimal)
                )
            }
        }
        val parts = change.fields.map { it.part }
        if ("money" in parts && "percent" in parts) {
            Line(words.say("one_is_enough"), EchoV2.type.meta, color = EchoV2.colors.textSecondary)
        }
        WideButton(
            words.say("take_line"),
            { desk.choose(AnswerDesk.OFFER, typed.mapValues { it.value.trim() }.filterValues { it.isNotEmpty() }) },
            enabled = desk.busy == null && typed.any { it.value.isNotBlank() },
            loading = desk.busy == "look"
        )
    }
}

/** The whole answer once more, with its text, before it goes out. */
@Composable
private fun ColumnScope.YourAnswer(page: AnswerPage, desk: AnswerDesk) {
    val c = EchoV2.colors
    val words = page.words
    PageTitle(words.say("your_answer"), words.say("sees_new"))
    Broken(desk)
    CardBox(null) {
        for (change in page.changes) {
            val how = desk.chosen[change.id]
            val said = change.ways.firstOrNull { it.`do` == how }?.text.orEmpty()
            val offer = desk.typed[change.id]?.values?.joinToString(" · ").orEmpty()
            Column {
                Line(own(change.about), EchoV2.type.meta, color = c.textSecondary)
                Line(
                    own(listOf(said, if (how == AnswerDesk.ACCEPT) change.new else offer).filter { it.isNotBlank() }.joinToString(": ")),
                    EchoV2.type.bodyStrong
                )
            }
        }
    }
    CardBox(null) {
        Line(words.say(if (page.fair) "fair" else "yours"), EchoV2.type.titleS)
        if (!page.fair) Line(words.say("yours_text"), EchoV2.type.meta, color = c.textSecondary)
        EchoTextField(desk.note, { desk.note = it.take(LONGEST) }, words.say("yours"), singleLine = false)
        // It says what was written for them, so not a word of it holds for a text of our user's own.
        val fair = desk.fair
        if (fair != null && fair.means.isNotBlank() && desk.note == fair.note) {
            Column {
                Line(words.say("fair_means"), EchoV2.type.meta, color = c.textSecondary)
                Line(fair.means, EchoV2.type.body, color = c.textSecondary)
            }
        }
        Line(words.say("fair_leaves"), EchoV2.type.meta, color = c.textSecondary)
    }
}

/** Why nothing was sent. Where it breaks a rule of our user's own, they can want it anyway. */
@Composable
private fun Broken(desk: AnswerDesk) {
    val why = desk.refusal
    if (why == null || why.sure.isBlank()) {
        Refused(desk)
        return
    }
    val c = EchoV2.colors
    ToneBox(c.dangerSoft, c.danger) {
        Line(why.text.orEmpty(), EchoV2.type.bodyStrong)
        for (rule in why.rules) Line("“$rule”", EchoV2.type.body, saidIn = shownLanguage(rule))
        WideButton(why.sureText, { desk.reply(why.sure) }, kind = EchoButtonKind.Danger, enabled = desk.busy == null)
    }
}

/** Whether this screen has buttons along the bottom. */
internal val AnswerPage.answers: Boolean get() = screen in setOf("changes", "no", "waiting", "agreed")

@Composable
internal fun ColumnScope.AnswerButtons(page: AnswerPage, desk: AnswerDesk, ways: AnswerWays) {
    val words = page.words
    val free = desk.busy == null
    var sure by remember(page.screen) { mutableStateOf(false) }
    when (page.screen) {
        "changes" -> when {
            desk.last -> WideButton(
                words.say("send"),
                { desk.reply() },
                main = true,
                enabled = free,
                loading = desk.busy == "reply",
                icon = EchoIcons.Send
            )

            else -> desk.now?.let { ChangeButtons(it, page, desk) }
        }

        "no" -> {
            if (ways.onProject != null) {
                WideButton(words.say("way_call_do"), { ways.onProject.invoke(page.projectId) }, main = true)
                Line(words.say("way_call_text"), EchoV2.type.meta, color = EchoV2.colors.textSecondary)
            }
            WideButton(words.say("way_close"), { desk.end(takeBack = false) }, enabled = free, loading = desk.busy == "end")
            Line(words.say("way_close_text"), EchoV2.type.meta, color = EchoV2.colors.textSecondary)
        }

        "waiting" -> {
            WideButton(words.say("tell"), ways.onTell, main = true, enabled = free, icon = EchoIcons.Send)
            if (sure) {
                Line(words.say("take_back_text"), EchoV2.type.meta, color = EchoV2.colors.textSecondary)
                WideButton(words.say("take_back_do"), { desk.end(takeBack = true) }, kind = EchoButtonKind.Danger, enabled = free)
            } else {
                WideButton(words.say("take_back"), { sure = true }, enabled = free)
            }
        }

        "agreed" -> WideButton(
            words.say("share_pdf"),
            { desk.share() },
            main = true,
            enabled = free,
            loading = desk.busy == "paper",
            icon = EchoIcons.Share
        )
    }
}

@Composable
private fun ColumnScope.ChangeButtons(change: AnswerPage.Change, page: AnswerPage, desk: AnswerDesk) {
    val words = page.words
    val free = desk.busy == null
    val accept = change.ways.firstOrNull { it.`do` == AnswerDesk.ACCEPT }
    if (accept != null) {
        if (desk.endsIt && page.changes.size > 1) Line(words.say("at_once"), EchoV2.type.meta, color = EchoV2.colors.textSecondary)
        WideButton(
            if (desk.endsIt) words.say("accept_now") else accept.text,
            { desk.choose(AnswerDesk.ACCEPT) },
            main = true,
            enabled = free,
            loading = desk.busy == "reply" || desk.busy == "look",
            icon = Icons.Outlined.DoneAll
        )
    }
    SideBySide(change.ways.filter { it.`do` != AnswerDesk.ACCEPT }) { way, place ->
        val offers = way.`do` == AnswerDesk.OFFER
        WideButton(
            if (offers) words.say("something_else") else way.text,
            { if (offers) desk.offering = !desk.offering else desk.choose(way.`do`) },
            place,
            enabled = free
        )
    }
}

private const val LONGEST = 500
