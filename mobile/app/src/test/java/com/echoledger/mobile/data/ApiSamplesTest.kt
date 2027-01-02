package com.echoledger.mobile.data

import java.io.File
import kotlinx.serialization.KSerializer
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * The answers the real server gives (docs/api-samples, kept true by the server's ApiSamplesTest) read with this app's own
 * models. The fakes in the other tests are written by hand and repeat what their author believes, so a wrong type survived
 * them: `workspace.id` as text would have stopped every sign-in.
 */
class ApiSamplesTest {
    private val dir = File("../../docs/api-samples")

    private val readBy: Map<String, KSerializer<*>> = mapOf(
        "account" to AccountDto.serializer(),
        "account_avatar" to AvatarDto.serializer(),
        "account_email" to PendingEmailDto.serializer(),
        "account_email_confirm" to AccountDto.serializer(),
        "account_export" to AccountExportDto.serializer(),
        "account_passkey" to AddedPasskeyDto.serializer(),
        "account_passkey_options" to PasskeyOptionsDto.serializer(),
        "account_recovery_codes" to RecoveryCodesDto.serializer(),
        "account_security" to AccountSecurityDto.serializer(),
        "account_two_factor" to TwoFactorSetupDto.serializer(),
        "account_two_factor_confirm" to RecoveryCodesDto.serializer(),
        "account_update" to AccountDto.serializer(),
        "activity" to ActivityResponse.serializer(),
        "activity_read" to UnreadAnswer.serializer(),
        "auth_options" to AuthOptionsDto.serializer(),
        "auth_start" to AuthStartDto.serializer(),
        "auth_start_new" to AuthStartDto.serializer(),
        "auth_code" to CodeSentDto.serializer(),
        "auth_code_verify_new" to SignUpNextDto.serializer(),
        "entitlements" to EntitlementsDto.serializer(),
        "transcription_key" to TranscriptionKeyDto.serializer(),
        "upgrade_request" to UpgradeRequestDto.serializer(),
        "upgrade_request_latest" to UpgradeRequestDto.serializer(),
        // What moving to another plan would do (contract 2.0.0-ap), read before a lower plan is asked for.
        "plan_change" to PlanChangeResponse.serializer(),
        "promo_check" to PromoCheckDto.serializer(),
        "auth_password" to RegisterResponse.serializer(),
        "bin" to BinResponse.serializer(),
        "client_brief" to BriefResponse.serializer(),
        "client_bundle" to BundleResponse.serializer(),
        "client_create" to ClientResponse.serializer(),
        "client_delete" to DeletedProjectAnswer.serializer(),
        "client_file" to ClientFileResponse.serializer(),
        "client_instructions" to ClientFileResponse.serializer(),
        "client_memory" to MemoryItemResponse.serializer(),
        // A project's Overview (2.0.0-cd), read by the redesigned Projects.
        "client_overview" to ProjectOverviewResponse.serializer(),
        "client_rule_create" to FilingRuleResponse.serializer(),
        "client_rules" to FilingRulesResponse.serializer(),
        "client_share_create" to ShareLinkDto.serializer(),
        "client_update" to ClientResponse.serializer(),
        "client_workspace" to WorkspaceResponse.serializer(),
        "clients" to ClientsResponse.serializer(),
        "config" to ServerConfig.serializer(),
        "library" to LibraryResponse.serializer(),
        "library_folder" to LibraryResponse.serializer(),
        "library_views" to LibraryViewsDto.serializer(),
        "live_translate_token" to LiveTranslateToken.serializer(),
        "recording_complete" to CompleteAnswer.serializer(),
        "recording_status" to RecordingUpload.serializer(),
        "request_link_create" to RequestLinkResponse.serializer(),
        "request_links" to RequestLinksResponse.serializer(),
        "request_submission" to SubmissionResponse.serializer(),
        "request_submissions" to SubmissionsPage.serializer(),
        "search" to SearchResponse.serializer(),
        "security" to SecurityResponse.serializer(),
        "send" to SentAnswer.serializer(),
        "sent" to SentListResponse.serializer(),
        "session" to SessionDetailDto.serializer(),
        "session_create" to CreateSessionResponse.serializer(),
        // A recording of the room (REC-02): the same answer, its recording_mode in_person.
        "session_create_in_person" to CreateSessionResponse.serializer(),
        "session_finish" to CreateSessionResponse.serializer(),
        "session_open" to CreateSessionResponse.serializer(),
        "session_screens" to ScreensResponse.serializer(),
        "sessions_bulk" to BulkAnswer.serializer(),
        // Audio only and Transcribe later (contract 2.0.0-j).
        "session_transcribe" to SessionTranscribeAnswer.serializer(),
        "sessions_transcribe" to TranscribeManyAnswer.serializer(),
        "sessions_transcribe_estimate" to TranscribeEstimateAnswer.serializer(),
        // Lists (contract 2.0.0-m).
        "lists" to ListsResponse.serializer(),
        "list_create" to ListResponse.serializer(),
        "list_update" to ListResponse.serializer(),
        "list_delete" to ListDeletedAnswer.serializer(),
        "list_order" to ListsResponse.serializer(),
        "share_create" to ShareLinkDto.serializer(),
        "shared_save" to SavedSharedAnswer.serializer(),
        "settings_retention" to RetentionDto.serializer(),
        // Some choices locked: which plan has each is the server's (STO-A).
        "settings_retention_locked" to RetentionDto.serializer(),
        "settings_retention_preview" to RetentionPreviewDto.serializer(),
        "settings_retention_update" to RetentionDto.serializer(),
        "shared_with_me" to SharedResponse.serializer(),
        "shares_by_client" to ShareListResponse.serializer(),
        "shares_list" to ShareListResponse.serializer(),
        "storage" to StorageDto.serializer(),
        "stt_token" to SttTokenResponse.serializer(),
        "stt_token_soniox_first" to SttTokenResponse.serializer(),
        "transcript" to TranscriptDto.serializer(),
        "transcript_in_progress" to TranscriptDto.serializer(),
        "transcript_suggestion" to TranscriptDto.serializer(),
        "transcript_views" to TranscriptViewsDto.serializer(),
        "transcript_views_make" to TranscriptViewsDto.serializer(),
        "session_notes" to CallNotesResponse.serializer(),
        "session_notes_make" to CallNotesResponse.serializer(),
        "client_ask" to AskResponse.serializer(),
        // Since 2.0.0-o: Ask about one recording, and across all of the person's.
        "session_ask" to AskResponse.serializer(),
        "ask" to AskResponse.serializer()
    )

    /** Answers the phone sends for and does not read (only whether the call worked). */
    private val notRead =
        setOf("device_rename", "recording_chunk", "session_marker", "session_restore", "session_speakers", "session_update")

    /**
     * Answers the phone does not ask for yet (contract 2.0.0-r, known not to be read yet): the one Activity number
     * (`badge`), Activity's groups (`activity_groups`) and Retry all (`activity_retry_all`). The phone takes them in
     * UX-08 and Wave 3; each moves to [readBy] with its model then.
     */
    private val notUsedYet = setOf("activity_groups", "activity_retry_all", "badge")

    private val everyField = Json {
        encodeDefaults = true
        explicitNulls = true
    }

    private fun text(name: String) = File(dir, "$name.json").readText()

    @Test
    fun `every sample has a model or is known not to be read`() {
        val files = dir.listFiles { f -> f.extension == "json" }!!.map { it.nameWithoutExtension }.toSet()
        assertEquals(emptySet<String>(), files - readBy.keys - notRead - notUsedYet)
        assertEquals(emptySet<String>(), notUsedYet - files)
        assertEquals(emptySet<String>(), readBy.keys - files)
    }

    @Test
    fun `the phone reads every real answer`() {
        val failures = readBy.mapNotNull { (name, serializer) ->
            runCatching { ApiJson.decodeFromString(serializer, text(name)) }.exceptionOrNull()?.let { "$name: ${it.message?.take(240)}" }
        }
        assertEquals(failures.joinToString("\n"), 0, failures.size)
    }

    /** Fields a model declares that the answer never holds: a wrong name reads as a default for ever and says nothing. */
    private fun waiting(model: JsonElement, real: JsonElement?, at: String, out: MutableList<String>) {
        when (model) {
            is JsonObject -> {
                val obj = real as? JsonObject
                if (obj == null) return
                model.forEach { (key, value) ->
                    if (key !in obj) {
                        out += "$at.$key"
                    } else {
                        waiting(value, obj[key], "$at.$key", out)
                    }
                }
            }

            is JsonArray -> (real as? JsonArray)?.let { list ->
                if (model.isNotEmpty() && list.isNotEmpty()) waiting(model[0], list[0], "$at[0]", out)
            }

            else -> Unit
        }
    }

    /** What the real answers leave out on purpose: fields of another kind of item, or only in another answer. */
    private val notInEveryAnswer = setOf(
        // Since v1.7 only the monthly minutes reset on a date; the other limits have no resets_at.
        "entitlements.limits.devices.resets_at",
        "entitlements.limits.storage_bytes.resets_at",
        "entitlements.limits.retention_days.resets_at",
        "entitlements.limits.seats.resets_at",
        "entitlements.limits.max_file_minutes.resets_at",
        "entitlements.limits.uploads_per_day.resets_at",
        "entitlements.limits.ai_usd_month.resets_at",
        // Limits that are not used up (how long recordings are kept, the longest recording) have no "used".
        "entitlements.limits.retention_days.used",
        "entitlements.limits.max_file_minutes.used",
        // A request just made has no answer yet: the latest request carries it.
        "upgrade_request.reply",
        "upgrade_request.decided_at",
        "upgrade_request.approved_plan",
        "upgrade_request.approved_until",
        // Promo codes (v1.6.2): only on a request made with one, until the server's samples carry them.
        "upgrade_request.promo_code",
        "upgrade_request.percent",
        "upgrade_request.amount_due",
        "upgrade_request_latest.promo_code",
        "upgrade_request_latest.percent",
        "upgrade_request_latest.amount_due",
        // Trash's keep time (contract 2.0.0-b) until the server's samples carry it; missing reads as 48 hours.
        "config.trash",
        "auth_password.config.trash",
        "auth_password.config.providers.live_captions.required_artifacts",
        "auth_password.config.providers.live_captions.preferred_primary",
        "auth_password.config.providers.dictation.required_artifacts",
        "auth_password.config.providers.dictation.preferred_primary",
        "auth_password.config.live_translate.watch.spoken",
        "config.providers.live_captions.required_artifacts",
        "config.providers.live_captions.preferred_primary",
        "config.providers.dictation.required_artifacts",
        "config.providers.dictation.preferred_primary",
        "config.live_translate.watch.spoken",
        // A filed client and a device share a model with the full client, which has a colour and a picture.
        "bin.data[0].client.color",
        "bin.data[0].client.avatar",
        "library_folder.data[0].device.color",
        "library_folder.data[0].device.avatar",
        "search.data[0].session.device.color",
        "search.data[0].session.device.avatar",
        "session_create.session.device.color",
        "session_create.session.device.avatar",
        "session_create_in_person.session.device.color",
        "session_create_in_person.session.device.avatar",
        "session_finish.session.device.color",
        "session_finish.session.device.avatar",
        "session_open.session.device.color",
        "session_open.session.device.avatar",
        "session_transcribe.session.device.color",
        "session_transcribe.session.device.avatar",
        // Only the page of one recording says who opened it.
        "search.data[0].session.opened",
        "session_create.session.opened",
        "session_create_in_person.session.opened",
        "session_finish.session.opened",
        "session_open.session.opened",
        "shared_with_me.data[0].session.opened",
        // A link's address exists only in the answer that made it: the server keeps a hash.
        "request_links.data[0].url",
        "shares_by_client.data[0].url",
        "shares_list.data[0].url",
        // A request link's own settings and its submissions count (contract 2.0.0-cc), until the server's samples carry them.
        "request_link_create.data.message_max_chars",
        "request_link_create.data.voice_note_max_minutes",
        "request_link_create.data.name_required",
        "request_link_create.data.email_required",
        "request_link_create.data.submissions",
        "request_links.data[0].message_max_chars",
        "request_links.data[0].voice_note_max_minutes",
        "request_links.data[0].name_required",
        "request_links.data[0].email_required",
        "request_links.data[0].submissions",
        // A citation of a recording has no file or page; a note without a kind is a plain line; saving a recording is not a project.
        "client_ask.data.citations[0].file_id",
        "client_ask.data.citations[0].page",
        // Since 2.0.0-o a recording's and every recording's Ask cite calls only (never a file).
        "session_ask.data.citations[0].file_id",
        "session_ask.data.citations[0].page",
        "ask.data.citations[0].file_id",
        "ask.data.citations[0].page",
        "session_notes.data.sections[0].items[0].kind",
        // A list's icon and its Undo time after Delete (contract 2.0.0-ce), until the server's samples carry them.
        "lists.data[0].icon",
        "list_create.data.icon",
        "list_update.data.icon",
        "list_order.data[0].icon",
        "list_delete.restore_until",
        "shared_save.client_id",
        // How many recordings the copy leaves out, only for a project too (2.0.0-dl).
        "shared_save.left_out",
        // Since v1.8 (contract 1.8.0-b) only a missed_recording item carries its reason and its row's id.
        "activity.data[0].reason",
        "activity.data[0].missed_recording_id",
        // Only a request_received item carries its submission (contract 2.0.0-cc).
        "activity.data[0].request_submission_id",
        // Only an agreement_answered or page_waits item carries its page (docs/MADAD_API.md): the test below reads one.
        "activity.data[0].agreement_id",
        // A token's grant (API 2.0.0-bx), until the server's samples carry it; stt/token has it only for an engine the
        // server pays for, and an older server never.
        "stt_token.grant_id",
        "live_translate_token.grant_id",
        // Only a Soniox grant carries its key; the sample's grants are AssemblyAI's.
        "stt_token.grants[0].api_key",
        // Only an answer that tried Soniox first has these (2.0.0-dd): stt_token_soniox_first is one, and has them all.
        "stt_token.falls_back",
        "stt_token.keeps_sound",
        // Since 2.2 the plan carries its free trial only while one runs (the sample's plan has none).
        "entitlements.plan.trial",
        // limits.prep is Get ready's settings (files, pages, voice notes, tiers: docs/API_ASSIST.md "Preps"), not a
        // counter: the phone reads only the named counters (monthly_minutes, …), so its counter fields never come.
        "entitlements.limits.prep.limit",
        "entitlements.limits.prep.used",
        "entitlements.limits.prep.resets_at",
        // call_rules in GET /api/config comes only while the account's call_rules flag is on (docs/API.md "Call rules");
        // the samples' account has it off. The phone reads its preferences there (V23-12).
        "config.call_rules",
        "auth_password.config.call_rules",
        // sidebar in GET /api/config comes only while sidebar_custom is on (2.0.0-cg, "Customizing the sidebar"); the
        // samples' account has it off. The phone reads its version to read the bottom bar's tabs again.
        "config.sidebar",
        "auth_password.config.sidebar",
        // How Arabic and Urdu speak of the person comes only while Madad is open for them (2.0.0-dc, "The profile inside
        // the apps"); the samples' account has it off. Without it the phone reads "not said" and shows no choice.
        "account.spoken_to_as",
        "account_email_confirm.spoken_to_as",
        "account_update.spoken_to_as",
        // Call Assistant's part of the entitlements (V23-15, behind ca_tiers) is not in the samples yet; the plan rows
        // leave out what is missing.
        "entitlements.call_assistant",
        // A share link's project comes only in a project's Members (2.0.0-bp: the project it sits in whose link it is),
        // never in the share list or a new link's answer.
        "client_share_create.project",
        "share_create.project",
        "shares_by_client.data[0].project",
        "shares_list.data[0].project",
        // A transcript's learn offers come only in the answer to an edit (PATCH, since v1.4, a recording in a project),
        // never when a transcript is read.
        "transcript.learn",
        "transcript_in_progress.learn",
        "transcript_suggestion.learn"
    )

    /** A limit's count in units comes only when it is not whole (V23-15: "2.5 of 30 used"). */
    private fun onlyWhenFractional(field: String) = field.startsWith("entitlements.limits.") && field.endsWith(".used_units")

    @Test
    fun `the activity sample's actor reads as no person (2_0_0-aa)`() {
        val items = ApiJson.decodeFromString(ActivityResponse.serializer(), text("activity")).data
        assertTrue(items.isNotEmpty())
        assertEquals(List(items.size) { null }, items.map { it.actor })
    }

    @Test
    fun `an item about a page after a call carries its page, and no other item does`() {
        fun item(kind: String, more: String = "") = ApiJson.decodeFromString(
            ActivityResponse.serializer(),
            """{"data":[{"id":"a1","kind":"$kind","title":"An answer to your page"$more}]}"""
        ).data.single()
        for (kind in listOf("agreement_answered", "page_waits")) {
            assertEquals("p1", item(kind, ""","agreement_id":"p1","client_id":"c1"""").agreementId)
        }
        assertEquals(null, item("transcript_ready").agreementId)
        val samples = ApiJson.decodeFromString(ActivityResponse.serializer(), text("activity")).data
        assertEquals(List(samples.size) { null }, samples.map { it.agreementId })
    }

    @Test
    fun `an answer with Soniox first says who stands behind it since 2_0_0_dc`() {
        val first = ApiJson.decodeFromString(SttTokenResponse.serializer(), text("stt_token_soniox_first"))
        assertEquals(listOf("soniox", true, true), listOf(first.provider, first.fallsBack, first.keepsSound))
        val today = ApiJson.decodeFromString(SttTokenResponse.serializer(), text("stt_token"))
        assertEquals(listOf("assemblyai", false, false), listOf(today.provider, today.fallsBack, today.keepsSound))
    }

    @Test
    fun `no model waits for a field the server never sends`() {
        val out = mutableListOf<String>()
        @Suppress("UNCHECKED_CAST")
        readBy.forEach { (name, serializer) ->
            val s = serializer as KSerializer<Any?>
            val model = everyField.encodeToJsonElement(s, ApiJson.decodeFromString(s, text(name)))
            waiting(model, ApiJson.parseToJsonElement(text(name)), name, out)
        }
        assertEquals(emptySet<String>(), out.filterNot(::onlyWhenFractional).toSet() - notInEveryAnswer)
    }
}
