package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.createComposeRule
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import com.echoledger.mobile.R
import com.echoledger.mobile.net.AiExportException
import com.echoledger.mobile.net.ApiException
import com.echoledger.mobile.ui.v2.library.ExportChoices
import com.echoledger.mobile.ui.v2.library.ExportFormat
import com.echoledger.mobile.ui.v2.library.PhoneAction
import com.echoledger.mobile.ui.v2.library.SelectionAction
import com.echoledger.mobile.ui.v2.library.aiExportProblem
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/**
 * Export ▸ For AI, with screens (AIX-01) on the phone: a row's Export sheet has the desktop's sub-menu as a group with
 * its action id (recording.exportForAi) and its two files, in English and Urdu, and says what went wrong in words.
 */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class ExportForAiMenuTest {
    @get:Rule
    val compose = createComposeRule()

    @Test
    fun aRowsExportOffersTheZipAndThePdfForAiUnderTheirGroup() {
        val picked = mutableListOf<SelectionAction>()
        var language by mutableStateOf(EchoLanguage.English)
        compose.setContent {
            EchoV2Theme(darkTheme = false, language = language) {
                Column(Modifier.verticalScroll(rememberScrollState())) { ExportChoices { picked += it } }
            }
        }
        for (lang in listOf(EchoLanguage.English, EchoLanguage.Urdu)) {
            language = lang
            compose.waitForIdle()
            val r = V2Testing.resources(lang)
            compose.onNode(
                hasTestTag("action:recording.exportForAi") and hasText(r.getString(PhoneAction.ExportForAi.label))
            ).assertExists()
            compose.onNode(hasText(r.getString(R.string.v2_rec_export_ai_zip)) and hasClickAction()).assertExists()
        }
        language = EchoLanguage.English
        compose.waitForIdle()
        val pdf = compose.onAllNodes(hasText("PDF (.pdf)") and hasClickAction()).onFirst()
        runCatching { pdf.performScrollTo() }
        pdf.performClick()
        compose.onAllNodes(hasText("ZIP (.zip)") and hasClickAction()).onFirst().performClick()
        assertEquals(listOf(SelectionAction.ExportForAi("ai_pdf"), SelectionAction.ExportForAi("ai_zip")), picked)
    }

    @Test
    fun theWordsAreTheDesktopsAndTheFormatsTheServers() {
        val en = V2Testing.resources(EchoLanguage.English)
        val ur = V2Testing.resources(EchoLanguage.Urdu)
        assertEquals("For AI, with screens", en.getString(PhoneAction.ExportForAi.label))
        assertEquals("اے آئی کے لیے، اسکرینز کے ساتھ", ur.getString(PhoneAction.ExportForAi.label))
        assertEquals(listOf("ai_zip", "ai_pdf"), ExportFormat.entries.filter { it.ai }.map { it.wire })
    }

    @Test
    fun eachFailureIsSaidInThePagesLanguage() {
        val ur = V2Testing.resources(EchoLanguage.Urdu)
        assertEquals(
            ur.getString(R.string.v2_rec_export_ai_failed),
            aiExportProblem(ur, AiExportException(AiExportException.Reason.Failed, "boom"))
        )
        assertEquals(ur.getString(R.string.v2_rec_export_ai_slow), aiExportProblem(ur, AiExportException(AiExportException.Reason.TooSlow)))
        assertEquals(
            ur.getString(R.string.v2_rec_export_ai_off_server),
            aiExportProblem(ur, AiExportException(AiExportException.Reason.OffServer))
        )
        // The server's own refusal keeps its words, as every export.
        assertEquals("Transcript not found.", aiExportProblem(ur, ApiException(404, "Transcript not found.", "transcript_not_found")))
    }
}
