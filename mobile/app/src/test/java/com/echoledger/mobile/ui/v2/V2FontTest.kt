package com.echoledger.mobile.ui.v2

import android.app.Application
import androidx.compose.material3.Text
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.test.junit4.createComposeRule
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.text.TextLayoutResult
import androidx.compose.ui.text.font.FontFamily
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.ui.design.ArabicNaskh
import com.echoledger.mobile.ui.design.Inter
import com.echoledger.mobile.ui.design.UrduNastaliq
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/**
 * v2's letters are the app's own, as on the classic screens (docs/PLAN_V2_PARITY.md section 6): Inter for Latin, Noto
 * Nastaliq Urdu for Urdu, Noto Naskh Arabic for Arabic, whatever font the phone uses (a Samsung with a handwritten
 * system font looked handwritten in v2). "Use the phone's font" is off by default and is the only way to the phone's.
 */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34], qualifiers = "w411dp-h891dp-420dpi", application = Application::class)
class V2FontTest {
    @get:Rule
    val compose = createComposeRule()

    private var phoneFont by mutableStateOf(AppSettings().phoneFont)
    private var language by mutableStateOf(EchoLanguage.English)

    private fun family(words: String): FontFamily? {
        val results = mutableListOf<TextLayoutResult>()
        compose.onNodeWithText(words).fetchSemanticsNode().config[SemanticsActions.GetTextLayoutResult].action?.invoke(results)
        return results.single().layoutInput.style.fontFamily
    }

    private fun show() = compose.setContent {
        EchoV2Theme(darkTheme = false, language = language, phoneFont = phoneFont) {
            androidx.compose.foundation.layout.Column {
                Text("Ayesha Siddiqui", style = EchoV2.type.body)
                Text("12:05", style = EchoV2.type.mono)
                Text("Payment in 45 days", style = EchoV2.type.content("Payment in 45 days", EchoV2.type.body))
                Text("کل کی میٹنگ", style = EchoV2.type.content("کل کی میٹنگ", EchoV2.type.body))
                Text("السلام عليكم", style = EchoV2.type.content("السلام عليكم", EchoV2.type.body))
            }
        }
    }

    @Test
    fun v2TextUsesTheBundledFacesWhileUseThePhonesFontIsOff() {
        assertFalse("Use the phone's font is off by default", AppSettings().phoneFont)
        show()
        assertEquals(Inter, family("Ayesha Siddiqui"))
        assertEquals(Inter, family("12:05"))
        assertEquals(Inter, family("Payment in 45 days"))
        assertEquals(UrduNastaliq, family("کل کی میٹنگ"))
        assertEquals(ArabicNaskh, family("السلام عليكم"))
        // On the Urdu screens: Urdu in Nastaliq, English content and clocks still in Inter.
        language = EchoLanguage.Urdu
        compose.waitForIdle()
        assertEquals(UrduNastaliq, family("Ayesha Siddiqui"))
        assertEquals(Inter, family("Payment in 45 days"))
        assertEquals(Inter, family("12:05"))
        assertEquals(UrduNastaliq, family("کل کی میٹنگ"))
    }

    @Test
    fun usingThePhonesFontChangesOnlyTheLatinFace() {
        phoneFont = true
        show()
        assertEquals(FontFamily.Default, family("Ayesha Siddiqui"))
        assertEquals(FontFamily.Default, family("12:05"))
        assertEquals(UrduNastaliq, family("کل کی میٹنگ"))
        language = EchoLanguage.Urdu
        compose.waitForIdle()
        assertEquals(UrduNastaliq, family("Ayesha Siddiqui"))
        assertEquals(FontFamily.Default, family("Payment in 45 days"))
    }

    /** A field's face follows what is typed: a Latin name on an Urdu screen in Inter (Nastaliq's Latin is serif), Urdu in Nastaliq. */
    @Test
    fun aLatinNameTypedOnAnUrduScreenIsInTheLatinFace() {
        language = EchoLanguage.Urdu
        compose.setContent {
            EchoV2Theme(darkTheme = false, language = language, phoneFont = phoneFont) {
                androidx.compose.foundation.layout.Column {
                    com.echoledger.mobile.ui.v2.components.EchoTextField("Ayesha Siddiqui", {}, label = "نام")
                    com.echoledger.mobile.ui.v2.components.EchoTextField("عائشہ صدیقی", {}, label = "دوسرا نام")
                }
            }
        }
        assertEquals(Inter, family("Ayesha Siddiqui"))
        assertEquals(UrduNastaliq, family("عائشہ صدیقی"))
    }

    /** On the Urdu screens the Latin words inside a line (a name, Pro, EchoLedger, GB) keep the Latin face, the rest Nastaliq. */
    @Test
    fun latinWordsInsideAnUrduLineKeepTheLatinFace() {
        val line = "Ayesha Siddiqui · Pro · 212 / 300 منٹ استعمال ہوئے"
        val urdu = com.echoledger.mobile.ui.v2.theme.EchoV2Type(UrduNastaliq, Inter, urdu = true).latinRuns(line)
        assertEquals(line, urdu.text)
        // The " · " between the parts too, so its spaces are a word's gap, not Nastaliq's hair.
        assertEquals(listOf("Ayesha Siddiqui", " · ", "Pro", " · "), urdu.spanStyles.map { line.substring(it.start, it.end) })
        assertEquals(listOf<FontFamily?>(Inter, Inter, Inter, Inter), urdu.spanStyles.map { it.item.fontFamily })
        val kept = "12 ریکارڈنگز میں 1.4 GB · 30 دن تک رکھی جاتی ہیں"
        val storage = com.echoledger.mobile.ui.v2.theme.EchoV2Type(UrduNastaliq, Inter, urdu = true).latinRuns(kept)
        assertEquals(listOf("GB", " · "), storage.spanStyles.map { kept.substring(it.start, it.end) })
        // A line with no Latin letters, and any line on the English screens, stays as it is.
        assertEquals(
            0,
            com.echoledger.mobile.ui.v2.theme.EchoV2Type(UrduNastaliq, Inter, urdu = true).latinRuns("کل کی میٹنگ").spanStyles.size
        )
        assertEquals(0, com.echoledger.mobile.ui.v2.theme.EchoV2Type(Inter, Inter, urdu = false).latinRuns(line).spanStyles.size)
    }
}
