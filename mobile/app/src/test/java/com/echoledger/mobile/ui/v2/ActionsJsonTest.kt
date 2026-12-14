package com.echoledger.mobile.ui.v2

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
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.createComposeRule
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performTouchInput
import com.echoledger.mobile.R
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.TranscriptSummary
import com.echoledger.mobile.ui.v2.library.DeleteRecordingDialog
import com.echoledger.mobile.ui.v2.library.ExportFormat
import com.echoledger.mobile.ui.v2.library.ImproveSheet
import com.echoledger.mobile.ui.v2.library.OrganiseChoices
import com.echoledger.mobile.ui.v2.library.PhoneAction
import com.echoledger.mobile.ui.v2.library.ReadChoices
import com.echoledger.mobile.ui.v2.library.RecordingMenuActions
import com.echoledger.mobile.ui.v2.library.RecordingMenuContent
import com.echoledger.mobile.ui.v2.library.RowMenuContent
import com.echoledger.mobile.ui.v2.library.SelectionBar
import com.echoledger.mobile.ui.v2.library.SwipeRow
import com.echoledger.mobile.ui.v2.library.rowTalkBack
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import java.io.File
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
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
 * English as the file says and in Urdu as the desktop says it (desktop/src/i18n/ur.json), exactly. "…" may follow a
 * label only where the phone asks before it acts. A line with no id must be one of [PHONE_ONLY] (the phone's own,
 * each with why), or the test fails.
 */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class ActionsJsonTest {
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

    /** Everything that can be tapped, and everything that names an action, with its id (if it has one) and words. */
    private fun lines(): List<Pair<String?, String>> {
        val nodes = compose.onAllNodes(SemanticsMatcher("taps or names an action") { it.taps() || it.actionId() != null })
            .fetchSemanticsNodes()
        return nodes.map { node ->
            val words = node.config.getOrNull(SemanticsProperties.Text)?.joinToString("") { it.text }
                ?: node.config.getOrNull(SemanticsProperties.ContentDescription)?.joinToString("")
                ?: ""
            node.actionId() to words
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

    /** Checks every line on screen now; [surface] names it in the failures. Returns how many lines named an action. */
    private fun check(surface: String, language: EchoLanguage): Int {
        val r = res(language)
        val own = PHONE_ONLY.map { (id, args) -> r.getString(id, *args) }.toSet() + CHROME.map { r.getString(it) }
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
     * What a line leads to speaks that line's words, as on the computer: Move to trash… asks whether to move to the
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

            // The selection's ⋮ › Move to trash…
            selection(language, allSelected = false)
            compose.onAllNodes(hasTestTag(TAG + "recording.moveToTrash") and hasClickAction()).onFirst().performClick()
            compose.waitForIdle()
            aboutTheTrash("the selection's question", r.getString(R.string.v2_lib_delete_one_title))
            aboutTheTrash("the selection's question for many", r.getString(R.string.v2_lib_delete_title, 2))
            compose.onNodeWithText(r.getString(R.string.v2_lib_delete_one_title)).assertExists()
            compose.onNode(hasText(trash) and hasClickAction()).assertExists()

            // A recording's ⋮ and a row's ⋮ › Move to trash…
            show(language) { DeleteRecordingDialog(onDelete = {}, onDismiss = {}) }
            aboutTheTrash("a recording's question", r.getString(R.string.v2_rec_delete_title))
            compose.onNodeWithText(r.getString(R.string.v2_rec_delete_title)).assertExists()
            compose.onNode(hasText(trash) and hasClickAction()).assertExists()

            // What it says after: one, many, and many as the server counted them.
            aboutTheTrash("the toast for one", r.getString(R.string.v2_lib_one_moved))
            aboutTheTrash("the toast for many", r.getString(R.string.v2_lib_n_moved, 2))
            aboutTheTrash("the server's count", r.getString(R.string.v2_vm_many_deleted, "2"))

            // A recording's ⋮ › Transcribe again…: a sheet of that name, its button the same words.
            val on = (ACTIONS.getValue("recording.transcribe")["state"] as JsonObject).text("on")!!
            val again = (if (language == EchoLanguage.English) on else URDU.getValue(on)).removeSuffix("…")
            show(language) { ImproveSheet(item(on = true), null, false, { _, _ -> }, {}, again = true) }
            compose.onNode(hasText(again) and !hasClickAction()).assertExists()
            compose.onNode(hasText(again) and hasClickAction()).assertExists()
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
        private const val TAG = "action:"

        /**
         * The phone's own lines, not (yet) in actions.json, each with why:
         * - Versions: the transcript an Improve replaced (RTX-01); the desktop shows it on the transcript, not in a menu.
         * - Back to WhatsApp: a voice note goes back to the app it came from (phone only).
         * - Stop skipping silence: the desktop ticks Skip silence; a phone menu has no ticks, so its on side has words.
         * - Unselect all: Select all once every row is picked.
         * - Add to list: the phone's lists (D14 §3).
         */
        private val PHONE_ONLY: List<Pair<Int, Array<Any>>> = listOf(
            R.string.v2_rec_versions to emptyArray(),
            R.string.v2_rec_back_to to arrayOf("WhatsApp"),
            R.string.v2_rec_play_silences to emptyArray(),
            R.string.v2_lib_unselect_all to emptyArray(),
            R.string.v2_lists_add_to to emptyArray()
        )

        /** Where Move to trash puts a recording, in each language's words (the desktop's: ur.json "Move to Trash"). */
        private val TRASH = mapOf(EchoLanguage.English to "trash", EchoLanguage.Urdu to "ردی")

        /** The words of deleting for good, which a move to the trash must not use. */
        private val DELETE = mapOf(EchoLanguage.English to listOf("Delete", "deleted"), EchoLanguage.Urdu to listOf("حذف"))

        /** The bar's own controls, not commands: close the selection, and its ⋮. */
        private val CHROME = listOf(R.string.v2_lib_close_selection, R.string.v2_lib_more)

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

        private val URDU: Map<String, String> by lazy {
            Json.parseToJsonElement(repoFile("desktop/src/i18n/ur.json").readText()).jsonObject
                .mapNotNull { (key, value) -> (value as? JsonPrimitive)?.takeIf { it.isString }?.let { key to it.content } }.toMap()
        }
    }
}
