package com.echoledger.mobile.madad.after

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.padding
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import com.echoledger.mobile.R
import com.echoledger.mobile.madad.own
import com.echoledger.mobile.madad.people.Buttons
import com.echoledger.mobile.madad.people.CardBox
import com.echoledger.mobile.madad.people.Line
import com.echoledger.mobile.madad.people.LocalPeopleWords
import com.echoledger.mobile.madad.people.Marked
import com.echoledger.mobile.madad.people.ToneBox
import com.echoledger.mobile.madad.people.shownLanguage
import com.echoledger.mobile.ui.design.DatePickerDialog
import com.echoledger.mobile.ui.v2.components.EchoBanner
import com.echoledger.mobile.ui.v2.components.EchoBannerKind
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoCheckbox
import com.echoledger.mobile.ui.v2.components.EchoIconButton
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoRadio
import com.echoledger.mobile.ui.v2.components.EchoSelect
import com.echoledger.mobile.ui.v2.components.EchoTextField
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.ProvidePageLook
import com.echoledger.mobile.ui.v2.theme.rememberPageLook
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneOffset
import java.time.format.DateTimeParseException
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.contentOrNull

/** The question of a line that only waits for its tick stands beside the line, not over the page. */
internal val CallPage.Sheet.asked: CallPage.Question?
    get() = question?.takeUnless { each && it.presses.any { press -> (press.with["ask"] as? JsonPrimitive)?.contentOrNull == LOOK } }

/** The page can go out: nothing is asked any more, and something stands on it. */
internal val CallPage.Sheet.ready: Boolean get() = asked == null && seen != null

/**
 * "Check": the page as the other person will read it, one question at a time over it, and each line opens to be changed.
 * With one side recorded every line has its own tick, and one without it stays off the page.
 */
@Composable
internal fun ColumnScope.Check(page: CallPage, sheet: CallPage.Sheet, desk: CallDesk, onHear: ((Long) -> Unit)?) {
    val words = page.words
    var editing by remember { mutableStateOf<String?>(null) }
    PageTitle(words.say("check"), if (desk.copy) words.say("copy_text") else "")
    if (sheet.each && page.because.isNotBlank()) EchoBanner(page.because, EchoBannerKind.Info)
    if (editing == null) Refused(desk)
    sheet.asked?.let { question -> Asked(question, page, desk) { editing = question.id } }
    CardBox(null) {
        Column {
            Line(sheet.title, EchoV2.type.titleS)
            if (sheet.call.isNotBlank()) Line(sheet.call, EchoV2.type.meta, color = EchoV2.colors.textSecondary, saidIn = sheet.language)
        }
        for (group in sheet.groups) {
            if (group.title.isNotBlank()) Line(group.title, EchoV2.type.section, color = EchoV2.colors.accentText)
            for (row in group.rows) OneLine(row, sheet, page, desk, onHear) { editing = row.id }
        }
    }
    Line(words.say("all_from_calls"), EchoV2.type.meta, color = EchoV2.colors.textSecondary)
    if (sheet.out.isNotEmpty()) {
        CardBox(null) {
            Line(words.say("you_left"), EchoV2.type.section, color = EchoV2.colors.textSecondary)
            for (one in sheet.out) LeftOut(one, words, desk)
        }
    }
    if (sheet.ready) sheet.send?.let { SendLetter(it.message, it.means, it.lockText, words, desk.letter, desk.copy) }

    val row = editing?.let { id -> sheet.groups.flatMap { it.rows }.firstOrNull { it.id == id } }
    if (row?.edit != null) {
        EchoBottomSheet(onDismiss = { editing = null }, title = words.say("edit")) {
            EditLine(row, row.edit, sheet, page, desk) { editing = null }
        }
    }
}

@Composable
internal fun ColumnScope.CheckButtons(page: CallPage, desk: CallDesk, hasWhatsApp: Boolean) =
    SendButtons(page.words, desk.busy, desk.letter, hasWhatsApp, onlyPaper = desk.copy) { desk.send(it) }

@Composable
private fun LeftOut(one: CallPage.LeftOut, words: Map<String, String>, desk: CallDesk) = Row(
    verticalAlignment = Alignment.CenterVertically,
    horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
) {
    val back = Press(words.say("put_back"), "back", one.id)
    Line(own(one.name), EchoV2.type.body, Modifier.weight(1f), color = EchoV2.colors.textSecondary)
    EchoButton(back.text, { desk.change(back) }, kind = EchoButtonKind.Quiet, enabled = desk.busy == null)
}

@Composable
private fun OneLine(
    row: CallPage.Row,
    sheet: CallPage.Sheet,
    page: CallPage,
    desk: CallDesk,
    onHear: ((Long) -> Unit)?,
    onEdit: () -> Unit
) {
    val c = EchoV2.colors
    val words = page.words
    val free = desk.busy == null
    Column {
        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
            Column(Modifier.weight(1f)) {
                val about = listOf(row.who, row.about).filter { it.isNotBlank() }.joinToString(" · ")
                if (about.isNotBlank()) Line(about, EchoV2.type.meta, color = c.textSecondary, saidIn = sheet.language)
                if (row.says.isNotBlank()) Line(row.says, EchoV2.type.bodyStrong, saidIn = sheet.language)
                for (small in row.small) Line(small, EchoV2.type.meta, color = c.textSecondary, saidIn = sheet.language)
                if (row.means.isNotBlank()) Line(own(row.means), EchoV2.type.meta, color = c.textSecondary)
            }
            if (row.startMs != null && onHear != null) {
                val name = LocalPeopleWords.current.of(R.string.md_af_hear, row.minute.orEmpty())
                EchoIconButton(EchoIcons.Play, name, { onHear(row.startMs) }, tint = c.textSecondary)
            }
            if (row.edit != null) {
                EchoIconButton(EchoIcons.Rename, words.say("change"), onEdit, enabled = free, tint = c.textSecondary)
            }
        }
        if (row.onlyYou.isNotEmpty()) {
            Column(Modifier.padding(vertical = EchoTokens.Space.s4), verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)) {
                OnlyYou(words.say("only"))
                for (said in row.onlyYou) Line(own(said), EchoV2.type.meta, color = c.textSecondary)
            }
        }
        when {
            // A tick that is taken away leaves the line out, and "Put it back" is one press away.
            sheet.each && row.edit != null && (row.tick != null || row.ready) -> {
                val out = Press("", "out", row.id)
                val yes = row.tick?.text ?: words.say("yes")
                fun tick(on: Boolean) {
                    if (on) row.tick?.let { desk.change(it) } else desk.change(out)
                }
                EchoCheckbox(row.tick == null, ::tick, yes, enabled = free)
            }

            row.held.isNotBlank() -> Marked(EchoIcons.Warning, row.held, c.warning)
        }
        row.gift?.let { EchoButton(it.text, { desk.change(it) }, kind = EchoButtonKind.Quiet, enabled = free) }
    }
}

/** One question, with everything that one press says yes to, and an answer on every button. */
@Composable
private fun Asked(question: CallPage.Question, page: CallPage, desk: CallDesk, onEdit: () -> Unit) {
    val c = EchoV2.colors
    val words = page.words
    var name by desk.fields.typed("name ${question.id}") { "" }
    var picking by remember(question) { mutableStateOf(false) }
    ToneBox(c.warningSoft, c.warning, Modifier.semantics { liveRegion = LiveRegionMode.Polite }) {
        Column {
            if (question.count.isNotBlank()) Line(question.count, EchoV2.type.meta, color = c.warning)
            Line(question.title, EchoV2.type.titleS)
        }
        if (question.quote.isNotBlank()) {
            Line("“${question.quote}”", EchoV2.type.body, color = c.textSecondary, saidIn = shownLanguage(question.quote))
        }
        for (part in question.parts) {
            Column {
                if (part.asks.isNotBlank()) Line(part.asks, EchoV2.type.meta, color = c.textSecondary)
                if (part.says.isNotBlank()) Line(own(part.says), EchoV2.type.bodyStrong)
            }
        }
        if (question.person) {
            Line(words.say("ask_person_text"), EchoV2.type.meta, color = c.textSecondary)
            EchoTextField(name, { name = it.take(LONGEST_NAME) }, words.say("name"))
            val take = Press(words.say("take_name"), "person", question.id)
            WideButton(
                take.text,
                { desk.change(take, mapOf("name" to JsonPrimitive(name.trim()))) },
                enabled = name.isNotBlank() && desk.busy == null,
                loading = desk.busy == desk.nameOf(take)
            )
        }
        Buttons {
            for (press in question.presses) {
                EchoButton(
                    LocalPeopleWords.current.drawn(press.text),
                    { desk.change(press) },
                    kind = EchoButtonKind.Secondary,
                    enabled = desk.busy == null,
                    loading = desk.busy == desk.nameOf(press)
                )
            }
            if (question.day != null) {
                EchoButton(words.say("another_day"), { picking = true }, kind = EchoButtonKind.Secondary, enabled = desk.busy == null)
            }
            if (question.edit) EchoButton(words.say("change"), onEdit, kind = EchoButtonKind.Quiet, enabled = desk.busy == null)
        }
    }
    if (picking && question.day != null) {
        PickDay("", words, onDismiss = { picking = false }) { day ->
            picking = false
            desk.change(question.day, mapOf("date" to JsonPrimitive(day)))
        }
    }
}

/** One line in its fields: the words in each language of the page, and what stands for itself, the amount and the day. */
@Composable
private fun EditLine(row: CallPage.Row, edit: CallPage.Edit, sheet: CallPage.Sheet, page: CallPage, desk: CallDesk, onDone: () -> Unit) {
    val words = page.words
    var label by remember(row.id) { mutableStateOf(edit.label) }
    var text by remember(row.id) { mutableStateOf(edit.text) }
    var typed by remember(row.id) {
        val now = mapOf("money" to edit.money, "unit" to edit.unit, "percent" to edit.percent, "date" to edit.date, "time" to edit.time)
        mutableStateOf(now)
    }
    var who by remember(row.id) { mutableStateOf(edit.who) }
    var why by remember(row.id) { mutableStateOf<String?>(null) }
    fun type(name: String, value: String) {
        typed = typed + (name to value)
    }
    Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)) {
        if (edit.quote.isNotBlank()) {
            Column {
                Line(words.say("was_said"), EchoV2.type.meta, color = EchoV2.colors.textSecondary)
                Line("“${edit.quote}”", EchoV2.type.body, saidIn = shownLanguage(edit.quote))
            }
        }
        Refused(desk)
        val two = maxOf(label.size, text.size) > 1
        for ((language, value) in label) {
            EchoTextField(value, { label = label + (language to it) }, named(words.say("words"), language.takeIf { two }))
        }
        for ((language, value) in text) {
            EchoTextField(value, { text = text + (language to it) }, named(words.say("words"), language.takeIf { two }), singleLine = false)
        }
        if (two) Line(words.say("words_two"), EchoV2.type.meta, color = EchoV2.colors.textSecondary)
        if ("money" in edit.has) {
            EchoTextField(typed.getValue("money"), { type("money", it) }, words.say("amount"))
            val units = (listOf(typed.getValue("unit")) + sheet.units.keys).distinct()
            EchoSelect(words.say("unit"), units, typed.getValue("unit"), { type("unit", it) }, { sheet.units[it] ?: it })
        }
        if ("percent" in edit.has) EchoTextField(typed.getValue("percent"), { type("percent", it) }, words.say("percent"))
        if ("date" in edit.has) DayField(typed.getValue("date"), words.say("date"), words) { type("date", it) }
        if ("time" in edit.has) EchoTextField(typed.getValue("time"), { type("time", it) }, words.say("time"), placeholder = CLOCK)
        if (edit.who != null) {
            Column {
                Line(words.say("who"), EchoV2.type.section)
                EchoRadio(who == "me", { who = "me" }, words.say("me"))
                EchoRadio(who == "them", { who = "them" }, page.call.person)
            }
        }
        if (!edit.mine) {
            Column {
                Line(words.say("why"), EchoV2.type.section)
                EchoRadio(why == "said", { why = "said" }, words.say("why_said"))
                EchoRadio(why == "want", { why = "want" }, words.say("why_want"), supporting = words.say("why_text"))
            }
        }
        val save = Press(words.say("save"), "edit", row.id)
        val out = Press(words.say("leave_out"), "out", row.id)
        WideButton(
            save.text,
            {
                val fields = typed.mapValues<String, String, JsonElement> { JsonPrimitive(it.value.trim()) } + mapOf(
                    "label" to JsonObject(label.mapValues { JsonPrimitive(it.value) }),
                    "text" to JsonObject(text.mapValues { JsonPrimitive(it.value) })
                ) + listOfNotNull(who?.let { "who" to JsonPrimitive(it) }, why?.let { "why" to JsonPrimitive(it) })
                desk.change(save, fields, onDone)
            },
            main = true,
            enabled = desk.busy == null,
            loading = desk.busy == desk.nameOf(save)
        )
        WideButton(out.text, { desk.change(out, done = onDone) }, enabled = desk.busy == null, loading = desk.busy == desk.nameOf(out))
    }
}

/** "In a few words · العربية". */
private fun named(name: String, language: String?): String = listOfNotNull(name, language?.let { LANGUAGES[it] ?: it }).joinToString(" · ")

/** A day, picked in the calendar and never typed. */
@Composable
internal fun DayField(day: String, name: String, words: Map<String, String>, onPick: (String) -> Unit) {
    var picking by remember { mutableStateOf(false) }
    val shown = LocalPeopleWords.current.date(day) ?: day
    Column {
        Line(name, EchoV2.type.meta, color = EchoV2.colors.textSecondary)
        EchoButton(shown.ifBlank { words.say("another_day") }, { picking = true }, kind = EchoButtonKind.Secondary)
    }
    if (picking) {
        PickDay(day, words, onDismiss = { picking = false }) {
            picking = false
            onPick(it)
        }
    }
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun PickDay(day: String, words: Map<String, String>, onDismiss: () -> Unit, onPick: (String) -> Unit) {
    val start = try {
        LocalDate.parse(day)
    } catch (_: DateTimeParseException) {
        null
    }
    val state = androidx.compose.material3.rememberDatePickerState(
        initialSelectedDateMillis = start?.atStartOfDay(ZoneOffset.UTC)?.toInstant()?.toEpochMilli()
    )
    val look = rememberPageLook()
    val people = LocalPeopleWords.current
    DatePickerDialog(
        onDismissRequest = onDismiss,
        confirmButton = {
            EchoButton(people.of(R.string.md_pe_save), {
                val picked = state.selectedDateMillis
                if (picked == null) onDismiss() else onPick(Instant.ofEpochMilli(picked).atZone(ZoneOffset.UTC).toLocalDate().toString())
            }, kind = EchoButtonKind.Quiet)
        },
        dismissButton = { EchoButton(people.of(R.string.md_pe_cancel), onDismiss, kind = EchoButtonKind.Quiet) }
    ) { ProvidePageLook(look) { androidx.compose.material3.DatePicker(state = state) } }
}

/** The server's name for "only one side was recorded, so look at this line yourself". */
private const val LOOK = "look"
private const val LONGEST_NAME = 120

/** How a time is typed. */
private const val CLOCK = "16:00"
private val LANGUAGES = mapOf("en" to "English", "ar" to "العربية", "ur" to "اردو")
