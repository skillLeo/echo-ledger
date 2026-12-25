package com.echoledger.mobile.madad.people

import android.content.Context
import android.net.Uri
import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.net.ApiException
import com.echoledger.mobile.net.NotPairedException
import com.echoledger.mobile.share.FileImport
import com.echoledger.mobile.ui.ClientFiles
import java.io.ByteArrayOutputStream
import java.io.IOException
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext

/** Where "Teach Madad" reads and what its buttons do, for the file with this id. */
interface TeachSource {
    /** This account has the checks of a call, so a sentence can be tried. */
    val tries: Boolean

    /** What the file was taught from. Null: the server has no such list for this account, and then takes no pasted text. */
    suspend fun sources(id: String): SourcesAnswer?

    suspend fun addText(id: String, text: String)

    /** Sends one file that our user picked on the phone. */
    suspend fun addFile(id: String, file: Uri)

    /** Null: nothing is said about earlier calls (a server that does not know them yet, or somebody else's file). */
    suspend fun oldCalls(id: String): OldCalls?

    /** The yes to [offer], as it stood on the button. */
    suspend fun readOldCalls(id: String, offer: OldPrice): OldCalls

    /** What is read stays. */
    suspend fun stopOldCalls(id: String): OldCalls

    /** Which [voice] of [asked] is our user's, for the sum that stood on it; null: not sure, which costs nothing. */
    suspend fun myVoice(id: String, asked: WhichVoice, voice: String?): OldCalls

    /** What Madad would show in a call if the other side said [words]. */
    suspend fun trySentence(id: String, words: String): Tried
}

/** The server. Every answer is asked for new and kept nowhere. */
class ServerTeach(private val context: Context, override val tries: Boolean, private val api: suspend () -> ApiClient?) : TeachSource {
    override suspend fun sources(id: String): SourcesAnswer? = part { client().sources(id) }

    override suspend fun addText(id: String, text: String) = client().addSourceText(id, text)

    override suspend fun addFile(id: String, file: Uri) {
        val picked = withContext(Dispatchers.IO) { FileImport.describe(context, file) }
        val mime = ClientFiles.mime(picked.mime, picked.name)
        if (mime !in FILE_KINDS) throw FileRefused(picked.name, WhyNot.WrongFile)
        if ((picked.size ?: 0L) > LARGEST_FILE) throw FileRefused(picked.name, WhyNot.LargeFile)
        val bytes = read(file) ?: throw FileRefused(picked.name, WhyNot.ShutFile)
        if (bytes.size > LARGEST_FILE) throw FileRefused(picked.name, WhyNot.LargeFile)
        try {
            client().uploadClientFile(id, picked.name, mime, bytes)
        } catch (e: IOException) {
            // The server looks into the file: one that is not what its name says is no such file either.
            throw FileRefused(picked.name, if ((e as? ApiException)?.status == 422) WhyNot.WrongFile else WhyNot.of(e))
        }
    }

    /** Null when the app that holds the file does not give it. One byte more than fits says that it is too large. */
    private suspend fun read(file: Uri): ByteArray? = withContext(Dispatchers.IO) {
        try {
            context.contentResolver.openInputStream(file)?.use { from ->
                val into = ByteArrayOutputStream()
                val piece = ByteArray(PIECE)
                while (into.size() <= LARGEST_FILE) {
                    val n = from.read(piece)
                    if (n < 0) break
                    into.write(piece, 0, n)
                }
                into.toByteArray()
            }
        } catch (_: IOException) {
            null
        } catch (_: SecurityException) {
            null
        }
    }

    override suspend fun oldCalls(id: String): OldCalls? = part { client().oldCalls(id) }

    override suspend fun readOldCalls(id: String, offer: OldPrice): OldCalls = client().readOldCalls(id, offer.calls, offer.usd)

    override suspend fun stopOldCalls(id: String): OldCalls = client().stopOldCalls(id)

    override suspend fun myVoice(id: String, asked: WhichVoice, voice: String?): OldCalls =
        client().myVoice(id, asked.recordingId, voice, if (voice == null) 0.0 else asked.usd)

    override suspend fun trySentence(id: String, words: String): Tried = client().trySentence(id, words)

    /** A part that this account or this server does not have is no failure of the page. */
    private suspend fun <T> part(ask: suspend () -> T): T? = try {
        ask()
    } catch (e: ApiException) {
        if (e.status == 404) null else throw e
    }

    private suspend fun client() = api() ?: throw NotPairedException()

    companion object {
        /** The flag of a call's checks, which "Try" needs. */
        const val CHECKS = "md_check"

        /** What a file of a project can be, on the server too. */
        val FILE_KINDS = listOf(
            "application/pdf",
            "application/vnd.openxmlformats-officedocument.wordprocessingml.document",
            "text/plain",
            "text/markdown"
        )

        private const val LARGEST_FILE = 20 * 1024 * 1024
        private const val PIECE = 64 * 1024
    }
}
