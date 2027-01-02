package com.echoledger.mobile.ui.v2

import android.content.Context
import android.content.res.Resources
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsNode
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isDialog
import androidx.compose.ui.test.junit4.createComposeRule
import androidx.compose.ui.test.longClick
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performTouchInput
import androidx.test.core.app.ApplicationProvider
import com.echoledger.mobile.R
import com.echoledger.mobile.core.LibraryPlace
import com.echoledger.mobile.data.BinItemDto
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.ListDto
import com.echoledger.mobile.data.MyView
import com.echoledger.mobile.data.SegmentDto
import com.echoledger.mobile.data.TranscriptSummary
import com.echoledger.mobile.data.ViewSpec
import com.echoledger.mobile.recording.PillMachine
import com.echoledger.mobile.recording.PillState
import com.echoledger.mobile.testsupport.EndsTheApp
import com.echoledger.mobile.ui.ShowAs
import com.echoledger.mobile.ui.v2.library.DeleteRecordingDialog
import com.echoledger.mobile.ui.v2.library.DesktopIcons
import com.echoledger.mobile.ui.v2.library.ExportFormat
import com.echoledger.mobile.ui.v2.library.ImproveSheet
import com.echoledger.mobile.ui.v2.library.LibraryMenuActions
import com.echoledger.mobile.ui.v2.library.LibraryMenuData
import com.echoledger.mobile.ui.v2.library.LibraryMenuSheet
import com.echoledger.mobile.ui.v2.library.LibraryModel
import com.echoledger.mobile.ui.v2.library.LibraryState
import com.echoledger.mobile.ui.v2.library.LibraryTarget
import com.echoledger.mobile.ui.v2.library.LineActionsSheet
import com.echoledger.mobile.ui.v2.library.LineUi
import com.echoledger.mobile.ui.v2.library.MoveSheet
import com.echoledger.mobile.ui.v2.library.NoAudioCard
import com.echoledger.mobile.ui.v2.library.OrganiseChoices
import com.echoledger.mobile.ui.v2.library.PhoneAction
import com.echoledger.mobile.ui.v2.library.ReadChoices
import com.echoledger.mobile.ui.v2.library.RecordingMenuActions
import com.echoledger.mobile.ui.v2.library.RecordingMenuContent
import com.echoledger.mobile.ui.v2.library.RowMenuContent
import com.echoledger.mobile.ui.v2.library.ScriptMenu
import com.echoledger.mobile.ui.v2.library.SelectionBar
import com.echoledger.mobile.ui.v2.library.ShareLineActions
import com.echoledger.mobile.ui.v2.library.ShareLines
import com.echoledger.mobile.ui.v2.library.SwipeRow
import com.echoledger.mobile.ui.v2.library.TranscriptState
import com.echoledger.mobile.ui.v2.library.UploadMenuContent
import com.echoledger.mobile.ui.v2.library.V2LibraryContent
import com.echoledger.mobile.ui.v2.library.V2RecordingContent
import com.echoledger.mobile.ui.v2.library.V2TrashContent
import com.echoledger.mobile.ui.v2.library.exportWords
import com.echoledger.mobile.ui.v2.library.rowTalkBack
import com.echoledger.mobile.ui.v2.live.V2PillMenu
import com.echoledger.mobile.ui.v2.live.V2RecordingPill
import com.echoledger.mobile.ui.v2.shell.v2Text
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import java.io.File
import java.time.ZonedDateTime
import java.util.Locale
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/**
 * UX-21 on the phone: every line of a recording's ⋮, the selection's bar and ⋮, and a row's swipe is a command of
 * actions.json (desktop/src/v2/actions), the one list every platform's menus are made from. Each line carries its
 * action's id (test tag "action:<id>") and says that action's words: its label, or its state's while that is on, in
 * English as the file says and in Urdu as the desktop says it (desktop/src/i18n/ur.json), exactly, leaving out the
 * desktop's direction marks (U+200E, U+200F): the phone sets direction itself and its strings carry none. "…" may
 * follow a label only where the phone asks before it acts. A line with no id must be one of [PHONE_ONLY] (the
 * phone's own, each with why), or the test fails.
 */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class ActionsJsonTest {
    @get:Rule(order = Int.MIN_VALUE)
    val endsTheApp = EndsTheApp()

    @get:Rule
    val compose = createComposeRule()

    private val actions = object : RecordingMenuActions {
        override fun rename() = Unit
        override fun move() = Unit
        override fun labels() = Unit
        override fun pin(on: Boolean) = Unit
        override fun keep(on: Boolean) = Unit
        override fun important(on: Boolean) = Unit
        override fun retranscribe() = Unit
        override fun skipSilences(on: Boolean) = Unit
        override fun export(format: ExportFormat) = Unit
        override fun delete() = Unit
    }

    private fun item(on: Boolean) = LibraryItem(
        id = "01JA",
        title = "Call",
        startedAt = "2026-10-20T10:00:00+00:00",
        updatedAt = "2026-10-20T10:00:00+00:00",
        pinned = on,
        important = on,
        keep = on,
        opened = on,
        // With an earlier version, so Versions shows too.
        transcript = TranscriptSummary(
            finalStatus = "completed",
            finalTranscriptId = "01JT",
            alternateTranscriptId = "01JU".takeIf { on },
            alternateStatus = "completed".takeIf { on }
        )
    )

    private var shown by mutableStateOf<(@Composable () -> Unit)?>(null)
    private var shownTimes by mutableIntStateOf(0)

    /** Shows [body] in [language], fresh (nothing remembered from what was shown before): one setContent per test. */
    private fun show(language: EchoLanguage, body: @Composable () -> Unit) {
        val first = shown == null
        shown = { EchoV2Theme(darkTheme = false, language = language) { body() } }
        shownTimes++
        if (first) compose.setContent { key(shownTimes) { shown?.invoke() } }
        compose.waitForIdle()
    }

    private fun recordingMenu(language: EchoLanguage, on: Boolean) = show(language) {
        RecordingMenuContent(
            item(on),
            hasAudio = true,
            skipSilence = on,
            canExport = true,
            exporting = false,
            onExporting = {},
            actions = actions,
            onDone = {},
            backToSource = "WhatsApp" to {}
        )
    }

    /** A row's ⋮ (UX-23): Transcribe… for audio only ([on] false), else Ask about this recording. */
    private fun rowMenu(language: EchoLanguage, on: Boolean) = show(language) {
        RowMenuContent(item(on), canTranscribe = !on, onOpen = {}, onAction = {}, onPage = {}, onAsk = {})
    }

    private fun selection(language: EchoLanguage, allSelected: Boolean) {
        show(language) {
            SelectionBar(
                count = 1,
                allSelected = allSelected,
                oneTitle = "Call",
                folders = emptyList(),
                labels = emptyList(),
                keepHours = 48,
                onClose = {},
                onSelectAll = {},
                onAction = {},
                choices = OrganiseChoices.ALL,
                reads = ReadChoices.BOTH,
                onAddToList = {},
                canTranscribe = true
            )
        }
        compose.onNodeWithContentDescription(res(language).getString(R.string.v2_lib_more)).performClick()
        compose.waitForIdle()
    }

    /** A row swiped part of the way toward its end (Pin) or its start (to the trash), held, so its back shows. */
    private fun swiped(language: EchoLanguage, toEnd: Boolean) {
        show(language) {
            SwipeRow(pinned = false, enabled = true, onPin = {}, onDelete = {}) {
                androidx.compose.material3.Text("A call", Modifier.fillMaxWidth().height(EchoTokens.Space.s64))
            }
        }
        compose.onNodeWithText("A call").performTouchInput {
            if (toEnd) {
                down(centerLeft + Offset(width * 0.1f, 0f))
                moveBy(Offset(width * 0.25f, 0f))
            } else {
                down(centerRight - Offset(width * 0.1f, 0f))
                moveBy(Offset(-width * 0.25f, 0f))
            }
        }
        compose.waitForIdle()
    }

    private fun res(language: EchoLanguage): Resources = V2Testing.resources(language)

    /**
     * A sheet's own controls from Compose (its scrim and handle), in [r]'s language and in the phone's: the scrim is
     * drawn in the sheet's own window, which takes the phone's language rather than the page's.
     */
    private fun sheetChrome(r: Resources): List<String> {
        val app = ApplicationProvider.getApplicationContext<Context>()
        return SHEET_CHROME.flatMap { name ->
            listOf(r, app.resources).mapNotNull { res ->
                res.getIdentifier(name, "string", app.packageName).takeIf { it != 0 }?.let(res::getString)
            }
        }
    }

    private val languages = listOf(EchoLanguage.English, EchoLanguage.Urdu)

    /** Everything that can be tapped, and everything that names an action, with its id (if it has one) and words. */
    private fun lines(): List<Pair<String?, String>> {
        val nodes = compose.onAllNodes(SemanticsMatcher("taps or names an action") { it.taps() || it.actionId() != null })
            .fetchSemanticsNodes()
        return nodes.flatMap { node ->
            val texts = node.config.getOrNull(SemanticsProperties.Text)?.map { it.text }
            val said = node.config.getOrNull(SemanticsProperties.ContentDescription)?.joinToString("")
            val id = node.actionId()
            // An action's line says its words first (a count may follow them). Any other line is judged on both what it
            // shows and what TalkBack says of it, so action words never hide behind a description of the phone's own.
            if (id != null) {
                listOf(id to (texts?.firstOrNull() ?: said).orEmpty())
            } else {
                listOfNotNull(said, texts?.joinToString("")).filter { it.isNotEmpty() }.distinct().ifEmpty { listOf("") }
                    .map { null to it }
            }
        }
    }

    private fun SemanticsNode.taps() = config.getOrNull(SemanticsActions.OnClick) != null

    private fun SemanticsNode.actionId() = config.getOrNull(SemanticsProperties.TestTag)?.takeIf { it.startsWith(TAG) }?.removePrefix(TAG)

    /**
     * The words actions.json gives [id] (its label, and its state's while on) in [language], exactly; with "…" added to
     * the label only where the phone asks before it acts (a [PhoneAction] of that id with asksFirst).
     */
    private fun wordsOf(id: String, language: EchoLanguage): Set<String> {
        val action = ACTIONS[id] ?: return emptySet()
        fun said(english: String) = if (language == EchoLanguage.English) english else URDU[english] ?: "ur.json has no “$english”"
        val label = said(action.text("label")!!)
        val on = (action["state"] as? JsonObject)?.text("on")?.let(::said)
        val asks = PhoneAction.entries.any { it.id == id && it.asksFirst }
        return setOfNotNull(label, on, "$label…".takeIf { asks && !label.endsWith("…") })
    }

    /** The open question's confirm button says [words] and carries Move to Trash's id (recording.moveToTrash). */
    private fun confirmIsTheAction(words: String) {
        compose.onNode(hasText(words) and hasClickAction() and hasAnyAncestor(isDialog()) and hasTestTag(TAG + "recording.moveToTrash"))
            .assertExists()
    }

    /**
     * Checks every line on screen now; [surface] names it in the failures. [content] are the lines that are people's own
     * (a project's or a view's name) or say a value (the pill's time). Returns how many lines named an action.
     */
    private fun check(surface: String, language: EchoLanguage, content: Set<String> = emptySet()): Int {
        val r = res(language)
        val own = PHONE_ONLY.map { (id, args) -> r.getString(id, *args) }.toSet() + LOOKALIKES.map { r.getString(it.words) } +
            CHROME.map { r.getString(it) } + sheetChrome(r) + content
        val wrong = mutableListOf<String>()
        var named = 0
        for ((id, words) in lines()) {
            when {
                id == null && words in own -> Unit

                id == null -> wrong += "“$words” is not an action of actions.json"

                id !in ACTIONS -> wrong += "“$words” names $id, which actions.json doesn't have"

                // An action the desktop ticks names its on side in the phone's own words (no ticks in a phone menu).
                words in own && (ACTIONS[id]?.get("state") as? JsonObject)?.containsKey("check") == true -> named++

                words !in wordsOf(id, language) -> wrong += "“$words” for $id, but actions.json says ${wordsOf(id, language).sorted()}"

                else -> named++
            }
        }
        assertTrue("$surface ($language):\n" + wrong.joinToString("\n"), wrong.isEmpty())
        return named
    }

    @Test
    fun aRecordingsMenuSaysTheActionsOfActionsJson() {
        for (language in listOf(EchoLanguage.English, EchoLanguage.Urdu)) {
            for (on in listOf(false, true)) {
                recordingMenu(language, on)
                assertTrue("the recording's ⋮ names actions", check("the recording's ⋮, states on: $on", language) >= 10)
            }
        }
    }

    @Test
    fun theSelectionsBarAndItsMenuSayTheActionsOfActionsJson() {
        for (language in listOf(EchoLanguage.English, EchoLanguage.Urdu)) {
            for (all in listOf(false, true)) {
                selection(language, all)
                assertTrue("the selection's bar and ⋮ name actions", check("the selection, all picked: $all", language) >= 12)
            }
        }
    }

    @Test
    fun aRowsMenuAndItsTalkBackActionsSayTheActionsOfActionsJson() {
        for (language in listOf(EchoLanguage.English, EchoLanguage.Urdu)) {
            for (on in listOf(false, true)) {
                rowMenu(language, on)
                assertTrue("a row's ⋮ names actions", check("a row's ⋮, states on: $on", language) >= 11)
                // TalkBack's actions on the row say the same words (its Options for … is the row's own ⋮).
                for (side in rowTalkBack(item(on))) {
                    val words = res(language).getString(side.label)
                    assertTrue(
                        "TalkBack's “$words” for ${side.action.id} ($language), but actions.json says ${wordsOf(side.action.id, language)}",
                        words in wordsOf(side.action.id, language)
                    )
                }
            }
        }
    }

    @Test
    fun aRowsSwipeSaysTheActionsOfActionsJson() {
        for (language in listOf(EchoLanguage.English, EchoLanguage.Urdu)) {
            for (toEnd in listOf(true, false)) {
                swiped(language, toEnd)
                assertEquals("a swipe names its action", 1, check("a row's swipe toward its ${if (toEnd) "end" else "start"}", language))
                compose.onNodeWithText("A call").performTouchInput { up() }
                compose.waitForIdle()
            }
        }
    }

    /**
     * What a line leads to speaks that line's words, as on the computer: Move to Trash… asks whether to move to the
     * trash, its button is the action's words and what the phone says after is that they went to the trash (never
     * "Delete"); Transcribe again… opens a sheet of that name whose button says it.
     */
    @Test
    fun whatALineAsksAndSaysAfterSpeaksItsActionsWords() {
        for (language in listOf(EchoLanguage.English, EchoLanguage.Urdu)) {
            val r = res(language)
            val trash = wordsOf("recording.moveToTrash", language).single { !it.endsWith("…") }
            val place = TRASH.getValue(language)
            fun aboutTheTrash(what: String, words: String) {
                assertTrue("$what ($language): “$words” names no “$place”", words.contains(place, ignoreCase = true))
                assertTrue("$what ($language): “$words” says delete", DELETE.getValue(language).none { words.contains(it) })
            }

            // The selection's ⋮ › Move to Trash…
            selection(language, allSelected = false)
            compose.onAllNodes(hasTestTag(TAG + "recording.moveToTrash") and hasClickAction()).onFirst().performClick()
            compose.waitForIdle()
            aboutTheTrash("the selection's question", r.getString(R.string.v2_lib_delete_one_title))
            aboutTheTrash("the selection's question for many", r.getString(R.string.v2_lib_delete_title, 2))
            compose.onNodeWithText(r.getString(R.string.v2_lib_delete_one_title)).assertExists()
            // Its button is the action itself: its words and its id, as the line that asked.
            confirmIsTheAction(trash)

            // A recording's ⋮ and a row's ⋮ › Move to Trash…
            show(language) { DeleteRecordingDialog(onDelete = {}, onDismiss = {}) }
            aboutTheTrash("a recording's question", r.getString(R.string.v2_rec_delete_title))
            compose.onNodeWithText(r.getString(R.string.v2_rec_delete_title)).assertExists()
            confirmIsTheAction(trash)

            // What it says after: one, many, and many as the server counted them.
            aboutTheTrash("the toast for one", r.getString(R.string.v2_lib_one_moved))
            aboutTheTrash("the toast for many", r.getString(R.string.v2_lib_n_moved, 2))
            aboutTheTrash("the server's count", r.getQuantityString(R.plurals.v2_vm_many_deleted, 2, "2"))
            aboutTheTrash("the server's count of one", r.getQuantityString(R.plurals.v2_vm_many_deleted, 1, "1"))

            // A recording's ⋮ › Transcribe again…: a sheet of that name, its button the same words.
            val on = (ACTIONS.getValue("recording.transcribe")["state"] as JsonObject).text("on")!!
            val again = (if (language == EchoLanguage.English) on else URDU.getValue(on)).removeSuffix("…")
            show(language) { ImproveSheet(item(on = true), null, false, { _, _ -> }, {}, again = true) }
            compose.onNode(hasText(again) and !hasClickAction()).assertExists()
            compose.onNode(hasText(again) and hasClickAction()).assertExists()

            // Trash › Delete immediately…: asked in that action's words (its confirm in actions.json, the
            // question then why), and the button says them again; never "Erase".
            show(language) { V2TrashContent(listOf(BinItemDto("01JT", "Old call")), 48, {}, {}, {}) }
            compose.onNode(hasText("Old call") and hasClickAction()).performClick()
            compose.waitForIdle()
            compose.onNode(hasTestTag(TAG + "recording.deleteNow") and hasClickAction()).performClick()
            compose.waitForIdle()
            val now = wordsOf("recording.deleteNow", language).single().removeSuffix("…")
            val question = r.getString(R.string.v2_act_delete_now_title)
            val why = r.getString(R.string.v2_act_delete_now_body)
            compose.onNodeWithText(question).assertExists()
            compose.onNodeWithText(why).assertExists()
            compose.onNode(hasText(now) and hasClickAction()).assertExists()
            assertEquals("Trash's question ($language)", now + if (language == EchoLanguage.English) "?" else "؟", question)
            val confirm = ACTIONS.getValue("recording.deleteNow").text("confirm")!!
            val asked = if (language == EchoLanguage.English) confirm else URDU.getValue(confirm)
            assertEquals("the question and why ($language)", asked, "$question $why")
            for (erase in listOf("Erase", "erase", "مٹا")) assertTrue("“$erase” ($language)", erase !in question + why + now)
        }
    }

    @Test
    fun aTranscriptLinesSheetSaysTheActionsOfActionsJson() {
        val segment = SegmentDto(channel = 0, speaker = "Client", startMs = 0, endMs = 2_000, text = "Hi, thanks for calling.")
        val line = LineUi(0, segment, "Omar", true, words = null, keptOriginal = false, active = false, found = false, spoken = -1)
        for (language in languages) {
            show(language) {
                LineActionsSheet(line, canPlay = true, onCopy = {}, onPlay = {}, onDismiss = {}, onCopyTurn = {}, onRenameSpeaker = {})
            }
            assertEquals("Play from here, Rename speaker… and Share", 3, check("a transcript line's sheet", language))
        }
    }

    @Test
    fun recentlyDeletedsSheetSaysTheActionsOfActionsJson() {
        for (language in languages) {
            show(language) { V2TrashContent(listOf(BinItemDto("01JT", "Old call")), 48, {}, {}, {}) }
            compose.onNode(hasText("Old call") and hasClickAction()).performClick()
            compose.waitForIdle()
            assertEquals("Restore and Delete immediately…", 2, check("Trash's sheet", language, content = setOf("Old call")))
        }
    }

    /** Nothing was heard: Run capture test is the phone's; its Move to Trash… is the action, as in the ⋮ it asks the same. */
    @Test
    fun theNoAudioCardSaysTheActionsOfActionsJson() {
        for (language in languages) {
            show(language) { NoAudioCard(onCaptureTest = {}, onDelete = {}) }
            assertEquals("Move to Trash…", 1, check("the no-audio card", language))
        }
    }

    /** A recording page without its ⋮ keeps Move to Trash… in the action row: the action's words, icon and id. */
    @Test
    fun aRecordingsActionRowWithoutItsMenuSaysTheActionsOfActionsJson() {
        for (language in languages) {
            show(language) {
                V2RecordingContent(
                    item = item(on = true),
                    transcript = TranscriptState.Loading,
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
                    onBack = {}
                )
            }
            val trash = compose.onNode(hasTestTag(TAG + "recording.moveToTrash")).fetchSemanticsNode()
            assertEquals(
                "the action row's Move to Trash… ($language)",
                wordsOf("recording.moveToTrash", language).single { it.endsWith("…") },
                trash.config.getOrNull(SemanticsProperties.Text)?.joinToString("") { it.text }
                    ?: trash.config.getOrNull(SemanticsProperties.ContentDescription)?.joinToString("")
            )
        }
    }

    /**
     * Every action has an icon (its on side too), so no line or button can crash or go bare for want of one; only the
     * lines of words alone in [WORDS_ONLY] have none, and each of those must really have none.
     */
    @Test
    fun everyActionHasAnIconButTheWordsOnlyOnes() {
        for (action in PhoneAction.entries) {
            if (action in WORDS_ONLY) {
                assertNull("${action.name} has an icon now: take it out of WORDS_ONLY", action.icon())
            } else {
                assertNotNull("${action.name} has no icon", action.icon())
                assertNotNull("${action.name} has no icon for its on side", action.icon(stateOn = true))
            }
        }
    }

    /**
     * A row's long press (the Library without its tools) moves the recording to the trash at once, as the swipe does:
     * its line says so in the swipe's words, with no "…", and no question follows.
     */
    @Test
    fun aRowsLongPressMovesToTrashAtOnceInTheSwipesWords() {
        for (language in languages) {
            val urdu = language == EchoLanguage.Urdu
            val locale = if (urdu) Locale.forLanguageTag("ur-PK") else Locale.UK
            val now = ZonedDateTime.parse("2026-11-17T12:00:00+05:00[Asia/Karachi]")
            val items = V2Fixtures.library(urdu)
            val deleted = mutableListOf<String>()
            show(language) {
                V2LibraryContent(
                    state = LibraryState.Ready(LibraryModel.rows(items, emptySet(), "", now, v2Text, locale), emptyList(), false, true),
                    query = "",
                    onQuery = {},
                    views = emptySet(),
                    onToggleView = {},
                    initials = "AS",
                    onOpen = {},
                    onDelete = { deleted += it.id },
                    onRetryUpload = {},
                    onRetry = {},
                    onTrash = {},
                    onAccount = {}
                )
            }
            compose.onAllNodes(hasText(checkNotNull(items.first().title))).onFirst().performTouchInput { longClick() }
            compose.waitForIdle()
            val words = res(language).getString(PhoneAction.SwipeToTrash.label)
            assertTrue("actions.json says $words ($language)", words in wordsOf("recording.moveToTrash", language))
            compose.onNode(hasTestTag(TAG + "recording.moveToTrash") and hasText(words) and hasClickAction()).performClick()
            compose.waitForIdle()
            assertEquals("moved at once ($language)", listOf(items.first().id), deleted)
            compose.onAllNodes(isDialog()).assertCountEquals(0)
        }
    }

    @Test
    fun aFailedUploadsMenuSaysTheActionsOfActionsJson() {
        for (language in languages) {
            show(language) { UploadMenuContent(failed = true, onRetry = {}, onDeleteNow = {}) }
            assertEquals("Retry and Delete immediately…", 2, check("a failed upload's ⋮", language))
        }
    }

    @Test
    fun theScriptMenuSaysTheActionsOfActionsJson() {
        for (language in languages) {
            val r = res(language)
            show(language) { ScriptMenu(listOf("urdu", "roman", "english"), ShowAs.ORIGINAL, null) {} }
            // The line that opens it says the script shown now.
            val opener = r.getString(R.string.v2_rec_script, r.getString(R.string.v2_rec_view_original))
            compose.onNode(hasText(opener) and hasClickAction()).performClick()
            compose.waitForIdle()
            assertEquals("Urdu and Roman Urdu", 2, check("the script menu", language, content = setOf(opener)))
        }
    }

    @Test
    fun bothMoveSheetsSayTheActionsOfActionsJson() {
        val projects = listOf(ClientDto(id = "c1", name = "Bilal Traders"), ClientDto(id = "c2", name = "Karachi Cargo"))
        val names = projects.map { it.name }.toSet()
        for (language in languages) {
            show(language) { MoveSheet(item(on = false), projects, onMove = {}, onCreate = {}, onDismiss = {}) }
            assertEquals("New project…", 1, check("the recording's Move to project", language, content = names))
            show(language) { MoveSheet(projects, onDismiss = {}, onAction = {}) }
            assertEquals("New project…", 1, check("the Library's Move to", language, content = names))
        }
    }

    @Test
    fun theRecordingPillAndItsMenuSayTheActionsOfActionsJson() {
        val states = listOf(
            "a call" to PillState(mode = PillState.Mode.MENU, call = true, inCall = true, more = true),
            "a call, paused with captions" to
                PillState(mode = PillState.Mode.MENU, call = true, inCall = true, more = true, paused = true, captions = true),
            "a voice note" to PillState(mode = PillState.Mode.MENU, source = "voice_note", more = true)
        )
        for (language in languages) {
            val r = res(language)
            val time = PillMachine.timer(0L)
            // What the pill's own line says (its time, also shown on its own), and the language it hears.
            val said = setOf(
                time,
                r.getString(R.string.v2_pill_close, time),
                r.getString(R.string.v2_live_pill_recording, time),
                r.getString(R.string.v2_live_pill_language, r.getString(R.string.v2_pill_auto))
            )
            for ((what, state) in states) {
                show(language) {
                    androidx.compose.foundation.layout.Column {
                        V2RecordingPill(state, nowMs = 0L, title = null, onEvent = {})
                        V2PillMenu(state, {}, onHideWindows = {})
                    }
                }
                // Pause or Resume recording, Show or Hide captions (not on a voice note), Transcribe (a voice note's
                // choice), Save audio only and Stop and delete.
                val named = check("the recording pill of $what", language, content = said)
                assertEquals("the pill of $what names its actions", 4, named)
            }
        }
    }

    @Test
    fun theLibrarysPlacesAndTheirMenusSayTheActionsOfActionsJson() {
        val views = listOf(MyView("v1", "Big calls", ViewSpec()), MyView("v2", "Karachi", ViewSpec()))
        val lists = listOf(ListDto("clients", "Clients"), ListDto("home", "Home"))
        val names = (views.map { it.name } + lists.map { it.name }).toSet()
        val data = LibraryMenuData(LibraryTarget.Place(LibraryPlace.ALL), mapOf(LibraryPlace.UNREAD to 2), views, true, lists, emptyMap())
        val menuActions = LibraryMenuActions(
            onChoose = {},
            onNewView = {},
            onRenameView = {},
            onMoveView = { _, _ -> },
            onDeleteView = {},
            onNewLabel = {},
            onRenameLabel = {},
            onRecolourLabel = {},
            onMoveLabel = { _, _ -> },
            onDeleteLabel = {},
            onSharedWithMe = {},
            onRequests = {},
            onTrash = {},
            onMarkAllRead = {}
        )
        for (language in languages) {
            val r = res(language)
            val owners = names + r.getString(R.string.v2_lists_unread)
            // Each ⋮ is named for its place, view or label.
            val content = names + owners.map { r.getString(R.string.v2_lf_item_options, it) }
            show(language) { LibraryMenuSheet(data, menuActions) {} }
            compose.onNode(hasContentDescription(r.getString(R.string.v2_lf_shared)) and hasClickAction()).performScrollTo().performClick()
            compose.waitForIdle()
            // All recordings, Unread, Needs you, Audio only, Shared, New label… and Trash.
            assertEquals("the Library's places", 7, check("the Library's places", language, content))
            for (owner in owners) {
                show(language) { LibraryMenuSheet(data, menuActions) {} }
                compose.onNode(hasContentDescription(r.getString(R.string.v2_lf_item_options, owner)) and hasClickAction())
                    .performScrollTo()
                    .performClick()
                compose.waitForIdle()
                assertTrue("$owner's ⋮ names actions", check("$owner's ⋮", language, content) > 6)
            }
        }
    }

    /**
     * labels_v2: a label's ⋮ is Edit label… (label.edit, in place of Rename… and Change colour…), Move up or down and
     * Delete label…; Edit label… opens that label's editor. The title menu's Add suggested labels is the phone's own.
     */
    @Test
    fun aLabelsMenuWithLabelsV2SaysTheActionsOfActionsJson() {
        val lists = listOf(ListDto("clients", "Clients"), ListDto("home", "Home"))
        val names = lists.map { it.name }.toSet()
        val data = LibraryMenuData(LibraryTarget.Place(LibraryPlace.ALL), emptyMap(), emptyList(), true, lists, emptyMap(), labelsV2 = true)
        var edited: ListDto? = null
        val menuActions = LibraryMenuActions(
            onChoose = {},
            onNewView = {},
            onRenameView = {},
            onMoveView = { _, _ -> },
            onDeleteView = {},
            onNewLabel = {},
            onRenameLabel = {},
            onRecolourLabel = {},
            onMoveLabel = { _, _ -> },
            onDeleteLabel = {},
            onSharedWithMe = {},
            onRequests = {},
            onTrash = {},
            onEditLabel = { edited = it }
        )
        for (language in languages) {
            val r = res(language)
            val content = names + names.map { r.getString(R.string.v2_lf_item_options, it) }
            edited = null
            show(language) { LibraryMenuSheet(data, menuActions) {} }
            compose.onNode(hasContentDescription(r.getString(R.string.v2_lf_item_options, "Clients")) and hasClickAction())
                .performScrollTo()
                .performClick()
            compose.waitForIdle()
            // The seven places and New label…, then the first label's Edit label…, Move down and Delete label….
            assertEquals("Clients' ⋮ with labels_v2", 10, check("Clients' ⋮ with labels_v2", language, content))
            val edit = compose.onNode(hasTestTag(TAG + "label.edit") and hasText(r.getString(R.string.v2_lb_edit_ask)))
            edit.assertExists()
            assertTrue(compose.onAllNodes(hasText(r.getString(R.string.v2_lf_rename))).fetchSemanticsNodes().isEmpty())
            assertTrue(compose.onAllNodes(hasText(r.getString(R.string.v2_lists_recolour))).fetchSemanticsNodes().isEmpty())
            edit.performClick()
            compose.waitForIdle()
            assertEquals("Edit label… opens Clients' editor ($language)", "clients", edited?.key)
        }
    }

    @Test
    fun aRecordingsShareSheetIsThePhonesOwn() {
        val lines = ShareLineActions({}, {}, {}, {}, {}, {})
        for (language in languages) {
            show(language) { ShareLines(whatsApp = true, business = false, hasAudio = true, working = null, lines = lines) }
            assertEquals("none of its lines is in actions.json", 0, check("a recording's Share sheet", language))
        }
    }

    /**
     * One name per export format, wherever it is offered (a recording's Export ▸ and the Library's): the desktop's
     * (desktop/src/v2/library/organise.tsx), in English and in its Urdu.
     */
    @Test
    fun theExportListsSayTheDesktopsNamesInEnglishAndUrdu() {
        val desktop = Regex("""format: "(\w+)", get label\(\) \{ return t\("([^"]+)"\); \}""")
            .findAll(repoFile("desktop/src/v2/library/organise.tsx").readText())
            .associate { it.groupValues[1] to it.groupValues[2] }
        val formats = listOf("docx", "html", "txt", "md", "srt", "vtt", "json")
        assertTrue("the desktop's formats: ${desktop.keys}", desktop.keys.containsAll(formats))
        for (language in languages) {
            val r = res(language)
            for ((format, name) in desktop) {
                val words = if (language == EchoLanguage.English) name else URDU[name] ?: "ur.json has no “$name”"
                // The desktop's "html" is PDF (print): its print page.
                val page = ExportFormat.entries.first { !it.pack && it.wire == format && (format != "html" || it.printed) }
                assertEquals("a recording's Export ▸ $format ($language)", words, r.getString(page.label))
                if (format != "html") assertEquals("the Library's Export ▸ $format ($language)", words, r.getString(exportWords(format)))
            }
        }
    }

    @Test
    fun everyPhoneActionsIconIsActionsJsons() {
        for (action in PhoneAction.entries) {
            val json = ACTIONS.getValue(action.id)
            val state = json["state"] as? JsonObject
            assertEquals("${action.name}: its icon", json.text("icon"), action.desktopIcon)
            assertEquals("${action.name}: its on side's icon", state?.text("onIcon"), action.desktopOnIcon)
            for (name in listOfNotNull(action.desktopIcon, action.desktopOnIcon)) {
                assertNotNull("${action.name}: the phone draws no $name", DesktopIcons.of(name))
            }
            // A line draws actions.json's icon where it gives one (its on side's while that is on).
            action.desktopIcon?.let { assertEquals(action.name, DesktopIcons.of(it), action.icon()) }
            action.desktopOnIcon?.let { assertEquals("${action.name} on", DesktopIcons.of(it), action.icon(stateOn = true)) }
        }
    }

    @Test
    fun theOnesThePhoneSaysAloneAreNotInActionsJson() {
        // A line kept out of the check must really be the phone's own: if actions.json has those words, the line takes
        // that action's id instead.
        val english = res(EchoLanguage.English)
        val labels = ACTIONS.values.flatMap { listOfNotNull(it.text("label"), (it["state"] as? JsonObject)?.text("on")) }.toSet()
        for ((id, args) in PHONE_ONLY) {
            val words = english.getString(id, *args)
            assertTrue(
                "“$words” is in actions.json: give its line that action's id",
                words !in labels && words.removeSuffix("…") !in labels
            )
        }
        // A line with an action's words that is not that action (or says it in other Urdu) stays listed only while so.
        val urdu = res(EchoLanguage.Urdu)
        for (look in LOOKALIKES) {
            val words = english.getString(look.words)
            assertTrue("“$words” is not ${look.id}'s: move it to PHONE_ONLY", words in wordsOf(look.id, EchoLanguage.English))
            if (look.urduDiffers) {
                assertTrue(
                    "“$words” now says ${look.id}'s Urdu: give its line that id",
                    urdu.getString(look.words) !in wordsOf(look.id, EchoLanguage.Urdu)
                )
            }
        }
    }

    @Test
    fun everyPhoneActionIsInActionsJsonWithItsWordsInEnglishAndUrdu() {
        val ticked = PHONE_ONLY.map { (id, args) -> res(EchoLanguage.English).getString(id, *args) }
        for (action in PhoneAction.entries) {
            val json = ACTIONS[action.id] ?: error("${action.name}: actions.json has no ${action.id}")
            val state = json["state"] as? JsonObject
            for (language in listOf(EchoLanguage.English, EchoLanguage.Urdu)) {
                val r = res(language)
                fun said(english: String): String {
                    val words = if (language == EchoLanguage.English) english else URDU[english] ?: error("ur.json has no “$english”")
                    // "…" only where the phone asks before it acts.
                    return if (action.asksFirst && !words.endsWith("…")) "$words…" else words
                }
                assertEquals("${action.name} ($language)", said(json.text("label")!!), r.getString(action.label))
                val on = action.on ?: continue
                if (state?.text("on") != null) {
                    assertEquals("${action.name} on ($language)", said(state.text("on")!!), r.getString(on))
                } else {
                    // Ticked on the desktop: the phone's own words for the on side, listed with why.
                    assertTrue("${action.name}: its on side must be in actions.json or PHONE_ONLY", state?.containsKey("check") == true)
                    assertTrue("${action.name}: its on side must be in PHONE_ONLY", res(EchoLanguage.English).getString(on) in ticked)
                }
            }
        }
        // One id, one name: two commands never share words, unless actions.json gives both those words (Share is
        // file.share in a recording's menu and text.share on a line's).
        val english = res(EchoLanguage.English)
        PhoneAction.entries.groupBy { english.getString(it.label) }.forEach { (words, same) ->
            val ids = same.map { it.id }.distinct()
            val named = ids.all { ACTIONS[it]?.text("label") == words }
            assertTrue("“$words” is $ids", ids.size == 1 || named)
        }
    }

    companion object {
        /** The actions that are lines of words alone: the script menu's choices and a view's Move up and Move down. */
        private val WORDS_ONLY = setOf(PhoneAction.ScriptUrdu, PhoneAction.ScriptRomanUrdu, PhoneAction.MoveUp, PhoneAction.MoveDown)

        private const val TAG = "action:"

        /**
         * The phone's own lines, not (yet) in actions.json, each with why:
         * - Versions: the transcript an Improve replaced (RTX-01); the desktop shows it on the transcript, not in a menu.
         * - Run capture test: a recording nothing was heard in checks the phone's capture (Android only).
         * - Back to WhatsApp: a voice note goes back to the app it came from (phone only).
         * - Stop skipping silence: the desktop ticks Skip silence; a phone menu has no ticks, so its on side has words.
         * - Unselect all: Select all once every row is picked.
         * - Add to list: the phone's lists (D14 §3).
         * - Copy paragraph, Copy line: a transcript line's sheet copies on the phone (the desktop selects and copies).
         * - Original, English: the script menu's original transcript and its English view (the desktop has Urdu and
         *   Roman Urdu only).
         * - No project: a move sheet's first line (the desktop drops on a project).
         * - Stop and save, Take a screenshot, Transcribe this call, Shrink to a dot, Hide controls, Hide EchoLedger
         *   windows: the pill's short words for what the desktop's Live menu says longer (or has no pill for).
         * - Important, Not transcribed, Shared with me, Request files, New view, Change colour…: the phone's places and
         *   what its views and labels offer, which the desktop names otherwise or not at all.
         * - Add suggested labels: the title menu's (labels_v2) while some defaults are missing; the desktop offers it on
         *   Settings › Labels, as a button, not in a menu.
         * - Share the transcript, Share link (it opens the link's settings, unlike the desktop's Copy link), Send to a
         *   teammate (the website's words), Text only, Text and voice, Link (works for 7 days): a recording's Share
         *   sheet, the phone's own (WhatsApp is the phone's).
         */
        private val PHONE_ONLY: List<Pair<Int, Array<Any>>> = listOf(
            R.string.v2_rec_versions to emptyArray(),
            R.string.v2_rec_capture_test to emptyArray(),
            R.string.v2_rec_back_to to arrayOf("WhatsApp"),
            R.string.v2_rec_play_silences to emptyArray(),
            R.string.v2_lib_unselect_all to emptyArray(),
            R.string.v2_lists_add_to to emptyArray(),
            R.string.v2_line_copy_turn to emptyArray(),
            R.string.v2_rec_copy_line to emptyArray(),
            R.string.v2_rec_view_original to emptyArray(),
            R.string.v2_rec_view_english to emptyArray(),
            R.string.v2_rec_no_project to emptyArray(),
            R.string.v2_lib_no_project to emptyArray(),
            R.string.v2_pill_stop to emptyArray(),
            R.string.v2_pill_screenshot to emptyArray(),
            R.string.cc_pill_transcribe to emptyArray(),
            R.string.v2_live_pill_shrink to emptyArray(),
            R.string.v2_live_pill_hide to emptyArray(),
            R.string.v2_live_pill_hide_windows to emptyArray(),
            R.string.v2_lists_important to emptyArray(),
            R.string.v2_lf_not_transcribed to emptyArray(),
            R.string.v2_fold_shared to emptyArray(),
            R.string.v2_links_title to emptyArray(),
            R.string.v2_req_title to emptyArray(),
            R.string.v2_lf_new_view to emptyArray(),
            R.string.v2_lists_recolour to emptyArray(),
            R.string.v2_lb_suggested to emptyArray(),
            R.string.v2_rec_share_text to emptyArray(),
            R.string.v2_rec_share_link to emptyArray(),
            R.string.v2_rec_send to emptyArray(),
            R.string.v2_rec_wa_text to emptyArray(),
            R.string.v2_rec_wa_voice to emptyArray(),
            R.string.v2_rec_wa_link to emptyArray(),
            // Save audio: the desktop's own line too (its recording menu's, not in actions.json).
            R.string.v2_rec_save_audio to emptyArray()
        )

        /** A line that has an action's words but is not that action ([id]), or says it in Urdu of its own. */
        private class Lookalike(val words: Int, val id: String, val urduDiffers: Boolean = false)

        /**
         * - Rename… of a view or a label: file.rename's words, but file.rename renames a recording.
         */
        private val LOOKALIKES = listOf(
            Lookalike(R.string.v2_lf_rename, "file.rename")
        )

        /** Compose's own sheet controls (the scrim's Close sheet, Material's handle), by their resource names. */
        private val SHEET_CHROME = listOf(
            "close_sheet",
            "m3c_bottom_sheet_dismiss_description",
            "m3c_bottom_sheet_drag_handle_description",
            "m3c_bottom_sheet_collapse_description",
            "m3c_bottom_sheet_expand_description"
        )

        /** Where Move to Trash puts a recording, in each language's words (the desktop's: ur.json "Move to Trash"). */
        private val TRASH = mapOf(EchoLanguage.English to "trash", EchoLanguage.Urdu to "ردی")

        /** The words of deleting for good, which a move to the trash must not use. */
        private val DELETE = mapOf(EchoLanguage.English to listOf("Delete", "deleted"), EchoLanguage.Urdu to listOf("حذف"))

        /** The bars' and sheets' own controls, not commands: close the selection, ⋮, a sheet's Close and handle, a page's Back. */
        private val CHROME = listOf(
            R.string.v2_lib_close_selection,
            R.string.v2_lib_more,
            R.string.v2_close,
            R.string.v2_drag_handle,
            R.string.v2_back
        )

        /** The file walked up to from where the tests run (mobile/app), so it is the repo's own copy. */
        private fun repoFile(path: String): File {
            var dir: File? = File(System.getProperty("user.dir")!!).absoluteFile
            while (dir != null) {
                File(dir, path).takeIf { it.isFile }?.let { return it }
                dir = dir.parentFile
            }
            error("$path is not above ${System.getProperty("user.dir")}")
        }

        private fun JsonObject.text(key: String) = (this[key] as? JsonPrimitive)?.content

        private val ACTIONS: Map<String, JsonObject> by lazy {
            Json.parseToJsonElement(repoFile("desktop/src/v2/actions/actions.json").readText()).jsonObject["actions"]!!
                .jsonArray.map { it.jsonObject }.associateBy { it["id"]!!.jsonPrimitive.content }
        }

        /** The desktop's Urdu words, without its direction marks (a desktop-only fix for lines that start with Latin). */
        private val URDU: Map<String, String> by lazy {
            Json.parseToJsonElement(repoFile("desktop/src/i18n/ur.json").readText()).jsonObject
                .mapNotNull { (key, value) ->
                    (value as? JsonPrimitive)?.takeIf { it.isString }?.let { key to it.content.replace(DIRECTION_MARKS, "") }
                }.toMap()
        }

        private val DIRECTION_MARKS = Regex("[\u200E\u200F]")
    }
}
