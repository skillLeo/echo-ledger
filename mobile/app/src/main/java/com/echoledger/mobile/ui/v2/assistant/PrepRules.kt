package com.echoledger.mobile.ui.v2.assistant

import android.content.res.Resources
import com.echoledger.mobile.R
import com.echoledger.mobile.assist.AssistHub
import com.echoledger.mobile.net.ApiException
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.doubleOrNull
import kotlinx.serialization.json.longOrNull

/** The kinds of call on the Assistant page (CA-B1): three equal choices, and two under "More types". */
enum class CallKind(val wire: String, val nameRes: Int, val lineRes: Int) {
    Interview("interview", R.string.ca_kind_interview, R.string.ca_kind_interview_line),
    Client("client", R.string.ca_kind_client, R.string.ca_kind_client_line),
    Practice("practice", R.string.ca_kind_practice, R.string.ca_kind_practice_line),
    NewClient("new_client", R.string.ca_kind_new_client, R.string.ca_kind_new_client_line),
    General("general", R.string.ca_kind_general, R.string.ca_kind_general_line);

    /** An interview or its practice: the job and the person's CV, an introduction, likely questions. */
    val interview: Boolean get() = this == Interview || this == Practice

    companion object {
        val MAIN = listOf(Interview, Client, Practice)
        val MORE = listOf(NewClient, General)

        fun of(wire: String?): CallKind? = entries.firstOrNull { it.wire == wire }

        /** The kind a prep is shown as: an interview prep is an interview (practice is a way to start one). */
        fun ofMeeting(type: String): CallKind = when (type) {
            "interview" -> Interview
            "new_client" -> NewClient
            "general" -> General
            else -> Client
        }
    }
}

/** Who a client or boss meeting is with: Client uses the existing-client template, Boss and Team the boss one. */
enum class Who(val nameRes: Int) {
    Client(R.string.ca_who_client),
    Boss(R.string.ca_who_boss),
    Team(R.string.ca_who_team)
}

/** One box of a kind's composer: its section on the server, its label and its placeholder. */
data class BoxSpec(val section: String, val label: Int, val placeholder: Int)

/** A tier of Go deeper and Get ready (CA-A10), its line, and the mode a session asks for with it. */
enum class Tier(val wire: String, val nameRes: Int, val lineRes: Int, val mode: String) {
    Light("light", R.string.ca_tier_light, R.string.ca_tier_light_line, "fast"),
    Standard("standard", R.string.ca_tier_standard, R.string.ca_tier_standard_line, "balanced"),
    Best("best", R.string.ca_tier_best, R.string.ca_tier_best_line, "deep");

    companion object {
        fun of(wire: String?): Tier? = entries.firstOrNull { it.wire == wire }

        /** The tier a prep's mode was saved with: fast is Light, balanced Standard, deep Best; none for another. */
        fun ofMode(mode: String?): Tier? = entries.firstOrNull { it.mode == mode }
    }
}

/** The answer languages (the relay's `answer_language`), English first. */
enum class AnswerLanguage(val wire: String, val nameRes: Int) {
    English("english", R.string.ca_lang_english),
    RomanUrdu("roman_urdu", R.string.ca_lang_roman_urdu),
    Urdu("urdu", R.string.ca_lang_urdu),
    Arabic("arabic", R.string.ca_lang_arabic);

    companion object {
        fun of(wire: String?): AnswerLanguage = entries.firstOrNull { it.wire == wire } ?: English
    }
}

/** Practice's level (`settings.practice_level`): Gentle by default. */
enum class PracticeLevel(val wire: String, val nameRes: Int, val lineRes: Int) {
    Gentle("gentle", R.string.ca_level_gentle, R.string.ca_level_gentle_line),
    Real("real", R.string.ca_level_real, R.string.ca_level_real_line),
    Tough("tough", R.string.ca_level_tough, R.string.ca_level_tough_line);

    companion object {
        fun of(wire: String?): PracticeLevel = entries.firstOrNull { it.wire == wire } ?: Gentle
    }
}

/** Get ready's state as the page shows it. */
enum class ReadyState { None, Building, Ready, Stale, Failed }

/**
 * The Assistant page's plain rules (V23-24, the desktop's prep.ts): the boxes, the limits as the composer says them, the
 * refusals in words with the server's own numbers, the bubbles' lines, the tiers and Get ready's progress. Every number
 * comes from the server (a prep's `limits`, the entitlements' `limits.prep` and `call_assistant`); a line whose number
 * is missing is left out, never guessed.
 */
object PrepRules {
    /** The page asks again every 2 s while a bubble is read or Get ready runs. */
    const val POLL_MS = 2_000L

    private val CLIENT_ASKED = BoxSpec("client_asked", R.string.ca_box_client_asked, R.string.ca_box_client_asked_hint)

    /** Each kind's boxes, top to bottom (CA-B2). */
    fun boxesOf(kind: CallKind): List<BoxSpec> = when (kind) {
        CallKind.Interview -> listOf(
            BoxSpec("job", R.string.ca_box_job, R.string.ca_box_job_hint),
            BoxSpec("cv", R.string.ca_box_cv, R.string.ca_box_cv_hint)
        )

        CallKind.Practice -> listOf(BoxSpec("job", R.string.ca_box_practice_job, R.string.ca_box_job_hint))

        CallKind.Client -> listOf(CLIENT_ASKED, BoxSpec("my_work", R.string.ca_box_my_work, R.string.ca_box_my_work_hint))

        CallKind.NewClient -> listOf(CLIENT_ASKED, BoxSpec("notes", R.string.ca_box_anything_else, R.string.ca_box_anything_else_hint))

        CallKind.General -> listOf(BoxSpec("notes", R.string.ca_box_notes, R.string.ca_box_notes_hint))
    }

    /** The kind's meeting type for the server. */
    fun meetingTypeOf(kind: CallKind, who: Who = Who.Client): String = when (kind) {
        CallKind.Interview, CallKind.Practice -> "interview"
        CallKind.NewClient -> "new_client"
        CallKind.General -> "general"
        CallKind.Client -> if (who == Who.Client) "existing_client" else "boss"
    }

    /** A new prep of this kind: the boxes stand in for the old brief, so it starts empty, in the Natural style. */
    fun draftOf(kind: CallKind, who: Who = Who.Client, mode: String = "balanced"): JsonObject = kotlinx.serialization.json.buildJsonObject {
        put("meeting_type", JsonPrimitive(meetingTypeOf(kind, who)))
        for (field in listOf("title", "counterpart", "company", "goals", "done", "not_done", "to_discuss", "instructions")) {
            put(field, JsonPrimitive(""))
        }
        put("hint_level", JsonPrimitive("natural"))
        put("mode", JsonPrimitive(mode))
        put("language_help", JsonPrimitive("off"))
    }

    // ---- limits ---------------------------------------------------------------------------------------------------

    /** The limits in use: the prep's own, else the entitlements' `limits.prep`; none when neither came. */
    fun limitsOf(prep: Prep?, plan: AssistantPlan?): PrepLimits? = prep?.limits ?: plan?.prepLimits

    /** The files a prep holds: files, photos and the saved CV count; typed text, voice notes and the project don't. */
    fun filesIn(items: List<PrepItem>, section: String? = null): Int =
        items.count { (it.kind == "file" || it.kind == "saved_cv") && (section == null || it.section == section) }

    fun voiceNotesIn(items: List<PrepItem>): Int = items.count { it.kind == "voice" }

    /** "3 of 10 files · 1 of 10 voice notes": each part only with the server's number. */
    fun limitsLine(res: Resources, items: List<PrepItem>, limits: PrepLimits?): String? {
        val parts = buildList {
            limits?.files?.let { add(res.getQuantityString(R.plurals.ca_limits_files, it.toCount(), filesIn(items), it.toCount())) }
            limits?.voiceNotes?.let {
                add(res.getQuantityString(R.plurals.ca_limits_voice, it.toCount(), voiceNotesIn(items), it.toCount()))
            }
        }
        return parts.takeIf { it.isNotEmpty() }?.joinToString(" · ")
    }

    /** Why another file is refused here before it is sent (the prep's files, or this box's), or null. */
    fun filesFull(res: Resources, items: List<PrepItem>, section: String, limits: PrepLimits?, perBox: Long?): String? {
        limits?.files?.let { if (filesIn(items) >= it) return limitWords(res, "files", it) }
        val box = limits?.filesPerBox ?: perBox
        if (box != null && filesIn(items, section) >= box) return limitWords(res, "files_per_box", box)
        return null
    }

    /** Why another voice note is refused before it is recorded, or null. */
    fun voiceFull(res: Resources, items: List<PrepItem>, limits: PrepLimits?): String? =
        limits?.voiceNotes?.takeIf { voiceNotesIn(items) >= it }?.let { limitWords(res, "voice_notes", it) }

    /** m:ss. */
    fun clock(seconds: Long): String {
        val s = seconds.coerceAtLeast(0)
        return "${s / 60}:${(s % 60).toString().padStart(2, '0')}"
    }

    // ---- refusals -------------------------------------------------------------------------------------------------

    /** A limit in words with the server's number; without one, the line has no number. */
    fun limitWords(res: Resources, limit: String?, value: Long?): String {
        val n = value?.takeIf { it >= 0 }
        return when (limit) {
            "files" -> n?.let { res.getString(R.string.ca_limit_files, it.toCount()) } ?: res.getString(R.string.ca_limit_files_full)

            "files_per_box" -> n?.let { res.getString(R.string.ca_limit_files_per_box, it.toCount()) }
                ?: res.getString(R.string.ca_limit_files_per_box_full)

            "pages" -> n?.let { res.getQuantityString(R.plurals.ca_limit_pages, it.toCount(), it.toCount()) }
                ?: res.getString(R.string.ca_limit_pages_full)

            "voice_notes" -> n?.let { res.getQuantityString(R.plurals.ca_limit_voice_notes, it.toCount(), it.toCount()) }
                ?: res.getString(R.string.ca_limit_voice_notes_full)

            "voice_notes_month" -> n?.let { res.getQuantityString(R.plurals.ca_limit_voice_month, it.toCount(), it.toCount()) }
                ?: res.getString(R.string.ca_limit_voice_month_full)

            "saved_cvs" -> n?.let { res.getString(R.string.ca_limit_saved_cvs, it.toCount()) }
                ?: res.getString(R.string.ca_limit_saved_cvs_full)

            "get_ready", "prep_builds" -> n?.let { res.getQuantityString(R.plurals.ca_limit_get_ready, it.toCount(), it.toCount()) }
                ?: res.getString(R.string.ca_limit_get_ready_full)

            else -> res.getString(R.string.ca_limit_reached)
        }
    }

    /** A refusal as the server sent it: its code and its numbers. */
    data class Refusal(
        val code: String?,
        val limit: String? = null,
        val value: Long? = null,
        val lowestPlan: String? = null,
        val feature: String? = null
    )

    /** The server's refusal in [e] (its flat body: `code`, `limit`, `value`, `lowest_plan`, `feature`); null for other failures. */
    fun refusalOf(e: Throwable): Refusal? {
        val api = e as? ApiException ?: return null
        val body = api.body
        fun text(key: String) = (body?.get(key) as? JsonPrimitive)?.contentOrNull
        val value = (body?.get("value") as? JsonPrimitive)?.let { it.longOrNull ?: it.doubleOrNull?.toLong() }
        return Refusal(api.code ?: text("code"), text("limit"), value, text("lowest_plan"), text("feature"))
    }

    /**
     * What a failure says: the server's code in the app's words, with the server's numbers (`value`, the plan's longest
     * voice note); never a number of the app's own. Other failures say the phone's own words ([fallback]).
     */
    fun refusalWords(
        res: Resources,
        e: Throwable,
        limits: PrepLimits? = null,
        planName: (String) -> String = { it },
        fallback: () -> String
    ): String {
        val r = refusalOf(e) ?: return fallback()
        return words(res, r, limits, planName)
            ?: if ((e as ApiException).status == 429) res.getString(R.string.ca_err_too_many) else fallback()
    }

    /** A refusal's words; null for a code this app doesn't word. */
    fun words(res: Resources, r: Refusal, limits: PrepLimits? = null, planName: (String) -> String = { it }): String? = when (r.code) {
        "limit_reached" -> limitWords(res, r.limit, r.value)

        "file_too_large" -> r.value?.let { res.getString(R.string.ca_err_file_too_large, it.toCount()) }
            ?: res.getString(R.string.ca_err_file_too_large_plain)

        "file_type_not_supported" -> res.getString(R.string.ca_err_file_type)

        "file_unreadable" -> res.getString(R.string.ca_err_file_unreadable)

        "pdf_pages_unknown" -> res.getString(R.string.ca_err_pdf_pages)

        "photo_too_large" -> res.getString(R.string.ca_err_photo_too_large)

        "voice_too_long" -> limits?.voiceSeconds?.let { res.getString(R.string.ca_err_voice_too_long, clock(it)) }
            ?: res.getString(R.string.ca_err_voice_too_long_plain)

        "voice_type_not_supported", "voice_unreadable" -> res.getString(R.string.ca_err_voice_unreadable)

        "budget_exceeded" -> res.getString(R.string.ca_err_budget_minutes)

        "budget_exhausted" -> res.getString(R.string.ca_err_budget_prep)

        "prep_busy" -> res.getString(R.string.ca_err_prep_busy)

        "prep_building" -> res.getString(R.string.ca_err_prep_building)

        "prep_not_ready" -> res.getString(R.string.ca_err_prep_not_ready)

        "corrections_used" -> res.getString(R.string.ca_err_corrections_used)

        "feature_not_in_plan" -> {
            val tier = when (r.feature) {
                "prep_best" -> Tier.Best
                "prep_standard" -> Tier.Standard
                else -> null
            }
            if (tier != null && r.lowestPlan != null) {
                res.getString(R.string.ca_err_tier_plan, res.getString(tier.nameRes), planName(r.lowestPlan))
            } else {
                res.getString(R.string.ca_err_not_in_plan)
            }
        }

        "storage_full" -> res.getString(R.string.ca_err_storage_full)

        "voice_not_set_up" -> res.getString(R.string.ca_err_voice_not_set_up)

        "prep_not_set_up", "pdf_not_set_up" -> res.getString(R.string.ca_err_not_set_up)

        "prep_unavailable" -> res.getString(R.string.ca_err_prep_failed)

        "turned_off" -> res.getString(R.string.ca_err_paused)

        else -> null
    }

    /** A failed bubble's line (its `error` code). */
    fun itemErrorWords(res: Resources, code: String?): String = when (code) {
        "pdf_pages_unknown" -> res.getString(R.string.ca_err_pdf_pages)
        "limit_reached" -> res.getString(R.string.ca_limit_reached)
        "budget_exhausted" -> res.getString(R.string.ca_err_budget_prep)
        "turned_off" -> res.getString(R.string.ca_err_paused)
        else -> res.getString(R.string.ca_err_file_unreadable)
    }

    // ---- bubbles --------------------------------------------------------------------------------------------------

    /** A bubble's kind of thing, for its icon and its name to a screen reader. */
    enum class Look { File, Photo, Voice, Cv, Project, Text }

    fun lookOf(item: PrepItem): Look = when (item.kind) {
        "voice" -> Look.Voice
        "saved_cv" -> Look.Cv
        "project" -> Look.Project
        "file" -> if (item.mime?.startsWith("image/") == true) Look.Photo else Look.File
        else -> Look.Text
    }

    /**
     * A bubble's two lines: its name or its words, then what is known of it ("12 pages", "0:42", "Reading…", the reason it
     * failed). Names and words are the person's own, shown as they are.
     */
    fun bubbleLines(res: Resources, item: PrepItem): Pair<String, String?> {
        val look = lookOf(item)
        val words = item.text.orEmpty().trim()
        val meta = mutableListOf<String>()
        when (item.status) {
            "reading" -> meta += res.getString(R.string.ca_reading)
            "failed" -> meta += itemErrorWords(res, item.error)
        }
        return when (look) {
            Look.Voice -> {
                item.durationMs?.let { meta.add(0, clock(it / 1000)) }
                if (item.edited) meta += res.getString(R.string.ca_edited)
                words.ifEmpty { res.getString(R.string.ca_voice_note) } to meta.joinToString(" · ").ifEmpty { null }
            }

            Look.File, Look.Photo, Look.Cv -> {
                item.pages?.takeIf {
                    item.status != "failed"
                }?.let { meta.add(0, res.getQuantityString(R.plurals.ca_pages, it.toCount(), it.toCount())) }
                val name =
                    item.name?.trim()?.ifEmpty { null } ?: res.getString(if (look == Look.Photo) R.string.ca_photo else R.string.ca_file)
                val title = if (look == Look.Cv) res.getString(R.string.ca_saved_cv_item, name) else name
                title to meta.joinToString(" · ").ifEmpty { null }
            }

            Look.Project -> res.getString(R.string.ca_from_project) to
                (if (words.isEmpty()) meta.joinToString(" · ").ifEmpty { null } else null)

            Look.Text -> words to meta.joinToString(" · ").ifEmpty { null }
        }
    }

    /** The bubbles of a box, in their order. */
    fun itemsOf(items: List<PrepItem>, section: String): List<PrepItem> = items.filter { it.section == section }.sortedBy { it.position }

    // ---- Get ready ------------------------------------------------------------------------------------------------

    /**
     * A server time ("2026-12-22T10:00:00+00:00", "…Z", or without its zone, which is UTC) as epoch ms; null when it
     * can't be read. Android 10 to 13 can't read an offset with [java.time.Instant.parse], so it is read as an offset time.
     */
    fun epochOf(iso: String?): Long? {
        val text = iso?.trim()?.takeIf { it.isNotEmpty() } ?: return null
        return runCatching { java.time.OffsetDateTime.parse(text).toInstant().toEpochMilli() }
            .recoverCatching { java.time.LocalDateTime.parse(text.replace(' ', 'T')).toInstant(java.time.ZoneOffset.UTC).toEpochMilli() }
            .getOrNull()
    }

    /**
     * When a prep waits for its call on this phone, from the server's times: a scheduled one from 2 minutes before its
     * time until 10 minutes after it; an armed one until the server's `armed_until` (from 2 minutes before its time, or
     * at once). Null for any other, or one whose time can't be read.
     */
    fun armWindow(prep: Prep): AssistHub.Armed? {
        val at = epochOf(prep.scheduledAt)
        return when (prep.status) {
            "scheduled" -> at?.let { AssistHub.Armed(prep.id, it - PrepSession.ARM_EARLY_MS, it + PrepSession.ARM_WAIT_MS) }

            "armed" -> {
                val until = epochOf(prep.armedUntil) ?: at?.plus(PrepSession.ARM_WAIT_MS) ?: return null
                AssistHub.Armed(prep.id, at?.minus(PrepSession.ARM_EARLY_MS) ?: 0L, until)
            }

            else -> null
        }
    }

    /**
     * Whether a draft has anything in it: a field typed, a box's item, a document, or Get ready (only once it ran: a
     * prep whose Get ready is `none` hasn't).
     */
    fun hasContent(prep: Prep): Boolean {
        val typed = listOf(
            prep.title,
            prep.counterpart,
            prep.company,
            prep.goals,
            prep.done,
            prep.notDone,
            prep.toDiscuss,
            prep.instructions
        )
            .any { it.isNotBlank() }
        val built = prep.build?.status?.let { it != "none" } == true
        return typed || prep.items.isNotEmpty() || prep.documents.isNotEmpty() || built
    }

    /**
     * Coming up (as the desktop's), from every prep the server lists: the scheduled and the armed ones, and the drafts
     * with something in them, in the server's order (1.10.2: armed first, then scheduled soonest first, then drafts
     * last changed first, then meetings that are over, the latest first). Done and cancelled ones, and empty drafts,
     * are left out.
     */
    fun comingUp(preps: List<Prep>): List<Prep> =
        preps.filter { it.status == "scheduled" || it.status == "armed" || (it.status == "draft" && hasContent(it)) }

    /**
     * A Coming up row's second line, its parts: the time first (a narrow row never cuts it off), the kind when the row
     * has a title of its own, who it is with. An untitled row is named by its kind already, so not again; with neither
     * a time nor a person, its first file's name says which one it is, else when it was saved ([saved]). [whenOf] and
     * [own] give a time and the person's words as the row shows them.
     */
    fun comingUpMeta(
        p: Prep,
        kindName: String,
        whenOf: (String) -> String?,
        saved: (String) -> String?,
        own: (String) -> String = { it }
    ): List<String> {
        val titled = p.title.isNotBlank()
        val parts = listOfNotNull(
            p.scheduledAt?.let(whenOf),
            kindName.takeIf { titled },
            p.counterpart.trim().ifEmpty { null }?.let(own)
        )
        if (titled || parts.isNotEmpty()) return parts
        p.items.firstNotNullOfOrNull { it.name?.trim()?.ifEmpty { null } }?.let { return listOf(own(it)) }
        return listOfNotNull(p.updatedAt?.let(saved))
    }

    /**
     * Whether the quick questions take a spoken answer: only once the server puts spoken words into a field without
     * keeping a voice note (`limits.voice_words`), so an answer never uses up one of the prep's voice notes.
     */
    fun quickVoiceOn(limits: PrepLimits?): Boolean = limits?.voiceWords == true

    /** Whether the page asks again: a bubble is being read, or Get ready runs. */
    fun needsPolling(prep: Prep?): Boolean = prep != null && (prep.items.any { it.status == "reading" } || prep.build?.status == "building")

    fun readyState(prep: Prep?): ReadyState = when (prep?.build?.status) {
        "building" -> ReadyState.Building
        "ready" -> ReadyState.Ready
        "stale" -> ReadyState.Stale
        "failed" -> ReadyState.Failed
        else -> ReadyState.None
    }

    /** Get ready's progress line: the files being read, then understanding, then writing, by how long it has run. */
    fun progressLine(res: Resources, prep: Prep, kind: CallKind, ranMs: Long): String {
        val files = prep.items.filter { it.kind == "file" || it.kind == "saved_cv" }
        val reading = files.count { it.status == "reading" }
        if (reading > 0) return res.getString(R.string.ca_progress_files, files.size - reading, files.size)
        if (ranMs < 6_000) return res.getString(if (kind.interview) R.string.ca_progress_job else R.string.ca_progress_meeting)
        return res.getString(R.string.ca_progress_writing)
    }

    // ---- tiers ----------------------------------------------------------------------------------------------------

    /** The tiers this plan has, lightest first: the prep's `limits.tiers`, else `call_assistant.tiers`; null when neither says. */
    fun planTiers(limits: PrepLimits?, plan: AssistantPlan?): List<Tier>? {
        val given = limits?.tiers ?: plan?.tiers ?: return null
        return Tier.entries.filter { it.wire in given }.takeIf { it.isNotEmpty() }
    }

    /**
     * The tier chosen first (as the desktop's): a saved prep ([saved]) opens with its own tier (its mode) when the plan
     * has it; a new one with the one kept from last time when the plan has it; else the server's default, else the first.
     */
    fun firstTier(tiers: List<Tier>?, kept: String?, limits: PrepLimits?, saved: Prep? = null): Tier? {
        if (tiers == null) return null
        val own = if (saved != null) Tier.ofMode(saved.mode) else Tier.of(kept)
        own?.takeIf { it in tiers }?.let { return it }
        Tier.of(limits?.defaultTier)?.takeIf { it in tiers }?.let { return it }
        return tiers.first()
    }

    /** The summary shown first and the other one: the screen's language first, when both are there and differ. */
    fun summaries(result: PrepResult, urduScreen: Boolean): Pair<String, String?> {
        val own = result.summary
        val en = result.summaryEn
        if (own.isEmpty() || en.isEmpty() || own == en) return own.ifEmpty { en } to null
        return if (urduScreen) own to en else en to own
    }

    private fun Long.toCount(): Int = coerceIn(0, Int.MAX_VALUE.toLong()).toInt()
}
