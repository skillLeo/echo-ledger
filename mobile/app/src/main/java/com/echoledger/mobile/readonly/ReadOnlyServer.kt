package com.echoledger.mobile.readonly

import com.echoledger.mobile.net.ApiException
import com.echoledger.mobile.net.NotPairedException
import java.io.IOException
import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable

/**
 * `POST /api/sessions` for a call that keeps nothing (docs/API.md). This is the whole request: nothing about the call, not
 * its app, its people, its language or its time. [clientRef] is made for one start; sent once more after an answer that
 * never came, it opens no second call.
 */
@Serializable
data class OpenReadOnlyRequest(@SerialName("client_ref") val clientRef: String, val keep: String = NOTHING) {
    companion object {
        const val NOTHING = "nothing"
    }
}

/** The answer, as far as it is needed. */
@Serializable
data class ReadOnlyOpened(val session: Session) {
    @Serializable
    data class Session(val id: String, val keep: String? = null)

    /** Whether the server says itself that it keeps nothing. One that does not know the word opens a normal recording. */
    val keepsNothing: Boolean get() = session.keep == OpenReadOnlyRequest.NOTHING
}

/** What a refusal of the server says to the person (the computer's read_only/server.rs). */
object ReadOnlyServer {
    /** Why it did not start. */
    fun why(e: IOException): ReadOnly.Why = when {
        e is NotPairedException -> ReadOnly.Why.REFUSED

        e !is ApiException -> ReadOnly.Why.NO_CONNECTION

        e.code == "session_active" -> ReadOnly.Why.ASSISTANT_ON

        e.code in OFF || e.status == 403 -> ReadOnly.Why.TURNED_OFF

        // A server that does not know `keep` wants to hear what app the call is in, and is not told.
        e.status == 422 -> ReadOnly.Why.SERVER_TOO_OLD

        else -> ReadOnly.Why.REFUSED
    }

    private val OFF = setOf("turned_off", "feature_not_in_plan", "not_allowed")
}
