package com.echoledger.mobile.notify

import com.echoledger.mobile.AppGraph
import com.echoledger.mobile.core.Owner
import com.echoledger.mobile.net.UploadWorker
import java.io.File
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive

/**
 * Retry all from any device or the console runs once on this phone (contract 2.0.0-r, BE-03): `GET /api/activity` and
 * `GET /api/activity/groups` carry the person's latest `retry_requested_at`; when it is newer than the one this phone
 * last ran for that account, every failed upload of that account is sent again at once, and its time is kept.
 *
 * Kept per account: another account's press never runs here, nor hides an older one. A time first seen after a sign-in
 * is learned, not run (an old press would otherwise retry at once); an account that has never pressed is kept as
 * "none", so its first real press runs. The later of two times is kept, whichever is written last.
 */
class RetryAllRuns(private val file: File) {
    /** Whether [seen] (the server's `retry_requested_at` for [owner]) is a press not run here yet. */
    fun due(owner: Owner, seen: String?): Boolean = synchronized(LOCK) {
        val kept = read()
        val key = key(owner)
        val last = kept[key]
        when {
            last == null -> {
                // First sight for this account here: remembered, never run.
                write(kept + (key to (seen ?: NONE)))
                false
            }

            seen == null -> false

            last == NONE -> true

            else -> later(seen, last)
        }
    }

    /**
     * Claims the press [seen] for [owner] in one step: true once, for the one caller that runs it, and it is remembered
     * as run at the same time. Activity's list, its groups and the background check may read the same press together;
     * only one of them retries.
     */
    fun claim(owner: Owner, seen: String?): Boolean = synchronized(LOCK) {
        // due() first, always: a first sight (even of no press yet) is learned there.
        if (!due(owner, seen) || seen == null) return@synchronized false
        ran(owner, seen)
        true
    }

    /** Remembers that the press of [time] ran here for [owner] (an older time never replaces a newer one). */
    fun ran(owner: Owner, time: String) = synchronized(LOCK) {
        val kept = read()
        val key = key(owner)
        val last = kept[key]
        if (last == null || last == NONE || later(time, last)) write(kept + (key to time))
    }

    private fun read(): Map<String, String> = runCatching {
        Json.parseToJsonElement(file.readText()).jsonObject.mapNotNull { (k, v) -> v.jsonPrimitive.contentOrNull?.let { k to it } }.toMap()
    }.getOrDefault(emptyMap())

    private fun write(kept: Map<String, String>) {
        val tmp = File(file.path + ".tmp")
        runCatching {
            tmp.writeText(JsonObject(kept.mapValues { JsonPrimitive(it.value) }).toString())
            if (!tmp.renameTo(file)) {
                file.writeText(tmp.readText())
                tmp.delete()
            }
        }
    }

    companion object {
        private val LOCK = Any()
        private const val NONE = "none"

        private fun key(owner: Owner): String = owner.server.lowercase() + "|" + owner.email.orEmpty().lowercase()

        /** Whether server time [a] is after [b] (both ISO 8601 from the same server; as text when one can't be read). */
        private fun later(a: String, b: String): Boolean {
            val ta = runCatching { java.time.OffsetDateTime.parse(a).toInstant() }.getOrNull()
            val tb = runCatching { java.time.OffsetDateTime.parse(b).toInstant() }.getOrNull()
            return if (ta != null && tb != null) ta.isAfter(tb) else a > b
        }

        fun of(graph: AppGraph) = RetryAllRuns(File(graph.context.noBackupFilesDir, "retry_all_ran.json"))

        /** The account a request is made for: the signed-in one (the server alone before it is known). */
        suspend fun owner(graph: AppGraph): Owner? =
            graph.settings.current().let { it.account ?: it.serverUrl?.let { url -> Owner.of(url, null) } }

        /**
         * Follows the [seen] `retry_requested_at` of a read made for [asked]: when it is a press not run here, retries
         * this account's failed uploads at once and remembers it. Nothing when the account changed during the read.
         * The number of uploads sent again.
         */
        suspend fun follow(graph: AppGraph, seen: String?, asked: Owner?): Int {
            val current = owner(graph) ?: return 0
            if (asked == null || current != asked) return 0
            if (!of(graph).claim(current, seen)) return 0
            return retryFailed(graph, current)
        }

        /** Every failed upload of [owner] on this phone, queued and started again now; how many. */
        fun retryFailed(graph: AppGraph, owner: Owner): Int {
            val failed = graph.recordings.all().filter { it.state == "failed" && Owner.mayUpload(it.owner, owner) }
            failed.forEach { rec ->
                graph.recordings.update(rec.id) { it.copy(state = "queued", lastError = null) }
                UploadWorker.retryNow(graph.context, rec.id)
            }
            return failed.size
        }
    }
}
