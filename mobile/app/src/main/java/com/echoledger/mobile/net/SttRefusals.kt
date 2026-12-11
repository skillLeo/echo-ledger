package com.echoledger.mobile.net

import java.util.concurrent.ConcurrentHashMap
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.launch

/**
 * ADM-01: when AssemblyAI refuses this phone's live session because the server's account has no credit left, or does not
 * accept its key, the phone tells the server (`POST /api/v1/stt/refusals`, `{"kind", "source": "phone"}`, 204), so the admin
 * console turns red and the admin hears of it before people complain. Only the kind and where it happened: never the
 * provider's words, audio or anything said.
 *
 * Once per kind every [QUIET_MS]: a caption stream that reconnects is refused again and again. A server that does not know
 * the call (404, older than the contract) is left alone for the rest of the process; any other failure is dropped (best
 * effort) and the next refusal tries again. The server records the refusals of its own token requests itself.
 */
object SttRefusals {
    const val NO_CREDIT = "no_credit"
    const val BAD_KEY = "bad_key"
    const val SOURCE = "phone"

    /** How long one report of a kind stands for every refusal of that kind after it. */
    const val QUIET_MS = 10 * 60_000L

    /**
     * The kind of refusal in AssemblyAI's Universal-Streaming error (the Error message sent before it closes with 1008):
     * "Insufficient funds" and a missing billing account are no credit; "Invalid API key" and "API key is disabled" a bad
     * key; anything else (an expired token, too many sessions, the network) is not reported.
     */
    fun kindOf(error: String?): String? {
        val words = error?.lowercase() ?: return null
        return when {
            "insufficient funds" in words || "insufficient balance" in words || "no metronome account" in words -> NO_CREDIT
            "invalid api key" in words || "api key is disabled" in words -> BAD_KEY
            else -> null
        }
    }

    private class Sender(val scope: CoroutineScope, val send: suspend (kind: String) -> Unit)

    @Volatile private var sender: Sender? = null

    @Volatile private var unsupported = false
    private val lastSent = ConcurrentHashMap<String, Long>()

    /** The clock, for tests. */
    @Volatile internal var clock: () -> Long = System::currentTimeMillis

    /** As the app starts: how a report reaches the server ([send], with this phone's API client) and where it runs. */
    fun install(scope: CoroutineScope, send: suspend (kind: String) -> Unit) {
        sender = Sender(scope, send)
    }

    /** The provider's error words of a refused live session: reported when they are no credit or a bad key. */
    fun onProviderError(error: String?) {
        kindOf(error)?.let(::report)
    }

    /** One refusal of [kind]: sent unless one was sent in the last [QUIET_MS], or the server does not take them. */
    fun report(kind: String) {
        val to = sender ?: return
        if (unsupported) return
        val now = clock()
        val before = lastSent[kind]
        if (before != null && now - before < QUIET_MS) return
        if (before == null && lastSent.putIfAbsent(kind, now) != null) return
        if (before != null && !lastSent.replace(kind, before, now)) return
        to.scope.launch {
            runCatching { to.send(kind) }.onFailure { problem ->
                if ((problem as? ApiException)?.status == 404) unsupported = true else lastSent.remove(kind, now)
            }
        }
    }

    /** Forgets what was sent and how, for tests. */
    internal fun resetForTest() {
        sender = null
        unsupported = false
        lastSent.clear()
        clock = System::currentTimeMillis
    }
}
