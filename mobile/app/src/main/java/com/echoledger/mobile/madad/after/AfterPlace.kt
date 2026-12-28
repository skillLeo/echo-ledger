package com.echoledger.mobile.madad.after

import android.content.res.Resources
import androidx.activity.compose.BackHandler
import androidx.annotation.StringRes
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.compose.LocalLifecycleOwner
import androidx.lifecycle.repeatOnLifecycle
import com.echoledger.mobile.R
import com.echoledger.mobile.madad.people.Load
import com.echoledger.mobile.madad.people.LocalPeopleWords
import com.echoledger.mobile.madad.people.NoAnswer
import com.echoledger.mobile.madad.people.PeopleTheme
import com.echoledger.mobile.madad.people.Stale
import com.echoledger.mobile.madad.people.Trouble
import com.echoledger.mobile.madad.people.peopleLanguage
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.components.EchoErrorState
import com.echoledger.mobile.ui.v2.components.EchoRadio
import com.echoledger.mobile.ui.v2.components.EchoSkeletonList
import com.echoledger.mobile.ui.v2.components.formatClock
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.systemEchoLanguage
import com.echoledger.mobile.util.AppClock
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch

/** Where the pages after a call read, and where their buttons lead; everything around them is the app of today. */
class AfterAround(
    /** The server in the language of the app. */
    val source: (language: String) -> AfterSource,
    val door: AfterDoor,
    val onBack: () -> Unit,
    /** Opens a recording at a place, where this phone has it. */
    val onHear: ((recording: String, atMs: Long) -> Unit)? = null,
    /** "Keep it for me": nothing is sent, and the app does not ask about this call again. */
    val onKeep: (session: String) -> Unit = {},
    val onProject: ((String) -> Unit)? = null,
    /** When the app asks by itself; left out, there is no such choice on the page. */
    val asks: AskChoice? = null,
    /** The app's language was chosen in Settings, so the phone's own does not count. */
    val languageChosen: Boolean = false,
    /** Holds what was chosen and typed while they listen to the recording; left out, it goes with the page. */
    val kept: AfterKept? = null
)

/** When "What now?" comes by itself after a call. */
interface AskChoice {
    var asks: Asks
}

enum class Asks { Always, WithPrice, Never }

/** "What now?" of the call [session] (behind md_page, pictures 65 and 66), with "Check" and "Send" behind its first button. */
@Composable
fun CallAfterPlace(session: String, around: AfterAround, modifier: Modifier = Modifier) = AfterTheme(around) {
    val kept = around.kept ?: rememberAfterKept(session)
    var answer by kept.typed("answer of $session") { null as String? }
    val page = answer
    if (page == null) CallAfter(session, around, modifier) { answer = it } else AnswerAfter(page, around, modifier) { answer = null }
}

/** What the other person answered to the page [page]. */
@Composable
fun AnswerPlace(page: String, around: AfterAround, modifier: Modifier = Modifier) =
    AfterTheme(around) { AnswerAfter(page, around, modifier, around.onBack) }

@Composable
private fun AfterTheme(around: AfterAround, content: @Composable () -> Unit) {
    val app = if (systemEchoLanguage() == EchoLanguage.Urdu) "ur" else "en"
    val phone = Resources.getSystem().configuration.locales[0]?.language.orEmpty()
    PeopleTheme(peopleLanguage(app, phone, around.languageChosen), content)
}

@Composable
internal fun CallAfter(session: String, around: AfterAround, modifier: Modifier = Modifier, onAnswer: (String) -> Unit) {
    val language = LocalPeopleWords.current.language
    val scope = rememberCoroutineScope()
    val kept = around.kept ?: rememberAfterKept(session)
    val desk = remember(kept, session, language) {
        kept.keep("call $session $language") { CallDesk(session, around.source(language), around.door, kept.scope) }
    }
    var choosing by remember { mutableStateOf(false) }
    // Read as the page opens and each time the app comes back; while the page is made, every few seconds.
    val waits = desk.paper.answer?.state == "waiting"
    ReadAgain(desk.paper, waits)
    LaunchedEffect(desk.paper.now) { desk.arrived() }

    val sent = desk.send
    if (sent != null) {
        fun toNow() {
            desk.send = null
            desk.checking = false
            scope.launch { desk.paper.again() }
        }
        BackHandler { toNow() }
        SendAfter(sent, desk.paper.answer?.head(), around, modifier, ::toNow)
        return
    }

    fun back() {
        if (desk.checking) desk.checking = false else around.onBack()
    }
    BackHandler { back() }
    val page = desk.paper.answer
    val sheet = page?.check?.takeIf { desk.checking }
    val buttons: @Composable ColumnScope.() -> Unit = {
        when {
            page == null -> Unit
            sheet == null -> WhatNowButtons(page, desk, { around.onKeep(session) }, onAnswer)
            else -> CheckButtons(page, desk, around.door.hasWhatsApp)
        }
    }
    AfterFrame(
        page?.head() ?: Head("", ""),
        page?.words?.say("only").orEmpty(),
        ::back,
        modifier,
        settings = page?.words?.say("ask_me")?.takeIf { around.asks != null && it.isNotBlank() },
        onSettings = { choosing = true },
        scroll = desk.fields.place(if (sheet == null) "now" else "check"),
        bottom = buttons.takeIf { page != null && (sheet == null || sheet.ready) }
    ) {
        Loaded(desk.paper, R.string.md_af_no_project_about, { scope.launch { desk.paper.again() } }) { shown ->
            if (sheet == null) {
                WhatNow(shown, desk)
            } else {
                Check(shown, sheet, desk, around.onHear?.let { hear -> { at -> hear(session, at) } })
            }
        }
    }
    val asks = around.asks
    if (choosing && asks != null && page != null) AskSheet(page.words, asks) { choosing = false }
}

/** "Send" by itself, also for a message about a new version. */
@Composable
internal fun SendAfter(desk: SendDesk, head: Head?, around: AfterAround, modifier: Modifier = Modifier, onBack: () -> Unit) {
    val scope = rememberCoroutineScope()
    ReadAgain(desk.paper, waits = false)
    val page = desk.paper.answer
    val goes = page != null && page.state in GOES && page.people.isNotEmpty()
    val buttons: @Composable ColumnScope.() -> Unit = { if (page != null) SendingButtons(page, desk, around.door.hasWhatsApp) }
    AfterFrame(
        head ?: Head(page?.people.orEmpty().joinToString(", ") { it.name }, ""),
        page?.words?.say("only").orEmpty(),
        onBack,
        modifier,
        scroll = desk.fields.place("send"),
        bottom = buttons.takeIf { goes }
    ) { Loaded(desk.paper, R.string.md_af_not_here_about, { scope.launch { desk.paper.again() } }) { Sending(it, desk) } }
}

@Composable
internal fun AnswerAfter(id: String, around: AfterAround, modifier: Modifier = Modifier, onBack: () -> Unit) {
    val language = LocalPeopleWords.current.language
    val scope = rememberCoroutineScope()
    val kept = around.kept ?: rememberAfterKept(id)
    val desk = remember(kept, id, language) {
        kept.keep("answer $id $language") { AnswerDesk(id, around.source(language), around.door, kept.scope) }
    }
    var choosing by remember { mutableStateOf(false) }
    val page = desk.paper.answer
    val head = page?.let { answer ->
        val came = if (answer.screen in ANSWERED) answer.words.say("answer_came") else ""
        val dot = when (answer.screen) {
            "changes", "no" -> Dot.Asks
            "agreed" -> Dot.Good
            else -> Dot.Quiet
        }
        Head(names(answer.person, answer.project), listOf(came, answer.at).filter { it.isNotBlank() }.joinToString(" · "), dot)
    }
    desk.telling?.let { message ->
        fun toAnswer() {
            desk.told()
            scope.launch { desk.paper.again() }
        }
        BackHandler { toAnswer() }
        SendAfter(message, head, around, modifier, ::toAnswer)
        return
    }
    ReadAgain(desk.paper, waits = false)
    LaunchedEffect(desk.paper.now) { desk.settle() }
    fun back() {
        if (!desk.back()) onBack()
    }
    BackHandler { back() }
    val ways = AnswerWays(around.onHear, around.onProject, desk::tell)
    val buttons: @Composable ColumnScope.() -> Unit = { if (page != null) AnswerButtons(page, desk, ways) }
    AfterFrame(
        head ?: Head("", ""),
        page?.words?.say("only").orEmpty(),
        ::back,
        modifier,
        settings = page?.words?.say("ask_me")?.takeIf { around.asks != null && it.isNotBlank() },
        onSettings = { choosing = true },
        scroll = desk.fields.place("${page?.screen} ${desk.at} ${desk.last}"),
        bottom = buttons.takeIf { page?.answers == true }
    ) {
        Loaded(desk.paper, R.string.md_af_not_here_about, { scope.launch { desk.paper.again() } }) { Answer(it, desk, ways) }
    }
    val asks = around.asks
    if (choosing && asks != null && page != null) AskSheet(page.words, asks) { choosing = false }
}

/** The answer, or why there is none. What was read before a line broke stays, and says that it may be old. */
@Composable
private fun <T : Any> Loaded(paper: Paper<T>, @StringRes notHere: Int, again: () -> Unit, page: @Composable (T) -> Unit) {
    val now = paper.now
    val answer = paper.answer
    when {
        now is Load.Broken && now.why == Trouble.Gone -> {
            val words = LocalPeopleWords.current
            EchoErrorState(words.of(R.string.md_af_not_here), words.of(notHere))
        }

        now is Load.Broken -> NoAnswer(now.why, again)

        answer == null -> EchoSkeletonList(ROWS, avatar = false)

        else -> {
            if (now.old) Stale(R.string.md_pe_stale, again)
            page(answer)
        }
    }
}

/** Reads while the app is in front: once, and with [waits] again every few seconds. */
@Composable
private fun ReadAgain(paper: Paper<*>, waits: Boolean) {
    val owner = LocalLifecycleOwner.current
    LaunchedEffect(paper, waits, owner) {
        owner.repeatOnLifecycle(Lifecycle.State.RESUMED) {
            paper.again()
            while (waits) {
                delay(POLL_MS)
                paper.again()
            }
        }
    }
}

/** When the app asks by itself. The choice holds at once. */
@Composable
private fun AskSheet(words: Map<String, String>, choice: AskChoice, onDismiss: () -> Unit) {
    var now by remember { mutableStateOf(choice.asks) }
    EchoBottomSheet(onDismiss = onDismiss, title = words.say("ask_me")) {
        Column {
            for (one in Asks.entries) {
                val name = when (one) {
                    Asks.Always -> words.say("ask_always")
                    Asks.WithPrice -> words.say("ask_price")
                    Asks.Never -> words.say("ask_never")
                }
                EchoRadio(now == one, {
                    now = one
                    choice.asks = one
                }, name)
            }
        }
    }
}

/** "Ahmed · Falcon Trading"; a project that has the person in its name says both alone. */
private fun names(person: String, project: String): String = when {
    project.isBlank() -> person
    person.isBlank() || person in project -> project
    else -> "$person · $project"
}

@Composable
private fun CallPage.head(): Head {
    val people = LocalPeopleWords.current
    val long = call.durationMs?.let(::formatClock)
    val day = call.startedAt?.let { people.around(it, AppClock.zonedNow().toOffsetDateTime()) }
    // "Call ended" is for a call; a file or a voice note that came in has its day.
    val under = listOfNotNull(if (call.isCall) words.say("ended") else day, long).filter { it.isNotBlank() }.joinToString(" · ")
    return Head(names(call.person, call.project), under)
}

private val ANSWERED = setOf("changes", "no", "agreed")
private const val ROWS = 5
private const val POLL_MS = 3_000L

/** While a page is in one of these, its message can go out. */
private val GOES = setOf("send", "waiting")
