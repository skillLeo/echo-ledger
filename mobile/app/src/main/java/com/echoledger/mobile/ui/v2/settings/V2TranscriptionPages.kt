package com.echoledger.mobile.ui.v2.settings

import android.content.Intent
import android.net.Uri
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.stringResource
import com.echoledger.mobile.R
import com.echoledger.mobile.account.AccountFormat
import com.echoledger.mobile.core.HintWords
import com.echoledger.mobile.core.Languages
import com.echoledger.mobile.core.PlanState
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.ui.MainViewModel
import com.echoledger.mobile.ui.newRecordingsLine
import com.echoledger.mobile.ui.rememberLinkQuestion
import com.echoledger.mobile.ui.v2.assistant.AssistantFlags
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoDialog
import com.echoledger.mobile.ui.v2.components.EchoGroupCard
import com.echoledger.mobile.ui.v2.components.EchoRadio
import com.echoledger.mobile.ui.v2.components.EchoSectionHeader
import com.echoledger.mobile.ui.v2.components.EchoSelect
import com.echoledger.mobile.ui.v2.components.EchoTextField
import com.echoledger.mobile.ui.v2.library.LinkQuestionDialog
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import kotlinx.coroutines.launch

@Composable
private fun Line(words: String, modifier: Modifier = Modifier) {
    Text(
        words,
        style = EchoV2.type.meta,
        color = EchoV2.colors.textSecondary,
        modifier = modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s4)
    )
}

/**
 * The quiet line under a name with a number in it: what is listened for ([HintWords]). Null: nothing to say, as always while
 * the server gives the engines numbers too.
 */
@Composable
internal fun hintLine(typed: String): String? {
    if (!AssistantFlags.on(HintWords.FLAG)) return null
    return when (val name = HintWords.heard(typed)) {
        null -> null
        "" -> stringResource(R.string.v2_tr_heard_nothing)
        else -> stringResource(R.string.v2_tr_heard_name, AccountFormat.balanced(name))
    }
}

/** What a main language choice means, in the screen's language (also Settings' Transcription & language row). */
@Composable
internal fun languageWords(code: String?): String = when (code) {
    null -> stringResource(R.string.v2_tr_lang_auto)
    "en" -> stringResource(R.string.v2_tr_lang_en)
    "ur" -> stringResource(R.string.v2_tr_lang_ur)
    "ar" -> stringResource(R.string.v2_tr_lang_ar)
    else -> Languages.menu(code)
}

/**
 * Language (Transcription & language, IA 5.2): the language of new recordings (the main ones, and the More languages in
 * a picker), and a word for the vocabulary (the selected project's, else every recording's), with Reset to defaults;
 * every control of today's page (TranscriptionPagesParityTest).
 */
@Composable
fun LanguagePage(vm: MainViewModel, settings: AppSettings, highlight: String?, onBack: () -> Unit, modifier: Modifier = Modifier) {
    val current = Languages.canonical(settings.transcriptionLanguage)
    val title = stringResource(R.string.v2_set_page_language)
    SettingsPageFrame(title, onBack, modifier, id = "language") {
        Column(Modifier.highlightedIf(highlight == "language.new")) {
            EchoSectionHeader(stringResource(R.string.v2_tr_language_title))
            EchoGroupCard {
                Languages.MAIN.forEach { option ->
                    EchoRadio(current == option.code, {
                        vm.updateSettings { it.copy(transcriptionLanguage = option.code) }
                    }, languageWords(option.code))
                }
            }
            // The More languages in one picker, so the list stays short.
            val none = stringResource(R.string.v2_tr_more_none)
            val more = listOf<Languages.Option?>(null) + Languages.MORE
            EchoSelect(
                label = stringResource(R.string.v2_tr_more),
                options = more,
                selected = Languages.MORE.firstOrNull { it.code == current },
                onSelect = { option -> option?.let { o -> vm.updateSettings { it.copy(transcriptionLanguage = o.code) } } },
                optionLabel = { it?.label ?: none },
                modifier = Modifier.padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8)
            )
            Line(stringResource(R.string.v2_tr_lang_help))
        }
        // The field's own label names it: no section header saying the same above it.
        val vocabulary = Modifier.highlightedIf(highlight == "language.vocabulary")
        var term by remember { mutableStateOf("") }
        Row(
            vocabulary.padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8),
            verticalAlignment = Alignment.Bottom,
            horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
        ) {
            EchoTextField(
                term,
                { term = it.take(TERM_MAX) },
                label = stringResource(R.string.v2_tr_vocab),
                modifier = Modifier.weight(1f)
            )
            EchoButton(stringResource(R.string.v2_tr_add), {
                vm.addKeyterm(term, settings.clientId)
                term = ""
            }, enabled = term.isNotBlank(), kind = EchoButtonKind.Secondary)
        }
        // P-147: what to add, under the field and wrapping, so it is whole at every text size. A number typed: what is heard.
        Line(hintLine(term) ?: stringResource(R.string.v2_tr_vocab_hint))
        Line(stringResource(if (settings.clientId != null) R.string.v2_tr_vocab_project else R.string.v2_tr_vocab_all))
        PageReset("language", title, vm::updateSettings)
    }
}

/** How long a vocabulary word can be (as today). */
private const val TERM_MAX = 50

/** Custom words: whose keyterms new recordings use (no project, or one of the projects), which is also where they go. */
@Composable
fun WordsPage(vm: MainViewModel, settings: AppSettings, highlight: String?, onBack: () -> Unit, modifier: Modifier = Modifier) {
    val clients by vm.clients.collectAsState()
    val question = rememberLinkQuestion(vm)
    LinkQuestionDialog(question)
    SettingsPageFrame(stringResource(R.string.v2_set_page_words), onBack, modifier, id = "words") {
        Column(Modifier.highlightedIf(highlight == "words.project")) {
            EchoSectionHeader(stringResource(R.string.v2_tr_keyterms))
            Line(stringResource(R.string.v2_tr_keyterms_help))
            Line(newRecordingsLine(clients))
            EchoGroupCard {
                EchoRadio(settings.clientId == null, {
                    vm.updateSettings { it.copy(clientId = null) }
                    question.projectChosen(null)
                }, stringResource(R.string.v2_tr_no_project))
                clients.forEach { client ->
                    EchoRadio(settings.clientId == client.id, {
                        vm.updateSettings { it.copy(clientId = client.id) }
                        question.projectChosen(client.id)
                    }, client.name)
                }
            }
        }
    }
}

/**
 * Transcription key: none needed on a plan with EchoLedger's engines; else the three steps to a free key with Open
 * console.groq.com, the field and Save; with one saved, Remove key (asked first) and Replace. On the Free plan with
 * minutes the page says that the key is used once the month's minutes are used up (2.0.0-cw).
 */
@Composable
fun KeyPage(vm: MainViewModel, plan: PlanState, highlight: String?, onBack: () -> Unit, modifier: Modifier = Modifier) {
    val c = EchoV2.colors
    val context = LocalContext.current
    val scope = rememberCoroutineScope()
    var key by remember { mutableStateOf("") }
    var saving by remember { mutableStateOf(false) }
    var removing by remember { mutableStateOf(false) }
    SettingsPageFrame(stringResource(R.string.v2_set_page_key), onBack, modifier, id = "key") {
        PageHeading(stringResource(R.string.v2_tr_key_title), Modifier.highlightedIf(highlight == "key.groq"))
        if (!plan.hasKeyPage) {
            Line(stringResource(R.string.v2_tr_key_not_needed))
            return@SettingsPageFrame
        }
        val saved = plan.transcriptionKey?.takeIf { it.set }
        val after = plan.keyAfterMinutes?.let { "%,d".format(java.util.Locale.ENGLISH, it) }
        Column(
            Modifier.fillMaxWidth().padding(horizontal = EchoTokens.Layout.pagePaddingMobile, vertical = EchoTokens.Space.s8),
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
        ) {
            if (saved != null) {
                val digits = saved.last4 ?: "····"
                Text(
                    if (after != null) {
                        stringResource(R.string.v2_tr_key_saved_after, digits, after)
                    } else {
                        stringResource(R.string.v2_tr_key_saved, digits)
                    },
                    style = EchoV2.type.body,
                    color = c.textPrimary
                )
                EchoButton(stringResource(R.string.v2_tr_key_remove), { removing = true }, kind = EchoButtonKind.Quiet)
            } else {
                Text(
                    if (after != null) stringResource(R.string.v2_tr_key_intro_after, after) else stringResource(R.string.v2_tr_key_intro),
                    style = EchoV2.type.body,
                    color = c.textPrimary
                )
                listOf(R.string.v2_tr_key_step1, R.string.v2_tr_key_step2, R.string.v2_tr_key_step3).forEach {
                    Text(stringResource(it), style = EchoV2.type.body, color = c.textPrimary)
                }
                EchoButton(stringResource(R.string.v2_tr_key_open), {
                    runCatching {
                        context.startActivity(Intent(Intent.ACTION_VIEW, Uri.parse(GROQ_KEYS)).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK))
                    }
                }, kind = EchoButtonKind.Secondary)
            }
            EchoTextField(
                key,
                { key = it.trim() },
                label = stringResource(if (saved != null) R.string.v2_tr_key_replace else R.string.v2_tr_key_field),
                secret = true
            )
            EchoButton(stringResource(R.string.v2_tr_key_save), {
                saving = true
                scope.launch {
                    if (vm.saveTranscriptionKey(key)) key = ""
                    saving = false
                }
            }, Modifier.fillMaxWidth(), enabled = key.length >= KEY_MIN, loading = saving)
            Text(stringResource(R.string.v2_tr_key_private), style = EchoV2.type.meta, color = c.textSecondary)
        }
    }
    if (removing) {
        EchoDialog(
            title = stringResource(R.string.v2_tr_key_remove),
            text = stringResource(
                if (plan.keyAfterMinutes != null) R.string.v2_tr_key_remove_question_after else R.string.v2_tr_key_remove_question
            ),
            confirmLabel = stringResource(R.string.v2_tr_key_remove_confirm),
            onConfirm = {
                removing = false
                scope.launch { vm.removeTranscriptionKey() }
            },
            dismissLabel = stringResource(R.string.v2_tr_key_cancel),
            onDismiss = { removing = false },
            destructive = true
        )
    }
}

private const val GROQ_KEYS = "https://console.groq.com/keys"

/** The shortest a key can be before Save (as today). */
private const val KEY_MIN = 20
