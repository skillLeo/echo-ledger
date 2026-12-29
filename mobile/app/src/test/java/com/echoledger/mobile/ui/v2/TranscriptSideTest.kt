package com.echoledger.mobile.ui.v2

import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onFirst
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.SegmentCheckDto
import com.echoledger.mobile.data.SegmentDto
import com.echoledger.mobile.data.TranscriptSummary
import com.echoledger.mobile.data.ViewCheckDto
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.ui.ShowAs
import com.echoledger.mobile.ui.v2.library.TranscriptState
import com.echoledger.mobile.ui.v2.library.TranscriptTools
import com.echoledger.mobile.ui.v2.library.V2RecordingContent
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Every line of a transcript stands on its own language's side, short or long: English on the left, Urdu on the right,
 * whatever the app speaks. A short line used to stand on the screen's side and a long one on its own.
 */
class TranscriptSideTest : ScreenTest() {
    private val shortEnglish = "Yes, sure."
    private val longEnglish =
        "The documents are ready, and the goods come by sea next Tuesday if the weather lets the ship leave the harbour."
    private val shortUrdu = "جی ہاں۔"
    private val longUrdu =
        "کاغذات تیار ہیں، اور اگر موسم نے جہاز کو بندرگاہ سے نکلنے دیا تو سامان اگلے منگل کو سمندر کے راستے پہنچ جائے گا۔"
    private val secondEngine = "Yes, sir."
    private val title = "Bilal Traders · shipment, prices and the papers for the harbour"

    private fun page(language: EchoLanguage, tools: TranscriptTools = TranscriptTools()) = show {
        EchoV2Theme(darkTheme = false, language = language) {
            V2RecordingContent(
                item = LibraryItem(
                    id = "01JSESSION",
                    sourceDevice = "phone",
                    sourceApp = "whatsapp",
                    title = title,
                    startedAt = "2026-10-20T10:00:00+00:00",
                    durationMs = 60_000,
                    status = "completed",
                    transcript = TranscriptSummary(finalStatus = "completed", finalTranscriptId = "01JTRANSCRIPT", finalLanguage = "ur"),
                    updatedAt = "2026-10-20T10:05:00+00:00"
                ),
                transcript = TranscriptState.Lines(
                    listOf(shortEnglish, longEnglish, shortUrdu, longUrdu).mapIndexed { i, words ->
                        SegmentDto(
                            channel = 1 + i % 2,
                            speaker = if (i % 2 == 0) "Me" else "Client",
                            startMs = 12_000L * i,
                            endMs = 12_000L * i + 10_000,
                            text = words,
                            check = if (words == shortEnglish) SegmentCheckDto(text = secondEngine) else null
                        )
                    }
                ),
                positionMs = 0,
                durationMs = 60_000,
                playing = false,
                speed = 1f,
                onPlayPause = {},
                onSeek = {},
                onSpeed = {},
                onShare = {},
                onDelete = {},
                onRetry = {},
                onBack = {},
                onCopy = {},
                onMore = {},
                tools = tools
            )
        }
    }

    private fun box(words: String) =
        compose.onAllNodes(hasText(words, substring = true), useUnmergedTree = true).onFirst().fetchSemanticsNode().boundsInRoot

    private fun eachOnItsSide() {
        assertEquals("a short and a long English line start on the same side", box(longEnglish).left, box(shortEnglish).left, 1f)
        assertEquals("a short and a long Urdu line start on the same side", box(longUrdu).right, box(shortUrdu).right, 1f)
        assertTrue("English on the left, Urdu on the right", box(shortEnglish).right < box(shortUrdu).left)
    }

    @Test
    fun onAnUrduPage() {
        page(EchoLanguage.Urdu)
        eachOnItsSide()
    }

    @Test
    fun onAnEnglishPage() {
        page(EchoLanguage.English)
        eachOnItsSide()
    }

    @Test
    fun whatASecondEngineHeardStandsUnderItsWords() {
        page(EchoLanguage.Urdu)
        assertEquals(box(shortEnglish).left, box(secondEngine).left, 1f)
    }

    /** A translation's "check amount" belongs to its line: on an Urdu page it stands under the English words, not across. */
    @Test
    fun aMarkToCheckStandsUnderItsWords() {
        val said = "پندرہ ہزار روپے"
        val shown = listOf("The price is 50,000 rupees", longEnglish, shortEnglish, longEnglish)
        page(
            EchoLanguage.Urdu,
            TranscriptTools(
                available = listOf("english"),
                showAs = ShowAs.ENGLISH,
                shown = shown,
                checks = mapOf(0 to listOf(ViewCheckDto("amount", said, "50,000 rupees", listOf(13, 26))))
            )
        )
        assertEquals(box(shown[0]).left, box(said).left, 1f)
    }
}
