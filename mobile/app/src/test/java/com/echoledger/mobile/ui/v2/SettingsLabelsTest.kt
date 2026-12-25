package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.material3.Text
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performTextInput
import com.echoledger.mobile.R
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.notify.AppWords
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.EchoToastHost
import com.echoledger.mobile.ui.v2.components.LabelLook
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.settings.SettingHit
import com.echoledger.mobile.ui.v2.settings.SettingsSearch
import com.echoledger.mobile.ui.v2.settings.V2SettingsScreen
import com.echoledger.mobile.ui.v2.settings.labelsOffered
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.UiFlags
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import java.io.File
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/**
 * Settings › Labels (labels_v2, contract 2.0.0-ce), as the computer's (desktop/src/v2/settings/pages/LabelsV2.tsx):
 * offered only with the flag on and signed in, right after Appearance; Restore default labels posts
 * `/api/lists/defaults` with nothing asked first, then says how many suggested labels it added, or that every one was
 * there already; a refusal is the view model's message. Its words are the computer's, in English and in Urdu.
 */
class SettingsLabelsTest : ScreenTest() {
    private val five = LabelLook.DEFAULTS.mapIndexed { i, d ->
        val hex = LabelLook.PRESETS.getValue(d.colour)
        """{"key":"${d.key}","name":"${d.english}","color":"$hex","position":$i,"count":0,"icon":"${d.icon}"}"""
    }.joinToString(",")

    @Before
    fun seed() {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        server.on("GET", "/api/lists", FakeServer.json(200, """{"data":[]}"""))
    }

    private fun labelsOn() {
        vm.updateSettings { it.copy(uiFlags = it.uiFlags + (UiFlags.LABELS_V2 to true)) }
        pumpUntil("the flag") { vm.settings.value.uiFlags[UiFlags.LABELS_V2] == true }
    }

    private fun showSettings(flags: UiFlags = UiFlags.Off) = show {
        EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
            val toasts = rememberEchoToastState()
            CompositionLocalProvider(LocalEchoToasts provides toasts) {
                // The message at the bottom, as in the app: at the top it would lie over Back.
                Box(Modifier.fillMaxSize()) {
                    V2SettingsScreen(vm, flags, {}, {}, { p, _ -> Text("classic $p") }, { _, _ -> }, {})
                    EchoToastHost(toasts, Modifier.align(Alignment.BottomCenter))
                }
            }
        }
    }

    private fun press(words: String) {
        compose.onAllNodes((hasText(words) or hasContentDescription(words)) and hasClickAction()).onFirst().performClick()
        compose.waitForIdle()
    }

    private fun count(words: String) = compose.onAllNodes(hasText(words, substring = true)).fetchSemanticsNodes().size

    private fun top(words: String) = compose.onNode(hasText(words) and hasClickAction()).fetchSemanticsNode().boundsInRoot.top

    /** From Settings, opens Labels and taps Restore default labels once. */
    private fun restore() {
        press("Labels")
        pumpUntil("the Labels page") { count("where you don't have them. Labels you already have stay as they are.") > 0 }
        press("Restore default labels")
        pumpUntil("asked the server") { server.requestsTo("POST", "/api/lists/defaults").isNotEmpty() }
    }

    @Test
    fun withoutLabelsV2OrSignedOutSettingsOffersNoLabels() {
        showSettings()
        compose.onNode(hasText("Appearance") and hasClickAction()).assertExists()
        assertEquals(0, count("Labels"))
        assertEquals(0, count("Restore default labels"))
        // Signed out there are no labels of the account's to restore, flag or not.
        val on = AppSettings(uiFlags = mapOf(UiFlags.LABELS_V2 to true))
        assertTrue(labelsOffered(on, signedIn = true))
        assertFalse(labelsOffered(on, signedIn = false))
        assertFalse(labelsOffered(AppSettings(), signedIn = true))
    }

    @Test
    fun settingsSearchFindsLabelsOnlyWhileTheyAreOfferedAndOpensTheirPage() {
        val on = UiFlags(mapOf(UiFlags.LABELS_V2 to true))
        fun found(query: String, flags: UiFlags, signedIn: Boolean = true, res: android.content.res.Resources = app.resources) =
            SettingsSearch.search(res, query, signedIn, flags::isOn).filter { it.item.id == "labels.restore" }
        for (query in listOf("labels", "Restore default labels", "tags")) {
            assertEquals(query, emptyList<SettingHit>(), found(query, UiFlags.Off))
            assertEquals(query, emptyList<SettingHit>(), found(query, on, signedIn = false))
            assertEquals(query, "Labels", found(query, on).single().path)
        }
        assertEquals("لیبلز", found("لیبل", on, res = AppWords.resources(app, "ur")).single().path)

        labelsOn()
        showSettings(on)
        compose.onNode(hasSetTextAction()).performTextInput("restore default")
        press("Restore default labels")
        pumpUntil("the Labels page") { count("where you don't have them. Labels you already have stay as they are.") > 0 }
    }

    @Test
    fun restoreDefaultLabelsAddsTheMissingOnesAndSaysHowMany() {
        labelsOn()
        val keys = LabelLook.DEFAULTS.joinToString(",") { "\"${it.key}\"" }
        server.on("POST", "/api/lists/defaults", FakeServer.json(200, """{"data":[$five],"added":[$keys]}"""))
        showSettings()
        // Its own row, right after Appearance, as on the computer.
        assertTrue(top("Appearance") < top("Labels") && top("Labels") < top("Account & plan"))
        restore()
        assertEquals("one tap, nothing asked first", 1, server.requestsTo("POST", "/api/lists/defaults").size)
        pumpUntil("the toast") { count("5 suggested labels added") > 0 }
        pumpUntil("the labels") { vm.lists.value.map { it.key } == LabelLook.DEFAULTS.map { it.key } }
        // Back goes to Settings.
        press("Back")
        compose.onNode(hasText("Appearance") and hasClickAction()).assertExists()
    }

    @Test
    fun restoreDefaultLabelsSaysWhenEveryOneWasThereAlready() {
        labelsOn()
        server.on("POST", "/api/lists/defaults", FakeServer.json(200, """{"data":[$five],"added":[]}"""))
        showSettings()
        restore()
        pumpUntil("the toast") { count("You already have every suggested label.") > 0 }
        assertEquals(0, count("suggested labels added"))
    }

    @Test
    fun aRefusedRestoreIsTheViewModelsMessage() {
        labelsOn()
        server.on(
            "POST",
            "/api/lists/defaults",
            FakeServer.json(422, """{"message":"Suggested labels need a newer server.","code":"not_supported"}""")
        )
        showSettings()
        restore()
        pumpUntil("the message") { vm.message.value?.contains("newer server") == true }
        assertEquals(0, count("suggested labels added"))
        assertEquals(0, count("You already have every suggested label."))
    }

    @Test
    fun itSaysTheComputersWordsInEnglishAndUrdu() {
        val desktop = Json.parseToJsonElement(File("../../desktop/src/i18n/ur.json").readText()).jsonObject
        val en = V2Testing.resources(EchoLanguage.English)
        val ur = V2Testing.resources(EchoLanguage.Urdu)
        val note = "Restore default labels adds Urgent, Pending, In progress, Follow up and Done where you don't have them. " +
            "Labels you already have stay as they are."
        val words = listOf(
            R.string.v2_set_page_labels to "Labels",
            R.string.v2_lb_restore to "Restore default labels",
            R.string.v2_lb_restore_note to note,
            R.string.v2_lb_restore_none to "You already have every suggested label.",
            R.string.v2_lb_adding to "Adding…"
        )
        for ((id, english) in words) {
            assertEquals(english, en.getString(id))
            assertEquals(english, desktop.getValue(english).jsonPrimitive.content, ur.getString(id))
        }
        val (one, other) = desktop.getValue(":count suggested label added|:count suggested labels added").jsonPrimitive.content.split('|')
        assertEquals("1 suggested label added", en.getQuantityString(R.plurals.v2_lb_restore_added, 1, 1))
        assertEquals("5 suggested labels added", en.getQuantityString(R.plurals.v2_lb_restore_added, 5, 5))
        assertEquals(one.replace(":count", "1"), ur.getQuantityString(R.plurals.v2_lb_restore_added, 1, 1))
        assertEquals(other.replace(":count", "5"), ur.getQuantityString(R.plurals.v2_lb_restore_added, 5, 5))
    }
}
