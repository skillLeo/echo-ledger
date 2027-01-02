package com.echoledger.mobile.ui.v2.shell

import android.content.res.Resources
import com.echoledger.mobile.R
import com.echoledger.mobile.account.AccountFormat
import com.echoledger.mobile.core.SourceApp

/** A recording's source in the screen's language, from the server's `source_app` key (never its English label). */
fun sourceName(res: Resources, wire: String?): String = res.getString(
    when (SourceApp.from(wire)) {
        SourceApp.WHATSAPP -> R.string.v2_source_whatsapp
        SourceApp.WHATSAPP_BUSINESS -> R.string.v2_source_whatsapp_business
        SourceApp.WHATSAPP_WEB -> R.string.v2_source_whatsapp_web
        SourceApp.GOOGLE_MEET -> R.string.v2_source_google_meet
        SourceApp.ZOOM -> R.string.v2_source_zoom
        SourceApp.MICROSOFT_TEAMS -> R.string.v2_source_microsoft_teams
        SourceApp.TELEGRAM -> R.string.v2_source_telegram
        SourceApp.SIGNAL -> R.string.v2_source_signal
        SourceApp.MESSENGER -> R.string.v2_source_messenger
        SourceApp.INSTAGRAM -> R.string.v2_source_instagram
        SourceApp.SKYPE -> R.string.v2_source_skype
        SourceApp.SLACK -> R.string.v2_source_slack
        SourceApp.DISCORD -> R.string.v2_source_discord
        SourceApp.PHONE_CALL -> R.string.v2_source_phone_call
        SourceApp.VOICE_NOTE -> R.string.v2_source_voice_note
        SourceApp.OTHER -> R.string.v2_source_other
    }
)

/**
 * The view model's one-line messages in the screen's language. The view model speaks English; each sentence it can say
 * maps to a key here (strings_v2_core.xml, `v2_vm_*`). A sentence with no key (a server's own words) shows as it is.
 */
object VmMessages {
    private val exact = mapOf(
        "Can't reach the server. Try again." to R.string.v2_vm_cant_reach,
        // core.Problems' sentences (the UX audit): they come from that mapper, not from a literal in the view model.
        com.echoledger.mobile.core.Problems.OFFLINE to R.string.v2_vm_offline_check,
        com.echoledger.mobile.core.Problems.SERVER to R.string.v2_vm_server_problem,
        com.echoledger.mobile.core.Problems.CERTIFICATE to R.string.v2_vm_certificate,
        // A project's change refused (UX-09, 2.0.0-ai): archived, a viewer's role, gone or someone else's.
        com.echoledger.mobile.core.Problems.PROJECT_ARCHIVED to R.string.v2_vm_project_archived,
        com.echoledger.mobile.core.Problems.PROJECT_NOT_ALLOWED to R.string.v2_vm_project_not_allowed,
        com.echoledger.mobile.core.Problems.PROJECT_NOT_FOUND to R.string.v2_vm_project_not_found,
        com.echoledger.mobile.core.Problems.AI_PAUSED to R.string.v2_vm_ai_paused,
        com.echoledger.mobile.core.Problems.VIEWS_PAUSED to R.string.v2_vm_views_paused,
        com.echoledger.mobile.core.Problems.ONLY_WORDS_SENT to R.string.v2_rec_only_words_sent,
        com.echoledger.mobile.core.Problems.AUDIO_IN_TRASH to R.string.sto_audio_trash,
        com.echoledger.mobile.core.Problems.AUDIO_GONE to R.string.sto_audio_gone,
        com.echoledger.mobile.core.Problems.AUDIO_NOT_THERE to R.string.v2_rec_audio_not_there,
        com.echoledger.mobile.core.Problems.NO_AUDIO to R.string.v2_rec_no_file,
        com.echoledger.mobile.core.Problems.RECORDING_GONE to R.string.v2_rec_no_longer_there,
        "The project could not be archived." to R.string.v2_vm_project_not_archived,
        "The project could not be unarchived." to R.string.v2_vm_project_not_unarchived,
        "The project could not be pinned." to R.string.v2_vm_project_not_pinned,
        "The project could not be unpinned." to R.string.v2_vm_project_not_unpinned,
        "The design could not be changed. Try again." to R.string.v2_vm_design_failed,
        "Could not sign in" to R.string.v2_vm_could_not_sign_in,
        "Could not start the capture helper through Shizuku." to R.string.v2_vm_shizuku_start_failed,
        "Device revoked" to R.string.v2_vm_device_revoked,
        "Erased" to R.string.v2_vm_erased,
        "It is uploading now, so it was not deleted. It will be in your Library in a moment." to R.string.v2_vm_uploading_not_deleted,
        "Key removed" to R.string.v2_vm_key_removed,
        "Key saved. New recordings are transcribed with it." to R.string.v2_vm_key_saved,
        "Offline: showing the last synced library" to R.string.v2_vm_offline,
        "Rename it in the console: Account → Devices." to R.string.v2_vm_rename_in_console,
        "Renamed" to R.string.v2_vm_renamed,
        "Restored: it uploads now" to R.string.v2_vm_restored_uploads,
        "Restored" to R.string.v2_vm_restored,
        "Saved to your library" to R.string.v2_vm_saved_to_library,
        "Sent to 1 person" to R.string.v2_vm_sent_one,
        "Sent to your admin" to R.string.v2_vm_sent_admin,
        "Settings imported" to R.string.v2_vm_settings_imported,
        "Settings saved" to R.string.v2_vm_settings_saved,
        "Shizuku is not running. Start it (Wireless debugging) and try again." to R.string.v2_vm_shizuku_not_running,
        "Signed in" to R.string.v2_vm_signed_in,
        "Signing in failed" to R.string.v2_vm_signing_in_failed,
        "Stop the recording first, then run the test." to R.string.v2_vm_stop_recording_first,
        "Stopped sharing" to R.string.v2_vm_stopped_sharing,
        "That sign-in link is not for this sign-in. Start again." to R.string.v2_vm_wrong_sign_in_link,
        "The voice could not be downloaded. Check the connection and try again." to R.string.v2_vm_audio_download_failed,
        "The change could not be saved." to R.string.v2_vm_change_not_saved,
        "The device could not be revoked." to R.string.v2_vm_device_not_revoked,
        "The export failed." to R.string.v2_vm_export_failed,
        "The file could not be read." to R.string.v2_vm_file_unreadable,
        "The link could not be made." to R.string.v2_vm_link_not_made,
        "The list could not be saved." to R.string.v2_vm_list_not_saved,
        "The list could not be deleted." to R.string.v2_vm_list_not_deleted,
        // Labels v2 (2.0.0-ce).
        "The default labels could not be added." to R.string.v2_vm_lb_defaults_failed,
        "The label could not be brought back." to R.string.v2_vm_lb_not_restored,
        "The lists could not be moved." to R.string.v2_vm_lists_not_moved,
        "The meeting pack could not be made." to R.string.v2_vm_pack_not_made,
        "The project could not be created." to R.string.v2_vm_project_not_created,
        "The project could not be updated." to R.string.v2_vm_project_not_updated,
        "The recording could not be erased." to R.string.v2_vm_not_erased,
        "The recording could not be re-transcribed." to R.string.v2_vm_not_retranscribed,
        "The recording could not be restored." to R.string.v2_vm_not_restored,
        "The settings could not be saved." to R.string.v2_vm_settings_not_saved,
        "The term could not be added." to R.string.v2_vm_term_not_added,
        "The views could not be started." to R.string.v2_vm_views_not_started,
        "This phone was signed out on the server. Sign in again." to R.string.v2_vm_signed_out,
        "1 recording updated" to R.string.v2_vm_one_updated,
        "Sign in on this phone first." to R.string.v2_vm_sign_in_first,
        "The link could not be revoked." to R.string.v2_vm_link_not_revoked,
        "The recording could not be deleted." to R.string.v2_vm_not_deleted,
        "The key could not be saved." to R.string.v2_vm_key_not_saved,
        // The one vendor name allowed: the Free plan's own-key step.
        "Groq did not accept that key. Copy it again from console.groq.com." to R.string.v2_vm_key_refused,
        // The workspace calls' own failure sentences (when the server gave no plain one).
        "It could not be removed." to R.string.v2_vm_ws_it_could_not_be_removed,
        "It could not be saved." to R.string.v2_vm_ws_it_could_not_be_saved,
        "It could not be sent." to R.string.v2_vm_ws_it_could_not_be_sent,
        "It could not be stopped." to R.string.v2_vm_ws_it_could_not_be_stopped,
        "Shared with me could not be loaded." to R.string.v2_vm_ws_shared_with_me_could_not_be_loaded,
        "Signing out failed." to R.string.v2_vm_ws_signing_out_failed,
        "The AI assistant could not answer right now. Try again in a minute." to R.string.v2_vm_ws_the_ai_assistant_could_not_answer_right,
        "The account could not be deleted." to R.string.v2_vm_ws_the_account_could_not_be_deleted,
        "The account could not be loaded." to R.string.v2_vm_ws_the_account_could_not_be_loaded,
        "The brief could not be made again." to R.string.v2_vm_ws_the_brief_could_not_be_made_again,
        "The brief could not be saved." to R.string.v2_vm_ws_the_brief_could_not_be_saved,
        "The export could not be checked." to R.string.v2_vm_ws_the_export_could_not_be_checked,
        "The file could not be removed." to R.string.v2_vm_ws_the_file_could_not_be_removed,
        "The files could not be added." to R.string.v2_vm_ws_the_files_could_not_be_added,
        "The filing rules could not be loaded." to R.string.v2_vm_ws_the_filing_rules_could_not_be_loaded,
        "The instructions could not be saved." to R.string.v2_vm_ws_the_instructions_could_not_be_saved,
        "The line could not be added." to R.string.v2_vm_ws_the_line_could_not_be_added,
        "The line could not be removed." to R.string.v2_vm_ws_the_line_could_not_be_removed,
        "The line could not be saved." to R.string.v2_vm_ws_the_line_could_not_be_saved,
        "That suggestion is no longer open." to R.string.v2_vm_fix_not_open,
        "What you typed may not be saved." to R.string.v2_line_unsure,
        "The links could not be loaded." to R.string.v2_vm_ws_the_links_could_not_be_loaded,
        "The notes could not be started." to R.string.v2_vm_ws_the_notes_could_not_be_started,
        "The project could not be deleted." to R.string.v2_vm_ws_the_project_could_not_be_deleted,
        "The screen could not be deleted." to R.string.v2_vm_ws_the_screen_could_not_be_deleted,
        "The audio could not be saved." to R.string.v2_vm_the_audio_could_not_be_saved,
        "The project could not be moved." to R.string.v2_vm_ws_the_project_could_not_be_moved,
        "The project could not be pinned." to R.string.v2_vm_ws_the_project_could_not_be_pinned,
        "The project could not be renamed." to R.string.v2_vm_ws_the_project_could_not_be_renamed,
        "The project's workspace could not be loaded." to R.string.v2_vm_ws_the_project_s_workspace_could_not_be_loa,
        "The report could not be sent." to R.string.v2_vm_ws_the_report_could_not_be_sent,
        "The request link could not be made." to R.string.v2_vm_ws_the_request_link_could_not_be_made,
        "The request link could not be turned off." to R.string.v2_vm_ws_the_request_link_could_not_be_turned_off,
        "The request links could not be loaded." to R.string.v2_vm_ws_the_request_links_could_not_be_loaded,
        // Request submissions (2.0.0-cc).
        "The submissions could not be loaded." to R.string.v2_vm_sub_list_failed,
        "The submission could not be loaded." to R.string.v2_vm_sub_failed,
        "The submission could not be moved." to R.string.v2_vm_sub_not_moved,
        "It could not be moved to Trash." to R.string.v2_vm_sub_part_not_trashed,
        "It could not be brought back." to R.string.v2_vm_sub_part_not_restored,
        "The submission could not be deleted." to R.string.v2_vm_sub_not_deleted,
        "The ZIP could not be made." to R.string.v2_vm_sub_zip_failed,
        "The rule could not be added." to R.string.v2_vm_ws_the_rule_could_not_be_added,
        "The rule could not be removed." to R.string.v2_vm_ws_the_rule_could_not_be_removed,
        "The setting could not be saved." to R.string.v2_vm_ws_the_setting_could_not_be_saved,
        "The suggestion could not be saved." to R.string.v2_vm_ws_the_suggestion_could_not_be_saved,
        "The text could not be made." to R.string.v2_vm_ws_the_text_could_not_be_made,
        "Project deleted" to R.string.v2_vm_ws_project_deleted,
        "Welcome to EchoLedger" to R.string.v2_vm_welcome,
        "Recording deleted" to R.string.v2_deleted
    )

    /**
     * The view model's sentences with a value in them: the exact Kotlin template in MainViewModel.kt (the test finds
     * each there), the pattern that reads it back, and the key that says it in the screen's language: a plurals
     * resource when [plural], counted by the number the pattern found ("1 recording moved to Trash").
     */
    class Template(val source: String, val pattern: Regex, val key: Int, val sample: String? = null, val plural: Boolean = false)

    val templates = listOf(
        Template("Signed in to \${payload.url.removePrefix(\"https://\")}", Regex("""Signed in to (.+)"""), R.string.v2_vm_signed_in_to),
        Template("Signed in as \${email.trim()}", Regex("""Signed in as (.+)"""), R.string.v2_vm_signed_in_as),
        Template("Signed in as \$email", Regex("""Signed in as (.+)"""), R.string.v2_vm_signed_in_as),
        Template("Sent to \$sent people", Regex("""Sent to (\d+) people"""), R.string.v2_vm_sent_many),
        Template(
            "Saved to your library · \${saved.leftOut} without a transcript left out",
            Regex("""Saved to your library · (\d+) without a transcript left out"""),
            R.string.v2_vm_saved_left_out
        ),
        Template(
            " · \${countLabel(answer.movedSessions)} moved to No project",
            Regex("""Project deleted · (\d+ recordings?) moved to No project"""),
            R.string.v2_vm_project_deleted_moved,
            sample = "Project deleted · 3 recordings moved to No project"
        ),
        Template("\$changed deleted", Regex("""(\d+) deleted"""), R.plurals.v2_vm_many_deleted, plural = true),
        Template("\$changed recordings updated", Regex("""(\d+) recordings updated"""), R.string.v2_vm_many_updated),
        Template(
            "Your changes to \${line.title} weren't saved. Open the recording to save them.",
            Regex("""Your changes to (.+) weren't saved\. Open the recording to save them\."""),
            R.string.v2_vm_line_waits
        ),
        Template(
            "Your changes to \${line.title} may not be saved. Open the recording to check.",
            Regex("""Your changes to (.+) may not be saved\. Open the recording to check\."""),
            R.string.v2_vm_line_unsure
        ),
        Template("Added “\${term.trim()}” to the vocabulary", Regex("""Added “(.+)” to the vocabulary"""), R.string.v2_vm_term_added)
    )

    /** Sentences the view model can say that stay in English on purpose: none. A new sentence needs a key (V2WordsTest). */
    val englishOnly: Set<String> = emptySet()

    /** The English sentences that have a key (the test checks each against the view model's source). */
    val known: Set<String> get() = exact.keys

    fun localize(res: Resources, english: String): String {
        exact[english]?.let { return res.getString(it) }
        for (t in templates) {
            // The value sits between the sentence's own isolate marks: it can't close them early or leave one open.
            t.pattern.matchEntire(english)?.let { m ->
                val value = AccountFormat.balanced(m.groupValues[1])
                return if (t.plural) {
                    res.getQuantityString(t.key, m.groupValues[1].toIntOrNull() ?: 0, value)
                } else {
                    res.getString(t.key, value)
                }
            }
        }
        return english
    }
}
