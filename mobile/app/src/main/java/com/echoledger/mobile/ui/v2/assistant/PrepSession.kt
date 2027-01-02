package com.echoledger.mobile.ui.v2.assistant

import android.content.Context
import android.content.SharedPreferences
import android.content.res.Resources
import com.echoledger.mobile.R
import com.echoledger.mobile.assist.AssistHub
import com.echoledger.mobile.core.Problems
import com.echoledger.mobile.net.ApiException
import java.io.File
import java.time.Instant
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.CoroutineStart
import kotlinx.coroutines.Deferred
import kotlinx.coroutines.Job
import kotlinx.coroutines.async
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.buildJsonObject

/** The prep page's two views: the boxes, or "Here's what I understood". */
enum class PrepView { Boxes, Result }

/** A voice note being recorded for [section]; [quick]: the quick question it answers on the result. */
data class VoiceRec(val section: String, val startedMs: Long, val quick: String? = null)

/** A quick question's own line under its field: why its spoken answer was refused ([error]), or that speaking is off. */
data class QuickLine(val text: String, val error: Boolean)

/** The last spoken answer to a quick question, for its field once ([n] counts them, so the same words twice still go in). */
data class Spoken(val key: String, val text: String, val n: Int)

/** One prep page's state ([PrepSession] moves it). Errors and the busy step are kept by their place on the page. */
data class PrepPage(
    val kind: CallKind,
    val prep: Prep? = null,
    val view: PrepView = PrepView.Boxes,
    val who: Who = Who.Client,
    val name: String = "",
    /** Pick a time (else Now) and the time picked (epoch ms). */
    val later: Boolean = false,
    val atMs: Long? = null,
    val answerLanguage: AnswerLanguage = AnswerLanguage.English,
    /** The plan's tiers (with `ca_tiers`), and the one chosen. */
    val tiers: List<Tier>? = null,
    val tier: Tier? = null,
    val level: PracticeLevel = PracticeLevel.Gentle,
    val errors: Map<String, String> = emptyMap(),
    val busy: String? = null,
    val recording: VoiceRec? = null,
    /** Armed for the next call on this phone ("Ready for your call"). */
    val armed: Boolean = false,
    /** The saved CVs (an interview's About you offers them); [libraryRead]: the server said which. */
    val library: List<LibraryFile> = emptyList(),
    val libraryRead: Boolean = false,
    /** "Save this CV for next time?": the name of the first CV sent while none is saved. */
    val cvOffer: String? = null,
    /** A box's file limit the server answered with (`files_per_box`). */
    val perBox: Long? = null,
    /** A quick question answered by voice: its words, for its field (once: [PrepSession.spokenUsed]). */
    val spoken: Spoken? = null,
    /** The quick question whose spoken answer the server is reading now. */
    val hearing: String? = null,
    /** Each quick question's own line under its field, by its key. */
    val quickLines: Map<String, QuickLine> = emptyMap(),
    /** The server can't hear spoken words now (`503 voice_not_set_up`): the quick questions' microphones go. */
    val speakingOff: Boolean = false,
    /** When this page last asked Get ready (for its progress line). */
    val buildAskedMs: Long? = null
) {
    val items: List<PrepItem> get() = prep?.items.orEmpty()

    /** A quick question's answer records or is being read: the page stays where it is meanwhile. */
    val held: Boolean get() = recording?.quick != null || hearing != null

    override fun toString(): String = "PrepPage($kind, $prep, $view, busy $busy, ${errors.keys})"
}

/** What the page keeps on this phone between visits (not the person's words): its choices. */
class AssistantPrefs(private val prefs: SharedPreferences) {
    constructor(context: Context) : this(context.getSharedPreferences(FILE, Context.MODE_PRIVATE))

    var lastKind: CallKind?
        get() = CallKind.of(prefs.getString(KIND, null))
        set(value) = prefs.edit().putString(KIND, value?.wire).apply()

    var tier: String?
        get() = prefs.getString(TIER, null)
        set(value) = prefs.edit().putString(TIER, value).apply()

    var howSeen: Boolean
        get() = prefs.getBoolean(HOW, false)
        set(value) = prefs.edit().putBoolean(HOW, value).apply()

    var answerLanguage: AnswerLanguage
        get() = AnswerLanguage.of(prefs.getString(LANGUAGE, null))
        set(value) = prefs.edit().putString(LANGUAGE, value.wire).apply()

    var level: PracticeLevel
        get() = PracticeLevel.of(prefs.getString(LEVEL, null))
        set(value) = prefs.edit().putString(LEVEL, value.wire).apply()

    companion object {
        const val FILE = "assistant_page"
        private const val KIND = "kind"
        private const val TIER = "tier"
        private const val HOW = "how_seen"
        private const val LANGUAGE = "answer_language"
        private const val LEVEL = "practice_level"
    }
}

/**
 * One prep page (V23-24, the desktop's PrepForm): the kind's boxes and what is under them, Get ready and its result.
 * The prep is made on the server the first time something is sent, so an empty page leaves nothing behind. Every limit
 * and refusal is the server's ([PrepRules]); a voice note's file is deleted once it was sent, failed or cancelled.
 */
class PrepSession(
    kind: CallKind,
    given: Prep?,
    private val data: GetReady,
    private val scope: CoroutineScope,
    private val res: Resources,
    private val prefs: AssistantPrefs,
    private val voice: VoiceNote,
    plan: AssistantPlan?,
    tiersOn: Boolean,
    profileName: String = "",
    /** A plan's name by its key, for "Best comes with Business". */
    private val planName: (String) -> String = { it },
    private val clock: () -> Long = System::currentTimeMillis
) {
    private val state = MutableStateFlow(first(kind, given, plan, tiersOn, profileName))
    val page: StateFlow<PrepPage> = state.asStateFlow()

    private var plan: AssistantPlan? = plan
    private val tiersOn = tiersOn
    private var creating: Deferred<Prep>? = null
    private var polling: Job? = null

    /** The copy of the CV "Save this CV for next time?" saves: deleted on Save, Not now, or leaving the page. */
    private var cvCopy: Attachment? = null

    /** A tier's mode being saved on the prep: Start waits for it, so the call has it. */
    private var tierSave: Job? = null

    private fun first(kind: CallKind, given: Prep?, plan: AssistantPlan?, tiersOn: Boolean, profileName: String): PrepPage {
        val limits = PrepRules.limitsOf(given, plan)
        val tiers = if (tiersOn) PrepRules.planTiers(limits, plan) else null
        return PrepPage(
            kind = kind,
            prep = given,
            view = if (given != null && PrepRules.readyState(given) != ReadyState.None) PrepView.Result else PrepView.Boxes,
            who = if (given?.meetingType == "boss") Who.Boss else Who.Client,
            name = given?.myName?.ifBlank { null } ?: profileName,
            later = given?.scheduledAt != null,
            atMs = PrepRules.epochOf(given?.scheduledAt),
            answerLanguage = prefs.answerLanguage,
            tiers = tiers,
            tier = PrepRules.firstTier(tiers, prefs.tier, limits, given),
            level = prefs.level,
            armed = given?.status == "armed" || (given != null && AssistHub.isArmed(given.id))
        )
    }

    /** Opened: the saved CVs for an interview, and the polling a prep being read or built needs. */
    fun open() {
        val now = state.value
        if (now.kind == CallKind.Interview) {
            scope.launch {
                runCatching { data.library() }.getOrNull()?.let { list ->
                    state.update { it.copy(library = list.filter { f -> f.status != "failed" }, libraryRead = true) }
                }
            }
        }
        if (plan == null) {
            scope.launch { runCatching { data.plan() }.getOrNull()?.let(::planCame) }
        }
        pollIfNeeded()
    }

    /** The entitlements came: the limits and tiers they say, unless the prep has its own. */
    fun planCame(p: AssistantPlan) {
        plan = p
        state.update { page ->
            val limits = PrepRules.limitsOf(page.prep, p)
            val tiers = if (tiersOn) PrepRules.planTiers(limits, p) else null
            page.copy(
                tiers = tiers,
                tier =
                    page.tier?.takeIf { tiers != null && it in tiers } ?: PrepRules.firstTier(tiers, prefs.tier, limits, page.prep)
            )
        }
    }

    val limits: PrepLimits? get() = PrepRules.limitsOf(state.value.prep, plan)

    // ---- the prep on the server ------------------------------------------------------------------------------------

    /** The prep, made on the server the first time it is needed (once, however many boxes ask together). */
    suspend fun ensure(): Prep {
        state.value.prep?.let { return it }
        val made = creating ?: scope.async {
            val page = state.value
            val draft = PrepRules.draftOf(page.kind, page.who, page.tier?.mode ?: "balanced")
            val p = data.create(draft)
            val named = page.name.trim().takeIf { it.isNotEmpty() }?.let { name ->
                runCatching { data.patch(p.id, fields("my_name" to JsonPrimitive(name))) }.getOrNull()?.let { merged(p, it) }
            } ?: p
            keep(named)
            named
        }.also { creating = it }
        return try {
            made.await()
        } catch (e: Exception) {
            if (creating === made) creating = null
            throw e
        }
    }

    private fun keep(p: Prep) {
        state.update { page -> page.copy(prep = p, armed = page.armed || p.status == "armed") }
        pollIfNeeded()
    }

    /** A PATCH answers without the bubbles' words or the result: those are kept from the prep shown. */
    private fun merged(current: Prep, fresh: Prep): Prep = fresh.copy(
        items = current.items,
        build = current.build?.let { b -> fresh.build?.let { b.copy(status = it.status) } ?: b } ?: fresh.build,
        limits = fresh.limits ?: current.limits,
        documents = current.documents
    )

    private fun putItem(item: PrepItem?) {
        item ?: return
        val p = state.value.prep ?: return
        keep(p.copy(items = p.items.filter { it.id != item.id } + item, build = staled(p.build)))
    }

    /** A bubble changed after Get ready: its result is stale until it runs again (as the server says on the next read). */
    private fun staled(b: PrepBuild?): PrepBuild? = b?.takeIf { it.status == "ready" }?.copy(status = "stale") ?: b

    /** Asks again every 2 s while a bubble is read or Get ready runs. */
    private fun pollIfNeeded() {
        if (polling?.isActive == true || !PrepRules.needsPolling(state.value.prep)) return
        polling = scope.launch {
            while (PrepRules.needsPolling(state.value.prep)) {
                delay(PrepRules.POLL_MS)
                val id = state.value.prep?.id ?: break
                val fresh = try {
                    data.prep(id)
                } catch (e: CancellationException) {
                    throw e
                } catch (_: Exception) {
                    continue
                }
                state.update { if (it.prep?.id == id) it.copy(prep = fresh, armed = it.armed || fresh.status == "armed") else it }
            }
        }
    }

    // ---- steps ------------------------------------------------------------------------------------------------------

    /** Runs [block] as the page's [key] step: busy meanwhile, and its failure in words under it. */
    private suspend fun <T> step(key: String, block: suspend () -> T): T? {
        state.update { it.copy(busy = key, errors = it.errors - key) }
        return try {
            block()
        } catch (e: CancellationException) {
            throw e
        } catch (e: Exception) {
            error(key, words(e))
            null
        } finally {
            state.update { if (it.busy == key) it.copy(busy = null) else it }
        }
    }

    fun error(key: String, line: String?) {
        state.update { if (line == null) it.copy(errors = it.errors - key) else it.copy(errors = it.errors + (key to line)) }
    }

    /** A failure in words: the server's refusal with its numbers, else the phone's own words. */
    fun words(e: Throwable): String = PrepRules.refusalWords(res, e, limits, planName) { fallback(res, e) }

    // ---- the boxes --------------------------------------------------------------------------------------------------

    /** Typed words as a bubble: true once it was taken (the field empties then). */
    suspend fun addText(section: String, text: String): Boolean {
        val words = text.trim()
        if (words.isEmpty()) return false
        return step(section) {
            putItem(data.addText(ensure().id, section, words))
            true
        } == true
    }

    /** A file or photo for [section]; its copy is deleted once sent or refused. */
    fun addFile(section: String, file: Attachment) {
        // Started whatever happens next, so its copy is always deleted.
        scope.launch(start = CoroutineStart.ATOMIC) { sendFile(section, file) }
    }

    /**
     * Sends a file or photo for [section] and waits for the server (files one after another, each checked against the
     * limits first); its copy is deleted whatever happened. False when it was refused.
     */
    suspend fun sendFile(section: String, file: Attachment): Boolean {
        try {
            filesFull(section)?.let {
                error(section, it)
                return false
            }
            // The first CV sent while none is saved is offered for next time (as the desktop's): its copy waits for the answer.
            val offer = if (offersCv(section)) keepCopy(file) else null
            return step(section) {
                try {
                    Attachments.send(file) { putItem(data.addFile(ensure().id, section, it)) }
                    offer?.let(::offerCv)
                    true
                } catch (e: ApiException) {
                    val r = PrepRules.refusalOf(e)
                    if (r?.code == "limit_reached" && r.limit == "files_per_box" &&
                        r.value != null
                    ) {
                        state.update { it.copy(perBox = r.value) }
                    }
                    throw e
                } finally {
                    if (offer != null && cvCopy !== offer) offer.file.delete()
                }
            } == true
        } finally {
            file.file.delete()
        }
    }

    /** A CV for [section] is offered for next time: an interview's About you, no CV saved (the server said), none offered yet. */
    private fun offersCv(section: String): Boolean {
        val page = state.value
        return section == CV && page.kind.interview && page.libraryRead && page.library.isEmpty() && page.cvOffer == null && cvCopy == null
    }

    private fun keepCopy(file: Attachment): Attachment? = runCatching {
        val copy = File(file.file.parentFile, "cv-offer-${java.util.UUID.randomUUID()}")
        file.file.copyTo(copy)
        Attachment(copy, file.name, file.mime)
    }.getOrNull()

    private fun offerCv(copy: Attachment) {
        cvCopy = copy
        state.update { it.copy(cvOffer = copy.name) }
    }

    /** "Save this CV for next time?" Save: in the saved CVs from now on; its copy goes. */
    fun saveCv() {
        // A second press while it is being saved does nothing.
        if (state.value.busy == CV_SAVE) return
        val copy = cvCopy ?: return
        scope.launch {
            step(CV_SAVE) {
                val saved = data.saveCv(copy)
                if (cvCopy === copy) dropCv()
                state.update { page -> page.copy(library = page.library + listOfNotNull(saved), cvOffer = null) }
            }
        }
    }

    /** Not now: the offer and its copy go. */
    fun notNowCv() {
        dropCv()
        state.update { it.copy(cvOffer = null, errors = it.errors - CV_SAVE) }
    }

    private fun dropCv() {
        cvCopy?.file?.delete()
        cvCopy = null
    }

    /** Why another file is refused in [section] now, or null. */
    fun filesFull(section: String): String? = PrepRules.filesFull(res, state.value.items, section, limits, state.value.perBox)

    /** The largest file the plan takes, in bytes (null: the server checks). */
    fun maxBytes(photo: Boolean): Long? = (if (photo) limits?.photoMb else limits?.fileMb)?.let { it * 1024 * 1024 }

    fun addSaved(section: String, cv: LibraryFile) {
        scope.launch { step(section) { putItem(data.addSaved(ensure().id, section, cv.id)) } }
    }

    /** A typed bubble or a voice note's words, changed: true once it was taken (or nothing changed). */
    suspend fun edit(item: PrepItem, text: String): Boolean {
        val words = text.trim()
        if (words.isEmpty()) return false
        if (words == item.text?.trim()) return true
        return step(item.section) {
            putItem(data.changeItem(ensure().id, item.id, text = words)?.let { it.copy(text = it.text ?: words) })
            true
        } == true
    }

    fun move(item: PrepItem, section: String) {
        if (section == item.section) return
        scope.launch {
            step(item.section) {
                putItem(
                    data.changeItem(ensure().id, item.id, section = section)?.let {
                        it.copy(
                            text =
                                it.text ?: item.text
                        )
                    }
                )
            }
        }
    }

    fun remove(item: PrepItem) {
        scope.launch {
            step(item.section) {
                val p = ensure()
                data.deleteItem(p.id, item.id)
                state.value.prep?.let { now -> keep(now.copy(items = now.items.filter { it.id != item.id }, build = staled(now.build))) }
            }
        }
    }

    // ---- voice notes ------------------------------------------------------------------------------------------------

    /** Why another voice note is refused now, or null. */
    fun voiceFull(): String? = PrepRules.voiceFull(res, state.value.items, limits)

    /**
     * The quick questions take a spoken answer: the server reads its words and keeps nothing (`voice_words`), until it
     * says it can't hear spoken words now.
     */
    fun quickVoice(): Boolean = PrepRules.quickVoiceOn(limits) && !state.value.speakingOff

    /**
     * Starts a voice note for [section] ([quick]: the quick question it answers). The prep is made first, so the note
     * has somewhere to go; at the plan's longest it is sent by itself.
     */
    fun startVoice(section: String, quick: String? = null) {
        if (state.value.recording != null || state.value.hearing != null) return
        // A quick answer is only words for its field (no voice note), and only from a server that reads them so; what
        // refuses it is said under its own question.
        if (quick != null) {
            if (!quickVoice()) return
            quickLine(quick, null)
            val started = voice.start(limits?.voiceSeconds) { scope.launch { sendVoice() } }
            if (!started) return quickRefused(quick, res.getString(R.string.ca_quick_no_mic))
            state.update { it.copy(recording = VoiceRec(section, clock(), quick)) }
            return
        }
        voiceFull()?.let { return error(section, it) }
        val started = voice.start(limits?.voiceSeconds) { scope.launch { sendVoice() } }
        if (!started) return error(section, res.getString(R.string.ca_voice_no_mic))
        state.update { it.copy(recording = VoiceRec(section, clock(), quick), errors = it.errors - section) }
    }

    /** The level for the recording bar (0..1). */
    fun level(): Float = voice.level()

    /** Sends the note being recorded; its file is deleted whether it was sent or not. */
    fun sendVoice() {
        val rec = state.value.recording ?: return
        state.update { it.copy(recording = null) }
        val note: File = voice.finish() ?: return
        if (rec.quick != null) return hear(rec.quick, note)
        val key = rec.section
        // Started whatever happens next, so the note is always deleted.
        scope.launch(start = CoroutineStart.ATOMIC) {
            try {
                step(key) {
                    val item = VoiceNote.send(note) { data.addVoice(ensure().id, rec.section, it) }
                    putItem(item)
                }
            } finally {
                note.delete()
            }
        }
    }

    /**
     * A quick question's spoken answer: the server reads its words (`voice-words`) and keeps nothing, so no bubble is
     * added and none of the prep's voice notes is used; the words go into the question's field for the person to read
     * and change. The recording's file is deleted whatever happened.
     */
    private fun hear(quick: String, note: File) {
        quickLine(quick, null)
        state.update { it.copy(hearing = quick) }
        scope.launch(start = CoroutineStart.ATOMIC) {
            try {
                val words = VoiceNote.send(note) { data.voiceWords(ensure().id, it) }.trim()
                if (words.isEmpty()) {
                    quickRefused(quick, res.getString(R.string.ca_quick_unheard))
                } else {
                    state.update { it.copy(spoken = Spoken(quick, words, (it.spoken?.n ?: 0) + 1)) }
                }
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                heardRefused(quick, e)
            } finally {
                note.delete()
                state.update { it.copy(hearing = null) }
            }
        }
    }

    /**
     * A quick answer's words refused, said under its question as the desktop says it: the server can't hear spoken words
     * now (`503 voice_not_set_up`), so the microphones go and that question says to type instead (a note, never an
     * error); audio it couldn't read is unheard; one too long says the plan's longest answer; else the refusal's words.
     */
    private fun heardRefused(quick: String, e: Exception) {
        val r = PrepRules.refusalOf(e)
        when (r?.code) {
            "voice_not_set_up" -> {
                state.update { it.copy(speakingOff = true) }
                quickLine(quick, QuickLine(res.getString(R.string.ca_quick_speaking_off), error = false))
            }

            "voice_unreadable", "voice_type_not_supported" -> quickRefused(quick, res.getString(R.string.ca_quick_unheard))

            "voice_too_long" -> quickRefused(
                quick,
                limits?.voiceSeconds?.let { res.getString(R.string.ca_quick_too_long, PrepRules.clock(it)) }
                    ?: res.getString(R.string.ca_quick_too_long_plain)
            )

            else -> quickRefused(quick, words(e))
        }
    }

    /** [line] under quick question [key] (null: none). */
    private fun quickLine(key: String, line: QuickLine?) =
        state.update { it.copy(quickLines = if (line == null) it.quickLines - key else it.quickLines + (key to line)) }

    /** Why quick question [key]'s spoken answer was refused, under its field. */
    fun quickRefused(key: String, words: String) = quickLine(key, QuickLine(words, error = true))

    /** A new answer typed into quick question [key]: its line has said its piece. */
    fun quickTyped(key: String) {
        if (key in state.value.quickLines) quickLine(key, null)
    }

    /** The spoken answer went into its field: a page drawn again never brings it back. */
    fun spokenUsed() = state.update { it.copy(spoken = null) }

    /**
     * A new result (Get ready again, or a change it took): the refusals under the quick questions have said their piece;
     * only the note that speaking isn't available stays, as speaking stays off.
     */
    private fun quickLinesForNewResult() = state.update { page -> page.copy(quickLines = page.quickLines.filterValues { !it.error }) }

    /** Drops the note being recorded (its file goes too). */
    fun cancelVoice() {
        if (state.value.recording == null) return
        voice.cancel()
        state.update { it.copy(recording = null) }
    }

    // ---- under the boxes --------------------------------------------------------------------------------------------

    fun setName(name: String) = state.update { it.copy(name = name) }

    /** The name is kept when the field is left (on a prep that exists; a new one takes it as it is made). */
    fun saveName() {
        val p = state.value.prep ?: return
        val name = state.value.name.trim()
        if (name == p.myName) return
        scope.launch {
            step(NAME) { data.patch(p.id, fields("my_name" to JsonPrimitive(name)))?.let { keep(merged(state.value.prep ?: p, it)) } }
        }
    }

    fun chooseWho(who: Who) {
        state.update { it.copy(who = who) }
        val p = state.value.prep ?: return
        val type = PrepRules.meetingTypeOf(CallKind.Client, who)
        scope.launch {
            step(WHO) { data.patch(p.id, fields("meeting_type" to JsonPrimitive(type)))?.let { keep(merged(state.value.prep ?: p, it)) } }
        }
    }

    /** A field of the prep (the project, More options' fields, Language help), kept at once. */
    fun saveField(key: String, value: JsonElement) {
        scope.launch {
            step(MORE) {
                val p = ensure()
                data.patch(p.id, fields(key to value))?.let { keep(merged(state.value.prep ?: p, it)) }
            }
        }
    }

    fun setProject(id: String?) = saveField("project_id", id?.let(::JsonPrimitive) ?: JsonNull)

    fun setUseProject(on: Boolean) = saveField("use_project", JsonPrimitive(on))

    fun setLater(later: Boolean) = state.update { it.copy(later = later) }

    fun setAt(ms: Long) = state.update { it.copy(atMs = ms, later = true) }

    fun chooseLanguage(language: AnswerLanguage) {
        prefs.answerLanguage = language
        state.update { it.copy(answerLanguage = language) }
    }

    /** A tier chosen: kept for the next prep, and saved as this prep's mode when there is one (a new prep is made with it). */
    fun chooseTier(tier: Tier) {
        prefs.tier = tier.wire
        state.update { it.copy(tier = tier) }
        val p = state.value.prep ?: return
        if (p.mode == tier.mode) return
        val before = tierSave
        tierSave = scope.launch {
            before?.join()
            step(MORE) { data.patch(p.id, fields("mode" to JsonPrimitive(tier.mode)))?.let { keep(merged(state.value.prep ?: p, it)) } }
        }
    }

    /** Waits for a tier's mode still being saved (Start, so the call has it). */
    suspend fun tierSaved() {
        tierSave?.join()
    }

    fun chooseLevel(level: PracticeLevel) {
        prefs.level = level
        state.update { it.copy(level = level) }
    }

    fun show(view: PrepView) = state.update { it.copy(view = view) }

    // ---- Get ready --------------------------------------------------------------------------------------------------

    /** Get ready (with the tier chosen, when the plan's tiers show); already building: its progress shows. */
    fun prepare() {
        scope.launch {
            step(GO) {
                val p = ensure()
                try {
                    data.prepare(p.id, state.value.tier?.wire)
                } catch (e: ApiException) {
                    if (PrepRules.refusalOf(e)?.code != "prep_building") throw e
                }
                state.update { it.copy(buildAskedMs = clock()) }
                keep(data.prep(p.id))
                quickLinesForNewResult()
                show(PrepView.Result)
            }
        }
    }

    /** "Something wrong? Tell me": true once it was taken (Get ready writes again). */
    suspend fun correct(text: String): Boolean {
        val words = text.trim()
        if (words.isEmpty()) return false
        return step(RESULT) {
            val p = ensure()
            data.correct(p.id, words)
            state.update { it.copy(buildAskedMs = clock()) }
            keep(data.prep(p.id))
            quickLinesForNewResult()
            true
        } == true
    }

    /** Prepared answer [n] in the person's own words. */
    suspend fun ownAnswer(n: Int, text: String): Boolean {
        val words = text.trim()
        if (words.isEmpty()) return false
        return step(RESULT) {
            val p = ensure()
            data.answer(p.id, n, words)
            keep(data.prep(p.id))
            quickLinesForNewResult()
            true
        } == true
    }

    /** The quick questions answered ("Update my prep"): sent as one fix. */
    suspend fun answerQuick(answers: List<Pair<String, String>>): Boolean {
        val text = answers.filter { it.second.isNotBlank() }.joinToString("\n\n") { (q, a) -> "$q\n${a.trim()}" }
        return correct(text)
    }

    /**
     * Start with no call recording: the prep waits for the call on this phone (now, or at the time picked). The
     * server arms it at once when that is now; a later time waits on the phone until 10 minutes after it.
     */
    fun armForCall() {
        val whose = AssistHub.whose
        scope.launch {
            step(RESULT) {
                tierSaved()
                val p = ensure()
                val now = clock()
                val page = state.value
                val at = if (page.later) page.atMs ?: now else now
                data.patch(
                    p.id,
                    fields(
                        "scheduled_at" to JsonPrimitive(Instant.ofEpochMilli(at).toString()),
                        "status" to JsonPrimitive("scheduled")
                    )
                )
                    ?.let { keep(merged(state.value.prep ?: p, it)) }
                // Its window: from 2 minutes before its time (now, when that is sooner) until 10 minutes after it. A
                // later time waits on this phone; the server arms it at once when that is now.
                if (at - now <= ARM_EARLY_MS) {
                    val until = runCatching { data.arm(p.id) }.getOrNull() ?: (at + ARM_WAIT_MS)
                    AssistHub.arm(p.id, minOf(now, at - ARM_EARLY_MS), until, whose)
                } else {
                    AssistHub.arm(p.id, at - ARM_EARLY_MS, at + ARM_WAIT_MS, whose)
                }
                state.update { it.copy(armed = true) }
            }
        }
    }

    /** Leaving the page: a note still recording is dropped (its file too); polling stops. */
    fun close() {
        cancelVoice()
        polling?.cancel()
        dropCv()
    }

    private fun fields(vararg pairs: Pair<String, JsonElement>): JsonObject = buildJsonObject { pairs.forEach { (k, v) -> put(k, v) } }

    companion object {
        const val RESULT = "result"
        const val GO = "go"
        const val MORE = "more"
        const val NAME = "name"
        const val WHO = "who"
        const val CV = "cv"
        const val CV_SAVE = "cv-save"

        /** The server arms a prep 2 minutes before its time and it waits 10 minutes after (docs/API_ASSIST.md). */
        const val ARM_EARLY_MS = 2 * 60_000L
        const val ARM_WAIT_MS = 10 * 60_000L

        /** The phone's own words for a failure that isn't a refusal. */
        fun fallback(res: Resources, e: Throwable): String = when ((e as? IllegalStateException)?.message ?: Problems.text(e, "")) {
            Problems.OFFLINE -> res.getString(R.string.v2_assist_offline)
            Problems.SERVER -> res.getString(R.string.v2_assist_server)
            Problems.SIGN_IN -> res.getString(R.string.v2_vm_sign_in_first)
            Problems.CERTIFICATE -> res.getString(R.string.v2_assist_certificate)
            else -> res.getString(R.string.ca_err_offline)
        }
    }
}
