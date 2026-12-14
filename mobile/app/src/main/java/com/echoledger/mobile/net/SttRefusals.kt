package com.echoledger.mobile.net

import android.os.SystemClock
import java.util.concurrent.ConcurrentHashMap
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.launch

/**
 * ADM-01: when AssemblyAI refuses this phone's live session (no credit left on the server's account, a key it does not
 * accept, too many sessions this minute, or anything else it refuses), the phone tells the server
 * (`POST /api/v1/stt/refusals`, `{"kind", "source": "phone"}`, 204), so the admin console turns red and the admin hears of
 * it before people complain. Only the kind and where it happened: never the provider's words, audio or anything said.
 *
 * Once per kind every [QUIET_MS] (on the phone's uptime clock, which a changed time of day does not move): a caption
 * stream that reconnects is refused again and again. A server that does not know the call (404, older than the contract)
 * is left alone until the next sign-in or sign-out. One that answered but will not take it (403 a role that cannot record,
 * 422, 429 too many) is dropped, as on the desktop: the next refusal in the quiet time does not send it again. One that
 * did not arrive (no connection, a server problem, no one signed in) is tried again with the next refusal. Another
 * account starts afresh. The server records the refusals of its own token requests itself.
 */
object SttRefusals {
    const val NO_CREDIT = "no_credit"
    const val BAD_KEY = "bad_key"
    const val TOO_MANY = "too_many"
    const val OTHER = "other"
    const val SOURCE = "phone"

    /** How long one report of a kind stands for every refusal of that kind after it. */
    const val QUIET_MS = 10 * 60_000L

    /** The server's answers that drop a report (the contract's 2.0.0-ad, as the desktop does); 404 is its own case. */
    private val DROPPED = setOf(403, 422, 429)

    /** The provider's words for an account without credit, as the desktop reads them (and API.md's "negative balance"). */
    private val NO_CREDIT_WORDS = listOf("insufficient", "balance", "funds", "credit", "payment")

    /** The key itself, in the provider's words; a bare authorization failure is most often the token's own trouble. */
    private val BAD_KEY_WORDS = listOf("invalid api key", "api key is disabled")

    /**
     * The kind of AssemblyAI's refusal, as the desktop's `refusal_kind` reads it: an end with [code] (a WebSocket close;
     * null for the Error message before it, or a connection that failed) and [words] (the provider's error, else the close
     * reason). Too many sessions this minute is `too_many`; a refusal (1008 or 3007, 3006 but for inactivity, or with no
     * code an unauthorized connection or a 401 or 403) is `no_credit` or `bad_key` by its words, else `other`. A token that
     * expired, a dropped connection, an ordinary close: no refusal, null.
     */
    fun kindOf(code: Int?, words: String?): String? {
        val lower = words?.lowercase().orEmpty()
        if ("too many concurrent sessions" in lower) return TOO_MANY
        val refused = when {
            "signature has expired" in lower -> false
            code == 1008 || code == 3007 -> true
            code == 3006 -> "inactivity" !in lower
            code != null -> false
            else -> "unauthorized connection" in lower || "http error: 401" in lower || "http error: 403" in lower
        }
        return when {
            !refused -> null
            NO_CREDIT_WORDS.any { it in lower } -> NO_CREDIT
            BAD_KEY_WORDS.any { it in lower } -> BAD_KEY
            else -> OTHER
        }
    }

    /** [kindOf] for the provider's Error message, which comes with no close code. */
    fun kindOf(error: String?): String? = kindOf(null, error)

    private class Sender(val scope: CoroutineScope, val epoch: () -> Int, val send: suspend (kind: String) -> Unit)

    @Volatile private var sender: Sender? = null

    @Volatile private var unsupported = false
    private val lastSent = ConcurrentHashMap<String, Long>()

    /** The account (the app's accountEpoch) [unsupported] and [lastSent] are about; another one starts afresh. */
    @Volatile private var epochSeen: Int? = null

    /** The clock, for tests. */
    @Volatile internal var clock: () -> Long = SystemClock::elapsedRealtime

    /**
     * As the app starts: how a report reaches the server ([send], with this phone's API client), where it runs, and
     * [epoch], which moves on at each sign-in and sign-out (the app's accountEpoch).
     */
    fun install(scope: CoroutineScope, epoch: () -> Int = { 0 }, send: suspend (kind: String) -> Unit) {
        sender = Sender(scope, epoch, send)
    }

    /** A report sent with the API client [api] gives: with no one signed in it did not arrive (and is tried again). */
    fun through(api: suspend () -> ApiClient?): suspend (kind: String) -> Unit = { kind ->
        (api() ?: throw NotPairedException()).reportSttRefusal(kind)
    }

    /** The provider's error words of a refused live session (its Error message): reported when they are a refusal. */
    fun onProviderError(error: String?) {
        kindOf(error)?.let(::report)
    }

    /** A live session the provider closed with [code] and [words] (its error, else the close reason): reported when refused. */
    fun onProviderClosed(code: Int, words: String?) {
        kindOf(code, words)?.let(::report)
    }

    /** One refusal of [kind]: sent unless one was sent in the last [QUIET_MS], or the server does not take them. */
    fun report(kind: String) {
        val to = sender ?: return
        val epoch = to.epoch()
        synchronized(this) {
            if (epoch != epochSeen) {
                unsupported = false
                lastSent.clear()
                epochSeen = epoch
            }
        }
        if (unsupported) return
        val now = clock()
        val before = lastSent[kind]
        if (before != null && now - before < QUIET_MS) return
        if (before == null && lastSent.putIfAbsent(kind, now) != null) return
        if (before != null && !lastSent.replace(kind, before, now)) return
        to.scope.launch {
            runCatching { to.send(kind) }.onFailure { problem ->
                // An answer about the account before a sign-in or sign-out says nothing about the one now.
                if (to.epoch() != epoch) return@onFailure
                when ((problem as? ApiException)?.status) {
                    404 -> unsupported = true

                    // Answered and refused: dropped, and its quiet time stands.
                    in DROPPED -> Unit

                    else -> lastSent.remove(kind, now)
                }
            }
        }
    }

    /** Forgets what was sent and how, for tests. */
    internal fun resetForTest() {
        sender = null
        unsupported = false
        lastSent.clear()
        epochSeen = null
        clock = SystemClock::elapsedRealtime
    }
}
