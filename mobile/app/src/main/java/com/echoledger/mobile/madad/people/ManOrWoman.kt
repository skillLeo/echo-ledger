package com.echoledger.mobile.madad.people

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Icon
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.semantics.Role
import com.echoledger.mobile.R
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoRadio
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import java.io.IOException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.NonCancellable
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext

/** In the order of the choice; null is where everybody starts. */
internal val FORMS = listOf(SpeakAnswer.HIM, SpeakAnswer.HER, null)

internal fun PeopleWords.form(form: String?): String = of(
    when (form) {
        SpeakAnswer.HIM -> R.string.md_pe_form_him
        SpeakAnswer.HER -> R.string.md_pe_form_her
        else -> R.string.md_pe_form_none
    }
)

/** The people of one file and what our user says of them. Null: not here yet, or this server has no such part. */
internal class FormsDesk(
    private val source: PeopleSource,
    private val id: String,
    private val scope: CoroutineScope,
    private val say: suspend (Trouble?) -> Unit
) {
    var people by mutableStateOf<List<SpeakAnswer.Person>?>(null)
        private set

    private var busy = false

    /** What cannot be read is not shown: the page is whole without it. */
    suspend fun read() {
        people = try {
            source.speak(id).people
        } catch (_: IOException) {
            people
        }
    }

    fun tell(name: String, form: String?) {
        if (busy) return
        busy = true
        scope.launch {
            val trouble = try {
                people = withContext(NonCancellable) { source.sayForm(id, name, form) }.people
                null
            } catch (e: IOException) {
                Trouble.of(e)
            }
            busy = false
            say(trouble)
        }
    }
}

@Composable
internal fun rememberFormsDesk(source: PeopleSource, id: String): FormsDesk {
    val words by rememberUpdatedState(LocalPeopleWords.current)
    val toasts = LocalEchoToasts.current
    val scope = rememberCoroutineScope()
    val desk = remember(source, id) { FormsDesk(source, id, scope) { toasts.show(words.of(it.line())) } }
    LaunchedEffect(desk) { desk.read() }
    return desk
}

/** Whether each of [people] is a man or a woman, for Arabic and Urdu. Only our user says it. A [viewer] reads it. */
@Composable
internal fun ManOrWoman(people: List<SpeakAnswer.Person>, viewer: Boolean, onSay: (String, String?) -> Unit) {
    val words = LocalPeopleWords.current
    var asked by remember { mutableStateOf<String?>(null) }
    Column {
        people.forEach { one -> FormRow(one, if (viewer) null else ({ asked = one.name })) }
    }
    people.find { it.name == asked }?.let { one ->
        EchoBottomSheet({ asked = null }) {
            FormChoice(one) { form ->
                asked = null
                if (form != one.form) onSay(one.name, form)
            }
        }
    }
}

@Composable
private fun FormRow(one: SpeakAnswer.Person, onOpen: (() -> Unit)?) {
    val words = LocalPeopleWords.current
    val c = EchoV2.colors
    Row(
        Modifier
            .fillMaxWidth()
            .clip(RoundedCornerShape(EchoTokens.Phone.rowRadius))
            .then(if (onOpen == null) Modifier else Modifier.clickable(role = Role.Button, onClick = onOpen))
            .heightIn(min = EchoTokens.Layout.controlTouchMin)
            .padding(horizontal = EchoTokens.Space.s12, vertical = EchoTokens.Space.s8),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s12)
    ) {
        Icon(EchoIcons.SettingsAccount, null, Modifier.size(EchoTokens.Icon.md), tint = c.textSecondary)
        Column(Modifier.weight(1f)) {
            Line(words.of(R.string.md_pe_form_ask, words.short(one.name)), EchoV2.type.body)
            Line(words.form(one.form), EchoV2.type.meta, color = c.textSecondary)
        }
        if (onOpen != null) Icon(EchoIcons.Next, null, Modifier.size(EchoTokens.Icon.md), tint = c.textSecondary)
    }
}

@Composable
internal fun FormChoice(one: SpeakAnswer.Person, onPick: (String?) -> Unit) = Column(
    Modifier.fillMaxWidth().padding(horizontal = EchoTokens.Layout.pagePaddingMobile),
    verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)
) {
    val words = LocalPeopleWords.current
    Line(words.of(R.string.md_pe_form_ask, words.short(one.name)), EchoV2.type.titleS)
    Line(words.of(R.string.md_pe_form_why), EchoV2.type.meta, color = EchoV2.colors.textSecondary)
    FORMS.forEach { form -> EchoRadio(form == one.form, { onPick(form) }, words.form(form)) }
}
