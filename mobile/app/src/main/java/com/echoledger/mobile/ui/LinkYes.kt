package com.echoledger.mobile.ui

import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.Stable
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.res.pluralStringResource
import androidx.compose.ui.res.stringResource
import com.echoledger.mobile.R
import com.echoledger.mobile.data.ClientDto
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.launch

/**
 * What comes into a project by itself (docs/API.md, 2.0.0-dt): recordings nobody put there by hand, such as all of this phone's
 * when the project is chosen under Custom words. The project's share links show them only after its maker said [yes]. [waits]
 * recordings right in the project wait for it; [asks]: one waits, or something may bring one; [isOpen]: a share link of this very
 * project is open now. The yes is for its own links alone: one of a project above never shows what came by itself in here.
 */
data class LinkYes(val yes: Boolean, val waits: Int, val asks: Boolean, val isOpen: Boolean)

/**
 * The one question before that yes, for both designs (each draws its own dialog while [asked] is set). Nothing waits for it: the
 * choice that led to it is saved already, and without a yes nothing is said to the server.
 */
@Stable
class LinkQuestion internal constructor(private val vm: MainViewModel, private val scope: CoroutineScope) {
    data class Asked(val project: String, val waits: Int)

    /** What the server took last, or null when its answer didn't come: a new one each time, so a switch reads again. */
    class Said(val yes: Boolean?)

    var asked by mutableStateOf<Asked?>(null)
        private set
    var said by mutableStateOf<Said?>(null)
        private set
    private var chosen: String? = null

    /** A project was chosen for its words: asked while a link of it is open and the yes is not said, for the last one chosen. */
    fun projectChosen(project: String?) {
        chosen = project
        asked = null
        if (project == null) return
        scope.launch {
            val now = vm.linkYes(project) ?: return@launch
            if (chosen == project && !now.yes && now.isOpen) ask(project, now.waits)
        }
    }

    fun ask(project: String, waits: Int) {
        asked = Asked(project, waits)
    }

    fun answer(yes: Boolean) {
        val project = asked?.project ?: return
        asked = null
        if (yes) say(project, true)
    }

    fun takeBack(project: String) = say(project, false)

    private fun say(project: String, yes: Boolean) {
        scope.launch { said = Said(yes.takeIf { vm.sayLinkYes(project, yes) }) }
    }
}

@Composable
internal fun rememberLinkQuestion(vm: MainViewModel): LinkQuestion {
    val scope = rememberCoroutineScope()
    return remember(vm) { LinkQuestion(vm, scope) }
}

/** The switch in a project's share sheet: on after the yes, with how many are there already before it. */
class ByItselfSwitch(val isOn: Boolean, val waits: Int, val turn: (Boolean) -> Unit)

/** Null for a recording, without an answer, from an older server, and for a project nothing comes into by itself. */
@Composable
internal fun rememberByItselfSwitch(vm: MainViewModel, project: String?, question: LinkQuestion): ByItselfSwitch? {
    val settings by vm.settings.collectAsState()
    var now by remember(project) { mutableStateOf<LinkYes?>(null) }
    LaunchedEffect(project, question.said) {
        if (project != null) {
            val said = question.said
            // No answer after a press: what was pressed, and after a yes nothing waits.
            now = vm.linkYes(project) ?: said?.yes?.let { yes -> now?.copy(yes = yes, waits = if (yes) 0 else now?.waits ?: 0) } ?: now
        }
    }
    val at = now ?: return null
    if (project == null || !(at.yes || at.asks || settings.clientId == project)) return null
    return ByItselfSwitch(at.yes, at.waits) { on -> if (on) question.ask(project, at.waits) else question.takeBack(project) }
}

@Composable
internal fun linkQuestionBody(waits: Int): String =
    if (waits == 0) stringResource(R.string.v2_by_itself_new) else pluralStringResource(R.plurals.v2_by_itself_new_and, waits, waits)

@Composable
internal fun byItselfHint(waits: Int): String =
    if (waits == 0) stringResource(R.string.v2_by_itself_hint) else pluralStringResource(R.plurals.v2_by_itself_hint_and, waits, waits)

/** Custom words: where new recordings go and who sees them there. An older server's links show everything. */
@Composable
internal fun newRecordingsLine(projects: List<ClientDto>): String =
    stringResource(if (projects.any { it.linkYes == null }) R.string.v2_tr_new_go_open else R.string.v2_tr_new_go)
