package com.echoledger.mobile.net

import com.echoledger.mobile.R
import com.echoledger.mobile.data.OpenSessionRequest
import com.echoledger.mobile.data.SttTokenResponse
import java.io.IOException
import kotlinx.coroutines.delay

/**
 * Gets a live-caption token for a running recording (A5.1). A v1.1 server hands out caption tokens only for an open
 * session of the recording, so that session is opened first; a v1 server gets the old token request. Captions never
 * stop the recording: every refusal comes back as a reason for the caption bubble ([Why]). A server that queues new live
 * sessions (429 `streaming_busy`) is asked again after its wait ([SttCapacity.queueWaitMs], spread by up to
 * [SttCapacity.QUEUE_SPREAD_MS]), for as long as the recording runs, while the bubble says "Starting…" (CA-A9: never a
 * failure); [wait] is the pause (a test's clock). With [terms] (the recording's captions), each token comes with the
 * note its streams need to say the Call Assistant session's names at their Begin ([Outcome.Token.names]).
 */
class CaptionTokens(
    private val api: ApiClient,
    private val wait: suspend (Long) -> Unit = { delay(it) },
    private val terms: AssistTerms? = null,
    private val spread: () -> Long = { kotlin.random.Random.nextLong(SttCapacity.QUEUE_SPREAD_MS + 1) }
) {
    /**
     * Why captions are missing: the caption bubble says it in the screen's language (strings_v2_captions.xml).
     * [NOT_IN_PLAN]: the plan has no live captions outside the person's own Call Assistant session (API 2.0.0-ch).
     */
    enum class Why { BUDGET, SESSION_ENDED, UNAVAILABLE, NOT_IN_PLAN }

    sealed interface Outcome {
        /** The server session of the recording (when one was opened), to finish on Keep or delete on Discard. */
        val sessionId: String?

        data class Token(val token: SttTokenResponse, override val sessionId: String?, val names: AssistTerms.Listener? = null) : Outcome

        /** [lowestPlan]: refused for the plan, the key of the plan that has live captions, when the server names one. */
        data class Refused(val why: Why, override val sessionId: String?, val lowestPlan: String? = null) : Outcome {
            /** Refused only for now ([againMs]): asked for again after the captions' plan's wait, and not before this one. */
            var againMs: Long? = null
                internal set
        }

        /** The recording stopped, was discarded or its call ended while the server queued it: nothing more was asked. */
        data class Abandoned(override val sessionId: String?) : Outcome
    }

    /**
     * [existingSession] is a session already opened for this recording. [stillWanted] is checked before each request
     * and each wait (the recording still running); [language] is read before each request (the chip may change during
     * a wait); [onSession] gets the server session as soon as it opens, so a stop keeps it and a Discard deletes it;
     * [onUnopened] gets what went wrong when this ends with none open (a Call Assistant start waits for that session);
     * [onBusy] runs each time the server asks to wait (the caller shows "Starting…"); [fallback] asks for Soniox (CA-A9:
     * AssemblyAI refused this recording's start as busy, and its two retries); [refusedBy] names the engine that refused the
     * last stream as full, and [onFull] runs when none has room (asked again as the server says); [onClientGone] runs when the server no
     * longer knows the selected client (the caller clears it in the settings) before the request is repeated without it.
     */
    suspend fun fetch(
        serverIsV1_1: Boolean,
        open: OpenSessionRequest,
        channels: List<String>,
        existingSession: String?,
        stillWanted: () -> Boolean = { true },
        language: () -> String? = { open.language },
        onSession: (String) -> Unit = {},
        onUnopened: (IOException) -> Unit = {},
        onBusy: () -> Unit = {},
        fallback: Boolean = false,
        refusedBy: String? = null,
        onFull: () -> Unit = onBusy,
        onClientGone: suspend () -> Unit
    ): Outcome {
        var clientId = open.clientId
        var sessionId = existingSession
        var needsSession = serverIsV1_1
        var retried = false
        // Named once: each naming keeps the device away from that engine for a minute.
        var full = refusedBy
        fun refused(why: Why, e: IOException, lowestPlan: String? = null): Outcome {
            if (sessionId == null) onUnopened(e)
            return Outcome.Refused(why, sessionId, lowestPlan).also { it.againMs = againMs(e) }
        }
        suspend fun openSession(): String =
            api.openSession(open.copy(clientId = clientId, language = language())).session.id.also(onSession)
        while (true) {
            if (!stillWanted()) return Outcome.Abandoned(sessionId)
            try {
                if (sessionId == null && needsSession) sessionId = openSession()
                if (!stillWanted()) return Outcome.Abandoned(sessionId)
                // Noted before the token is asked for: whether a Call Assistant session's names may be in it (V23-32).
                val names = terms?.listen(sessionId)
                val token = api.sttToken("live_captions", channels, clientId, sessionId, language(), fallback = fallback, refused = full)
                return Outcome.Token(token, sessionId, names)
            } catch (e: ApiException) {
                when {
                    e.code == "budget_exceeded" -> return refused(Why.BUDGET, e)

                    e.code == "session_not_recording" -> return refused(Why.SESSION_ENDED, e)

                    e.code == "feature_not_in_plan" -> return refused(Why.NOT_IN_PLAN, e, lowestPlanOf(e))

                    // The server's queue of new live sessions: nothing was started, so wait as it says and ask again, for
                    // as long as the recording runs (CA-A9: never a failure).
                    // No engine with room is waited out the same way, and said in its own words.
                    e.code == "streaming_busy" || e.code == SttCapacity.ENGINES_FULL -> {
                        full = null
                        if (!stillWanted()) return Outcome.Abandoned(sessionId)
                        if (e.code == SttCapacity.ENGINES_FULL) onFull() else onBusy()
                        wait(SttCapacity.queueWaitMs(e) + spread())
                    }

                    e.code == "client_not_found" && !retried -> {
                        onClientGone()
                        clientId = null
                        retried = true
                    }

                    // The server was upgraded since the last config: open the session now and ask again once.
                    e.code == "session_required" && sessionId == null && !retried -> {
                        needsSession = true
                        retried = true
                    }

                    else -> return refused(Why.UNAVAILABLE, e)
                }
            } catch (e: IOException) {
                return refused(Why.UNAVAILABLE, e)
            }
        }
    }

    companion object {
        /**
         * What the server's silence means for the next ask, as the desktop's `open_failure`: nobody answered (the network is
         * still away after a stream was lost), or the server failed, is asked again as after a dropped stream; its limit on
         * asking names the shortest wait. Null: refused for good.
         */
        fun againMs(e: IOException): Long? = when {
            e is NotPairedException -> null
            e !is ApiException -> 0
            e.code == "provider_not_configured" -> null
            e.status == 429 -> (e.retryAfterSeconds ?: THROTTLED_S).coerceIn(1, MAX_THROTTLED_S) * 1_000
            e.status == 408 || e.status >= 500 -> 0
            else -> null
        }

        /** The server's limit on asking without a time of its own, and the longest it is waited for. */
        private const val THROTTLED_S = 15L
        private const val MAX_THROTTLED_S = 60L

        /** The caption bubble's words for [why] (strings_v2_captions.xml), in the app's language. */
        fun words(why: Why): Int = when (why) {
            Why.BUDGET -> R.string.v2_cap_notice_budget
            Why.SESSION_ENDED -> R.string.v2_cap_notice_ended
            Why.UNAVAILABLE -> R.string.v2_cap_notice_unavailable
            Why.NOT_IN_PLAN -> R.string.v2_cap_notice_not_in_plan
        }

        /** The plan a refusal for the plan names (`lowest_plan`, a plan's key such as `pro`); null when it names none. */
        fun lowestPlanOf(e: ApiException): String? = planKey(
            (e.body?.get("lowest_plan") as? kotlinx.serialization.json.JsonPrimitive)?.takeIf { it.isString }?.content
        )

        /** [key] when it reads as a plan's key (`pro`, `business`: 1–32 letters, digits, `_` or `-`); else null. */
        fun planKey(key: String?): String? = key?.trim()?.takeIf { PLAN_KEY.matches(it) }

        private val PLAN_KEY = Regex("[A-Za-z0-9_-]{1,32}")

        /** The caption bubble's words while no stream is live (CA-A9, the desktop's), in the app's language. */
        fun words(shown: SttCapacity.Shown): Int = when (shown) {
            SttCapacity.Shown.Starting -> R.string.v2_cap_notice_starting
            SttCapacity.Shown.Connecting -> R.string.v2_cap_notice_connecting
            SttCapacity.Shown.Reconnecting -> R.string.v2_cap_notice_reconnecting
            SttCapacity.Shown.NoRoom -> R.string.v2_cap_notice_no_room
            SttCapacity.Shown.Unavailable -> R.string.v2_cap_notice_unavailable
        }
    }
}
