package com.echoledger.mobile.ui.v2.assistant

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performTextClearance
import androidx.compose.ui.test.performTextInput
import com.echoledger.mobile.R
import com.echoledger.mobile.core.HintWords
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.settings.LanguagePage
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import java.io.File
import java.util.concurrent.CopyOnWriteArrayList
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.serialization.json.JsonObject
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Test

/** Where a name is typed: with a number in it, a quiet line says what is listened for (`gt_numbers`); the name is saved as typed. */
class HintLineScreenTest : ScreenTest() {
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.Unconfined)

    @After
    fun stopSessions() = scope.cancel()

    private fun numbersAreKept() {
        vm.updateSettings { it.copy(uiFlags = it.uiFlags + (HintWords.FLAG to true)) }
        pumpUntil("the app sees the flag") { app.graph.liveSettings.value?.uiFlags?.get(HintWords.FLAG) == true }
    }

    private fun heard(name: String) = app.getString(R.string.v2_tr_heard_name, name)

    private fun type(label: Int, words: String) {
        val field = compose.onNode(hasSetTextAction() and hasText(app.getString(label)))
        field.performScrollTo()
        field.performTextClearance()
        field.performTextInput(words)
        compose.waitForIdle()
    }

    private fun shows(line: String, times: Int) {
        compose.onAllNodesWithText(line, substring = true, useUnmergedTree = true).assertCountEquals(times)
    }

    @Test
    fun aCustomWordWithANumberSaysWhatIsListenedFor() {
        numbersAreKept()
        theVocabulary()
        val usual = app.getString(R.string.v2_tr_vocab_hint)
        shows(usual, 1)
        type(R.string.v2_tr_vocab, "Studio 54")
        shows(heard("Studio"), 1)
        shows(usual, 0)
        type(R.string.v2_tr_vocab, "10Pearls")
        shows(app.getString(R.string.v2_tr_heard_nothing), 1)
        type(R.string.v2_tr_vocab, "Farah Khan")
        shows(usual, 1)
    }

    @Test
    fun theVocabularyKeepsItsLineWhileTheEnginesGetNumbersToo() {
        theVocabulary()
        type(R.string.v2_tr_vocab, "Studio 54")
        shows(app.getString(R.string.v2_tr_vocab_hint), 1)
        shows(heard("Studio"), 0)
    }

    private fun theVocabulary() {
        show {
            val settings by vm.settings.collectAsState()
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    LanguagePage(vm, settings, highlight = null, onBack = {})
                }
            }
        }
    }

    @Test
    fun aMeetingsNamesSayWhatIsListenedForAndAreSavedAsTyped() {
        numbersAreKept()
        val fake = FakeGetReady()
        val prep = Prep("p1", meetingType = "existing_client")
        fake.preps[prep.id] = prep
        val saved = CopyOnWriteArrayList<String>()
        val data = object : GetReady by fake {
            override suspend fun patch(id: String, fields: JsonObject): Prep? {
                fields.forEach { (key, value) -> saved += "$key=$value" }
                return fake.patch(id, fields)
            }
        }
        val prefs = AssistantPrefs(app.getSharedPreferences("hint-line-test", 0))
        val voice = VoiceNote(File(app.cacheDir, "hint-notes"), FakeRecorder())
        val session = PrepSession(CallKind.Client, prep, data, scope, app.resources, prefs, voice, null, tiersOn = false)
        show {
            val page by session.page.collectAsState()
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) { PrepScreen(page, session, NoBoxes, NoHost) }
        }
        shows(app.getString(R.string.ca_your_name_hint), 1)
        type(R.string.ca_your_name, "Sara 7")
        shows(heard("Sara"), 1)
        shows(app.getString(R.string.ca_your_name_hint), 0)
        compose.onNodeWithTag(MORE_TAG).performScrollTo().performClick()
        type(R.string.ca_field_with, "Khalid (2)")
        shows(heard("Khalid"), 1)
        type(R.string.ca_field_company, "Studio 54")
        shows(heard("Studio"), 1)
        // A title is no name: nobody listens for it.
        type(R.string.ca_field_title, "Room 12")
        shows(heard("Room"), 0)
        assertEquals(listOf("my_name=\"Sara 7\"", "counterpart=\"Khalid (2)\"", "company=\"Studio 54\""), saved.distinct())
    }

    private object NoBoxes : BoxActions {
        override suspend fun text(section: String, text: String) = true
        override fun attach(section: String, how: AttachHow) = Unit
        override fun saved(section: String, cv: LibraryFile) = Unit
        override suspend fun edit(item: PrepItem, text: String) = true
        override fun move(item: PrepItem, section: String) = Unit
        override fun remove(item: PrepItem) = Unit
        override fun voiceStart(section: String) = false
        override fun voiceSend() = Unit
        override fun voiceCancel() = Unit
    }

    private object NoHost : PrepHost {
        override fun back() = Unit
        override fun start(endOther: Boolean) = Unit
        override fun practise(question: Int?) = Unit
        override fun speak(key: String) = Unit
        override fun pickTime() = Unit
        override fun copyConsent() = Unit
        override fun replace() = Unit
    }
}
