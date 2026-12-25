package com.echoledger.mobile.data

import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable

/**
 * One send through a request link (contract 2.0.0-cc "A submission", flag request_messages): who sent it, the message
 * (the server's cleaned HTML and its plain-text copy) and its parts, each where it is now. Both texts are null when
 * only files were sent and once the message was removed; a list may also leave the HTML of a very long message out.
 */
@Serializable
data class SubmissionDto(
    val id: String,
    @SerialName("request_link_id") val requestLinkId: String? = null,
    @SerialName("request_link_title") val requestLinkTitle: String? = null,
    @SerialName("client_id") val clientId: String? = null,
    val sender: SubmissionSender = SubmissionSender(),
    @SerialName("message_html") val messageHtml: String? = null,
    @SerialName("message_text") val messageText: String? = null,
    @SerialName("message_chars") val messageChars: Int = 0,
    val counts: SubmissionCounts = SubmissionCounts(),
    val parts: List<SubmissionPartDto> = emptyList(),
    @SerialName("created_at") val createdAt: String? = null
)

@Serializable
data class SubmissionSender(val name: String? = null, val email: String? = null)

/** The parts not removed, by kind. */
@Serializable
data class SubmissionCounts(
    @SerialName("voice_notes") val voiceNotes: Int = 0,
    val recordings: Int = 0,
    val screenshots: Int = 0,
    val files: Int = 0
)

/**
 * A part: `message` | `voice_note` | `recording` | `screenshot` | `file`. [sessionId] is its recording (voice notes and
 * recordings), [fileId] its project file, [clientId] where it is now (null: the Inbox for a recording, the submission
 * for the rest), [removedAt] when it was taken out to Trash (7 days).
 */
@Serializable
data class SubmissionPartDto(
    val id: String,
    val kind: String = "file",
    val name: String? = null,
    val mime: String? = null,
    @SerialName("size_bytes") val sizeBytes: Long? = null,
    @SerialName("client_id") val clientId: String? = null,
    @SerialName("session_id") val sessionId: String? = null,
    @SerialName("file_id") val fileId: String? = null,
    @SerialName("removed_at") val removedAt: String? = null
) {
    val recording: Boolean get() = kind == "voice_note" || kind == "recording"
}

@Serializable
data class SubmissionResponse(val data: SubmissionDto)

@Serializable
data class SubmissionsPage(val data: List<SubmissionDto> = emptyList(), @SerialName("next_cursor") val nextCursor: String? = null)
