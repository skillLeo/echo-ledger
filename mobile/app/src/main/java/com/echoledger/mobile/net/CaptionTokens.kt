package com.echoledger.mobile.net

import com.echoledger.mobile.data.OpenSessionRequest
import com.echoledger.mobile.data.SttTokenResponse
import java.io.IOException
import kotlinx.coroutines.delay

/**
 * Gets a live-caption token for a running recording (A5.1). A v1.1 server hands out caption tokens only for an open
 * session of the recording, so that session is opened first; a v1 server gets the old token request. Captions never
 * stop the recording: every refusal comes back as a message for the caption bubble. A server that queues new live
 * sessions (429 `streaming_busy`) is asked again after its Retry-After, while the bubble says "Connecting…"; [wait]
 * is the pause (a test's clock).
 */
class CaptionTokens(private val api: ApiClient, private val wait: suspend (Long) -> Unit = { delay(it) }) {
    sealed interface Outcome {
        /** The server session of the recording (when one was opened), to finish on Keep or delete on Discard. */
        val sessionId: String?

        data class Token(val token: SttTokenResponse, override val sessionId: String?) : Outcome

        data class Refused(val message: String, override val sessionId: String?) : Outcome
    }

    /**
     * [existingSession] is a session already opened for this recording; [onBusy] runs each time the server asks to
     * wait (the caller shows [CONNECTING]); [onClientGone] runs when the server no longer knows the selected client (the
     * caller clears it in the settings) before the request is repeated without it.
     */
    suspend fun fetch(
        serverIsV1_1: Boolean,
        open: OpenSessionRequest,
        channels: List<String>,
        existingSession: String?,
        onBusy: () -> Unit = {},
        onClientGone: suspend () -> Unit
    ): Outcome {
        var clientId = open.clientId
        var sessionId = existingSession
        var retried = false
        var busy = 0
        while (true) {
            try {
                if (sessionId == null && serverIsV1_1) sessionId = api.openSession(open.copy(clientId = clientId)).session.id
                return Outcome.Token(api.sttToken("live_captions", channels, clientId, sessionId, open.language), sessionId)
            } catch (e: ApiException) {
                when {
                    e.code == "budget_exceeded" -> return Outcome.Refused(BUDGET, sessionId)

                    e.code == "session_not_recording" -> return Outcome.Refused(SESSION_ENDED, sessionId)

                    // The server's queue of new live sessions: nothing was started, so wait as it says and ask again.
                    e.code == "streaming_busy" && busy < BUSY_TRIES -> {
                        busy++
                        onBusy()
                        wait(busyWaitMs(e.retryAfterSeconds))
                    }

                    e.code == "client_not_found" && !retried -> {
                        onClientGone()
                        clientId = null
                        retried = true
                    }

                    // The server was upgraded since the last config: open the session now and ask again once.
                    e.code == "session_required" && sessionId == null && !retried -> {
                        sessionId = api.openSession(open.copy(clientId = clientId)).session.id
                        retried = true
                    }

                    else -> return Outcome.Refused(UNAVAILABLE, sessionId)
                }
            } catch (e: NotPairedException) {
                return Outcome.Refused(UNAVAILABLE, sessionId)
            } catch (e: IOException) {
                return Outcome.Refused(UNAVAILABLE, sessionId)
            }
        }
    }

    companion object {
        const val BUDGET = "Monthly limit reached — raise it in Settings"
        const val SESSION_ENDED = "Live captions stopped. Recording continues."
        const val UNAVAILABLE = "Live captions are unavailable right now. Recording continues."

        /** While the server queues new live sessions: calm, never an error. */
        const val CONNECTING = "Connecting…"

        /** How often a queued start is asked again before captions say they are unavailable. */
        const val BUSY_TRIES = 5

        /** The wait the server asked for (its Retry-After, 2 s without one), between 1 s and a minute. */
        fun busyWaitMs(retryAfterSeconds: Long?): Long = (retryAfterSeconds ?: 2L).coerceIn(1L, 60L) * 1_000L
    }
}
