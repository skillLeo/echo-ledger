package com.echoledger.mobile.ui.v2.assistant

import android.content.Context
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Build
import com.echoledger.mobile.core.Problems
import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.share.FileImport
import com.echoledger.mobile.share.ShareIntentParser
import java.io.File
import java.util.UUID
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.buildJsonObject

/**
 * Get ready on the server (docs/API_ASSIST.md, "Get ready"), as the Assistant page uses it: the person's preps, one
 * prep, its bubbles, Get ready itself, its fixes and the saved CVs. A refusal comes as the server's
 * [com.echoledger.mobile.net.ApiException] (its code and numbers, worded by [PrepRules]).
 */
interface GetReady {
    suspend fun preps(status: String?): List<Prep>

    suspend fun prep(id: String): Prep

    suspend fun create(fields: JsonObject): Prep

    /** Only [fields] change (`my_name`, `use_project`, `meeting_type`, the brief's fields…); the prep as it is now. */
    suspend fun patch(id: String, fields: JsonObject): Prep?

    /** Armed for the next call; when it stops waiting (epoch ms), or null when the server didn't say. */
    suspend fun arm(id: String): Long?

    suspend fun addText(id: String, section: String, text: String): PrepItem?

    suspend fun addFile(id: String, section: String, file: Attachment): PrepItem?

    suspend fun addVoice(id: String, section: String, audio: File): PrepItem?

    suspend fun addSaved(id: String, section: String, libraryFileId: String): PrepItem?

    suspend fun changeItem(id: String, item: String, text: String? = null, section: String? = null): PrepItem?

    suspend fun deleteItem(id: String, item: String)

    /** The prep goes (its notes, files and voice notes); the person's project files and saved CVs stay. */
    suspend fun delete(id: String)

    /** Spoken words for a field (`voice-words`): nothing is added to the prep or kept; empty when nothing was heard. */
    suspend fun voiceWords(id: String, audio: File): String

    suspend fun prepare(id: String, tier: String?)

    suspend fun correct(id: String, text: String)

    suspend fun answer(id: String, n: Int, text: String)

    suspend fun library(): List<LibraryFile>

    /** Saves [file] as a CV for next time (`POST /api/assist/library`); null when the answer can't be read. */
    suspend fun saveCv(file: Attachment): LibraryFile?

    suspend fun plan(): AssistantPlan
}

/** [GetReady] on this phone's API client; no client (signed out) fails with the app's sign-in words. */
class ApiGetReady(private val client: suspend () -> ApiClient?) : GetReady {
    private suspend fun api(): ApiClient = client() ?: throw IllegalStateException(Problems.SIGN_IN)

    override suspend fun preps(status: String?): List<Prep> = Prep.listFrom(api().assistPreps(status))

    override suspend fun prep(id: String): Prep = Prep.of(api().assistPrep(id)) ?: throw IllegalStateException(Problems.SERVER)

    override suspend fun create(fields: JsonObject): Prep {
        val api = api()
        val made = Prep.of(api.assistPrepCreate(fields)) ?: throw IllegalStateException(Problems.SERVER)
        // The single read has its limits and bubbles; the answer to a create may not.
        return runCatching { prep(made.id) }.getOrDefault(made)
    }

    override suspend fun patch(id: String, fields: JsonObject): Prep? = Prep.of(api().assistPrepPatch(id, fields))

    override suspend fun arm(id: String): Long? {
        val answer = api().assistPrepArm(id).unwrapped()
        return PrepRules.epochOf(answer?.text("armed_until"))
    }

    override suspend fun addText(id: String, section: String, text: String): PrepItem? =
        PrepItem.of(api().assistPrepItemText(id, section, text))

    override suspend fun addFile(id: String, section: String, file: Attachment): PrepItem? =
        PrepItem.of(api().assistPrepItemFile(id, section, file.name, file.mime, file.file))

    override suspend fun addVoice(id: String, section: String, audio: File): PrepItem? =
        PrepItem.of(api().assistPrepItemVoice(id, section, audio, VoiceNote.MIME))

    override suspend fun addSaved(id: String, section: String, libraryFileId: String): PrepItem? =
        PrepItem.of(api().assistPrepItemSaved(id, section, libraryFileId))

    override suspend fun changeItem(id: String, item: String, text: String?, section: String?): PrepItem? = PrepItem.of(
        api().assistPrepItemPatch(
            id,
            item,
            buildJsonObject {
                text?.let { put("text", JsonPrimitive(it)) }
                section?.let { put("section", JsonPrimitive(it)) }
            }
        )
    )

    override suspend fun deleteItem(id: String, item: String) = api().assistPrepItemDelete(id, item)

    override suspend fun delete(id: String) = api().assistPrepDelete(id)

    override suspend fun voiceWords(id: String, audio: File): String =
        api().assistPrepVoiceWords(id, audio, VoiceNote.MIME).unwrapped()?.text("text")?.trim().orEmpty()

    override suspend fun prepare(id: String, tier: String?) = api().assistPrepPrepare(id, tier)

    override suspend fun correct(id: String, text: String) = api().assistPrepCorrect(id, text)

    override suspend fun answer(id: String, n: Int, text: String) = api().assistPrepAnswer(id, n, text)

    override suspend fun library(): List<LibraryFile> = LibraryFile.listFrom(api().assistLibrary())

    override suspend fun saveCv(file: Attachment): LibraryFile? = LibraryFile.of(api().assistLibrarySave(file.name, file.mime, file.file))

    override suspend fun plan(): AssistantPlan = AssistantPlan.of(api().entitlementsJson())
}

/**
 * A file on its way into a box: a copy in this app's cache (the picker's or another app's file is never kept), its
 * name and type as the server takes them. The copy is deleted once it was sent, failed or was given up
 * ([Attachments.send]).
 */
class Attachment(val file: File, val name: String, val mime: String) {
    val bytes: Long get() = file.length()

    val photo: Boolean get() = mime.startsWith("image/")

    override fun toString(): String = "Attachment($mime, ${file.length()} bytes)"
}

/** What a box takes in and how a picked or shared file becomes an [Attachment]. */
object Attachments {
    const val DOCX = "application/vnd.openxmlformats-officedocument.wordprocessingml.document"

    /** The server's own list: PDF, Word (.docx), text, Markdown and JPEG, PNG or WebP photos. */
    val TYPES = listOf("application/pdf", DOCX, "text/plain", "text/markdown", "image/jpeg", "image/png", "image/webp")

    /** The photos the server reads: JPEG, PNG and WebP. */
    val PHOTO_TYPES = listOf("image/jpeg", "image/png", "image/webp")

    /** What the share sheet offers EchoLedger for a box (text arrives as words, not a file). */
    val SHARE_TYPES = listOf("application/pdf", DOCX) + PHOTO_TYPES

    /**
     * A picked type the server reads, or null: a Word or text file by its name when the provider says only "a file". A
     * photo of another kind (HEIC, GIF…) is refused whatever its name says.
     */
    fun typeOf(mime: String?, name: String): String? {
        val bare = mime?.let(ShareIntentParser::bareType)
        if (bare in TYPES) return bare
        if (bare == "image/jpg") return "image/jpeg"
        if (bare != null && bare.startsWith("image/")) return null
        return when (name.substringAfterLast('.', "").lowercase()) {
            "pdf" -> "application/pdf"
            "docx" -> DOCX
            "txt" -> "text/plain"
            "md", "markdown" -> "text/markdown"
            "jpg", "jpeg" -> "image/jpeg"
            "png" -> "image/png"
            "webp" -> "image/webp"
            else -> null
        }
    }

    /** The cache folder the copies wait in (emptied of anything left behind when the page opens). */
    fun dir(context: Context) = File(context.cacheDir, "prep-files")

    /** The photos the camera takes for a box (the shared FileProvider's `camera/` folder). */
    fun cameraFile(context: Context): File =
        File(File(context.cacheDir, "camera").apply { mkdirs() }, "prep-photo-${UUID.randomUUID()}.jpg")

    /**
     * This app's own content authorities: every provider in its manifest (the exports, hand-off and library ones).
     * Anything starting with its package name counts as its own as well ([own]).
     */
    fun ownAuthorities(context: Context): Set<String> {
        val pm = context.packageManager
        val info = runCatching {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
                pm.getPackageInfo(context.packageName, PackageManager.PackageInfoFlags.of(PackageManager.GET_PROVIDERS.toLong()))
            } else {
                @Suppress("DEPRECATION")
                pm.getPackageInfo(context.packageName, PackageManager.GET_PROVIDERS)
            }
        }.getOrNull()
        return info?.providers.orEmpty()
            .flatMap { it.authority.orEmpty().split(';') }
            .map { it.trim().lowercase() }
            .filter { it.isNotEmpty() }
            .toSet()
    }

    /**
     * [uri] is one of this app's own files: a file:// path, or content from one of its own providers (its authority
     * starts with the package name or is in the manifest's list; a user-qualified `10@authority` too). Read with this
     * app's own permission, such a file could be one it never meant to give out, so it is never read for a prep: another
     * app sharing it must not get this app to upload its own private files (a confused deputy).
     */
    fun own(uri: Uri, packageName: String, authorities: Set<String>): Boolean {
        if (uri.scheme != "content") return true
        val authority = uri.authority?.substringAfterLast('@')?.trim()?.lowercase()
        if (authority.isNullOrEmpty()) return true
        return authority.startsWith(packageName.lowercase()) || authority in authorities
    }

    fun own(context: Context, uri: Uri): Boolean = own(uri, context.packageName, ownAuthorities(context))

    /**
     * Copies a picked or shared content:// file into this app's cache, at most [maxBytes] (the plan's size, when the
     * server gave one): null when it can't be read or its type is not one the server reads; [TooLarge] when over.
     */
    fun copy(context: Context, uri: Uri, maxBytes: Long?): Copy {
        // Only another app's content:// files: never a file:// path or one of this app's own providers ([own]).
        if (own(context, uri)) return Copy.Unreadable
        val picked = FileImport.describe(context, uri)
        val mime = typeOf(picked.mime, picked.name) ?: return Copy.WrongType
        if (maxBytes != null && picked.size != null && picked.size > maxBytes) return Copy.TooLarge
        val dir = dir(context).apply { mkdirs() }
        val out = File(dir, "prep-${UUID.randomUUID()}")
        return try {
            val written = context.contentResolver.openInputStream(uri)?.use { input ->
                out.outputStream().use { output -> copyAtMost(input, output, maxBytes) }
            } ?: return Copy.Unreadable.also { out.delete() }
            when {
                written < 0 -> {
                    out.delete()
                    Copy.TooLarge
                }

                // A photo is what its first bytes say: a JPEG, a PNG or a WebP, else it is refused here.
                mime.startsWith("image/") && photoType(out) != mime -> {
                    out.delete()
                    Copy.WrongType
                }

                else -> Copy.Ready(Attachment(out, picked.name.take(200), mime))
            }
        } catch (_: Exception) {
            out.delete()
            Copy.Unreadable
        }
    }

    /** A photo's type by its first bytes: JPEG, PNG or WebP; null for anything else. */
    fun photoType(head: ByteArray): String? {
        fun at(i: Int) = head.getOrNull(i)?.toInt()?.and(0xFF)
        fun ascii(from: Int, text: String) = text.indices.all { at(from + it) == text[it].code }
        return when {
            at(0) == 0xFF && at(1) == 0xD8 && at(2) == 0xFF -> "image/jpeg"
            at(0) == 0x89 && ascii(1, "PNG") && at(4) == 0x0D && at(5) == 0x0A && at(6) == 0x1A && at(7) == 0x0A -> "image/png"
            ascii(0, "RIFF") && ascii(8, "WEBP") -> "image/webp"
            else -> null
        }
    }

    private fun photoType(file: File): String? = runCatching {
        file.inputStream().use { input ->
            val head = ByteArray(12)
            var n = 0
            while (n < head.size) {
                val read = input.read(head, n, head.size - n)
                if (read < 0) break
                n += read
            }
            photoType(head.copyOf(n))
        }
    }.getOrNull()

    /** Copies at most [maxBytes]; -1 when there was more. */
    internal fun copyAtMost(input: java.io.InputStream, output: java.io.OutputStream, maxBytes: Long?): Long {
        val buffer = ByteArray(64 * 1024)
        var total = 0L
        while (true) {
            val n = input.read(buffer)
            if (n < 0) return total
            total += n
            if (maxBytes != null && total > maxBytes) return -1
            output.write(buffer, 0, n)
        }
    }

    /** Sends [attachment] with [upload] and deletes its copy afterwards, whatever happened. */
    suspend fun <T> send(attachment: Attachment, upload: suspend (Attachment) -> T): T = try {
        upload(attachment)
    } finally {
        attachment.file.delete()
    }

    /** Copies left behind by a page that closed mid-send. */
    fun sweep(context: Context) {
        dir(context).listFiles()?.forEach { it.delete() }
        File(context.cacheDir, "camera").listFiles { f -> f.name.startsWith("prep-photo-") }?.forEach { it.delete() }
    }

    /** A copy, or why there is none. */
    sealed interface Copy {
        data class Ready(val attachment: Attachment) : Copy

        data object WrongType : Copy

        data object TooLarge : Copy

        data object Unreadable : Copy
    }
}
