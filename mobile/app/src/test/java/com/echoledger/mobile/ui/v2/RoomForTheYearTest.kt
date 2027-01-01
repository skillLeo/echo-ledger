package com.echoledger.mobile.ui.v2

import android.content.res.Configuration
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.text.TextLayoutResult
import androidx.compose.ui.unit.Density
import com.echoledger.mobile.calls.MissedItem
import com.echoledger.mobile.calls.MissedReason
import com.echoledger.mobile.data.ActivityItemDto
import com.echoledger.mobile.data.ActivityResponse
import com.echoledger.mobile.data.BinItemDto
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.storeRecording
import com.echoledger.mobile.ui.TextCuts
import com.echoledger.mobile.ui.WaitingSummaryCard
import com.echoledger.mobile.ui.v2.activity.ActivityActions
import com.echoledger.mobile.ui.v2.activity.V2ActivityContent
import com.echoledger.mobile.ui.v2.assistant.AssistantHub
import com.echoledger.mobile.ui.v2.assistant.AssistantWords
import com.echoledger.mobile.ui.v2.assistant.CallKind
import com.echoledger.mobile.ui.v2.assistant.HubActions
import com.echoledger.mobile.ui.v2.assistant.HubUi
import com.echoledger.mobile.ui.v2.assistant.Prep
import com.echoledger.mobile.ui.v2.components.EchoAvatar
import com.echoledger.mobile.ui.v2.components.EchoIconButton
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoListRow
import com.echoledger.mobile.ui.v2.components.EchoSettingRow
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.library.LibraryModel
import com.echoledger.mobile.ui.v2.library.V2TrashContent
import com.echoledger.mobile.ui.v2.requests.V2SubmissionsPage
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.v2Text
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.theme.screenLocale
import com.echoledger.mobile.ui.v2.workspace.ProjectCard
import com.echoledger.mobile.ui.v2.workspace.ProjectRow
import com.echoledger.mobile.util.AppClock
import com.echoledger.mobile.util.FixedClockRule
import java.time.Instant
import java.time.LocalDate
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * A day of another year is longer by its year: on the narrowest phone, in English and Urdu, from the normal text to twice as
 * large, it stands there whole, and pushes nothing out that stood there before. Read on 5 January 2027.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w360dp-h3000dp-xhdpi")
class RoomForTheYearTest : ScreenTest() {
    @get:Rule
    val clock = FixedClockRule(Instant.parse("2027-01-05T09:00:00Z"))

    private data class Look(val language: EchoLanguage, val scale: Float)

    private val looks = EchoLanguage.entries.flatMap { l -> listOf(1f, 1.15f, 1.3f, 1.5f, 2f).map { Look(l, it) } }

    /** The texts on the screen that can't be read whole: they end in "…", or ([words]) a line ends inside a word. */
    private fun cut(words: Boolean): List<String> =
        compose.onAllNodes(hasText("", substring = true), useUnmergedTree = true).fetchSemanticsNodes().mapNotNull { node ->
            val drawn = mutableListOf<TextLayoutResult>()
            node.config.getOrNull(SemanticsActions.GetTextLayoutResult)?.action?.invoke(drawn)
            drawn.firstOrNull { it.isLineEllipsized(it.lineCount - 1) || (words && TextCuts.problem(it) != null) }?.layoutInput?.text?.text
        }

    /** What is cut of [page] in each look, where [counts] holds for the text; [shown] is on the page once it is loaded. */
    private fun cutOn(
        shown: String,
        counts: (String) -> Boolean,
        words: Boolean = true,
        page: @Composable () -> Unit
    ): Map<Look, List<String>> {
        var look by mutableStateOf(looks.first())
        show {
            key(look) {
                TextScale(look.scale) {
                    EchoV2Theme(darkTheme = false, language = look.language) {
                        CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) { page() }
                    }
                }
            }
        }
        return looks.associateWith { one ->
            look = one
            compose.waitForIdle()
            pumpUntil("\"$shown\" in $one") { compose.onAllNodesWithText(shown, substring = true).fetchSemanticsNodes().isNotEmpty() }
            cut(words).filter(counts)
        }.filterValues { it.isNotEmpty() }
    }

    /** The text [scale] as Android 14 does it: large letters grow less than small ones. */
    @Composable
    private fun TextScale(scale: Float, content: @Composable () -> Unit) {
        val base = LocalContext.current
        val config = Configuration(LocalConfiguration.current).apply { fontScale = scale }
        val scaled = remember(scale) { base.createConfigurationContext(config) }
        CompositionLocalProvider(LocalDensity provides Density(scaled), LocalConfiguration provides config, content = content)
    }

    private val whole = emptyMap<Look, List<String>>()
    private val withAYear = { text: String -> "202" in text }

    @Test
    fun theDayARecordingInTrashIsErased() = assertEquals(
        whole,
        cutOn("Karachi Cargo", withAYear) {
            V2TrashContent(
                listOf(
                    BinItemDto("1", "Karachi Cargo", eraseAt = "2026-12-31T18:45:00Z", audioOnly = true),
                    BinItemDto("2", "Bilal Traders", eraseAt = "2026-12-31T09:05:00Z")
                ),
                168,
                {},
                {},
                {}
            )
        }
    )

    /** The title too: "Transcription failed" stands whole beside "Oct 22 2026", or over it. */
    @Test
    fun anOldRowOfActivityAndItsTitle() {
        fun item(id: String, title: String, at: String, kind: String) =
            ActivityItemDto(id = id, kind = kind, title = title, body = "Bilal Traders", sessionId = "s-$id", at = at)
        val items = listOf(
            item("a1", "Transcript ready", "2026-12-22T07:00:00Z", "transcript_ready"),
            item("a2", "Transcription failed", "2026-10-22T07:00:00Z", "transcript_failed"),
            item("a3", "New device signed in", "2026-11-10T07:00:00Z", "device_new")
        )
        val missed = MissedItem(
            ref = "m1",
            app = "whatsapp",
            startedAtMs = Instant.parse("2026-12-20T08:00:00Z").toEpochMilli(),
            durationS = 312,
            reason = MissedReason.MIC_BUSY.wire,
            detail = MissedReason.MIC_BUSY.detail,
            foundAtMs = 0
        )
        val cut = cutOn("Bilal Traders", { true }) {
            V2ActivityContent(
                load = { ActivityResponse(items, unreadCount = 3) },
                markRead = { 0 },
                waiting = emptyList(),
                failedUploads = emptyList(),
                untranscribed = 0,
                failedTranscripts = 0,
                skipped = emptyList(),
                missed = listOf(missed),
                actions = ActivityActions(onOpenRecording = {}, onFix = {}, onOpenUntranscribed = {}),
                onKeep = {},
                onDiscard = {},
                onRetryUploads = {},
                onRestore = {},
                onMissedRead = {},
                onMissedDismiss = {},
                today = LocalDate.parse("2027-01-05")
            )
        }
        assertEquals(whole, cut)
    }

    /** The Library's rows, Home's and a project's, with the avatar and the menu beside them. */
    @Test
    fun aRowOfTheLibrary() {
        val now = AppClock.zonedNow()
        val cut = cutOn("2026", { true }) {
            Column {
                for (title in listOf("WhatsApp call", "Bilal Traders")) {
                    val item = LibraryItem(id = title, title = title, startedAt = "2026-10-22T09:00:00+00:00", updatedAt = "")
                    EchoListRow(
                        title,
                        meta = "Acme",
                        titleEnd = LibraryModel.time(item, now, v2Text, screenLocale()),
                        leading = { EchoAvatar(icon = EchoIcons.PhoneCall) },
                        trailing = { EchoIconButton(EchoIcons.More, "More", {}) },
                        tall = true
                    )
                }
            }
        }
        assertEquals(whole, cut)
    }

    /** The last call of a project, at the end of its line: in the list and on its card. */
    @Test
    fun theLastCallOfAProject() = assertEquals(
        whole,
        cutOn("Acme", withAYear) {
            val project = ClientDto("acme", "Acme", fileCount = 3)
            Column {
                ProjectRow(project, recordings = 12, folders = 2, onOpen = {}, lastCall = "Oct 22 2026", onMenu = {})
                ProjectCard(project, recordings = 12, lastWords = "22 Oct 2026", onOpen = {}, onMenu = {})
            }
        }
    )

    /** The older pages' line for the calls that wait, beside its button: the oldest day, and the length behind it. */
    @Test
    fun theCallsThatWait() {
        val waiting = listOf("call-1" to "2026-10-21T14:00:00Z", "call-2" to "2026-12-30T09:30:00Z").map { (id, at) ->
            app.storeRecording(id = id, state = "pending_decision", durationMs = 4_500_000, startedAt = at)
        }
        assertEquals(whole, cutOn("2 calls waiting", { true }) { WaitingSummaryCard(waiting, onReview = {}) })
    }

    /** A time of this year stays where it was, with any text; one of another year makes room only when the text is larger. */
    @Test
    fun onlyATimeWithItsYearGoesUnderTheTitle() {
        var scale by mutableStateOf(1f)
        show {
            TextScale(scale) {
                EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                    Column {
                        EchoListRow("This year", titleEnd = "Oct 22")
                        EchoListRow("Last year", titleEnd = "Oct 22 2026")
                    }
                }
            }
        }
        fun beside(title: String, time: String) = bounds(time).top < bounds(title).bottom
        val seen = listOf(1f, 1.15f, 2f).associateWith {
            scale = it
            compose.waitForIdle()
            beside("This year", "Oct 22") to beside("Last year", "Oct 22 2026")
        }
        assertEquals(mapOf(1f to (true to true), 1.15f to (true to false), 2f to (true to false)), seen)
    }

    /** Beside its chip a prep's time would stand in a narrow column: one with its year goes under the chip. */
    @Test
    fun aDayWithItsYearGoesUnderTheStatus() {
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                Column {
                    EchoListRow("Acme", meta = "23 Dec 2026, 10:00 AM", metaWhole = true, status = { Text("Ready") })
                    EchoListRow("Acme", meta = "5 Jan, 10:00 AM", status = { Text("Waits") })
                }
            }
        }
        assertTrue("under", bounds("23 Dec 2026, 10:00 AM").top >= bounds("Ready").bottom)
        assertTrue("beside", bounds("5 Jan, 10:00 AM").top < bounds("Waits").bottom)
    }

    private fun bounds(text: String) = compose.onNodeWithText(text, useUnmergedTree = true).fetchSemanticsNode().boundsInRoot

    /** The chosen time in Get ready: beside its name, in less than half of the row. */
    @Test
    fun theTimeChosenForACall() = assertEquals(
        whole,
        cutOn("2026", withAYear) {
            EchoSettingRow("Date and time", value = AssistantWords.whenOf("2026-12-23T10:00:00Z"), icon = EchoIcons.Bell)
        }
    )

    /**
     * A prep's time, beside its button and with its Ready chip, and the day an untitled one was saved. At the largest text
     * the button leaves so little room that a long word behind the time breaks, as the title does: only "…" counts here.
     */
    @Test
    fun theTimeOfAPreparedCall() {
        val preps = listOf(
            Prep("p1", title = "Acme", counterpart = "Sara", scheduledAt = "2026-12-23T10:00:00Z", status = "armed"),
            Prep("p2", title = "Acme", scheduledAt = "2026-12-24T07:30:00+00:00", status = "scheduled"),
            Prep("p3", meetingType = "new_client", status = "draft", updatedAt = "2026-12-20T09:30:00Z")
        )
        val none = object : HubActions {
            override fun choose(kind: CallKind) = Unit
            override fun open(prep: Prep) = Unit
            override fun start(prep: Prep) = Unit
            override fun helpNow(endOther: Boolean) = Unit
            override fun howSeen(practice: Boolean) = Unit
            override fun retry() = Unit
        }
        val cut = cutOn("Acme", withAYear, words = false) {
            Column(Modifier.verticalScroll(rememberScrollState())) { AssistantHub(HubUi(comingUp = preps, past = preps), none) }
        }
        assertEquals(whole, cut)
    }

    /** Submissions say their day behind everything else. One of this year keeps its one line, as before. */
    @Test
    fun theDayBehindALongLine() {
        fun row(id: String, at: String) = """{"id":"$id","request_link_title":"Receipts for November","sender":{"name":"Ayesha"},
            "counts":{"voice_notes":2,"recordings":1},"created_at":"$at"}"""
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        val rows = listOf(row("new", "2027-01-02T14:00:00Z"), row("old", "2026-12-20T14:00:00Z")).joinToString(",")
        server.on("GET", "/api/request-submissions", FakeServer.json(200, """{"data":[$rows],"next_cursor":null}"""))

        val cut = cutOn("Ayesha", { true }) { V2SubmissionsPage(vm, clientId = null, onBack = {}, onOpen = {}) }

        assertEquals(whole, cut.mapValues { it.value.filter(withAYear) }.filterValues { it.isNotEmpty() })
        assertEquals("the new one in each look", looks.toSet(), cut.filterValues { it.single().endsWith("Jan 2 · 2:00 PM") }.keys)
    }
}
