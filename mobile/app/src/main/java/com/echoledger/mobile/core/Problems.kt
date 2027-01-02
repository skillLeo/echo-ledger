package com.echoledger.mobile.core

import com.echoledger.mobile.data.SoundKept
import com.echoledger.mobile.net.ApiException
import com.echoledger.mobile.net.EMPTY_ANSWER
import com.echoledger.mobile.net.HTTPS_ONLY
import com.echoledger.mobile.net.NotPairedException
import com.echoledger.mobile.net.UNREADABLE_ANSWER
import java.io.IOException

/**
 * What went wrong, in words for people (since v1.8.1, bug P-024): one mapper from a failure to a sentence. A
 * connection's own text ("Unable to resolve host …"), an exception's name or a bare HTTP status never reaches the
 * screen; they stay in Copy diagnostics. The server's own message is used when it is written for people (and names no
 * engine or vendor).
 */
object Problems {
    const val OFFLINE = "Can't reach the server. Check the connection and try again."
    const val SERVER = "The server had a problem. Try again in a minute."
    const val SIGN_IN = "Sign in on this phone first."
    const val CERTIFICATE = "The server's certificate is not the one this phone expects. Check the server address."

    /** `409 project_archived` (since 2.0.0-ai, UX-09): a project made in or moved into an archived one. */
    const val PROJECT_ARCHIVED = "That project is archived. Unarchive it first."

    /** `403 not_allowed` on a project's change (a viewer). */
    const val PROJECT_NOT_ALLOWED = "Your role in this workspace can't change projects."

    /** `404 client_not_found` on a project's change: it was deleted, or another person made it. */
    const val PROJECT_NOT_FOUND = "This project is gone, or only the person who made it can change it."

    /** The server's own sentence while the AI answers nothing for now (`403 turned_off`, a brief's or a note's error). */
    const val AI_PAUSED = "AI is paused for now. Your recordings and transcripts are safe: try again later."

    /** The same for a transcript's views. */
    const val VIEWS_PAUSED = "Views are paused for now. Your recording and transcript are safe: try again later."

    /** A sound is kept and the server gives no address to it: a film somebody imported, sent to this person. */
    const val ONLY_WORDS_SENT = "Only the transcript of this recording was sent to you, not its audio."
    const val AUDIO_IN_TRASH = "Audio is in the Trash. The transcript stays."
    const val AUDIO_GONE = "This audio was deleted for good. The transcript stays."
    const val AUDIO_NOT_THERE = "Audio is not available (still uploading, deleted, or retention expired)."
    const val NO_AUDIO = "No audio in this recording"

    /** `404` on a recording: it was deleted, or the person who sent it has taken it back. */
    const val RECORDING_GONE = "This recording is no longer available."

    /** Why there is no address to play a recording from, save its audio or send it on, by where its sound is; [own]: the person's. */
    fun noSound(sound: SoundKept, own: Boolean = false): String = when (sound) {
        SoundKept.Stored -> ONLY_WORDS_SENT
        SoundKept.Trash -> AUDIO_IN_TRASH
        SoundKept.Gone -> AUDIO_GONE
        SoundKept.None -> AUDIO_NOT_THERE
        SoundKept.NoFile -> if (own) NO_AUDIO else AUDIO_NOT_THERE
    }

    /** Why a recording's details did not come. */
    fun recording(e: Throwable?): String = if ((e as? ApiException)?.status == 404) RECORDING_GONE else text(e, SERVER)

    /**
     * The codes of an edited line that nothing was saved of, since 2.0.0-dk: it says something else by now (`409
     * line_changed`), or the recording has another version (`409 transcript_replaced`). The page shows what is there now.
     */
    val NEWER_TEXT = setOf("line_changed", "transcript_replaced")

    /** The sentence for [e]; [fallback] says what did not work ("The link could not be made.") when nothing better is known. */
    fun text(e: Throwable?, fallback: String): String = when (e) {
        null -> fallback

        is NotPairedException -> SIGN_IN

        is ApiException -> when {
            e.status >= 500 -> SERVER
            else -> VendorNames.plain(e.message?.takeUnless(::technical), fallback)
        }

        // A certificate the phone does not accept: never "can't reach", which would send people looking at the network.
        // Any other failure of the secure connection (reset, cut, timed out) is the connection's.
        is javax.net.ssl.SSLPeerUnverifiedException -> CERTIFICATE

        is javax.net.ssl.SSLHandshakeException -> if (causedByCertificate(e)) CERTIFICATE else OFFLINE

        // The client's own sentences for an empty or unreadable answer are for people already.
        is IOException -> e.message?.takeIf { it == EMPTY_ANSWER || it == UNREADABLE_ANSWER } ?: OFFLINE

        is IllegalStateException -> e.message?.takeIf { it == SIGN_IN } ?: fallback

        // The client's own check of a typed address; any other argument error is a library's words.
        is IllegalArgumentException -> e.message?.takeIf { it == HTTPS_ONLY } ?: fallback

        else -> fallback
    }

    /**
     * The sentence for a refused change of a project (archive, unarchive; UX-09) by the server's code: archived, a
     * viewer's role, or a project that is gone or someone else's; otherwise [text].
     */
    fun project(e: Throwable?, fallback: String): String = when ((e as? ApiException)?.code) {
        "project_archived" -> PROJECT_ARCHIVED
        "not_allowed" -> PROJECT_NOT_ALLOWED
        "client_not_found" -> PROJECT_NOT_FOUND
        else -> text(e, fallback)
    }

    /**
     * Whether [e] is the connection's own failure (no network, the server not reached, a connection cut): never a server
     * that answered (an error status, not signed in) or an answer that couldn't be read.
     */
    fun isOffline(e: Throwable?): Boolean = e != null && text(e, "") == OFFLINE

    /**
     * Whether what was asked may have been done all the same, although [e] is all that came back: the server was reached, and
     * only its answer did not come, or something in front of it gave up waiting (5xx). Its own no (4xx) is one, and where no
     * connection was made nothing was asked.
     */
    fun mayBeDone(e: Throwable?): Boolean = when (e) {
        is ApiException -> e.status >= 500

        is NotPairedException, is java.net.UnknownHostException, is java.net.ConnectException, is java.net.NoRouteToHostException,
        is javax.net.ssl.SSLHandshakeException, is javax.net.ssl.SSLPeerUnverifiedException -> false

        else -> e is IOException
    }

    private fun causedByCertificate(e: Throwable): Boolean =
        generateSequence(e.cause) { it.cause }.take(8).any { it is java.security.cert.CertificateException }

    /** A server answer without words for people: "Request failed (404)", or an exception's text passed through. */
    private fun technical(message: String): Boolean = message.startsWith("Request failed (") ||
        Regex("""\b[a-z]+(\.[a-z]+)+\.[A-Z]\w*(Exception|Error)\b""").containsMatchIn(message)
}
