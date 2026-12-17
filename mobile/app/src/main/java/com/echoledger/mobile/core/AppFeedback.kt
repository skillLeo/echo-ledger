package com.echoledger.mobile.core

import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.put

/**
 * Feedback on the app itself (`POST /api/v1/feedback`, Help's Send feedback): an idea, a problem or anything else, in the
 * person's own words, with this app's version. Nothing else goes with it: no device details, no recordings, no usage.
 */
object AppFeedback {
    /** What the feedback is, in the order the sheet's chips show them. */
    enum class Kind(val wire: String) {
        Idea("idea"),
        Problem("problem"),
        Other("other")
    }

    /** The server's limit: longer text is cut here, never refused there. */
    const val MESSAGE_MAX = 2000

    /** The request's JSON: the trimmed message cut to [MESSAGE_MAX]; no version is left out, never sent empty. */
    fun body(kind: Kind, message: String, appVersion: String?): JsonObject = buildJsonObject {
        put("message", message.trim().take(MESSAGE_MAX))
        put("kind", kind.wire)
        appVersion?.takeIf { it.isNotBlank() }?.let { put("app_version", it) }
    }
}
