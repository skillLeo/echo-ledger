package com.echoledger.mobile.madad.after

import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.runtime.Composable
import androidx.compose.ui.text.input.KeyboardType
import com.echoledger.mobile.madad.SideBySide
import com.echoledger.mobile.madad.people.CardBox
import com.echoledger.mobile.madad.people.Line
import com.echoledger.mobile.madad.people.shownLanguage
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoSwitch
import com.echoledger.mobile.ui.v2.components.EchoTextField
import com.echoledger.mobile.ui.v2.theme.EchoV2

/**
 * What goes out beside the link: the message, which our user can write anew, what it means where it is in another language,
 * and the lock. Without a phone number of theirs the server asks for its last digits, or the lock goes off.
 */
@Composable
internal fun SendLetter(message: String, means: String, lockText: String, words: Map<String, String>, letter: Letter, onlyPaper: Boolean) {
    // The PDF goes without a link and without a message.
    if (onlyPaper) return
    val c = EchoV2.colors
    CardBox(null) {
        EchoTextField(
            letter.typed ?: message,
            { letter.typed = it.take(LONGEST).takeIf { text -> text != message } },
            words.say("send_message"),
            singleLine = false
        )
        // It says what was written for them, so not a word of it holds for a text of our user's own.
        if (letter.typed == null && means.isNotBlank()) {
            Column {
                Line(words.say("send_means"), EchoV2.type.meta, color = c.textSecondary)
                Line(means, EchoV2.type.body, color = c.textSecondary, saidIn = shownLanguage(means))
            }
        }
        EchoSwitch(letter.locks, { letter.locks = it }, words.say("send_lock"), supporting = lockText, icon = EchoIcons.Lock)
        val asks = letter.asksDigits
        if (asks != null && letter.locks) {
            Line(asks, EchoV2.type.meta, color = c.warning)
            EchoTextField(
                letter.digits,
                { typed -> letter.digits = typed.mapNotNull { it.digitToIntOrNull() }.take(DIGITS).joinToString("") },
                words.say("digits"),
                keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Number)
            )
        }
    }
}

/** WhatsApp first, then the share sheet with the link, or with the PDF. On a phone without WhatsApp the share sheet is first. */
@Composable
internal fun ColumnScope.SendButtons(
    words: Map<String, String>,
    busy: String?,
    letter: Letter,
    hasWhatsApp: Boolean,
    onlyPaper: Boolean = false,
    onSend: (How) -> Unit
) {
    fun free(how: How) = busy == null && (how == How.Paper || !letter.isEmpty)

    fun name(how: How) = when (how) {
        How.WhatsApp -> words.say("send_open_whatsapp")
        How.Link -> words.say("other_app")
        How.Paper -> words.say("share_pdf")
    }
    val main = when {
        onlyPaper -> How.Paper
        hasWhatsApp -> How.WhatsApp
        else -> How.Link
    }
    val icon = when (main) {
        How.WhatsApp -> EchoIcons.WhatsApp
        How.Link -> EchoIcons.Share
        How.Paper -> EchoIcons.Send
    }
    WideButton(name(main), { onSend(main) }, main = true, enabled = free(main), loading = busy?.startsWith(main.name) == true, icon = icon)
    if (main == How.WhatsApp) Line(words.say("send_note_whatsapp"), EchoV2.type.meta, color = EchoV2.colors.textSecondary)
    val others = if (onlyPaper) emptyList() else listOf(How.Link, How.Paper).filter { it != main }
    SideBySide(others) { how, place ->
        WideButton(name(how), { onSend(how) }, place, enabled = free(how), loading = busy?.startsWith(how.name) == true)
    }
}

/** After it went out: what happened to it for each person, and the one thing that helps now. */
@Composable
internal fun ColumnScope.Sending(page: SendPage, desk: SendDesk) {
    val c = EchoV2.colors
    val words = page.words
    PageTitle(page.title, page.text)
    Refused(desk)
    for (one in page.people) {
        CardBox(null) {
            if (page.people.size > 1) Line(one.name, EchoV2.type.bodyStrong)
            Column { for (line in one.happened) Line(line, EchoV2.type.body) }
            // Nobody is asked about a page that takes no answer any more.
            if (page.state == "waiting") {
                when (one.asks) {
                    "press" -> Question(words.say("send_press_question"), words.say("send_press_text")) {
                        WideButton(words.say("send_press_yes"), { desk.pressed(one.id) }, enabled = desk.busy == null)
                        WideButton(words.say("send_press_no"), { desk.send(one.way, one.id, again = true) }, enabled = desk.busy == null)
                    }

                    "reminder" -> Question(words.say("send_remind_question"), words.say("send_remind_text")) {
                        Line(one.reminder, EchoV2.type.body, saidIn = shownLanguage(one.reminder))
                        if (one.reminderMeans.isNotBlank()) Line(one.reminderMeans, EchoV2.type.meta, color = c.textSecondary)
                        val name = if (one.way == How.WhatsApp) words.say("send_open_whatsapp") else words.say("send_share")
                        WideButton(name, { desk.send(one.way, one.id, reminder = true) }, enabled = desk.busy == null)
                    }
                }
                if (one.later.isNotBlank()) Line(one.later, EchoV2.type.meta, color = c.textSecondary)
            }
        }
    }
    if (page.state != "over" && page.state != "ended" && page.people.isNotEmpty()) {
        SendLetter(page.message, page.means, page.people.first().lockText, words, desk.letter, onlyPaper = false)
    }
}

/** With one person the buttons send to them; with several, each has their own: WhatsApp opens for one at a time. */
@Composable
internal fun ColumnScope.SendingButtons(page: SendPage, desk: SendDesk, hasWhatsApp: Boolean) {
    val words = page.words
    if (page.state == "waiting") Line(words.say("send_again"), EchoV2.type.meta, color = EchoV2.colors.textSecondary)
    if (page.people.size <= 1) {
        SendButtons(words, desk.busy, desk.letter, hasWhatsApp) { desk.send(it, page.people.firstOrNull()?.id) }
        return
    }
    val how = if (hasWhatsApp) How.WhatsApp else How.Link
    for (one in page.people) {
        WideButton(
            one.name,
            { desk.send(how, one.id) },
            enabled = desk.busy == null && !desk.letter.isEmpty,
            loading = desk.busy == how.name + one.id,
            icon = if (hasWhatsApp) EchoIcons.WhatsApp else EchoIcons.Share
        )
    }
}

private val SendPage.Person.way: How get() = if (byWhatsapp) How.WhatsApp else How.Link

@Composable
private fun Question(title: String, text: String, answers: @Composable () -> Unit) {
    Column {
        Line(title, EchoV2.type.bodyStrong)
        Line(text, EchoV2.type.meta, color = EchoV2.colors.textSecondary)
    }
    answers()
}

/** As the server takes it. */
private const val LONGEST = 500
private const val DIGITS = 4
