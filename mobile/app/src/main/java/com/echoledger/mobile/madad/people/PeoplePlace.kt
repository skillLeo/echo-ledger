package com.echoledger.mobile.madad.people

import android.content.res.Resources
import androidx.activity.compose.BackHandler
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.lifecycle.compose.LifecycleResumeEffect
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.systemEchoLanguage
import java.io.IOException
import kotlinx.coroutines.launch

/** Where these pages read and where their buttons go; everything around them is the app of today. */
class PeopleAround(
    val source: PeopleSource,
    /** A viewer of the workspace reads and answers nothing. */
    val viewer: Boolean = false,
    /** Whether this phone can open the recording. */
    val hears: (recording: String) -> Boolean = { true },
    val onHear: (recording: String, atMs: Long) -> Unit = { _, _ -> },
    /** Today's page of a project: its calls, files and everything else. */
    val onProject: (String) -> Unit = {},
    val onAdd: () -> Unit = {},
    /** Today's page of all projects, with the folders and the archive. */
    val onRest: () -> Unit = {},
    /** The calls in no file. */
    val onLoose: () -> Unit = {},
    /** The app's language was chosen in Settings, so the phone's own does not count. */
    val languageChosen: Boolean = false,
    /** Where "Teach Madad" reads and writes; left out, there is no such page. */
    val teach: TeachSource? = null
)

/**
 * People & projects (behind md_people, picture 22 and 23 in the phone's own style): everybody our user talks with, and one
 * of them with what counts, each fact with its proof. Only the names, which the phone has anyway ([names]), outlive a
 * page: what is known about a person is asked for when the page opens and gone when it closes. Only who was open is
 * remembered, so Back from a call leads to their page again.
 */
@Composable
fun PeoplePlace(names: List<ClientDto>, around: PeopleAround, modifier: Modifier = Modifier, onBack: (() -> Unit)? = null) {
    val app = if (systemEchoLanguage() == EchoLanguage.Urdu) "ur" else "en"
    val phone = Resources.getSystem().configuration.locales[0]?.language.orEmpty()
    PeopleTheme(peopleLanguage(app, phone, around.languageChosen)) { PeoplePages(names, around, modifier, onBack) }
}

@Composable
internal fun PeoplePages(names: List<ClientDto>, around: PeopleAround, modifier: Modifier = Modifier, onBack: (() -> Unit)? = null) {
    var open by rememberSaveable { mutableStateOf<String?>(null) }
    when (val id = open) {
        null -> PeopleListPage(names, around, onOpen = { open = it }, modifier = modifier, onBack = onBack)

        // Each person has a page of their own: nothing of the one before is left in it.
        else -> key(id) {
            val look = names.firstOrNull { it.id == id }
            // Teaching writes, so a viewer has no way to it.
            val teach = around.teach?.takeIf { !around.viewer }
            var teaching by rememberSaveable { mutableStateOf(false) }
            if (teach != null && teaching) {
                BackHandler { teaching = false }
                TeachScreen(id, look, around, teach, onBack = { teaching = false }, modifier = modifier)
            } else {
                BackHandler { open = null }
                PersonScreen(id, look, around, { open = null }, modifier, onTeach = teach?.let { { teaching = true } })
            }
        }
    }
}

/** What a page has: nothing yet, the answer (with why it may be old), or why there is none. */
internal sealed interface Load<out T> {
    /** It is here, but reading it again did not work. */
    val old: Boolean get() = (this as? Here<*>)?.stale != null

    data object Waits : Load<Nothing>

    class Here<T>(val answer: T, val stale: Trouble? = null) : Load<T>

    class Broken(val why: Trouble) : Load<Nothing>
}

/** One answer of the server for as long as its page is open. */
internal class Reading<T>(private val read: suspend () -> T) {
    var now: Load<T> by mutableStateOf(Load.Waits)
        private set

    suspend fun again() {
        now = try {
            Load.Here(read())
        } catch (e: IOException) {
            val why = Trouble.of(e)
            val had = now as? Load.Here<T>
            // What was deleted or is no longer theirs goes from the screen; a break of the line leaves it there.
            if (had == null || why == Trouble.Gone || why == Trouble.ReadOnly) Load.Broken(why) else Load.Here(had.answer, why)
        }
    }
}

/** Reads as the page opens, and again each time the app comes back to it. */
@Composable
internal fun <T> rememberReading(read: suspend () -> T): Reading<T> {
    val reading = remember { Reading(read) }
    val scope = rememberCoroutineScope()
    LifecycleResumeEffect(reading) {
        val job = scope.launch { reading.again() }
        onPauseOrDispose { job.cancel() }
    }
    return reading
}
