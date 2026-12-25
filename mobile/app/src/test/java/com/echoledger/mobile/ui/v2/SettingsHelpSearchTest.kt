package com.echoledger.mobile.ui.v2

import android.content.res.Configuration
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performTextInput
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.settings.SettingsHelp
import com.echoledger.mobile.ui.v2.settings.SettingsSearch
import com.echoledger.mobile.ui.v2.settings.V2SettingsRoot
import com.echoledger.mobile.ui.v2.shell.ProfileState
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import java.util.Locale
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Settings search finds Help answers apart from the settings, as on the computer (bugs/PARITY.md section 3): the
 * question with its answer's first sentence, in English and Urdu; a tap opens the setting it is about.
 */
class SettingsHelpSearchTest : ScreenTest() {
    private val urdu
        get() = app.createConfigurationContext(Configuration(app.resources.configuration).apply { setLocale(Locale("ur")) }).resources

    @Test
    fun helpAnswersAreFoundByTheirWordsAndOpenTheirSetting() {
        val pay = SettingsSearch.help(app.resources, "pay").map { it.answer.id }
        assertTrue(pay.toString(), "help.article.pay" in pay)
        val dark = SettingsSearch.help(app.resources, "dark mode").single()
        assertEquals("help.article.dark_mode", dark.answer.id)
        assertEquals("How do I turn on dark mode?", dark.question)
        assertEquals("Go to Settings › Appearance › Theme and choose Dark.", dark.line)
        assertEquals("appearance.theme", dark.item.id)
        // The settings stay apart: Theme is still a setting result.
        assertTrue(SettingsSearch.search(app.resources, "dark mode").any { it.item.id == "appearance.theme" })
        assertEquals(emptyList<String>(), SettingsSearch.help(app.resources, "  ").map { it.answer.id })
        // Every answer opens a setting this phone shows.
        val shown = SettingsSearch.items().map { it.id }.toSet()
        SettingsHelp.answers.forEach { assertTrue(it.opens, it.opens in shown) }
    }

    @Test
    fun theFirstSentenceInEnglishAndUrdu() {
        assertEquals(
            "Tap Upgrade, choose a plan and send the amount to the account shown (bank transfer or JazzCash).",
            SettingsHelp.firstSentence(
                "Tap Upgrade, choose a plan and send the amount to the account shown (bank transfer or JazzCash). Then add a receipt."
            )
        )
        assertEquals(
            "ہم ہر روز رسیدیں دیکھتے ہیں۔",
            SettingsHelp.firstSentence("ہم ہر روز رسیدیں دیکھتے ہیں۔ زیادہ تر چند گھنٹوں میں ہو جاتی ہیں۔")
        )
        assertEquals("No full stop", SettingsHelp.firstSentence("No full stop"))
    }

    /** Both ways to pay since JazzCash came next to bank transfer: the answer points at the account the Pay screen shows. */
    @Test
    fun thePayAnswerNamesBankTransferAndJazzCash() {
        val pay = SettingsSearch.help(app.resources, "pay").first { it.answer.id == "help.article.pay" }
        assertEquals("Tap Upgrade, choose a plan and send the amount to the account shown (bank transfer or JazzCash).", pay.line)
        val urduPay = SettingsSearch.help(urdu, "ادائیگی").first { it.answer.id == "help.article.pay" }
        assertEquals("اپ گریڈ دبائیں، کوئی پلان چنیں اور رقم دکھائے گئے اکاؤنٹ (بینک ٹرانسفر یا JazzCash) میں بھیجیں۔", urduPay.line)
    }

    @Test
    fun anUrduQuestionIsFoundByItsUrduWords() {
        val hit = SettingsSearch.help(urdu, "ڈارک موڈ").single()
        assertEquals("ڈارک موڈ کیسے آن کروں؟", hit.question)
        assertEquals("ترتیبات › ظاہری شکل › تھیم میں جائیں اور ڈارک چنیں۔", hit.line)
    }

    @Test
    fun searchShowsHelpUnderItsHeadingAndATapOpensTheSetting() {
        var opened: Pair<String, String?>? = null
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                V2SettingsRoot(AppSettings(), ProfileState.Loading, true, {}, {}, { p, h -> opened = p to h }, {}, {})
            }
        }
        compose.onNodeWithText("Search settings").performTextInput("delete my account")
        pumpUntil("the answer") { compose.onAllNodesWithText("How do I delete my account?").fetchSemanticsNodes().isNotEmpty() }
        compose.onNodeWithText("Help").assertExists()
        compose.onNodeWithText("Go to Settings › Privacy & data › Delete my account.").assertExists()
        compose.onNode(hasText("How do I delete my account?") and hasClickAction()).performClick()
        assertEquals("privacy" to "account.delete", opened)
    }
}
