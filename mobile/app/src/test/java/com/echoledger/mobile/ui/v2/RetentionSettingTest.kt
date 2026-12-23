package com.echoledger.mobile.ui.v2

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.performSemanticsAction
import androidx.compose.ui.test.performTextReplacement
import com.echoledger.mobile.R
import com.echoledger.mobile.account.AccountActions
import com.echoledger.mobile.data.AccountDto
import com.echoledger.mobile.data.ApiJson
import com.echoledger.mobile.data.BinItemDto
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.RetentionDto
import com.echoledger.mobile.data.RetentionOptionDto
import com.echoledger.mobile.data.RetentionRangeDto
import com.echoledger.mobile.data.StorageDto
import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.FlowStart
import com.echoledger.mobile.ui.v2.account.LocalAccountActions
import com.echoledger.mobile.ui.v2.components.EchoToastHost
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.library.LibraryModel
import com.echoledger.mobile.ui.v2.library.V2TrashContent
import com.echoledger.mobile.ui.v2.settings.Retention
import com.echoledger.mobile.ui.v2.settings.StoragePage
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.V2Text
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.workspace.V2WorkspaceScreen
import java.io.File
import java.time.ZonedDateTime
import java.util.Locale
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.int
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Settings › Storage's Keep recordings for and What to delete (STO-A): the row says the server's days, a choice is written
 * (`PUT /api/settings/retention`), Custom… says live what it deletes, a choice the plan lacks opens the plans, and a
 * shorter time shows what it deletes now (the preview) before anything is written. Also the project's Keep forever switch,
 * and the Trash and Library words for a recording whose audio retention moved.
 */
class RetentionSettingTest : ScreenTest() {
    private fun retention(
        days: Int?,
        effective: Int?,
        default: Int? = 30,
        scope: String = "audio",
        max: Int? = 60,
        neverAllowed: Boolean = false,
        lockedPlan: String? = "pro"
    ) = RetentionDto(
        days = days,
        scope = scope,
        effectiveDays = effective,
        defaultDays = default,
        maxDays = max,
        neverAllowed = neverAllowed,
        options = listOf(7, 14, 30, 60, 90).map {
            val ok = max == null || it <= max
            RetentionOptionDto(it, available = ok, lowestPlan = if (ok) null else lockedPlan)
        } + RetentionOptionDto(0, available = neverAllowed, lowestPlan = if (neverAllowed) null else "business"),
        custom = RetentionRangeDto(1, max ?: 3650),
        trashDays = 7,
        trashHours = 168
    )

    private fun json(r: RetentionDto) = ApiJson.encodeToString(RetentionDto.serializer(), r)

    private var shown by mutableStateOf<RetentionDto?>(null)
    private val saved = mutableListOf<RetentionDto>()
    private val locked = mutableListOf<FlowStart>()

    private fun page(r: RetentionDto?, language: EchoLanguage = EchoLanguage.English) {
        shown = r
        val client = ApiClient(server.baseUrl, emptyList(), token = "7|eld_test")
        show {
            EchoV2Theme(darkTheme = false, language = language) {
                val toasts = rememberEchoToastState()
                CompositionLocalProvider(LocalEchoToasts provides toasts, LocalAccountActions provides AccountActions { client }) {
                    androidx.compose.foundation.layout.Box {
                        StoragePage(
                            load = {
                                StorageDto(recordingsBytes = 1_500_000_000, recordingsCount = 12, retentionDays = r?.effectiveDays ?: 0)
                            },
                            planStorage = null,
                            keepHours = 48,
                            highlight = null,
                            onBack = {},
                            retention = shown,
                            onRetention = {
                                saved += it
                                shown = it
                            },
                            onLocked = { locked += it }
                        )
                        EchoToastHost(toasts)
                    }
                }
            }
        }
        compose.waitForIdle()
    }

    private fun words(id: Int, vararg args: Any) = app.getString(id, *args)

    private fun exists(text: String, substring: Boolean = false) =
        compose.onAllNodesWithText(text, substring = substring, useUnmergedTree = true).fetchSemanticsNodes().isNotEmpty()

    /** The last of several with these words: the sheet's or the dialog's, drawn over the page. */
    private fun clickLast(text: String) {
        val nodes = compose.onAllNodes(hasText(text) and hasClickAction())
        nodes[nodes.fetchSemanticsNodes().size - 1].performSemanticsAction(SemanticsActions.OnClick)
        compose.waitForIdle()
    }

    private fun openChoices() = clickLast(words(R.string.v2_sto_keep_title))

    private fun puts() = server.requestsTo("PUT", "/api/settings/retention")

    private fun previews() = server.requestsTo("GET", "/api/settings/retention/preview")

    private fun sent(i: Int = 0) = ApiJson.parseToJsonElement(puts()[i].bodyText()).jsonObject

    private fun answerWith(r: RetentionDto) = server.on("PUT", "/api/settings/retention", FakeServer.json(200, json(r)))

    private fun previewSays(count: Int, bytes: Long = 610_000_000, trashDays: Int = 7) = server.on(
        "GET",
        "/api/settings/retention/preview",
        FakeServer.json(200, """{"days": 7, "scope": "audio", "recordings": $count, "bytes": $bytes, "trash_days": $trashDays}""")
    )

    @Test
    fun theStoragePageSaysTheServersDaysWhatItDeletesAndTheFooter() {
        page(retention(days = null, effective = 30))
        assertTrue(exists(words(R.string.v2_sto_keep_title)))
        assertTrue(exists("30 days"))
        assertTrue(exists(words(R.string.v2_sto_what)))
        assertTrue(exists(words(R.string.v2_sto_audio_only)))
        // As on the website: the footer, then that we tell you 3 days before anything moves to Trash.
        assertTrue(exists(words(R.string.v2_sto_footer) + " We tell you 3 days before anything moves to Trash."))
    }

    @Test
    fun neverDeletedSaysSo() {
        page(retention(days = 0, effective = null, neverAllowed = true, max = null))
        assertTrue(exists(words(R.string.v2_sto_never)))
    }

    @Test
    fun anOlderServerShowsThePlainLineAndNoRows() {
        page(null)
        pumpUntil("the storage") { exists(words(R.string.v2_priv_storage_recordings)) }
        assertFalse(exists(words(R.string.v2_sto_keep_title)))
        assertTrue(exists(words(R.string.v2_priv_storage_kept, "0 days")) || exists(words(R.string.v2_sto_saved_never)))
    }

    @Test
    fun theRowsAreInUrdu() {
        page(retention(days = 14, effective = 14), EchoLanguage.Urdu)
        assertTrue(exists("ریکارڈنگز کتنے دن رکھیں"))
        assertTrue(exists("14 دن"))
        assertTrue(exists("کیا حذف ہو"))
        assertTrue(exists("صرف آڈیو"))
    }

    @Test
    fun aLongerTimeIsWrittenWithoutAskingOrAPreview() {
        answerWith(retention(days = 60, effective = 60))
        page(retention(days = 14, effective = 14))
        openChoices()
        clickLast("60 days")
        pumpUntil("written") { puts().size == 1 }
        assertEquals(60, sent()["days"]!!.jsonPrimitive.int)
        assertFalse("days only", "scope" in sent())
        assertTrue("no preview for a longer time", previews().isEmpty())
        pumpUntil("saved") { saved.isNotEmpty() }
        pumpUntil("said") { exists(words(R.string.v2_sto_saved, 60)) }
        assertTrue(exists("60 days"))
    }

    @Test
    fun aShorterTimeShowsWhatItDeletesAndWritesOnlyOnDelete() {
        previewSays(42)
        answerWith(retention(days = 7, effective = 7))
        page(retention(days = null, effective = 30))
        openChoices()
        clickLast("7 days")
        pumpUntil("asked") { exists(words(R.string.v2_sto_confirm_title, 7)) }
        val preview = previews().single().url
        assertEquals("7", preview.queryParameter("days"))
        assertEquals("audio", preview.queryParameter("scope"))
        val says = "The audio of 42 recordings $enSize moves to Trash at the next daily cleanup, around 03:00, and stays there for 7 days."
        assertTrue("says what really happens", exists(says))
        assertTrue("nothing written before Delete", puts().isEmpty())
        clickLast(words(R.string.v2_lib_cancel))
        assertFalse(exists(words(R.string.v2_sto_confirm_title, 7)))
        assertTrue("Cancel writes nothing", puts().isEmpty())

        openChoices()
        clickLast("7 days")
        pumpUntil("asked again") { exists(words(R.string.v2_sto_confirm_title, 7)) }
        clickLast("Move to Trash")
        pumpUntil("written") { puts().size == 1 }
        assertEquals(7, sent()["days"]!!.jsonPrimitive.int)
        pumpUntil("said") { exists(words(R.string.v2_sto_saved, 7)) }
    }

    @Test
    fun aShorterTimeThatDeletesNothingIsSavedWithoutAsking() {
        previewSays(0, 0)
        answerWith(retention(days = 7, effective = 7))
        page(retention(days = null, effective = 30))
        openChoices()
        clickLast("7 days")
        pumpUntil("written") { puts().size == 1 }
        assertEquals(1, previews().size)
        assertFalse(exists(words(R.string.v2_sto_confirm_title, 7)))
    }

    @Test
    fun aLockedChoiceSaysItsPlanAndOpensThePlans() {
        page(retention(days = null, effective = 30))
        openChoices()
        assertTrue(exists(words(R.string.v2_sto_available_on, "Pro")))
        clickLast("90 days")
        assertEquals(listOf("pro"), locked.map { it.planKey })
        assertTrue("nothing written", puts().isEmpty())
    }

    @Test
    fun neverDeleteIsLockedWhenThePlanDoesNotAllowIt() {
        page(retention(days = null, effective = 30))
        openChoices()
        assertTrue(exists(words(R.string.v2_sto_available_on, "Business")))
        clickLast(words(R.string.v2_sto_never))
        assertEquals(listOf("business"), locked.map { it.planKey })
        assertTrue(puts().isEmpty())
    }

    @Test
    fun neverDeleteIsWrittenAsZeroWhenAllowed() {
        answerWith(retention(days = 0, effective = null, neverAllowed = true, max = null))
        page(retention(days = null, effective = 30, neverAllowed = true, max = null))
        openChoices()
        clickLast(words(R.string.v2_sto_never))
        pumpUntil("written") { puts().size == 1 }
        assertEquals(0, sent()["days"]!!.jsonPrimitive.int)
        assertTrue("longer: no preview", previews().isEmpty())
        pumpUntil("said") { exists(words(R.string.v2_sto_saved_never)) }
    }

    @Test
    fun aChoiceNoPlanHasIsNotAvailable() {
        page(retention(days = null, effective = 30, lockedPlan = null))
        openChoices()
        assertTrue(exists(words(R.string.v2_sto_not_available)))
        compose.onAllNodes(hasText("90 days", substring = true) and hasClickAction()).onFirst().assertIsNotEnabled()
    }

    @Test
    fun aRefusalForThePlanOpensThePlans() {
        server.on(
            "PUT",
            "/api/settings/retention",
            FakeServer.json(
                403,
                """{"message":"Not in your plan.","code":"feature_not_in_plan","feature":"retention","lowest_plan":"pro"}"""
            )
        )
        page(retention(days = 14, effective = 14))
        openChoices()
        clickLast("60 days")
        pumpUntil("the plans") { locked.isNotEmpty() }
        assertEquals("pro", locked.single().planKey)
        assertTrue(saved.isEmpty())
    }

    @Test
    fun customSaysLiveWhatItDeletesAndKeepsWithinThePlan() {
        answerWith(retention(days = 45, effective = 45))
        page(retention(days = 14, effective = 14))
        openChoices()
        clickLast(words(R.string.v2_sto_custom))
        val field = compose.onAllNodes(hasSetTextAction()).onFirst()
        field.performTextReplacement("45")
        compose.waitForIdle()
        assertTrue(exists(words(R.string.v2_sto_custom_audio, 45)))
        field.performTextReplacement("400")
        compose.waitForIdle()
        assertTrue(exists(words(R.string.v2_sto_up_to, 60)))
        compose.onAllNodes(hasText(words(R.string.v2_acct_save)) and hasClickAction()).onFirst().assertIsNotEnabled()
        field.performTextReplacement("45")
        compose.waitForIdle()
        clickLast(words(R.string.v2_acct_save))
        pumpUntil("written") { puts().size == 1 }
        assertEquals(45, sent()["days"]!!.jsonPrimitive.int)
        pumpUntil("shown") { exists("45 days") }
    }

    @Test
    fun aCustomChoiceShowsAsCustomWithItsDays() {
        page(retention(days = 45, effective = 45))
        openChoices()
        compose.onAllNodes(hasText(words(R.string.v2_sto_custom), substring = true) and hasClickAction()).onFirst().assertIsSelected()
        assertTrue(exists("45 days"))
    }

    @Test
    fun thePlanDefaultIsOfferedWheneverItIsNoneOfTheFiveAndWritesNull() {
        answerWith(retention(days = null, effective = 45, default = 45))
        page(retention(days = 14, effective = 14, default = 45))
        openChoices()
        val planDefault = words(R.string.v2_sto_plan_default, 45)
        assertTrue("offered so people can go back", exists(planDefault))
        clickLast(planDefault)
        pumpUntil("written") { puts().size == 1 }
        assertEquals(JsonNull, sent()["days"])
        assertTrue("longer: no preview", previews().isEmpty())
    }

    @Test
    fun theChosenDaysAreSelectedAndReTappingWritesNothing() {
        page(retention(days = 14, effective = 14))
        openChoices()
        val nodes = compose.onAllNodes(hasText("14 days") and hasClickAction())
        nodes[nodes.fetchSemanticsNodes().size - 1].assertIsSelected()
        assertFalse("the default is one of the five", exists(words(R.string.v2_sto_plan_default, 30)))
        clickLast("14 days")
        compose.waitForIdle()
        assertTrue(puts().isEmpty())
    }

    @Test
    fun whatToDeleteWritesTheScopeAndEverythingShowsWhatItDeletesFirst() {
        server.on(
            "GET",
            "/api/settings/retention/preview",
            FakeServer.json(200, """{"days": 30, "scope": "all", "recordings": 5, "bytes": 1048576, "trash_days": 7}""")
        )
        answerWith(retention(days = null, effective = 30, scope = "all"))
        page(retention(days = null, effective = 30))
        clickLast(words(R.string.v2_sto_what))
        assertTrue(exists(words(R.string.v2_sto_audio_only_line)))
        clickLast(words(R.string.v2_sto_everything))
        pumpUntil("asked") {
            exists("5 recordings (1 MB) move to Trash at the next daily cleanup, around 03:00, and stay there for 7 days.")
        }
        assertEquals("all", previews().single().url.queryParameter("scope"))
        assertEquals("30", previews().single().url.queryParameter("days"))
        assertTrue(puts().isEmpty())
        clickLast("Move to Trash")
        pumpUntil("written") { puts().size == 1 }
        assertEquals("all", sent()["scope"]!!.jsonPrimitive.content)
        assertFalse("scope only", "days" in sent())
        pumpUntil("shown") { exists(words(R.string.v2_sto_everything)) }

        // Back to audio only never asks.
        answerWith(retention(days = null, effective = 30, scope = "audio"))
        clickLast(words(R.string.v2_sto_what))
        clickLast(words(R.string.v2_sto_audio_only))
        pumpUntil("written again") { puts().size == 2 }
        assertEquals("audio", sent(1)["scope"]!!.jsonPrimitive.content)
        assertEquals(1, previews().size)
    }

    @Test
    fun theConfirmSaysWhatHappensInUrdu() {
        previewSays(42)
        page(retention(days = null, effective = 30), EchoLanguage.Urdu)
        clickLast("ریکارڈنگز کتنے دن رکھیں")
        clickLast("7 دن")
        pumpUntil("asked") { exists("ریکارڈنگز 7 دن رکھیں؟") }
        assertTrue(
            exists(
                "42 ریکارڈنگز کی آڈیو (\u2066581.7 MB\u2069) اگلی روزانہ صفائی پر، تقریباً 03:00 بجے، ردی میں چلی جائے گی اور وہاں 7 دن رہے گی۔"
            )
        )
        assertTrue("nothing written before Delete", puts().isEmpty())
    }

    /** Asks for 7 days (shorter than 30) with [count] recordings to move, in [scope] and [language]; the confirm's text and button. */
    private fun confirmFor(count: Int, scope: String, language: EchoLanguage, trashDays: Int = 7) {
        previewSays(count, trashDays = trashDays)
        page(retention(days = null, effective = 30, scope = scope), language)
        val ur = language == EchoLanguage.Urdu
        clickLast(if (ur) "ریکارڈنگز کتنے دن رکھیں" else words(R.string.v2_sto_keep_title))
        clickLast(if (ur) "7 دن" else "7 days")
        pumpUntil("asked") { exists(if (ur) "ریکارڈنگز 7 دن رکھیں؟" else words(R.string.v2_sto_confirm_title, 7)) }
    }

    private fun button(label: String) = compose.onAllNodes(hasText(label) and hasClickAction()).fetchSemanticsNodes().isNotEmpty()

    private val enSize = "(581.7 MB)"
    private val urSize = "(\u2066581.7 MB\u2069)"

    @Test
    fun oneRecordingsAudioInEnglish() {
        confirmFor(1, "audio", EchoLanguage.English)
        assertTrue(
            exists("The audio of 1 recording $enSize moves to Trash at the next daily cleanup, around 03:00, and stays there for 7 days.")
        )
        assertTrue("the button says what happens", button("Move to Trash"))
        assertFalse(button(words(R.string.v2_delete)))
    }

    @Test
    fun twoRecordingsAudioInEnglish() {
        confirmFor(2, "audio", EchoLanguage.English)
        assertTrue(
            exists("The audio of 2 recordings $enSize moves to Trash at the next daily cleanup, around 03:00, and stays there for 7 days.")
        )
    }

    @Test
    fun oneRecordingEverythingInEnglish() {
        confirmFor(1, "all", EchoLanguage.English)
        assertTrue(exists("1 recording $enSize moves to Trash at the next daily cleanup, around 03:00, and stays there for 7 days."))
        assertTrue("the button says what happens", button("Move to Trash"))
    }

    @Test
    fun twoRecordingsEverythingInEnglish() {
        confirmFor(2, "all", EchoLanguage.English)
        assertTrue(exists("2 recordings $enSize move to Trash at the next daily cleanup, around 03:00, and stay there for 7 days."))
    }

    @Test
    fun oneRecordingsAudioInUrdu() {
        confirmFor(1, "audio", EchoLanguage.Urdu)
        assertTrue(
            exists("1 ریکارڈنگ کی آڈیو $urSize اگلی روزانہ صفائی پر، تقریباً 03:00 بجے، ردی میں چلی جائے گی اور وہاں 7 دن رہے گی۔")
        )
        assertTrue("the button says what happens", button("ردی میں ڈالیں"))
    }

    @Test
    fun twoRecordingsAudioInUrdu() {
        confirmFor(2, "audio", EchoLanguage.Urdu)
        assertTrue(
            exists("2 ریکارڈنگز کی آڈیو $urSize اگلی روزانہ صفائی پر، تقریباً 03:00 بجے، ردی میں چلی جائے گی اور وہاں 7 دن رہے گی۔")
        )
    }

    @Test
    fun oneRecordingEverythingInUrdu() {
        confirmFor(1, "all", EchoLanguage.Urdu)
        assertTrue(exists("1 ریکارڈنگ $urSize اگلی روزانہ صفائی پر، تقریباً 03:00 بجے، ردی میں چلی جائے گی اور وہاں 7 دن رہے گی۔"))
        assertTrue("the button says what happens", button("ردی میں ڈالیں"))
    }

    @Test
    fun twoRecordingsEverythingInUrdu() {
        confirmFor(2, "all", EchoLanguage.Urdu)
        assertTrue(exists("2 ریکارڈنگز $urSize اگلی روزانہ صفائی پر، تقریباً 03:00 بجے، ردی میں چلی جائیں گی اور وہاں 7 دن رہیں گی۔"))
    }

    /** Trash time comes from the preview's `trash_days`, with a proper singular: 1 day, never "1 days". */
    @Test
    fun aOneDayTrashSaysOneDayInEnglish() {
        confirmFor(2, "audio", EchoLanguage.English, trashDays = 1)
        assertTrue(
            exists("The audio of 2 recordings $enSize moves to Trash at the next daily cleanup, around 03:00, and stays there for 1 day.")
        )
        assertFalse(exists("1 days", substring = true))
    }

    @Test
    fun aOneDayTrashSaysOneDayInEnglishForEverything() {
        confirmFor(1, "all", EchoLanguage.English, trashDays = 1)
        assertTrue(exists("1 recording $enSize moves to Trash at the next daily cleanup, around 03:00, and stays there for 1 day."))
    }

    @Test
    fun aOneDayTrashSaysOneDayInUrdu() {
        confirmFor(2, "audio", EchoLanguage.Urdu, trashDays = 1)
        assertTrue(
            exists("2 ریکارڈنگز کی آڈیو $urSize اگلی روزانہ صفائی پر، تقریباً 03:00 بجے، ردی میں چلی جائے گی اور وہاں 1 دن رہے گی۔")
        )
    }

    @Test
    fun aOneDayTrashSaysOneDayInUrduForEverything() {
        confirmFor(2, "all", EchoLanguage.Urdu, trashDays = 1)
        assertTrue(exists("2 ریکارڈنگز $urSize اگلی روزانہ صفائی پر، تقریباً 03:00 بجے، ردی میں چلی جائیں گی اور وہاں 1 دن رہیں گی۔"))
    }

    /** The server's own answer (docs/api-samples/settings_retention_locked.json): every lock and its plan are the answer's. */
    @Test
    fun theLocksAreExactlyTheServersAnswer() {
        val r = ApiJson.decodeFromString(
            RetentionDto.serializer(),
            File("../../docs/api-samples/settings_retention_locked.json").readText()
        )
        page(r)
        openChoices()

        fun row(label: String) = compose.onAllNodes(hasText(label) and hasClickAction()).let { it[it.fetchSemanticsNodes().size - 1] }
        fun says(label: String) = row(label).fetchSemanticsNode().config.getOrNull(SemanticsProperties.Text).orEmpty().map { it.text }

        for (open in listOf("7 days", "14 days", "30 days")) {
            assertEquals("$open is open", listOf(open), says(open))
            row(open).assertIsEnabled()
        }
        assertEquals(listOf("60 days", words(R.string.v2_sto_available_on, "Pro")), says("60 days"))
        assertEquals(listOf("90 days", words(R.string.v2_sto_available_on, "Pro")), says("90 days"))
        val never = words(R.string.v2_sto_never)
        assertEquals(listOf(never, words(R.string.v2_sto_available_on, "Business")), says(never))
        assertEquals(
            "three locked, no more",
            3,
            compose.onAllNodesWithText("Available on", substring = true, useUnmergedTree = true).fetchSemanticsNodes().size
        )

        clickLast("60 days")
        openChoices()
        clickLast(never)
        assertEquals(listOf("pro", "business"), locked.map { it.planKey })
        assertTrue("a locked choice writes nothing", puts().isEmpty())
    }

    /** The row says what the server answered, not what was tapped: here the admin's limit holds it at 45. */
    @Test
    fun theRowShowsTheServersAnswerNotTheChoice() {
        answerWith(retention(days = 60, effective = 45))
        page(retention(days = 14, effective = 14))
        openChoices()
        clickLast("60 days")
        pumpUntil("written") { puts().size == 1 }
        assertEquals(60, sent()["days"]!!.jsonPrimitive.int)
        pumpUntil("the server's days") { exists("45 days") }
        assertFalse(exists("60 days"))
        assertEquals(45, saved.single().effectiveDays)
    }

    /** A choice made on another device: Settings reads the account again as it opens and shows the server's days. */
    @Test
    fun aChoiceMadeOnAnotherDeviceShowsWhenSettingsOpensAgain() {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"code":"not_found"}"""))
        var held = retention(days = 30, effective = 30)
        server.on("GET", "/api/account") {
            FakeServer.json(200, ApiJson.encodeToString(AccountDto.serializer(), AccountDto(name = "Ayesha", retention = held)))
        }
        server.on("GET", "/api/storage") {
            FakeServer.json(200, """{"recordings_bytes": 1, "recordings_count": 1, "retention_days": ${held.effectiveDays ?: 0}}""")
        }
        var opened by mutableStateOf(0)
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    androidx.compose.runtime.key(opened) {
                        com.echoledger.mobile.ui.v2.settings.V2SettingsScreen(
                            vm,
                            com.echoledger.mobile.ui.v2.shell.UiFlags.Off,
                            {},
                            {},
                            { p, _ -> androidx.compose.material3.Text("classic $p") },
                            { _, _ -> },
                            {},
                            initialPage = "storage"
                        )
                    }
                }
            }
        }
        pumpUntil("the server's days") { exists("30 days") }
        // Changed on the computer: this phone writes nothing.
        held = retention(days = 60, effective = 60)
        opened++
        pumpUntil("read again") { exists("60 days") && !exists("30 days") }
        assertTrue(puts().isEmpty())
        assertTrue(server.requestsTo("GET", "/api/account").size >= 2)
    }

    @Test
    fun shorteningIsWorkedOutFromThePlansLongest() {
        val r = retention(days = 30, effective = 30, max = 30)
        assertFalse("60 is still 30 on this plan", Retention.shortens(60, r))
        assertTrue(Retention.shortens(7, r))
        assertFalse(Retention.shortens(0, r))
        assertTrue("from never, any number is shorter", Retention.shortens(90, retention(days = 0, effective = null, max = null)))
        assertTrue("back to a shorter plan default", Retention.shortens(null, retention(days = 30, effective = 30, default = 14)))
    }

    /** Settings reads the account as it opens (a choice made on another device shows on Storage), then writes and re-reads storage. */
    @Test
    fun settingsShowsTheAccountsRetentionOnStorage() {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"code":"not_found"}"""))
        var held = retention(days = 30, effective = 30)
        server.on("GET", "/api/account") {
            FakeServer.json(200, ApiJson.encodeToString(AccountDto.serializer(), AccountDto(name = "Ayesha", retention = held)))
        }
        server.on("GET", "/api/storage") {
            FakeServer.json(200, """{"recordings_bytes": 1, "recordings_count": 1, "retention_days": ${held.effectiveDays ?: 0}}""")
        }
        server.on("PUT", "/api/settings/retention") {
            held = retention(days = 60, effective = 60)
            FakeServer.json(200, json(held))
        }
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    com.echoledger.mobile.ui.v2.settings.V2SettingsScreen(
                        vm,
                        com.echoledger.mobile.ui.v2.shell.UiFlags.Off,
                        {},
                        {},
                        { p, _ -> androidx.compose.material3.Text("classic $p") },
                        { _, _ -> },
                        {},
                        initialPage = "storage"
                    )
                }
            }
        }
        pumpUntil("the server's days") { exists("30 days") }
        assertTrue(server.requestsTo("GET", "/api/account").isNotEmpty())
        val storageReads = server.requestsTo("GET", "/api/storage").size
        openChoices()
        clickLast("60 days")
        pumpUntil("written") { puts().size == 1 }
        pumpUntil("the new days") { exists("60 days") && !exists("30 days") }
        pumpUntil("the storage read again") { server.requestsTo("GET", "/api/storage").size > storageReads }
        openChoices()
        clickLast("90 days")
        // Locked: the plans open in place of the page, and nothing more is written.
        pumpUntil("the plans") { !exists(words(R.string.v2_sto_footer)) }
        assertEquals(1, puts().size)
    }

    /** Settings' Storage row says the person's own days (2.0.0-ao), and follows a change made on the Storage page. */
    @Test
    fun theStorageRowFollowsAChangeOfKeepRecordingsFor() {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"code":"not_found"}"""))
        var held = retention(days = 30, effective = 30)
        server.on("GET", "/api/account") {
            FakeServer.json(200, ApiJson.encodeToString(AccountDto.serializer(), AccountDto(name = "Ayesha", retention = held)))
        }
        server.on("GET", "/api/storage") {
            FakeServer.json(200, """{"recordings_bytes": 1, "recordings_count": 1, "retention_days": ${held.effectiveDays ?: 0}}""")
        }
        server.on("GET", "/api/v1/storage") {
            FakeServer.json(
                200,
                """{"data":{"used_bytes":1288490189,"total_bytes":10737418240,"level":"ok","retention_days":${held.effectiveDays}}}"""
            )
        }
        server.on("PUT", "/api/settings/retention") {
            held = retention(days = 60, effective = 60)
            FakeServer.json(200, json(held))
        }
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    com.echoledger.mobile.ui.v2.settings.V2SettingsScreen(
                        vm,
                        com.echoledger.mobile.ui.v2.shell.UiFlags.Off,
                        {},
                        {},
                        { p, _ -> androidx.compose.material3.Text("classic $p") },
                        { _, _ -> },
                        {},
                        initialPage = "storage"
                    )
                }
            }
        }
        pumpUntil("the server's days") { exists("30 days") }
        openChoices()
        clickLast("60 days")
        pumpUntil("written") { puts().size == 1 }
        pumpUntil("the storage's own days read again") { com.echoledger.mobile.net.StorageWatch.info.value?.retentionDays == 60 }
        val line = com.echoledger.mobile.ui.v2.storage.storageRowLine(
            V2Testing.resources(EchoLanguage.English),
            com.echoledger.mobile.net.StorageWatch.info.value,
            null
        )!!
        assertEquals("1.2\u00A0GB of 10\u00A0GB used · kept 60 days", line.text)
    }

    @Test
    fun theProjectsKeepForeverSwitchWritesIt() {
        WorkspaceFixtures.serve(server, vm, app)
        server.on("PATCH", "/api/clients/${WorkspaceFixtures.PROJECT}") {
            FakeServer.json(200, """{"data":{"id":"${WorkspaceFixtures.PROJECT}","name":"Qureshi Textiles","keep_forever":true}}""")
        }
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    V2WorkspaceScreen(vm, WorkspaceFixtures.PROJECT, onBack = {
                    }, onOpenProject = {}, onOpenRecording = {}, onOpenAt = { _, _ -> })
                }
            }
        }
        val label = words(R.string.v2_sto_project_keep)
        pumpUntil("the switch") { exists(label) }
        clickLast(label)
        pumpUntil("written") { server.requestsTo("PATCH", "/api/clients/${WorkspaceFixtures.PROJECT}").isNotEmpty() }
        val body = ApiJson.parseToJsonElement(
            server.requestsTo("PATCH", "/api/clients/${WorkspaceFixtures.PROJECT}").single().bodyText()
        ).jsonObject
        assertEquals("true", body["keep_forever"]!!.jsonPrimitive.content)
        assertEquals(setOf("keep_forever"), body.keys)
    }

    @Test
    fun trashAndLibrarySayWhenOnlyTheAudioWent() {
        val text = V2Text.from(app.resources)
        val row = LibraryModel.row(
            LibraryItem(id = "s1", title = "Kick-off", updatedAt = "2026-12-01T03:00:00Z", audioDeletedAt = "2026-12-01T03:00:00Z"),
            ZonedDateTime.now(),
            text,
            Locale.ENGLISH
        )
        assertTrue(row.meta, row.meta.startsWith(words(R.string.v2_sto_audio_in_trash)))
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                V2TrashContent(
                    items = listOf(BinItemDto("s1", "Kick-off", audioOnly = true), BinItemDto("s2", "Standup")),
                    keepHours = 168,
                    onBack = {},
                    onRestore = {},
                    onErase = {}
                )
            }
        }
        compose.waitForIdle()
        assertEquals(1, compose.onAllNodesWithText(words(R.string.v2_sto_audio_only), substring = true).fetchSemanticsNodes().size)
    }
}
