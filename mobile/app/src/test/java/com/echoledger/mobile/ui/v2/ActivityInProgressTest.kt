package com.echoledger.mobile.ui.v2

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import com.echoledger.mobile.data.ActivityResponse
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.TranscriptSummary
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.activity.ActivityActions
import com.echoledger.mobile.ui.v2.activity.InProgressRow
import com.echoledger.mobile.ui.v2.activity.V2ActivityContent
import com.echoledger.mobile.ui.v2.activity.inProgressRows
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.V2Text
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import java.time.LocalDate
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Activity › In progress, as the computer has it (bugs/PARITY.md section 3): this phone's uploads first, waiting or
 * being sent with how much went, then the Library's recordings being transcribed, each opening its recording; a failed
 * upload stays in Needs action.
 */
class ActivityInProgressTest : ScreenTest() {
    private val opened = mutableListOf<String>()

    private fun libraryItem(id: String, title: String, finalStatus: String?, deleted: Boolean = false) = LibraryItem(
        id = id,
        title = title,
        sourceApp = "whatsapp",
        deleted = deleted,
        transcript = TranscriptSummary(finalStatus = finalStatus),
        updatedAt = "2026-11-21T09:00:00Z"
    )

    @Test
    fun theRowsAreThePhonesUploadsThenTheRecordingsBeingTranscribed() {
        val text = V2Text.from(app.resources)
        val rows = inProgressRows(
            pending = listOf(
                HomeFixtures.waiting("q1", "Omar Khan", 60_000, state = "queued"),
                HomeFixtures.waiting("u1", "Sana Malik", 60_000, state = "uploading"),
                HomeFixtures.waiting("f1", "Bilal Traders", 60_000, state = "failed"),
                HomeFixtures.waiting("w1", "Ayesha Khan", 60_000)
            ),
            library = listOf(
                libraryItem("r1", "Weekly sync", "processing"),
                libraryItem("r2", "Client review", "completed"),
                libraryItem("r3", "Old call", "processing", deleted = true),
                libraryItem("r4", "Interview", "failed")
            ),
            text = text,
            transcribing = "Transcribing…",
            uploadingPercent = { "Uploading $it%" },
            sent = mapOf("u1" to (2 to 5))
        )
        assertEquals(
            listOf(
                InProgressRow("upload-q1", "Omar Khan", text.waitingToUpload, null),
                InProgressRow("upload-u1", "Sana Malik", "Uploading 40%", null),
                InProgressRow("r1", "Weekly sync", "Transcribing…", "r1")
            ),
            rows
        )
    }

    private fun show(rows: List<InProgressRow>, language: EchoLanguage = EchoLanguage.English) = show {
        EchoV2Theme(darkTheme = false, language = language) {
            CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                V2ActivityContent(
                    load = { ActivityResponse() },
                    markRead = { 0 },
                    waiting = emptyList(),
                    failedUploads = emptyList(),
                    untranscribed = 0,
                    failedTranscripts = 0,
                    skipped = emptyList(),
                    missed = emptyList(),
                    actions = ActivityActions(onOpenRecording = { opened += it }, onFix = {}, onOpenUntranscribed = {}),
                    onKeep = {},
                    onDiscard = {},
                    onRetryUploads = {},
                    onRestore = {},
                    onMissedRead = {},
                    onMissedDismiss = {},
                    today = LocalDate.parse("2026-11-21"),
                    inProgress = rows
                )
            }
        }
    }

    private val rows = listOf(
        InProgressRow("upload-u1", "Sana Malik", "Uploading 40%", null),
        InProgressRow("r1", "Weekly sync", "Transcribing…", "r1")
    )

    @Test
    fun activityListsInProgressAndATranscribingRowOpensItsRecording() {
        show(rows)
        pumpUntil("In progress") { compose.onAllNodesWithText("In progress").fetchSemanticsNodes().isNotEmpty() }
        compose.onNodeWithText("Uploading 40%").assertExists()
        assertTrue(
            "something on its way is not 'all caught up'",
            compose.onAllNodesWithText("You're all caught up").fetchSemanticsNodes().isEmpty()
        )
        compose.onNode(hasText("Weekly sync") and hasClickAction()).performClick()
        assertEquals(listOf("r1"), opened)
        assertTrue(
            "an upload still on this phone opens nothing",
            compose.onAllNodes(hasText("Sana Malik") and hasClickAction()).fetchSemanticsNodes().isEmpty()
        )
    }

    @Test
    fun inProgressInUrdu() {
        show(rows, language = EchoLanguage.Urdu)
        pumpUntil("جاری ہے") { compose.onAllNodesWithText("جاری ہے").fetchSemanticsNodes().isNotEmpty() }
    }

    @Test
    fun nothingOnItsWayShowsNoInProgress() {
        show(emptyList())
        pumpUntil("all caught up") { compose.onAllNodesWithText("You're all caught up").fetchSemanticsNodes().isNotEmpty() }
        assertTrue(compose.onAllNodesWithText("In progress").fetchSemanticsNodes().isEmpty())
    }
}
