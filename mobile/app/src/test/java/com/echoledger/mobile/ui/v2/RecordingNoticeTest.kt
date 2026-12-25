package com.echoledger.mobile.ui.v2

import android.app.Application
import android.content.ClipboardManager
import android.content.Context
import android.content.res.Configuration
import androidx.compose.foundation.text.contextmenu.data.TextContextMenuItem
import androidx.compose.foundation.text.contextmenu.data.TextContextMenuKeys
import androidx.compose.foundation.text.contextmenu.provider.LocalTextContextMenuToolbarProvider
import androidx.compose.foundation.text.contextmenu.provider.TextContextMenuDataProvider
import androidx.compose.foundation.text.contextmenu.provider.TextContextMenuProvider
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.junit4.createComposeRule
import androidx.compose.ui.test.longClick
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performTouchInput
import androidx.test.core.app.ApplicationProvider
import com.echoledger.mobile.R
import com.echoledger.mobile.testsupport.QuietMagnifier
import com.echoledger.mobile.ui.v2.madad.RecordingNotice
import com.echoledger.mobile.ui.v2.madad.RecordingNoticeText
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import java.util.Locale
import kotlinx.coroutines.awaitCancellation
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * Madad MM-17: the recording notice, ready to copy into the chat before a call, in the other person's language (English
 * while it is not known). One tap copies it; the person sends it, the app never does.
 */
@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w411dp-h891dp-420dpi", application = Application::class)
class RecordingNoticeTest {
    @get:Rule
    val compose = createComposeRule()

    private val en = "I use an assistant that records and translates this call. Is that okay?"
    private val ar = "أستخدم مساعدًا يسجل هذه المكالمة ويترجمها. هل توافق؟"
    private val ur = "میں ایک اسسٹنٹ استعمال کرتا ہوں جو کال ریکارڈ اور ترجمہ کرتا ہے۔ ٹھیک ہے؟"

    private val context: Context get() = ApplicationProvider.getApplicationContext()

    private fun clip(): String? =
        (context.getSystemService(Context.CLIPBOARD_SERVICE) as ClipboardManager).primaryClip?.getItemAt(0)?.text?.toString()

    @Test
    fun the_sentences_are_the_designs_in_arabic_urdu_and_english_and_wait_for_a_native_check() {
        assertEquals(mapOf("en" to en, "ar" to ar, "ur" to ur), RecordingNoticeText.SENTENCES)
        assertEquals(listOf("ar", "ur", "en"), RecordingNoticeText.LANGUAGES)
        assertEquals(listOf("ar", "ur"), RecordingNoticeText.NEEDS_NATIVE_CHECK)
        // The same sentences as the desktop's (desktop/src/v2/madad/noticeText.ts).
        val desktop = java.io.File("../../desktop/src/v2/madad/noticeText.ts").readText()
        for (sentence in listOf(en, ar, ur)) assert(desktop.contains("\"$sentence\"")) { sentence }
    }

    @Test
    fun it_goes_in_the_other_persons_language_and_english_while_that_is_not_known() {
        assertEquals("ar", RecordingNoticeText.languageFor("ar"))
        assertEquals("ar", RecordingNoticeText.languageFor("ar-SA"))
        assertEquals("ar", RecordingNoticeText.languageFor("Arabic"))
        assertEquals("ur", RecordingNoticeText.languageFor("ur_PK"))
        assertEquals("ur", RecordingNoticeText.languageFor("urdu"))
        assertEquals("en", RecordingNoticeText.languageFor("de"))
        assertEquals("en", RecordingNoticeText.languageFor("auto"))
        assertEquals("en", RecordingNoticeText.languageFor(null))
    }

    @Test
    fun one_tap_copies_the_sentence_in_their_language() {
        compose.setContent { EchoV2Theme(darkTheme = false, language = EchoLanguage.English) { RecordingNotice(theirLanguage = "ar") } }
        compose.onNodeWithText(ar).assertIsDisplayed()
        // What it says, for a person who does not read Arabic.
        compose.onNodeWithText(en).assertIsDisplayed()
        compose.onNodeWithText(ur).assertDoesNotExist()
        compose.onNodeWithText("Copy").performClick()
        assertEquals(ar, clip())
        compose.onNodeWithText("Copied. Paste it into your chat with them.").assertIsDisplayed()
    }

    @Test
    fun the_person_can_choose_another_language_before_copying() {
        var their by mutableStateOf<String?>(null)
        compose.setContent { EchoV2Theme(darkTheme = true, language = EchoLanguage.English) { RecordingNotice(theirLanguage = their) } }
        compose.onNodeWithText("English").assertIsSelected()
        compose.onNodeWithText(en).assertIsDisplayed()
        compose.onNodeWithText("اردو").performClick()
        compose.onNodeWithText(ur).assertIsDisplayed()
        compose.onNodeWithText("Copy").performClick()
        assertEquals(ur, clip())
        // Their language became known: the notice follows it.
        their = "ar"
        compose.waitForIdle()
        compose.onNodeWithText("العربية").assertIsSelected()
        compose.onNodeWithText(ar).assertIsDisplayed()
    }

    @Test
    fun its_words_are_in_urdu_on_an_urdu_phone_and_the_english_notice_stays_english() {
        val urdu = context.createConfigurationContext(Configuration(context.resources.configuration).apply { setLocale(Locale("ur")) })
        val label = urdu.getString(R.string.md_notice_label)
        assertNotEquals(context.getString(R.string.md_notice_label), label)
        val shown =
            listOf(
                R.string.md_notice_language,
                R.string.md_notice_copy,
                R.string.md_notice_copied,
                R.string.md_notice_copy_failed
            )
        for (id in shown) {
            assertNotEquals(context.getString(id), urdu.getString(id))
        }
        // The same Urdu as the computer's for the same English.
        val computer = java.io.File("../../desktop/src/v2/madad/noticeText.ts").readText()
        val shared =
            listOf(
                R.string.md_notice_label,
                R.string.md_notice_language,
                R.string.md_notice_copied,
                R.string.md_notice_copy_failed
            )
        for (id in shared) {
            assert(computer.contains("\"${context.getString(id)}\": \"${urdu.getString(id)}\"")) { context.getString(id) }
        }
        compose.setContent { EchoV2Theme(darkTheme = false, language = EchoLanguage.Urdu) { RecordingNotice(theirLanguage = "en") } }
        compose.onNodeWithText(label).assertIsDisplayed()
        compose.onNodeWithText(en).assertIsDisplayed()
    }

    @Test
    fun an_urdu_phone_says_in_urdu_what_the_sentence_means() {
        compose.setContent { EchoV2Theme(darkTheme = false, language = EchoLanguage.Urdu) { RecordingNotice(theirLanguage = "ar") } }
        compose.onNodeWithText(ar).assertIsDisplayed()
        compose.onNodeWithText(ur).assertIsDisplayed()
        compose.onNodeWithText(en).assertDoesNotExist()
        // In Urdu it says itself what it means: once is enough.
        compose.onNodeWithText("اردو").performClick()
        compose.onNodeWithText(ur).assertIsDisplayed()
        compose.onNodeWithText(ar).assertDoesNotExist()
        compose.onNodeWithText(en).assertDoesNotExist()
    }

    @Test
    @Config(shadows = [QuietMagnifier::class])
    fun the_sentence_can_be_copied_by_hand_when_the_button_cannot() {
        var menu by mutableStateOf<TextContextMenuDataProvider?>(null)
        val toolbar =
            object : TextContextMenuProvider {
                override suspend fun showTextContextMenu(dataProvider: TextContextMenuDataProvider) {
                    menu = dataProvider
                    awaitCancellation()
                }
            }
        compose.setContent {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                CompositionLocalProvider(LocalTextContextMenuToolbarProvider provides toolbar) { RecordingNotice(theirLanguage = "ar") }
            }
        }
        compose.onNodeWithText(ar).performTouchInput { longClick() }
        compose.waitUntil(10_000) { menu != null }
        val offered = menu!!.data().components.filterIsInstance<TextContextMenuItem>().map { it.key }
        assert(TextContextMenuKeys.CopyKey in offered) { offered }
    }
}
