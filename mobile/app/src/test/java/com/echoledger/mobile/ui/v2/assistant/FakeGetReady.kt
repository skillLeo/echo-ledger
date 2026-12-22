package com.echoledger.mobile.ui.v2.assistant

import com.echoledger.mobile.net.ApiException
import java.io.File
import java.util.concurrent.CopyOnWriteArrayList
import kotlinx.coroutines.CompletableDeferred
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.jsonObject

/**
 * Get ready as the tests' server: one person's preps in memory, every call recorded (no words in the log), the files
 * it was sent checked for existing at that moment. [refuse] makes the next call of that name fail with the server's
 * refusal.
 */
class FakeGetReady(
    var limits: PrepLimits? =
        PrepLimits(
            files = 3,
            voiceNotes = 2,
            voiceSeconds = 180,
            fileMb = 20,
            tiers = listOf("light", "standard"),
            defaultTier = "standard"
        ),
    var plan: AssistantPlan = AssistantPlan(planKey = "pro", prepLimits = limits, tiers = listOf("light", "standard"))
) : GetReady {
    val calls = CopyOnWriteArrayList<String>()
    val preps = linkedMapOf<String, Prep>()
    val upcoming = mutableListOf<Prep>()
    val refuse = mutableMapOf<String, Throwable>()

    /** Files as they were when sent: existed then (and their names). */
    val sentFiles = CopyOnWriteArrayList<Pair<String, Boolean>>()

    /** Holds the next upload until completed (a send under way). */
    var hold: CompletableDeferred<Unit>? = null
    private var n = 0

    private fun check(name: String) {
        calls += name
        refuse.remove(name)?.let { throw it }
    }

    private fun item(section: String, kind: String, text: String? = null, name: String? = null, mime: String? = null) =
        PrepItem("i${++n}", section, kind, name = name, mime = mime, text = text, position = n.toLong())

    private fun keepItem(id: String, item: PrepItem): PrepItem {
        val p = preps.getValue(id)
        preps[id] = p.copy(items = p.items.filter { it.id != item.id } + item)
        return item
    }

    override suspend fun preps(status: String?): List<Prep> {
        check("preps $status")
        // Every prep (null), or the scheduled ones.
        return when (status) {
            null -> upcoming.toList()
            "scheduled" -> upcoming.filter { it.status == "scheduled" }
            else -> emptyList()
        }
    }

    override suspend fun prep(id: String): Prep {
        check("prep $id")
        return preps[id] ?: throw ApiException(404, "Not found", code = "not_found")
    }

    override suspend fun create(fields: JsonObject): Prep {
        check("create ${fields["meeting_type"]}")
        val p = Prep("p${preps.size + 1}", meetingType = fields["meeting_type"].toString().trim('"'), limits = limits)
        preps[p.id] = p
        return p
    }

    override suspend fun patch(id: String, fields: JsonObject): Prep? {
        check("patch $id ${fields.keys.sorted().joinToString(",")}")
        val p = preps.getValue(id)
        val status = fields["status"]?.toString()?.trim('"')
        val next = p.copy(
            status = status ?: p.status,
            myName = fields["my_name"]?.toString()?.trim('"') ?: p.myName,
            scheduledAt = fields["scheduled_at"]?.toString()?.trim('"') ?: p.scheduledAt,
            mode = fields["mode"]?.toString()?.trim('"') ?: p.mode
        )
        preps[id] = next
        // A PATCH answers without the bubbles' words.
        return next.copy(items = next.items.map { it.copy(text = null) })
    }

    var armedUntil: Long? = 1_000_000L

    override suspend fun arm(id: String): Long? {
        check("arm $id")
        preps[id] = preps.getValue(id).copy(status = "armed")
        return armedUntil
    }

    override suspend fun addText(id: String, section: String, text: String): PrepItem? {
        check("text $id $section")
        return keepItem(id, item(section, "text", text))
    }

    override suspend fun addFile(id: String, section: String, file: Attachment): PrepItem? {
        sentFiles += file.name to file.file.exists()
        hold?.await()
        check("file $id $section ${file.mime}")
        return keepItem(id, item(section, "file", name = file.name, mime = file.mime))
    }

    override suspend fun addVoice(id: String, section: String, audio: File): PrepItem? {
        sentFiles += audio.name to audio.exists()
        hold?.await()
        check("voice $id $section")
        return keepItem(id, item(section, "voice", text = "spoken words"))
    }

    override suspend fun addSaved(id: String, section: String, libraryFileId: String): PrepItem? {
        check("saved $id $section $libraryFileId")
        return keepItem(id, item(section, "saved_cv", name = "cv.pdf"))
    }

    override suspend fun changeItem(id: String, item: String, text: String?, section: String?): PrepItem? {
        check("change $id $item")
        val old = preps.getValue(id).items.first { it.id == item }
        return keepItem(id, old.copy(text = text ?: old.text, section = section ?: old.section, edited = text != null || old.edited))
    }

    override suspend fun deleteItem(id: String, item: String) {
        check("delete $id $item")
        val p = preps.getValue(id)
        preps[id] = p.copy(items = p.items.filter { it.id != item })
    }

    override suspend fun delete(id: String) {
        check("delete $id")
        preps.remove(id)
        upcoming.removeAll { it.id == id }
    }

    /** What the server hears in a spoken answer. */
    var heard = "Two weeks"

    override suspend fun voiceWords(id: String, audio: File): String {
        sentFiles += audio.name to audio.exists()
        hold?.await()
        check("words $id")
        return heard
    }

    /** What Get ready leaves: building first, then [built] on the next read. */
    var built: PrepBuild = PrepBuild(status = "ready", result = PrepResult(summary = "You are ready."), correctionsLeft = 5)

    override suspend fun prepare(id: String, tier: String?) {
        check("prepare $id $tier")
        preps[id] = preps.getValue(id).copy(build = PrepBuild(status = "building", tier = tier))
        pending = id
    }

    private var pending: String? = null

    /** Get ready finished on the server. */
    fun finishBuild() {
        pending?.let { id -> preps[id] = preps.getValue(id).copy(build = built) }
        pending = null
    }

    override suspend fun correct(id: String, text: String) {
        check("correct $id")
    }

    override suspend fun answer(id: String, n: Int, text: String) {
        check("answer $id $n")
    }

    /** The saved CVs ("My documents"). */
    val saved = CopyOnWriteArrayList(listOf(LibraryFile("cv1", "Ayesha CV.pdf", "ready")))

    override suspend fun library(): List<LibraryFile> {
        check("library")
        return saved.toList()
    }

    override suspend fun saveCv(file: Attachment): LibraryFile? {
        check("saveCv")
        sentFiles += file.name to file.file.exists()
        return LibraryFile("cv${saved.size + 1}", file.name, "extracting").also { saved += it }
    }

    override suspend fun plan(): AssistantPlan {
        check("plan")
        return plan
    }

    companion object {
        /** The server's flat refusal body. */
        fun refusal(status: Int, body: String): ApiException {
            val o = Json.parseToJsonElement(body).jsonObject
            return ApiException(status, "Refused", code = o["code"]?.toString()?.trim('"'), body = o)
        }
    }
}

/** The phone's recorder in tests: writes a few bytes, or fails to start. */
class FakeRecorder(var startFails: Boolean = false, var level: Int = 16_000) : VoiceNote.Recorder {
    var file: File? = null
    var onFull: (() -> Unit)? = null
    var released = 0

    override fun start(file: File, maxMs: Int?, onFull: () -> Unit) {
        if (startFails) error("no microphone")
        this.file = file
        this.onFull = onFull
        file.writeBytes(ByteArray(2048) { 1 })
    }

    override fun stop(): Boolean = file?.exists() == true

    override fun release() {
        released++
    }

    override fun amplitude(): Int = level
}
