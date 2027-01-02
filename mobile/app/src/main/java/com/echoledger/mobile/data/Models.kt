package com.echoledger.mobile.data

import kotlinx.serialization.EncodeDefault
import kotlinx.serialization.ExperimentalSerializationApi
import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable
import kotlinx.serialization.builtins.MapSerializer
import kotlinx.serialization.builtins.serializer
import kotlinx.serialization.descriptors.nullable
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonElement

/** Wire types for docs/API.md. */
val ApiJson = Json {
    ignoreUnknownKeys = true
    explicitNulls = false
    encodeDefaults = true
}

@Serializable
data class DeviceDto(val id: String, val name: String, val platform: String, @SerialName("source_device") val sourceDevice: String)

@Serializable
data class UploadConfig(
    @SerialName("chunk_size_bytes") val chunkSizeBytes: Long,
    @SerialName("max_recording_bytes") val maxRecordingBytes: Long,
    @SerialName("accepted_mimes") val acceptedMimes: List<String> = emptyList()
)

@Serializable
data class ProviderConfig(
    val provider: String,
    val mode: String,
    @SerialName("required_artifacts") val requiredArtifacts: List<String>? = null,
    @SerialName("preferred_primary") val preferredPrimary: String? = null
)

@Serializable
data class CaptionsConfig(val channels: String = "both")

@Serializable
data class ServerConfig(
    val device: DeviceDto,
    @SerialName("server_time") val serverTime: String,
    @SerialName("retention_days") val retentionDays: Int,
    val upload: UploadConfig,
    val providers: Map<String, ProviderConfig> = emptyMap(),
    val captions: CaptionsConfig = CaptionsConfig(),
    /** The server's pins; absent or null says nothing about them, and the stored pins stay (`Pins.fromServer`). */
    val pins: List<String>? = null,
    /** "1.1" on a v1.1 server; absent on a v1 server (the app then uses the v1 flows). */
    @SerialName("api_version") val apiVersion: String? = null,
    val usage: UsageDto? = null,
    /** Bookmark tag presets from the console (since v1.1). */
    val markers: MarkersConfig? = null,
    /** How unsure words appear in copied text (since v1.3, plan A4). */
    val unsure: UnsureConfig? = null,
    /** The console's Live Translate defaults and this month's spending (since v1.3, Phase B). */
    @SerialName("live_translate") val liveTranslate: LiveTranslateConfig? = null,
    /** The workspace plan and this person's role there (since v1.5); null on older servers. */
    val plan: PlanDto? = null,
    val workspace: ConfigWorkspaceDto? = null,
    /** Since v1.6 (P2.7): this app is older than the admin's minimum; null when it is not. */
    @SerialName("app_update") val appUpdate: AppUpdateDto? = null,
    /** Since v1.6: the admin's banner for everyone; null when there is none. */
    val announcement: AnnouncementDto? = null,
    /** Since v1.6: the server is in maintenance; null when it is not. */
    val maintenance: MaintenanceDto? = null,
    /** Since 2.0.0-a: the redesigned screens' flags for this person, read leniently (only an exact `true` is on). */
    @SerialName("ui_flags") @Serializable(with = LenientFlags::class) val uiFlags: Map<String, Boolean> = emptyMap(),
    /** Since 2.0.0-a: this person chose "Switch back to classic" (every `ui_v2.*` flag then answers off). */
    @SerialName("ui_classic") @Serializable(with = LenientTrue::class) val uiClassic: Boolean = false,
    /** Since 1.9.0-g (Live Assist): the relay host's pins, never the server's own; empty: Live Assist can't connect yet. */
    @SerialName("relay_pins") val relayPins: List<String> = emptyList(),
    /** Since 2.0.0-b: how long a deleted recording can be restored; null on an older server (the default, 7 days). */
    @Serializable(with = LenientTrash::class) val trash: TrashConfig? = null,
    /** Since 2.0.0-g: the person's design (classic or the new one) and which switch to offer; null on an older server. */
    @SerialName("ui_design") val uiDesign: UiDesignDto? = null,
    /** Since 2.1: how to reach support outside the app; null on an older server. */
    val support: SupportDto? = null,
    /** Since 2.0.0-x, behind `call_rules`: the choices kept for the account (only `preferences` is read here). */
    @SerialName("call_rules") val callRules: CallRulesConfigDto? = null,
    /** Since 2.0.0-cg, only while `sidebar_custom` is on: the version of the person's sidebar and bottom bar. */
    val sidebar: SidebarConfigDto? = null
)

/** `sidebar` of `GET /api/config` (since 2.0.0-cg): a [version] the phone doesn't hold means its tabs are read again. */
@Serializable
data class SidebarConfigDto(val version: Int = 0)

/**
 * `GET` and `PUT /api/settings/sidebar` (since 2.0.0-cg, docs/API.md "Customizing the sidebar"): what the phone reads
 * of it, its bottom bar's tabs ([phoneTabs], 1 to 4 ids, already normalized by the server) and the [version] they are
 * at. The computer's order, hidden items and names are left alone: the bar never changes them.
 */
@Serializable
data class SidebarDto(@SerialName("phone_tabs") val phoneTabs: List<String> = emptyList(), val version: Int = 0)

/** `call_rules` of `GET /api/config`: [preferences] (`hide_live_words`, `private_calls_migrated`…), read leniently. */
@Serializable
data class CallRulesConfigDto(val preferences: kotlinx.serialization.json.JsonObject? = null)

/**
 * `GET /api/config` `support` (since 2.1): the WhatsApp number to show ([whatsapp], "+92 310 1111571") and the link that
 * opens a chat ([whatsappUrl], "https://wa.me/923101111571"); either can be null, and Help offers WhatsApp only with a
 * link.
 */
@Serializable
data class SupportDto(val whatsapp: String? = null, @SerialName("whatsapp_url") val whatsappUrl: String? = null)

/**
 * `ui_design` (since 2.0.0-g, docs/API.md "The design switch"): [choice] is the person's own (`"v2"`, `"classic"` or
 * null), [current] what they see; classic › Settings › Appearance offers "Try the new design" while [canTry], the new
 * design "Switch back to classic" while [canSwitchBack].
 */
@Serializable
data class UiDesignDto(
    val choice: String? = null,
    val current: String = "classic",
    @SerialName("can_try") val canTry: Boolean = false,
    @SerialName("can_switch_back") val canSwitchBack: Boolean = false
)

/** Live Assist (docs/API_ASSIST.md "Sessions"): the relay block of a session start and of each token refresh. */
@Serializable
data class AssistRelayDto(val url: String, val token: String, @SerialName("expires_at") val expiresAt: String? = null) {
    override fun toString(): String = "AssistRelayDto($url, expires $expiresAt)"
}

@Serializable
data class AssistSessionInfoDto(
    val id: String,
    @SerialName("auto_saved") val autoSaved: Boolean = false,
    val mode: String? = null,
    val practice: Boolean = false
)

@Serializable
data class AssistPlanDto(val modes: List<String> = emptyList(), @SerialName("seconds_left") val secondsLeft: Long? = null)

/**
 * Live Assist HTTP mode (contract 1.9.0-q): where each app message is POSTed, and the relay's `ready` as it is now (the
 * mode, the allowed modes and the limits).
 */
@Serializable
data class AssistHttpDto(@SerialName("live_url") val liveUrl: String, val ready: kotlinx.serialization.json.JsonObject? = null) {
    override fun toString(): String = "AssistHttpDto($liveUrl)"
}

/**
 * `POST /api/assist/sessions` → `201`; the phone follows its own recording's captions, so `stt` is not read. [transport]
 * says which block is set: `relay` (also from a server before 1.9.0-q, which sends no `transport`) or `http`.
 */
@Serializable
data class AssistStartDto(
    val session: AssistSessionInfoDto,
    val transport: String = "relay",
    val relay: AssistRelayDto? = null,
    val http: AssistHttpDto? = null,
    val plan: AssistPlanDto? = null,
    /** The session's names for the recording's captions (1.9.0-w); null for Practice or with no recording beside it. */
    val captions: kotlinx.serialization.json.JsonElement? = null
)

/** `POST /api/assist/sessions/{id}/token`: a fresh `relay` or `http` block, as [transport] says. */
@Serializable
data class AssistTokenDto(
    val transport: String = "relay",
    val relay: AssistRelayDto? = null,
    val http: AssistHttpDto? = null,
    val plan: AssistPlanDto? = null,
    /** As at the start, with the session's names now (1.9.0-w). */
    val captions: kotlinx.serialization.json.JsonElement? = null
)

/** Help (contract 2.0.0-d): `GET /api/help/guides?q=` rows. */
@Serializable
data class HelpGuideHitDto(val id: String, val title: String = "", val excerpt: String? = null)

@Serializable
data class HelpGuidesDto(val data: List<HelpGuideHitDto> = emptyList())

/** `GET /api/help/guides/{id}`. */
@Serializable
data class HelpGuideDto(val id: String, val title: String = "", val markdown: String = "")

/** `GET /api/help/whats-new?platform=android` rows: one release's notes (Markdown). */
@Serializable
data class ReleaseNotesDto(
    val version: String,
    val platform: String? = null,
    @SerialName("released_at") val releasedAt: String? = null,
    val notes: String = ""
)

@Serializable
data class WhatsNewDto(val data: List<ReleaseNotesDto> = emptyList())

/** `GET /api/config` `trash` (since 2.0.0-b). */
@Serializable
data class TrashConfig(@SerialName("keep_hours") val keepHours: Int = TrashConfig.DEFAULT_HOURS) {
    companion object {
        const val DEFAULT_HOURS = 168
    }
}

/** `PUT /api/account/ui` (since 2.0.0-a): the person's flags and choice after "Switch back to classic" or its undo. */
@Serializable
data class UiChoiceDto(
    @SerialName("ui_flags") @Serializable(with = LenientFlags::class) val uiFlags: Map<String, Boolean> = emptyMap(),
    @SerialName("ui_classic") @Serializable(with = LenientTrue::class) val uiClassic: Boolean = false,
    /** Since 2.0.0-g. */
    @SerialName("ui_design") val uiDesign: UiDesignDto? = null
)

/**
 * Interface flags read leniently (2.0.0-a): only an exact JSON `true` is on. A flag the app doesn't know, a string, a
 * number or null is off, and a malformed `ui_flags` (not an object) is no flags at all: it never breaks the config read.
 */
object LenientFlags : kotlinx.serialization.KSerializer<Map<String, Boolean>> {
    private val map = MapSerializer(String.serializer(), Boolean.serializer())
    override val descriptor = map.descriptor

    override fun deserialize(decoder: kotlinx.serialization.encoding.Decoder): Map<String, Boolean> {
        val element = (decoder as? kotlinx.serialization.json.JsonDecoder)?.decodeJsonElement() ?: return map.deserialize(decoder)
        return (element as? kotlinx.serialization.json.JsonObject)?.mapValues { (_, value) -> isTrue(value) }.orEmpty()
    }

    override fun serialize(encoder: kotlinx.serialization.encoding.Encoder, value: Map<String, Boolean>) = map.serialize(encoder, value)

    /** An exact JSON `true`: never the string "true", 1 or null. */
    fun isTrue(value: JsonElement): Boolean =
        value is kotlinx.serialization.json.JsonPrimitive && !value.isString && value.content == "true"
}

/**
 * `trash` read leniently (2.0.0-b): `keep_hours` counts only as a positive whole number; anything else (a string, a
 * fraction, null, a malformed `trash`) is the default (7 days) and never breaks the config read.
 */
object LenientTrash : kotlinx.serialization.KSerializer<TrashConfig> {
    override val descriptor = TrashConfig.serializer().descriptor

    override fun deserialize(decoder: kotlinx.serialization.encoding.Decoder): TrashConfig {
        val element =
            (decoder as? kotlinx.serialization.json.JsonDecoder)?.decodeJsonElement()
                ?: return TrashConfig.serializer().deserialize(decoder)
        val hours = ((element as? kotlinx.serialization.json.JsonObject)?.get("keep_hours") as? kotlinx.serialization.json.JsonPrimitive)
            ?.takeUnless { it.isString }?.content?.toIntOrNull()?.takeIf { it > 0 }
        return TrashConfig(hours ?: TrashConfig.DEFAULT_HOURS)
    }

    override fun serialize(encoder: kotlinx.serialization.encoding.Encoder, value: TrashConfig) =
        TrashConfig.serializer().serialize(encoder, value)
}

/** Text that may be missing or of another type on an older or newer server: anything but a string is null, never an error. */
@OptIn(kotlinx.serialization.ExperimentalSerializationApi::class)
object LenientText : kotlinx.serialization.KSerializer<String?> {
    override val descriptor = kotlinx.serialization.descriptors.PrimitiveSerialDescriptor(
        "LenientText",
        kotlinx.serialization.descriptors.PrimitiveKind.STRING
    ).nullable

    override fun deserialize(decoder: kotlinx.serialization.encoding.Decoder): String? {
        val json = decoder as? kotlinx.serialization.json.JsonDecoder ?: return decoder.decodeString()
        return (json.decodeJsonElement() as? kotlinx.serialization.json.JsonPrimitive)?.takeIf { it.isString }?.content
    }

    override fun serialize(encoder: kotlinx.serialization.encoding.Encoder, value: String?) {
        if (value == null) encoder.encodeNull() else encoder.encodeString(value)
    }
}

/** A boolean read like [LenientFlags]: only an exact `true` is true; anything else is false and never an error. */
object LenientTrue : kotlinx.serialization.KSerializer<Boolean> {
    override val descriptor = kotlinx.serialization.descriptors.PrimitiveSerialDescriptor(
        "LenientTrue",
        kotlinx.serialization.descriptors.PrimitiveKind.BOOLEAN
    )

    override fun deserialize(decoder: kotlinx.serialization.encoding.Decoder): Boolean =
        (decoder as? kotlinx.serialization.json.JsonDecoder)?.decodeJsonElement()?.let(LenientFlags::isTrue) ?: decoder.decodeBoolean()

    override fun serialize(encoder: kotlinx.serialization.encoding.Encoder, value: Boolean) = encoder.encodeBoolean(value)
}

/** `GET /api/config` `app_update` (since v1.6). [refused]: the server no longer takes this version's uploads. */
@Serializable
data class AppUpdateDto(
    val minimum: String = "",
    val required: Boolean = false,
    val refused: Boolean = false,
    val message: String = "",
    val url: String? = null
)

/** `GET /api/config` `announcement` (since v1.6): [level] `info` or `warning`, shown until [until] (ISO) or for good. */
@Serializable
data class AnnouncementDto(val text: String = "", val level: String = "info", val until: String? = null)

/** `GET /api/config` `maintenance` (since v1.6). */
@Serializable
data class MaintenanceDto(val message: String = "", val until: String? = null)

@Serializable
data class LiveTranslateConfig(
    @SerialName("monthly_usd") val monthlyUsd: Double? = null,
    val game: LiveTranslateModeConfig? = null,
    val watch: LiveTranslateModeConfig? = null
)

@Serializable
data class LiveTranslateModeConfig(val target: String? = null, val spoken: List<String>? = null, val speed: String? = null)

@Serializable
data class UnsureConfig(val style: String = "brackets", val threshold: Double = 0.5, val note: Boolean = true)

@Serializable
data class MarkersConfig(val tags: List<String> = emptyList())

/** A bookmark on the recording's timeline (since v1.1): recorded time, optional preset tag and short note. */
@Serializable
data class MarkerDto(@SerialName("at_ms") val atMs: Long, val tag: String? = null, val note: String? = null)

/** A paused stretch (since v1.1): at recorded time `at_ms` the recording paused for `paused_ms` of wall time. */
@Serializable
data class PauseDto(@SerialName("at_ms") val atMs: Long, @SerialName("paused_ms") val pausedMs: Long)

/** The month's speech-to-text use and the console limits (docs/API.md `GET /api/config` `usage`, since v1.1). */
@Serializable
data class UsageDto(
    val month: String? = null,
    val minutes: Double = 0.0,
    @SerialName("cost_usd") val costUsd: Double = 0.0,
    @SerialName("limit_minutes") val limitMinutes: Int? = null,
    @SerialName("limit_usd") val limitUsd: Double? = null,
    @SerialName("warn_at_percent") val warnAtPercent: Int = 80,
    val warn: Boolean = false,
    @SerialName("limit_reached") val limitReached: Boolean = false
)

@Serializable
data class RegisterResponse(
    val device: DeviceDto,
    val token: String,
    @SerialName("token_expires_at") val tokenExpiresAt: String? = null,
    val config: ServerConfig
)

@Serializable
data class AudioSpec(
    val encoding: String,
    @SerialName("sample_rate") val sampleRate: Int,
    val channels: Int,
    @SerialName("frame_ms") val frameMs: Int
)

/**
 * One stream of a speech token. Its address holds the provider's token, [apiKey] Soniox's key (API 2.0.0-ck, sent with
 * the connection) and, from an older server, its init messages may hold that key (Soniox's configuration): none is ever
 * printed ([toString]), as [AssistRelayDto]'s token isn't.
 */
@Serializable
data class Grant(
    val channel: String,
    val transport: String,
    val protocol: String? = null,
    @SerialName("ws_url") val wsUrl: String? = null,
    @SerialName("max_session_seconds") val maxSessionSeconds: Long? = null,
    val audio: AudioSpec? = null,
    @SerialName("init_messages") val initMessages: List<JsonElement> = emptyList(),
    /** Soniox's temporary key (`soniox_rt_header` grants): it goes with the connection, never in a message (MA-01). */
    @SerialName("api_key") val apiKey: String? = null,
    /** The server changes engines when one is full: the sound of the wait is kept for this stream (never on the wire). */
    @kotlinx.serialization.Transient val longWait: Boolean = false,
    /** Another engine stands behind this stream's: it hears sooner than this one would be tried again (never on the wire). */
    @kotlinx.serialization.Transient val fallsBack: Boolean = false
) {
    override fun toString(): String = "Grant($channel, $transport, $protocol, ${initMessages.size} init messages)"
}

/** A speech token (`POST /api/stt/token`): printed without its grants' addresses and keys, or the key terms. */
@Serializable
data class SttTokenResponse(
    val provider: String? = null,
    val mode: String,
    @SerialName("expires_at") val expiresAt: String? = null,
    val keyterms: List<String> = emptyList(),
    val grants: List<Grant> = emptyList(),
    /**
     * The grant the server keeps for this token (API 2.0.0-bx), which every usage report of its streams names; null from
     * an older server, or for an engine the server does not pay for.
     */
    @SerialName("grant_id") val grantId: String? = null,
    /** The server has another engine should this one refuse the stream as full; null from one that never changes engines. */
    @SerialName("other_engine") val otherEngine: Boolean? = null,
    /** Another engine stands behind this one: it takes over when this one is lost before it began or refuses for good. */
    @SerialName("falls_back") val fallsBack: Boolean = false,
    /** The server's choice of an engine may have taken its time: the stream gets what was said since the token was asked for. */
    @SerialName("keeps_sound") val keepsSound: Boolean = false,
    /** Whose pairing got it (never on the wire): its usage reports are sent by that pairing only ([UsageAccount]). */
    @kotlinx.serialization.Transient val account: UsageAccount? = null
) {
    override fun toString(): String = "SttTokenResponse($provider, $mode, expires $expiresAt, ${grants.size} grants)"
}

@Serializable
data class ArtifactDto(
    val role: String,
    val mime: String,
    val codec: String?,
    val channels: Int,
    @SerialName("sample_rate") val sampleRate: Int?,
    @SerialName("size_bytes") val sizeBytes: Long,
    val sha256: String,
    @SerialName("duration_ms") val durationMs: Long?
)

/** The language chip changed during the recording (since v1.2): the recording time and the new language (null = Auto). */
@Serializable
data class LanguageMarkDto(@SerialName("at_ms") val atMs: Long, val language: String? = null)

@Serializable
data class CreateSessionRequest(
    @SerialName("client_ref") val clientRef: String,
    @SerialName("source_app") val sourceApp: String,
    @SerialName("client_id") val clientId: String?,
    val title: String?,
    @SerialName("started_at") val startedAt: String,
    @SerialName("ended_at") val endedAt: String?,
    @SerialName("duration_ms") val durationMs: Long?,
    val language: String?,
    val artifacts: List<ArtifactDto>,
    /** Sent only when there are some, so a v1 server never sees the keys. */
    @OptIn(ExperimentalSerializationApi::class)
    @EncodeDefault(EncodeDefault.Mode.NEVER)
    val markers: List<MarkerDto> = emptyList(),
    @OptIn(ExperimentalSerializationApi::class)
    @EncodeDefault(EncodeDefault.Mode.NEVER)
    val pauses: List<PauseDto> = emptyList(),
    /** Sent only when the chip changed during the recording (since v1.2). */
    @OptIn(ExperimentalSerializationApi::class)
    @EncodeDefault(EncodeDefault.Mode.NEVER)
    @SerialName("language_marks") val languageMarks: List<LanguageMarkDto> = emptyList(),
    /** Who the call was with, when the phone saw it (since v1.2). */
    @OptIn(ExperimentalSerializationApi::class)
    @EncodeDefault(EncodeDefault.Mode.NEVER)
    val caller: CallerDto? = null,
    /** Imports (since 1.4): skip a file the Library already has (`409 duplicate_recording`). Left out when false. */
    @OptIn(ExperimentalSerializationApi::class)
    @EncodeDefault(EncodeDefault.Mode.NEVER)
    @SerialName("skip_duplicate") val skipDuplicate: Boolean = false,
    /**
     * Audio only (2.0.0-j): false keeps it as audio, with no transcript started (Save audio after a call); left out
     * when null, so the server transcribes as before.
     */
    @OptIn(ExperimentalSerializationApi::class)
    @EncodeDefault(EncodeDefault.Mode.NEVER)
    val transcribe: Boolean? = null,
    /**
     * A person picked this project for this recording (2.0.0-dt), so the project's share links show it. Left out when false:
     * then it came in by itself, and they show it only after the project's yes ([com.echoledger.mobile.ui.LinkYes]).
     */
    @OptIn(ExperimentalSerializationApi::class)
    @EncodeDefault(EncodeDefault.Mode.NEVER)
    @SerialName("client_picked") val clientPicked: Boolean = false
)

@Serializable
data class UploadState(
    @SerialName("chunk_size_bytes") val chunkSizeBytes: Long = 0,
    @SerialName("total_chunks") val totalChunks: Int,
    @SerialName("received_chunks") val receivedChunks: List<Int> = emptyList(),
    val status: String,
    /** Why the server gave up on the file (status `failed`): the device uploads it again from the start. */
    val error: String? = null
)

/** `POST /api/sessions` without artifacts: an open session for live captions (since v1.1). */
@Serializable
data class OpenSessionRequest(
    @SerialName("client_ref") val clientRef: String,
    @SerialName("source_app") val sourceApp: String,
    @SerialName("client_id") val clientId: String?,
    @SerialName("started_at") val startedAt: String,
    /** The language chosen in Settings (`en`, `ur`, `hi`, `en+ur`); left out for automatic. */
    @OptIn(ExperimentalSerializationApi::class)
    @EncodeDefault(EncodeDefault.Mode.NEVER)
    val language: String? = null
)

/** `POST /api/sessions/{id}/finish`: a null `client_id` is left out, so the server keeps the stored client. */
@Serializable
data class FinishSessionRequest(
    @SerialName("ended_at") val endedAt: String,
    @SerialName("duration_ms") val durationMs: Long?,
    @SerialName("client_id") val clientId: String? = null,
    val artifacts: List<ArtifactDto>,
    /** A title typed before Keep (since v1.3); null is left out, so a title set elsewhere is never cleared. */
    val title: String? = null,
    /** The Keep card's language (since v1.1.2): a code, or "" for automatic, so the choice always reaches the server. */
    val language: String = "",
    /** Sent only when there are some, so a v1 server never sees the keys. */
    @OptIn(ExperimentalSerializationApi::class)
    @EncodeDefault(EncodeDefault.Mode.NEVER)
    val markers: List<MarkerDto> = emptyList(),
    @OptIn(ExperimentalSerializationApi::class)
    @EncodeDefault(EncodeDefault.Mode.NEVER)
    val pauses: List<PauseDto> = emptyList(),
    /** Sent only when the chip changed during the recording (since v1.2). */
    @OptIn(ExperimentalSerializationApi::class)
    @EncodeDefault(EncodeDefault.Mode.NEVER)
    @SerialName("language_marks") val languageMarks: List<LanguageMarkDto> = emptyList(),
    /** Who the call was with, when the phone saw it (since v1.2). */
    @OptIn(ExperimentalSerializationApi::class)
    @EncodeDefault(EncodeDefault.Mode.NEVER)
    val caller: CallerDto? = null,
    /**
     * Audio only (2.0.0-j): false keeps it as audio, with no transcript started (Save audio after a call); left out
     * when null, so the server transcribes as before.
     */
    @OptIn(ExperimentalSerializationApi::class)
    @EncodeDefault(EncodeDefault.Mode.NEVER)
    val transcribe: Boolean? = null,
    /**
     * A person picked this project for this recording (2.0.0-dt), so the project's share links show it. Left out when false:
     * then it came in by itself, and they show it only after the project's yes ([com.echoledger.mobile.ui.LinkYes]).
     */
    @OptIn(ExperimentalSerializationApi::class)
    @EncodeDefault(EncodeDefault.Mode.NEVER)
    @SerialName("client_picked") val clientPicked: Boolean = false
)

/** Caller names (since v1.2): who a recording was with and where the phone saw the name. */
@Serializable
data class CallerDto(val name: String? = null, val number: String? = null, val source: String? = null)

/** One streaming period (socket open → close) for `POST /api/usage` (since v1.1). */
@Serializable
data class UsageReport(
    @SerialName("report_id") val reportId: String,
    @SerialName("use_case") val useCase: String,
    val provider: String,
    @SerialName("session_id") val sessionId: String? = null,
    @SerialName("streamed_ms") val streamedMs: Long,
    val channels: Int,
    @SerialName("ended_at") val endedAt: String? = null,
    /**
     * The `grant_id` of the token the period streamed under (API 2.0.0-bx): the report counts against that grant, and a
     * 0 ms one settles a token never used. Left out when null (an older server's token), so it is matched by time.
     */
    @SerialName("grant_id") val grantId: String? = null,
    /**
     * Whose report it is: the pairing that got its token, kept with it on this phone (the queue, the checkpoints) and
     * never sent ([com.echoledger.mobile.net.ApiClient.reportUsage] leaves it out). Null for a report queued before it
     * was kept, which goes with any pairing, as before.
     */
    val account: UsageAccount? = null
) {
    /** Whether the pairing [current] may send it: its own, or one with no account kept. */
    fun goesWith(current: UsageAccount?): Boolean = account == null || account.same(current)
}

/**
 * Whose a usage report is: the server and this phone's device there, which the server gives back to the same person on
 * this install and to nobody else (and whose grants a report's `grant_id` names). A report is sent only by the pairing
 * whose token got its grant; after a sign-out it waits on this phone for that account to sign in again, as a recording
 * made under another account waits ([com.echoledger.mobile.core.Owner]).
 */
@Serializable
data class UsageAccount(val server: String, val device: String) {
    fun same(other: UsageAccount?): Boolean = other != null && server.equals(other.server, ignoreCase = true) && device == other.device

    companion object {
        /** The pairing of [server] and [device]; null while either is missing (not paired). */
        fun of(server: String?, device: String?): UsageAccount? =
            if (server.isNullOrBlank() || device.isNullOrBlank()) null else UsageAccount(server.trim().trimEnd('/'), device)
    }
}

/** `POST /api/recordings/{id}/complete`: `ready` or `assembling`. */
@Serializable
data class CompleteAnswer(val status: String = "assembling")

@Serializable
data class RecordingUpload(val id: String, val role: String, val upload: UploadState)

@Serializable
data class LibraryItem(
    val id: String,
    @SerialName("client_ref") val clientRef: String? = null,
    val deleted: Boolean = false,
    @SerialName("source_device") val sourceDevice: String? = null,
    @SerialName("source_device_label") val sourceDeviceLabel: String? = null,
    @SerialName("source_app") val sourceApp: String? = null,
    @SerialName("source_app_label") val sourceAppLabel: String? = null,
    val device: NamedRef? = null,
    val client: NamedRef? = null,
    val title: String? = null,
    /** The server wrote this title from what was said (since v1.5); a title a person set is false and never replaced. */
    @SerialName("title_auto") val titleAuto: Boolean = false,
    /**
     * Where [title] came from (2.0.0-k): "own" (the person's rename), "person" ("Call with …"), "auto" (from what was
     * said) or "app" (the app's name for an untitled recording); null from an older server.
     */
    @SerialName("title_source") val titleSource: String? = null,
    @SerialName("started_at") val startedAt: String? = null,
    @SerialName("duration_ms") val durationMs: Long? = null,
    val status: String? = null,
    val transcript: TranscriptSummary? = null,
    @SerialName("updated_at") val updatedAt: String,
    /** Bookmarks on the recording and the distinct tags among them (since v1.1). */
    @SerialName("marker_count") val markerCount: Int = 0,
    val tags: List<String> = emptyList(),
    /** Pinned to the top and the recording's labels (since v1.1, B15). */
    val pinned: Boolean = false,
    val labels: List<String> = emptyList(),
    /** Never deleted by the retention rules (B17). */
    val keep: Boolean = false,
    /** The recording's language chip, "UR+EN" (since v1.1.2). */
    @SerialName("language_chip") val languageChip: String? = null,
    /** The language chosen for the recording (since v1.1.2); null = automatic. */
    val language: String? = null,
    /** Whether this user has opened it (since v1.3); false shows the unopened dot, null (an older server) does not. */
    val opened: Boolean? = null,
    /** How it got its project (since v1.5): "user", "contact", "rule", or null (No project). */
    @SerialName("filed_by") val filedBy: String? = null,
    /** Screen moments kept during the meeting (since v1.5); null from an older server. */
    @SerialName("screen_count") val screenCount: Int? = null,
    /** The person flagged it (contract 2.0.0-i). */
    val important: Boolean = false,
    /** The colours of its labels that have one, `{label: "#rrggbb"}` (contract 2.0.0-i). */
    @SerialName("label_colors") val labelColors: Map<String, String> = emptyMap(),
    /** When retention moves it to Trash (contract 2.0.0-i); null when kept forever or still recording. */
    @SerialName("expires_at") val expiresAt: String? = null,
    /** Since 2.0.0-am (STO-A): what retention deletes at [expiresAt], "audio" or "all"; null without a date. */
    @SerialName("expires_scope") val expiresScope: String? = null,
    /**
     * Since 2.0.0-al: when its audio went to Trash, by retention (STO-A) or Free up space (STO-C); the transcript stays.
     * Null while it has audio.
     */
    @SerialName("audio_deleted_at") val audioDeletedAt: String? = null,
    /** An audio-only recording (2.0.0-j): the plan minutes its transcript would use and the month's minutes left. */
    @SerialName("transcribe_estimate") val transcribeEstimate: TranscribeEstimateDto? = null,
    /** When it ended; null while still recording. */
    @SerialName("ended_at") val endedAt: String? = null,
    /** Its value in the Library's Source, Status and Language filters, as the server works them out (2.0.0-p). */
    val facets: ItemFacetsDto? = null,
    /** When the current upload or transcript attempt began (2.0.0-p): Needs you's 24 hours count from it. */
    @SerialName("processing_since") val processingSince: String? = null
)

/**
 * One of My views (contract 2.0.0-p "Saved views"): a saved filter set with a name, the search and how the list is
 * shown. [filters] is read forgivingly ([com.echoledger.mobile.core.LibraryFilterSet.read]); `[]` is no filter too.
 */
@Serializable
data class SavedViewDto(
    val id: String,
    val name: String,
    val filters: kotlinx.serialization.json.JsonElement? = null,
    val search: String? = null,
    val sort: String? = null,
    val group: String? = null,
    val density: String? = null,
    val position: Int = 0,
    @SerialName("client_ref") val clientRef: String? = null
)

/** `GET /api/views` and `PUT /api/views/order`: the views in their order, and the version they are. */
@Serializable
data class SavedViewsAnswer(
    val data: List<SavedViewDto> = emptyList(),
    @SerialName("views_version") val viewsVersion: Long = 0,
    val limit: Int = 30
)

/** `POST /api/views` and `PATCH /api/views/{id}`: the view as it is now. */
@Serializable
data class SavedViewAnswer(val data: SavedViewDto, @SerialName("views_version") val viewsVersion: Long = 0)

/** `DELETE /api/views/{id}`. */
@Serializable
data class SavedViewDeleted(val id: String? = null, @SerialName("views_version") val viewsVersion: Long = 0)

/**
 * A library item's `facets` (contract 2.0.0-p): the apps count with these instead of working them out again. [kind] (since
 * 2.0.0-q): `call`, `meeting`, `voice_note` or `other` ("The Library's kinds"). [state] (since 2.0.0-r): its state in
 * the glossary's words (`waiting`, `waiting_to_upload`…), which decides whether a call is waiting (2.0.0-z).
 */
@Serializable
data class ItemFacetsDto(
    val source: String? = null,
    val status: String? = null,
    val language: String? = null,
    val kind: String? = null,
    val state: String? = null
)

@Serializable
data class NamedRef(val id: String, val name: String, val color: String? = null, val avatar: String? = null)

@Serializable
data class TranscriptSummary(
    @SerialName("final_status") val finalStatus: String? = null,
    @SerialName("final_transcript_id") val finalTranscriptId: String? = null,
    @SerialName("live_available") val liveAvailable: Boolean = false,
    @SerialName("live_transcript_id") val liveTranscriptId: String? = null,
    val preview: String? = null,
    /** The language the final transcript came back in (since v1.1.2). */
    @SerialName("final_language") val finalLanguage: String? = null,
    /** Why the final transcript failed (since v1.1.2); `no_audio`: the recording has no sound. */
    @SerialName("final_error_code") val finalErrorCode: String? = null,
    /** The other version (since v1.2): the previous transcript after "Re-transcribe as", or a second engine's run. */
    @SerialName("alternate_transcript_id") val alternateTranscriptId: String? = null,
    @SerialName("alternate_status") val alternateStatus: String? = null,
    @SerialName("alternate_language") val alternateLanguage: String? = null,
    /** Parts done of all parts while a long recording is transcribed in pieces (since v1.2). */
    @SerialName("final_progress") val finalProgress: ProgressDto? = null,
    /** The views of the finished transcript (since v1.5): being made and how far, for "Improving Roman Urdu… 60%". */
    val views: RowViewsDto? = null,
    /** Which words [preview] is in (contract 2.0.0-n): "roman", "urdu", "english" or "original" (the default view once ready). */
    @SerialName("preview_view") val previewView: String? = null
)

/** A Library row's views (since v1.5, Phase 1C): `{"status": "making", "default": "roman", "progress": {"roman": {…}}}`. */
@Serializable
data class RowViewsDto(val status: String = "none", val default: String = "original", val progress: Map<String, ProgressDto> = emptyMap())

/**
 * Parts done of all parts while a recording is transcribed (since v1.2 for runs in pieces, since v1.5 for every run), and
 * the seconds left from the engine's measured speed (null until the server has a measure). Also lines done of lines of a
 * view being made (`views.progress`, since v1.5).
 */
@Serializable
data class ProgressDto(val done: Int = 0, val total: Int = 0, @SerialName("eta_seconds") val etaSeconds: Long? = null)

/** `GET /api/me/entitlements` (since v1.6, P1): what this person's plan allows; the server alone decides. */
@Serializable
data class EntitlementsDto(
    val plan: EntitlementPlanDto = EntitlementPlanDto(),
    val features: Map<String, FeatureDto> = emptyMap(),
    val limits: Map<String, LimitDto> = emptyMap(),
    val engines: List<String> = emptyList(),
    @SerialName("transcription_key") val transcriptionKey: TranscriptionKeyDto? = null,
    @SerialName("upgrade_request") val upgradeRequest: UpgradeRequestDto? = null,
    val plans: List<PlanOfferDto> = emptyList(),
    /** Since 1.9.0-v (V23-15): Call Assistant's tiers and features on this plan; null from an older server. */
    @SerialName("call_assistant") val callAssistant: CallAssistantDto? = null
)

@Serializable
data class EntitlementPlanDto(
    val key: String = "",
    val name: String = "",
    val badge: String = "",
    val color: String? = null,
    @SerialName("expires_at") val expiresAt: String? = null,
    @SerialName("trial_minutes_left") val trialMinutesLeft: Long = 0,
    /** Since 2.0.0-cw: on this plan (the free one, with minutes) the person's own key is used once the month's minutes are used up. */
    @SerialName("own_key_after_minutes") val ownKeyAfterMinutes: Boolean = false,
    /** Since 2.0.0-ap: the plan approved to start when this one ends, or null. */
    val next: PlanNextDto? = null,
    /** Since 2.2: the free Pro trial while it runs, else null. */
    val trial: PlanTrialDto? = null,
    /** Since 2.0.0-bt: the free trial an app sign-up may still start on the console's trial page, else null. */
    @SerialName("trial_offer") val trialOffer: TrialOfferDto? = null
)

/**
 * Since 2.0.0-bt (`plan.trial_offer`): an app sign-up's free trial, started on the console's page (`/app/trial`, where the
 * anti-bot check runs): its address, its days and the plan it gives.
 */
@Serializable
data class TrialOfferDto(val url: String = "", val days: Int = 0, val plan: String = "")

/** Since 2.2 (`plan.trial`): the free Pro trial's days left and the plan it goes back to. */
@Serializable
data class PlanTrialDto(@SerialName("days_left") val daysLeft: Int = 0, val after: String? = null)

/** Since 2.0.0-ap (`plan.next`, the preview's `waiting`): a plan change approved and waiting to start. */
@Serializable
data class PlanNextDto(
    val key: String = "",
    val name: String = "",
    @SerialName("starts_at") val startsAt: String? = null,
    val until: String? = null
)

@Serializable
data class FeatureDto(
    val enabled: Boolean = true,
    val name: String = "",
    val description: String = "",
    val cost: String = "free",
    @SerialName("lowest_plan") val lowestPlan: String? = null
)

/**
 * One limit of the plan. Since 1.9.0-v (V23-15) `limits.go_deeper` and `limits.get_ready` count in units, so `used` may
 * be a fraction (a Best answer is 2.5): [used] keeps its whole part, as every other limit's, and [usedUnits] the count as
 * sent ([LimitDtoSerializer]); a fraction never fails the whole answer.
 */
@OptIn(ExperimentalSerializationApi::class)
@kotlinx.serialization.KeepGeneratedSerializer
@Serializable(with = LimitDtoSerializer::class)
data class LimitDto(
    val limit: Long? = null,
    val used: Long? = null,
    @SerialName("resets_at") val resetsAt: String? = null,
    /** The count as the server sent it when it is not whole (units), else null. */
    @SerialName("used_units") val usedUnits: Double? = null
)

/** Reads a limit whose `limit` or `used` is a fraction: the whole part in the number, the count itself in `used_units`. */
@OptIn(ExperimentalSerializationApi::class)
object LimitDtoSerializer : kotlinx.serialization.json.JsonTransformingSerializer<LimitDto>(LimitDto.generatedSerializer()) {
    override fun transformDeserialize(element: JsonElement): JsonElement {
        val o = element as? kotlinx.serialization.json.JsonObject ?: return element
        var out: Map<String, JsonElement> = o
        for (key in listOf("limit", "used")) {
            val n = o[key] as? kotlinx.serialization.json.JsonPrimitive ?: continue
            if (n is kotlinx.serialization.json.JsonNull || n.isString || n.content.toLongOrNull() != null) continue
            val units = n.content.toDoubleOrNull()?.takeIf { it.isFinite() }
            out = if (units == null) {
                out - key
            } else {
                val whole = out + (key to kotlinx.serialization.json.JsonPrimitive(kotlin.math.floor(units).toLong()))
                if (key == "used") whole + ("used_units" to kotlinx.serialization.json.JsonPrimitive(units)) else whole
            }
        }
        return if (out === o) o else kotlinx.serialization.json.JsonObject(out)
    }
}

/**
 * `call_assistant` of the entitlements (1.9.0-v, V23-15): the Go deeper and Get ready tiers this plan has, and its
 * features (`screen_help`, `project_folder`). Absent on an older server.
 */
@Serializable
data class CallAssistantDto(val tiers: List<String> = emptyList(), val features: List<String> = emptyList(), val trial: Boolean = false)

@Serializable
data class TranscriptionKeyDto(val provider: String = "groq", val set: Boolean = false, val last4: String? = null)

@Serializable
data class UpgradeRequestDto(
    val id: String,
    val plan: String,
    val status: String = "pending",
    val message: String? = null,
    @SerialName("payment_instructions") val paymentInstructions: String? = null,
    val reply: String? = null,
    @SerialName("created_at") val createdAt: String? = null,
    @SerialName("decided_at") val decidedAt: String? = null,
    @SerialName("approved_plan") val approvedPlan: String? = null,
    @SerialName("approved_until") val approvedUntil: String? = null,
    /** Since v1.6.2: the promo code used, its discount and what is left to pay. */
    @SerialName("promo_code") val promoCode: String? = null,
    val percent: Int? = null,
    @SerialName("amount_due") val amountDue: String? = null,
    /** Since v1.7 (docs/API.md "Payment receipts"): the code to put in the transfer, the amount in rupees, how to pay. */
    @SerialName("reference_code") val referenceCode: String? = null,
    @SerialName("amount_due_pkr") val amountDuePkr: Long? = null,
    val payment: PaymentDto? = null,
    val timeline: List<TimelineStepDto> = emptyList(),
    /** Since 2.0.0-ap: `higher` or `lower` as it was when asked (null for storage and older requests), and when it starts. */
    val change: String? = null,
    @SerialName("starts_at") val startsAt: String? = null
) {
    /** Where the request stands; an older server sends no `payment`, so it is worked out from `status`. */
    val stage: String
        get() = payment?.stage ?: when (status) {
            "approved" -> "approved"
            "declined" -> "declined"
            else -> "awaiting_payment"
        }

    /** Waiting on the person or on staff: no Upgrade buttons then (docs/DESIGN_SYSTEM.md "Settings"). */
    val open: Boolean get() = stage in OPEN_STAGES

    companion object {
        val OPEN_STAGES = setOf("awaiting_payment", "in_review", "needs_receipt")
    }
}

@Serializable
data class PaymentDto(
    val stage: String = "awaiting_payment",
    val accounts: List<PaymentAccountDto> = emptyList(),
    val note: String? = null,
    @SerialName("review_hours") val reviewHours: String? = null,
    @SerialName("paid_at") val paidAt: String? = null,
    val reference: String? = null,
    @SerialName("payer_name") val payerName: String? = null,
    @SerialName("proof_request") val proofRequest: ProofRequestDto? = null,
    val proofs: List<ProofDto> = emptyList(),
    @SerialName("max_proofs") val maxProofs: Int = 3,
    @SerialName("max_bytes") val maxBytes: Long = 5_242_880,
    val accepts: List<String> = listOf("image/jpeg", "image/png", "image/webp", "application/pdf")
)

/**
 * One account to pay into. Since 2.0.0-bw each has a [method]: `bank` (as before) or `jazzcash` (a JazzCash mobile
 * account: [title] its name, [accountNumber] 03 and 9 digits, no branch or IBAN). An older server sends none: a bank.
 */
@Serializable
data class PaymentAccountDto(
    val bank: String? = null,
    val branch: String? = null,
    val title: String? = null,
    @SerialName("account_number") val accountNumber: String? = null,
    val iban: String? = null,
    val method: String? = null
) {
    val isJazzCash: Boolean get() = method == JAZZCASH

    companion object {
        const val BANK = "bank"
        const val JAZZCASH = "jazzcash"
    }
}

@Serializable
data class ProofRequestDto(val note: String? = null, val at: String? = null)

@Serializable
data class ProofDto(
    val id: String,
    val kind: String = "image",
    val mime: String? = null,
    val name: String? = null,
    val bytes: Long = 0,
    val width: Int? = null,
    val height: Int? = null,
    @SerialName("created_at") val createdAt: String? = null,
    val locked: Boolean = false,
    @SerialName("thumb_url") val thumbUrl: String? = null,
    @SerialName("file_url") val fileUrl: String? = null
)

@Serializable
data class ProofResponse(val data: ProofDto)

@Serializable
data class TimelineStepDto(val step: String, val at: String? = null)

/** `POST /api/promo-codes/check` (since v1.6.2): what a promo code does for its one plan. */
@Serializable
data class PromoCheckDto(
    val code: String,
    val plan: String,
    @SerialName("plan_name") val planName: String = "",
    val percent: Int = 0,
    val price: String? = null,
    @SerialName("final_price") val finalPrice: String? = null,
    val free: Boolean = false,
    val months: Int = 1
)

@Serializable
data class PlanOfferDto(
    val key: String,
    val name: String,
    val badge: String = "",
    val color: String? = null,
    val price: String? = null,
    val description: String? = null,
    val features: List<String> = emptyList(),
    val limits: Map<String, Long?> = emptyMap(),
    /** Since v1.7: the price in whole rupees and as shown ("Rs 2,999 a month"). */
    @SerialName("price_pkr") val pricePkr: Long? = null,
    @SerialName("price_text") val priceText: String? = null,
    /** Since 2.0.0-ap: where this plan is from the one in use, `current`, `higher` or `lower`; null on an older server. */
    val change: String? = null
)

/**
 * `GET /api/v1/plan-change?plan=` (since 2.0.0-ap, docs/API.md "Changing plan"): what moving to a plan would do. It
 * changes nothing; the apps show it before a lower plan is asked for.
 */
@Serializable
data class PlanChangeDto(
    val plan: PlanOfferDto? = null,
    val change: String = "",
    val current: PlanChangeCurrentDto? = null,
    /** false: this person may not ask for any plan change (`403 not_allowed`). */
    val allowed: Boolean = true,
    /** false: nothing to pay, the request is approved at once. */
    val payment: Boolean = true,
    /** When a lower plan would start; null: once approved. */
    @SerialName("starts_at") val startsAt: String? = null,
    /** A change already waiting to start (a request is then `409 plan_change_waiting`). */
    val waiting: PlanNextDto? = null,
    val storage: PlanChangeStorageDto = PlanChangeStorageDto(),
    @SerialName("monthly_minutes") val monthlyMinutes: PlanChangeUseDto = PlanChangeUseDto(),
    val devices: PlanChangeUseDto = PlanChangeUseDto(),
    val seats: PlanChangeUseDto = PlanChangeUseDto(),
    @SerialName("retention_days") val retentionDays: PlanChangeKeepDto = PlanChangeKeepDto(),
    /** true: the request needs `confirm_retention` (a lower plan that keeps recordings for fewer days). */
    @SerialName("needs_confirm") val needsConfirm: Boolean = false,
    @SerialName("features_lost") val featuresLost: List<String> = emptyList()
)

@Serializable
data class PlanChangeResponse(val data: PlanChangeDto)

/** `{"data": <request>}` (`POST /api/v1/plan-change/cancel`). */
@Serializable
data class UpgradeRequestResponse(val data: UpgradeRequestDto)

@Serializable
data class PlanChangeCurrentDto(val key: String = "", val name: String = "", @SerialName("expires_at") val expiresAt: String? = null)

@Serializable
data class PlanChangeStorageDto(
    @SerialName("used_bytes") val usedBytes: Long = 0,
    @SerialName("total_bytes") val totalBytes: Long? = null,
    val over: Boolean = false,
    @SerialName("over_bytes") val overBytes: Long = 0,
    /** The new plan takes no storage add-ons (the person's own run until they end). */
    @SerialName("addons_lost") val addonsLost: Boolean = false
)

/** Minutes, devices or seats: what is used now against the new plan's limit (null: no limit). */
@Serializable
data class PlanChangeUseDto(val used: Long = 0, val limit: Long? = null, val over: Boolean = false)

/** How long recordings are kept now and on the new plan (null: never deleted), and what would move to Trash today. */
@Serializable
data class PlanChangeKeepDto(
    val now: Long? = null,
    val new: Long? = null,
    val shorter: Boolean = false,
    val scope: String = "all",
    val recordings: Long = 0,
    val bytes: Long = 0,
    @SerialName("warn_days") val warnDays: Int = 3,
    @SerialName("trash_days") val trashDays: Int = 7,
    /** A ready sentence in the person's app language, shown as it is. */
    val message: String? = null
)

/** `POST /api/auth/start` (since v1.6): whether the email has an account, and what it can sign in with. */
@Serializable
data class AuthStartDto(
    val account: String = "existing",
    val methods: List<String> = emptyList(),
    @SerialName("sign_up") val signUp: Boolean = false
)

/** `POST /api/auth/code` (since v1.6): a code was emailed; again after [resendAfter] s, valid [expiresIn] s. */
@Serializable
data class CodeSentDto(@SerialName("resend_after") val resendAfter: Int = 60, @SerialName("expires_in") val expiresIn: Int = 600)

/** `POST /api/auth/code/verify` for a new email (since v1.6): the name and Terms come next. */
@Serializable
data class SignUpNextDto(val next: String = "profile", @SerialName("sign_up_token") val signUpToken: String)

/** `GET /api/auth/options` (since v1.5, Phase 1C): what the sign-in screen offers on this server. */
@Serializable
data class AuthOptionsDto(
    val password: Boolean = true,
    val google: Boolean = false,
    @SerialName("sign_up") val signUp: Boolean = false,
    @SerialName("sign_up_url") val signUpUrl: String? = null,
    @SerialName("reset_url") val resetUrl: String? = null,
    @SerialName("browser_sign_in") val browserSignIn: Boolean = true,
    /** Since 2.0.0-l: what a new password needs, so the phone can say so before sending; the server still decides. */
    @SerialName("password_rules") val passwordRules: PasswordRulesDto? = null
)

@Serializable
data class CreateSessionResponse(
    val session: LibraryItem,
    val recordings: List<RecordingUpload>,
    @SerialName("required_artifacts") val requiredArtifacts: List<String> = emptyList()
)

@Serializable
data class LibraryResponse(
    val data: List<LibraryItem>,
    @SerialName("next_cursor") val nextCursor: String? = null,
    @SerialName("server_time") val serverTime: String,
    /** Changes whenever the person's saved views change (2.0.0-p); null from an older server. */
    @SerialName("views_version") val viewsVersion: Long? = null
)

@Serializable
data class SegmentDto(
    val channel: Int,
    val speaker: String,
    @SerialName("start_ms") val startMs: Long,
    @SerialName("end_ms") val endMs: Long,
    val text: String,
    /** Word timings when the engine gave them; never sent by the phone. */
    @OptIn(ExperimentalSerializationApi::class)
    @EncodeDefault(EncodeDefault.Mode.NEVER)
    val words: List<WordDto> = emptyList(),
    /**
     * The language this line was heard in (since 2.0.0-o: `ur`, `en`, `ar`…), null when the engine did not say; the
     * page can skip a language's lines (null lines always show). Sent with live captions only when known.
     */
    @OptIn(ExperimentalSerializationApi::class)
    @EncodeDefault(EncodeDefault.Mode.NEVER)
    val language: String? = null,
    /** The engine was not sure of this line (since v1.2); kept as heard. Never sent by the phone. */
    @OptIn(ExperimentalSerializationApi::class)
    @EncodeDefault(EncodeDefault.Mode.NEVER)
    val uncertain: Boolean = false,
    /** Double-check: what a second engine heard on this line when it disagreed (since v1.2). Never sent by the phone. */
    @OptIn(ExperimentalSerializationApi::class)
    @EncodeDefault(EncodeDefault.Mode.NEVER)
    val check: SegmentCheckDto? = null
)

/** What a second engine heard on a line (Double-check): shown under it, never merged into the transcript. */
@Serializable
data class SegmentCheckDto(val provider: String = "", val label: String = "", val text: String = "")

@Serializable
data class WordDto(
    val text: String = "",
    @SerialName("start_ms") val startMs: Long = 0,
    @SerialName("end_ms") val endMs: Long = 0,
    /** 0-1 when the engine scored the word (since v1.2: below [com.echoledger.mobile.core.Uncertain.BELOW] it is uncertain). */
    val confidence: Double? = null
)

/** One transcript match of `GET /api/search` (since v1.1): jump to `start_ms`; highlights are [start, length]. */
@Serializable
data class SearchHitDto(
    @SerialName("transcript_id") val transcriptId: String,
    @SerialName("segment_index") val segmentIndex: Int = 0,
    @SerialName("start_ms") val startMs: Long = 0,
    val speaker: String = "",
    val snippet: String = "",
    val highlights: List<List<Int>> = emptyList()
)

@Serializable
data class SearchItemDto(
    val session: LibraryItem,
    val hits: List<SearchHitDto> = emptyList(),
    @SerialName("hit_count") val hitCount: Int = 0
)

@Serializable
data class SearchResponse(val data: List<SearchItemDto> = emptyList(), @SerialName("next_page") val nextPage: Int? = null)

/** A view-only share link (since v1.1); `url` only right after it was made. */
@Serializable
data class ShareLinkDto(
    val id: String,
    val active: Boolean = false,
    val url: String? = null,
    @SerialName("expires_at") val expiresAt: String? = null,
    @SerialName("revoked_at") val revokedAt: String? = null,
    @SerialName("view_count") val viewCount: Int = 0,
    @SerialName("has_password") val hasPassword: Boolean = false,
    @SerialName("include_audio") val includeAudio: Boolean = false,
    @SerialName("created_at") val createdAt: String? = null,
    /** Since v1.5: a recording's or a project's link, who may open it, and whether files can be downloaded. */
    val kind: String = "session",
    @SerialName("session_id") val sessionId: String? = null,
    @SerialName("client_id") val clientId: String? = null,
    val audience: String = "public",
    /** Null unless the link is for chosen people. */
    val people: List<String>? = null,
    @SerialName("allow_download") val allowDownload: Boolean? = null,
    @SerialName("last_viewed_at") val lastViewedAt: String? = null,
    /** Only in a project's Members (since 2.0.0-bp): the project it sits in whose link this is; null for its own. */
    val project: MemberProjectDto? = null
)

/** A project a project sits in, as Members names it (since 2.0.0-bp). */
@Serializable
data class MemberProjectDto(val id: String, val name: String)

/** Why a person can open a project: `sent` or `link`, of it ([project] null) or of a project it sits in. */
@Serializable
data class MemberWayDto(val via: String, val project: MemberProjectDto? = null)

/** A person who can open a project (since 2.0.0-bp); a link's people have only [email]. */
@Serializable
data class ProjectMemberDto(
    val name: String? = null,
    val email: String? = null,
    @SerialName("avatar_color") val avatarColor: Int? = null,
    val ways: List<MemberWayDto> = emptyList()
)

/** `GET /api/clients/{id}/members` (since 2.0.0-bp): everyone besides you, and the open links that open it. */
@Serializable
data class ProjectMembersResponse(
    val people: List<ProjectMemberDto> = emptyList(),
    val links: List<ShareLinkDto> = emptyList(),
    /** Since 2.0.0-dt: its links also show what came in by itself; null from an older server. */
    @SerialName("link_yes") val linkYes: Boolean? = null,
    /** How many recordings right in it wait for that yes; 0 once it is said. */
    @SerialName("link_waits") val linkWaits: Int = 0,
    /** One waits, or a caller, a rule or a request link may bring one. */
    @SerialName("link_asks") val linkAsks: Boolean = false
)

@Serializable
data class ShareResponse(val data: ShareLinkDto)

@Serializable
data class ShareListResponse(val data: List<ShareLinkDto> = emptyList())

@Serializable
data class TranscriptDto(
    val id: String,
    val kind: String,
    val provider: String,
    val status: String,
    val language: String? = null,
    val text: String? = null,
    val segments: List<SegmentDto> = emptyList(),
    /** Set only when `status` is `failed`: the reason, written for the user. */
    val error: String? = null,
    /** Machine-readable reason of a failure (`no_audio`, `provider_rejected`, `budget_exceeded`, ...). */
    @SerialName("error_code") val errorCode: String? = null,
    /** Parts done of all parts while it is being made in pieces (since v1.2). */
    val progress: ProgressDto? = null,
    /** Show as: the views this transcript can have and whether they are made (since v1.2). */
    val views: ViewsSummaryDto? = null,
    /** Likely mishearings Claude flagged with the client's vocabulary (since 1.4); nothing changes until accepted. */
    val suggestions: List<SuggestionDto> = emptyList(),
    /**
     * Since v1.5: an Urdu or Auto recording made by a lower-ranked engine (the preferred one stayed unavailable or
     * refused it): "Backup engine — Re-transcribe?". [backupReason] is `waited` or `rejected`.
     */
    @SerialName("backup_engine") val backupEngine: Boolean = false,
    @SerialName("backup_reason") val backupReason: String? = null,
    /** Since v1.5: while an Urdu or Auto transcript waits for its preferred engine (`rate_limited` or `unavailable`). */
    @SerialName("retry_at") val retryAt: String? = null,
    @SerialName("retry_reason") val retryReason: String? = null,
    @SerialName("provider_label") val providerLabel: String? = null,
    /**
     * Only in the answer to a line's edit (`PATCH /api/transcripts/{id}`, since v1.4), for a recording in a project: the
     * words the edit changed that could become "Always write X as Y" for the project; empty otherwise.
     */
    val learn: List<LearnOfferDto> = emptyList()
)

/** "Always write [from] as [to] for [clientName]?" after an edit (since v1.4). */
@Serializable
data class LearnOfferDto(
    val from: String,
    val to: String,
    @SerialName("client_id") val clientId: String? = null,
    @SerialName("client_name") val clientName: String? = null
)

/**
 * What a new "Always write X as Y" did besides. [remembered] comes while md_people is on: "listed", the name is also among
 * the person's own words, which a live call listens for; "full", those are full; null, it is no name.
 */
@Serializable
data class ReplacementSavedDto(val remembered: String? = null)

@Serializable
data class SuggestionDto(val id: Int, val index: Int, val from: String, val to: String, val reason: String = "")

/** Show as (since v1.2): `roman` and/or `english`, and `status` unavailable | none | making | ready | failed. */
@Serializable
data class ViewsSummaryDto(
    val available: List<String> = emptyList(),
    val status: String = "unavailable",
    val default: String = "original",
    /** While views are being made (since v1.5): lines done of lines per view, `{"roman": {"done": 12, "total": 20}}`. */
    val progress: Map<String, ProgressDto> = emptyMap()
)

/**
 * `GET /api/transcripts/{id}/views` (since v1.2): the reading views, each a list aligned with the segments (null for an
 * empty line); `arabic` only where the server offers it. The transcript itself never changes.
 */
@Serializable
data class TranscriptViewsDto(
    val status: String = "none",
    val available: List<String> = emptyList(),
    val roman: List<String?>? = null,
    val english: List<String?>? = null,
    val urdu: List<String?>? = null,
    val arabic: List<String?>? = null,
    val model: String? = null,
    val error: String? = null,
    /** Lines shown with their original words in a view because the view failed the checks twice (since v1.3). */
    val kept: Map<String, List<Int>> = emptyMap(),
    /**
     * Lines whose number, amount, percent, date or time still differs from what was said: view → line → what to check
     * ([com.echoledger.mobile.core.ViewChecks]). Empty when every line agrees, and from a server without the check.
     */
    val check: Map<String, Map<String, List<ViewCheckDto>>> = emptyMap(),
    /** While being made (since v1.5): lines done of lines per view. */
    val progress: Map<String, ProgressDto> = emptyMap()
)

/**
 * One thing to check in a view's line. [kind]: amount, percent, number, duration, time, date, month or code. [heard] is
 * the original's words (null when the translation added it), [shown] the view's (null when it left it out), and [at] where
 * [shown] stands in the view's line, `[start, end)` in UTF-16 units, as Kotlin counts.
 */
@Serializable
data class ViewCheckDto(val kind: String = "amount", val heard: String? = null, val shown: String? = null, val at: List<Int>? = null)

/** The part of GET /api/sessions/{id} the app needs: a temporary signed URL to stream the decrypted recording. */
@Serializable
data class SessionDetailDto(
    @SerialName("playback_url") val playbackUrl: String? = null,
    /** Bookmarks on the recording, in time order (since v1.1). */
    val markers: List<SessionMarkerDto> = emptyList(),
    /** Renamed speakers: label in the segments → name (since v1.1). */
    @SerialName("speaker_names") val speakerNames: Map<String, String> = emptyMap(),
    /** The recording's files (the primary one first): their size for Details. */
    val recordings: List<RecordingFileDto> = emptyList(),
    /** The person or project it is filed under; null: none. */
    val client: NamedRef? = null,
    /** When its audio went to the Trash (since 2.0.0-al), also after that was emptied; null: it did not. */
    @SerialName("audio_deleted_at") val audioDeletedAt: String? = null,
    /** While it is `recording` or `uploading`, a file may still come. */
    val status: String? = null
) {
    /** Where its sound is, for when there is no address to play it from. Once the Trash is emptied its day stays, its file does not. */
    val sound: SoundKept
        get() {
            val file = recordings.firstOrNull { it.role == "primary" } ?: recordings.firstOrNull()
            return when {
                audioDeletedAt != null -> if (file != null) SoundKept.Trash else SoundKept.Gone
                file?.status == "ready" -> SoundKept.Stored
                file == null && status != null && status != "recording" && status != "uploading" -> SoundKept.NoFile
                else -> SoundKept.None
            }
        }
}

/**
 * A recording's sound is kept on the server, in the Trash, deleted for good, or not there (yet, or any more). [NoFile]: there is
 * none and none is on its way, as in one's own copy of a film that somebody sent.
 */
enum class SoundKept { Stored, Trash, Gone, None, NoFile }

/** One of a recording's files in `GET /api/sessions/{id}`; [status] `ready` once all of it is there. */
@Serializable
data class RecordingFileDto(
    val id: String,
    val role: String = "primary",
    @SerialName("size_bytes") val sizeBytes: Long = 0,
    val status: String? = null
)

@Serializable
data class SessionMarkerDto(val id: String, @SerialName("at_ms") val atMs: Long, val tag: String? = null, val note: String? = null)

@Serializable
data class DeviceTranscript(val kind: String, val provider: String, val language: String?, val segments: List<SegmentDto>)

@Serializable
data class ClientDto(
    val id: String,
    val name: String,
    @SerialName("keyterm_count") val keytermCount: Int = 0,
    /** Client folder look (since v1.1, B15): `#rrggbb`, one emoji or two letters, listed first when pinned. */
    val color: String? = null,
    val avatar: String? = null,
    val pinned: Boolean = false,
    @SerialName("session_count") val sessionCount: Int = 0,
    /** The client's default language (since v1.1.2); null = the console default. */
    val language: String? = null,
    /** Since v1.5 (Projects): the folder it sits in (null = top level), its ancestors from the top, and counts. */
    @SerialName("parent_id") val parentId: String? = null,
    val path: List<NamedRef> = emptyList(),
    @SerialName("children_count") val childrenCount: Int = 0,
    @SerialName("nested_session_count") val nestedSessionCount: Int? = null,
    /** Since 2.0.0-ai (UX-09): when it was archived (ISO-8601), or null while it is not (and on an older server). */
    @SerialName("archived_at") val archivedAt: String? = null,
    /** Since 2.0.0-am (STO-A): its recordings are never deleted by retention. */
    @SerialName("keep_forever") val keepForever: Boolean = false,
    /** Since 2.0.0-cd (projects_v2): one of the 30 project icon names, or null for its initials. */
    val icon: String? = null,
    /** Since 2.0.0-cd: one of the 8 colour names, the name's default when none was chosen; null from an older server. */
    @SerialName("color_token") val colorToken: String? = null,
    /** Since 2.0.0-cd: the person picked [colorToken] (it no longer follows the name). */
    @SerialName("color_token_chosen") val colorTokenChosen: Boolean = false,
    /** Since 2.0.0-cd: one line, at most 140 characters, or null. */
    val description: String? = null,
    /** Since 2.0.0-cd: its documents, images and pasted instructions. */
    @SerialName("file_count") val fileCount: Int = 0,
    /** Since 2.0.0-cd: the newest recording, file or submission in it (ISO-8601), or null; Last activity sorts by it. */
    @SerialName("last_activity_at") val lastActivityAt: String? = null,
    /** Since 2.0.0-dt: its share links also show what came into it by itself; null from an older server. */
    @SerialName("link_yes") val linkYes: Boolean? = null
)

/**
 * A project's look as the picker sets it (2.0.0-cd): [icon] null is its initials, [colorToken] null goes back to the
 * name's default, [description] empty or null is none. All three are sent, so what the sheet shows is what is kept.
 */
data class ProjectLookEdit(val icon: String?, val colorToken: String?, val description: String?)

/** A filing rule of a project (since v1.5): "title" contains, "app" (a source_app), or a "contact". */
@Serializable
data class FilingRuleDto(val id: Long, val kind: String, val value: String, @SerialName("created_at") val createdAt: String? = null)

@Serializable
data class FilingRulesResponse(val data: List<FilingRuleDto> = emptyList())

@Serializable
data class FilingRuleResponse(val data: FilingRuleDto)

/** DELETE /api/clients/{id} (since v1.5): its recordings went to No project, its subfolders up a level. */
@Serializable
data class DeletedProjectAnswer(
    @SerialName("moved_sessions") val movedSessions: Int = 0,
    @SerialName("moved_projects") val movedProjects: Int = 0
)

/** Something a teammate sent (since v1.5): a recording or a project, read-only until saved. */
@Serializable
data class SharedItemDto(
    val id: String,
    val kind: String = "session",
    val from: SenderDto? = null,
    val note: String? = null,
    val title: String? = null,
    @SerialName("sent_at") val sentAt: String? = null,
    @SerialName("saved_at") val savedAt: String? = null,
    val session: LibraryItem? = null,
    val client: ClientDto? = null
)

/** A person shown beside an item; since 2.0.0-l with their picture ([avatarUrl] null: initials). */
@Serializable
data class SenderDto(
    val name: String? = null,
    val email: String? = null,
    @SerialName("avatar_url") val avatarUrl: String? = null,
    @SerialName("avatar_version") val avatarVersion: Long? = null
)

/** What you sent of a recording or a project (`GET /api/sent`, since v1.5). */
@Serializable
data class SentItemDto(
    val id: String,
    val kind: String = "session",
    val to: SenderDto? = null,
    val title: String? = null,
    val note: String? = null,
    @SerialName("sent_at") val sentAt: String? = null,
    @SerialName("saved_at") val savedAt: String? = null
)

@Serializable
data class SentListResponse(val data: List<SentItemDto> = emptyList())

@Serializable
data class SharedResponse(val data: List<SharedItemDto> = emptyList())

@Serializable
data class SentAnswer(val sent: Int = 0)

@Serializable
data class SavedSharedAnswer(
    @SerialName("session_id") val sessionId: String? = null,
    @SerialName("client_id") val clientId: String? = null,
    /** Since 2.0.0-dl: so many recordings of a project are not in the copy, for they have no transcript yet. */
    @SerialName("left_out") val leftOut: Int = 0
)

/** A "Request files" link (since v1.5): anyone with it can send files into No project or a project. */
@Serializable
data class RequestLinkDto(
    val id: String,
    val url: String? = null,
    val title: String? = null,
    @SerialName("client_id") val clientId: String? = null,
    @SerialName("expires_at") val expiresAt: String? = null,
    @SerialName("max_files") val maxFiles: Int? = null,
    @SerialName("max_mb") val maxMb: Int? = null,
    val received: Int = 0,
    @SerialName("revoked_at") val revokedAt: String? = null,
    /** Since 2.0.0-cc (flag request_messages): the longest message, in characters (1,000 to 50,000). */
    @SerialName("message_max_chars") val messageMaxChars: Int? = null,
    /** Since 2.0.0-cc: the longest voice note, in minutes (1 to 60). */
    @SerialName("voice_note_max_minutes") val voiceNoteMaxMinutes: Int? = null,
    @SerialName("name_required") val nameRequired: Boolean? = null,
    @SerialName("email_required") val emailRequired: Boolean? = null,
    /** Since 2.0.0-cc: how many submissions the link received (read only). */
    val submissions: Int? = null
) {
    /** Its message settings, as the server has them (the contract's defaults where an older server says nothing). */
    fun settings() = RequestSettings(
        messageMaxChars ?: RequestSettings.DEFAULT.messageMaxChars,
        voiceNoteMaxMinutes ?: RequestSettings.DEFAULT.voiceNoteMaxMinutes,
        nameRequired ?: false,
        emailRequired ?: false
    )
}

/**
 * A request link's message settings (2.0.0-cc, plans/REQUEST_MESSAGES.md D6): the longest message and voice note, and
 * whether the sender must give a name and an email address.
 */
data class RequestSettings(
    val messageMaxChars: Int = 20_000,
    val voiceNoteMaxMinutes: Int = 30,
    val nameRequired: Boolean = false,
    val emailRequired: Boolean = false
) {
    companion object {
        val DEFAULT = RequestSettings()

        /** The choices offered, inside the contract's ranges (1,000 to 50,000 characters, 1 to 60 minutes). */
        val MESSAGE_CHARS = listOf(1_000, 5_000, 10_000, 20_000, 50_000)
        val VOICE_MINUTES = listOf(1, 5, 10, 15, 30, 60)
    }
}

@Serializable
data class RequestLinksResponse(val data: List<RequestLinkDto> = emptyList())

@Serializable
data class RequestLinkResponse(val data: RequestLinkDto)

@Serializable
data class ClientResponse(val data: ClientDto)

@Serializable
data class BulkAnswer(val changed: Int = 0)

/**
 * The answer to marking many read or unread (contract 2.0.0-y): the ids it did and the ones it can't find. [done] null
 * is an older server's answer (its route doesn't exist): the app asks one recording at a time then.
 */
@Serializable
data class OpenedAnswer(val done: List<String>? = null, @SerialName("not_found") val notFound: List<String> = emptyList())

/** A Library item's `transcribe_estimate` (2.0.0-j); [minutesLeft] null: no limit. */
@Serializable
data class TranscribeEstimateDto(val minutes: Long = 0, @SerialName("minutes_left") val minutesLeft: Long? = null)

/** The transcript `POST /api/sessions/{id}/transcribe` started. */
@Serializable
data class StartedTranscriptDto(
    val id: String,
    val kind: String? = null,
    val provider: String? = null,
    val status: String? = null,
    val language: String? = null
)

@Serializable
data class SessionTranscribeAnswer(val session: LibraryItem, val transcript: StartedTranscriptDto)

@Serializable
data class TranscribeEstimateItem(val id: String, val minutes: Long = 0)

/** `POST /api/sessions/transcribe-estimate`: only the person's audio-only recordings among the ids are in [items]. */
@Serializable
data class TranscribeEstimateAnswer(
    val minutes: Long = 0,
    @SerialName("minutes_left") val minutesLeft: Long? = null,
    val items: List<TranscribeEstimateItem> = emptyList()
)

@Serializable
data class TranscribeSkipped(val id: String, val code: String? = null)

/** `POST /api/sessions/transcribe`: the ones started, the ones skipped (and why), the minutes they use. */
@Serializable
data class TranscribeManyAnswer(
    val started: List<String> = emptyList(),
    val skipped: List<TranscribeSkipped> = emptyList(),
    val minutes: Long = 0
)

/** `GET /api/activity` (since v1.1, B18): the activity centre. */
@Serializable
data class ActivityItemDto(
    val id: String,
    val kind: String? = null,
    val title: String = "",
    val body: String = "",
    @SerialName("session_id") val sessionId: String? = null,
    val read: Boolean = false,
    val at: String? = null,
    /**
     * Since v1.8 (contract 1.8.0-e), on `missed_recording` items: why the call was not recorded, as the reason's wire
     * value (the phone shows its own sentence for it; the server keeps no free text).
     */
    val reason: String? = null,
    @SerialName("missed_recording_id") val missedRecordingId: String? = null,
    /** Since 2.0.0-r (BE-02): how often the same thing happened to this recording (1 for most). */
    @SerialName("repeat_count") val repeatCount: Int = 1,
    /** Since 2.0.0-r: `upload_failed` for an upload that didn't finish, else null. */
    val group: String? = null,
    /** Since 2.0.0-r: what it asked for is done (an upload that has since reached the server reads "Uploaded"). */
    val resolved: Boolean = false,
    /**
     * Since 2.0.0-aa: the person the item is about (a recording's sender, an upgrade asked for), whose picture or
     * initials take the kind's icon's place for [com.echoledger.mobile.ui.v2.activity.ActivityPeople.KINDS]. Null for
     * every other item, from an older server (no key) and for one that can't be read, which never costs the item.
     */
    @Serializable(with = LenientActor::class) val actor: ActorDto? = null,
    /** Since 2.0.0-cc, on `request_received` items: the submission it is about (null on every other kind). */
    @SerialName("request_submission_id") val requestSubmissionId: String? = null,
    /** On `agreement_answered` and `page_waits` items: the page after a call that was answered, or that waits. */
    @SerialName("agreement_id") val agreementId: String? = null
)

/** The person an Activity item is about (contract 2.0.0-aa), as the API shows people (2.0.0-l and 2.0.0-r §6). */
@Serializable
data class ActorDto(
    val id: Long? = null,
    val name: String? = null,
    /** Their picture's signed address; null shows the initials. */
    @SerialName("avatar_url") val avatarUrl: String? = null,
    /** Changes only when the picture does: the phone keeps one copy per version. */
    @SerialName("avatar_version") val avatarVersion: Long? = null,
    /** The colour of their initials' circle, 0 to 7; null or out of range: [com.echoledger.mobile.ui.v2.activity.ActivityPeople.colourOf]. */
    @SerialName("avatar_color") val avatarColor: Int? = null
)

/**
 * `actor` read leniently, as the desktop's core does: an object whose `name` is text or null is a person; its id may be
 * a number or digits, and a field of another type is left out. Anything else ("Ana", a list, a number for a name) is no
 * person, so the item keeps its icon and the Activity list never fails to read.
 */
@OptIn(ExperimentalSerializationApi::class)
object LenientActor : kotlinx.serialization.KSerializer<ActorDto?> {
    override val descriptor = ActorDto.serializer().descriptor.nullable

    override fun deserialize(decoder: kotlinx.serialization.encoding.Decoder): ActorDto? {
        val json = decoder as? kotlinx.serialization.json.JsonDecoder ?: return ActorDto.serializer().deserialize(decoder)
        val o = json.decodeJsonElement() as? kotlinx.serialization.json.JsonObject ?: return null
        fun primitive(key: String) = o[key] as? kotlinx.serialization.json.JsonPrimitive
        val name = o["name"]
        if (name != null && name !is kotlinx.serialization.json.JsonNull && primitive("name")?.isString != true) return null
        val number = { key: String -> primitive(key)?.takeUnless { it.isString || it is kotlinx.serialization.json.JsonNull }?.content }
        return ActorDto(
            id = primitive("id")?.takeUnless {
                it is kotlinx.serialization.json.JsonNull
            }?.content?.takeIf { id -> id.all(Char::isDigit) }?.toLongOrNull(),
            name = primitive("name")?.takeIf { it.isString }?.content,
            avatarUrl = primitive("avatar_url")?.takeIf { it.isString }?.content?.ifBlank { null },
            avatarVersion = number("avatar_version")?.toLongOrNull(),
            avatarColor = number("avatar_color")?.toIntOrNull()
        )
    }

    override fun serialize(encoder: kotlinx.serialization.encoding.Encoder, value: ActorDto?) {
        if (value == null) encoder.encodeNull() else encoder.encodeSerializableValue(ActorDto.serializer(), value)
    }
}

/** `GET /api/activity/groups` (since 2.0.0-r): a group with at least one unresolved item, as one line. */
@Serializable
data class ActivityGroupDto(
    val group: String,
    val count: Int = 0,
    val unread: Int = 0,
    @SerialName("session_ids") val sessionIds: List<String> = emptyList(),
    val at: String? = null
)

@Serializable
data class ActivityGroupsResponse(
    val data: List<ActivityGroupDto> = emptyList(),
    @SerialName("retry_requested_at") val retryRequestedAt: String? = null
)

/** `GET /api/badge` (since 2.0.0-r, BE-04): Activity's one number, the same in every app and the web console. */
@Serializable
data class BadgeDto(val count: Int = 0, val label: String? = null, val tone: String? = null)

/**
 * Activity's number as read (UX-08): the server's [badge] and [at], the server's own clock when it answered (its Date
 * header), which is what its 4 hours ran to, whatever this phone's clock says ([com.echoledger.mobile.ui.ActivityBadge.bell]).
 */
data class BadgeRead(val badge: BadgeDto, val at: java.time.Instant)

/** `POST /api/activity/retry-all` (since 2.0.0-r, BE-03): when the person's Retry all was asked, and for how many. */
@Serializable
data class RetryAllAnswer(@SerialName("retry_requested_at") val retryRequestedAt: String? = null, val count: Int = 0)

/** `POST /api/devices/missed-recordings` (since v1.8): the server's id for the report. */
@Serializable
data class MissedRecordingAnswer(val data: MissedRecordingRef)

@Serializable
data class MissedRecordingRef(val id: String)

@Serializable
data class ActivityResponse(
    val data: List<ActivityItemDto> = emptyList(),
    @SerialName("unread_count") val unreadCount: Int = 0,
    /** Since 2.0.0-r: the person's latest Retry all (any device or the console), or null; run once on each device. */
    @SerialName("retry_requested_at") val retryRequestedAt: String? = null
)

@Serializable
data class UnreadAnswer(@SerialName("unread_count") val unreadCount: Int = 0)

/** `GET /api/bin` (since v1.1, B17): recordings in Trash (the server's `trash.keep_hours`). */
@Serializable
data class BinItemDto(
    val id: String,
    val title: String = "",
    val client: NamedRef? = null,
    @SerialName("started_at") val startedAt: String? = null,
    @SerialName("deleted_at") val deletedAt: String? = null,
    @SerialName("erase_at") val eraseAt: String? = null,
    /** Since 2.0.0-am (STO-A): only its audio is in Trash (retention); restoring brings the audio back. */
    @SerialName("audio_only") val audioOnly: Boolean = false
)

@Serializable
data class BinResponse(val data: List<BinItemDto> = emptyList())

/** `GET /api/storage` (since v1.1, B17): the storage meter. */
@Serializable
data class StorageDto(
    @SerialName("recordings_bytes") val recordingsBytes: Long = 0,
    @SerialName("recordings_count") val recordingsCount: Int = 0,
    @SerialName("disk_free_bytes") val diskFreeBytes: Long? = null,
    @SerialName("disk_total_bytes") val diskTotalBytes: Long? = null,
    @SerialName("retention_days") val retentionDays: Int = 30
)

/** `GET /api/security` (since v1.1, B16): paired devices and the recent audit log. */
@Serializable
data class SecurityResponse(val devices: List<SecurityDeviceDto> = emptyList(), val events: List<SecurityEventDto> = emptyList())

@Serializable
data class SecurityDeviceDto(
    val id: String,
    val name: String,
    val platform: String = "",
    @SerialName("app_version") val appVersion: String? = null,
    @SerialName("last_seen_at") val lastSeenAt: String? = null,
    val current: Boolean = false
)

@Serializable
data class SecurityEventDto(
    val id: Long,
    val event: String,
    val label: String = "",
    val summary: String = "",
    val actor: String = "system",
    val device: String? = null,
    val at: String = ""
)

@Serializable
data class ClientsResponse(
    val data: List<ClientDto>,
    /**
     * Whether the server's projects carry `archived_at` (even when null): a server of 2.0.0-ai or later, which can archive
     * (UX-09). Read from the answer itself ([com.echoledger.mobile.net.ApiClient.clients]), never sent.
     */
    @kotlinx.serialization.Transient val archiveKnown: Boolean = false
)

/**
 * `POST /api/live-translate/token` (since v1.3, Phase B): a temporary Soniox key and how to open its WebSocket. Printed
 * without the key.
 */
@Serializable
data class LiveTranslateToken(
    val provider: String,
    @SerialName("api_key") val apiKey: String,
    @SerialName("expires_at") val expiresAt: String,
    @SerialName("websocket_url") val websocketUrl: String,
    val model: String,
    val translation: LiveTranslation,
    @SerialName("language_hints") val languageHints: List<String> = emptyList(),
    /** The key's grant (API 2.0.0-bx), which the usage report of a stream opened with it names; null from an older server. */
    @SerialName("grant_id") val grantId: String? = null,
    /** Whose pairing got it (never on the wire): its usage reports are sent by that pairing only ([UsageAccount]). */
    @kotlinx.serialization.Transient val account: UsageAccount? = null
) {
    override fun toString(): String = "LiveTranslateToken($provider, $model, expires $expiresAt, grant $grantId)"
}

@Serializable
data class LiveTranslation(val type: String, @SerialName("target_language") val targetLanguage: String)

/** `GET /api/links/resolve` (since v1.5): a link opened in the app goes to this recording, project or list. */
@Serializable
data class ResolvedLinkDto(
    val kind: String,
    @SerialName("session_id") val sessionId: String? = null,
    @SerialName("client_id") val clientId: String? = null,
    @SerialName("shared_id") val sharedId: String? = null,
    @SerialName("request_link_id") val requestLinkId: String? = null
)

/** A screen moment (since v1.5): what was on the shared screen at [atMs] of the recording ("Screen 7 at 14:32"). */
@Serializable
data class ScreenDto(
    val id: String,
    val index: Int = 0,
    @SerialName("at_ms") val atMs: Long = 0,
    val width: Int = 0,
    val height: Int = 0,
    val trigger: String? = null,
    @SerialName("ocr_text") val ocrText: String? = null,
    val description: String? = null,
    @SerialName("image_url") val imageUrl: String? = null,
    @SerialName("thumb_url") val thumbUrl: String? = null,
    /** Since 2.0.0-e: its name in the meeting pack's `screens/` folder ("S07_14-32_invoice-page.webp"); null if missing. */
    @SerialName("file_name") @Serializable(with = LenientText::class) val fileName: String? = null,
    /** Since 2.0.0-e: what was said within 15 s of it, "Speaker: text" a line; null without a transcript. */
    @Serializable(with = LenientText::class) val said: String? = null
)

@Serializable
data class ScreensResponse(val data: List<ScreenDto> = emptyList())

/** One screen just sent (`POST /api/sessions/{id}/screens`). */
@Serializable
data class ScreenResponse(val data: ScreenDto)

/** `GET /api/account` (since v1.5): who this phone is signed in as, and their workspace and role. */
@Serializable
data class AccountDto(
    val name: String? = null,
    val email: String? = null,
    @SerialName("email_verified") val emailVerified: Boolean = false,
    @SerialName("two_factor") val twoFactor: Boolean = false,
    val google: Boolean = false,
    @SerialName("created_at") val createdAt: String? = null,
    val workspace: AccountWorkspaceDto? = null,
    @SerialName("deletes_at") val deletesAt: String? = null,
    /** Since 2.0.0-l: the person's picture, null for initials; [avatarVersion] changes only when the picture does. */
    @SerialName("avatar_url") val avatarUrl: String? = null,
    @SerialName("avatar_version") val avatarVersion: Long? = null,
    /** False for an account made with Google that never set a password (it proves itself with an email code). */
    @SerialName("has_password") val hasPassword: Boolean = true,
    /** A new address waiting for its code or link; null once confirmed, cancelled, blocked or expired. */
    @SerialName("pending_email") val pendingEmail: String? = null,
    @SerialName("pending_email_expires_at") val pendingEmailExpiresAt: String? = null,
    /** False when this server is not set up for phone passkeys: they are managed on the website. */
    @SerialName("passkeys_available") val passkeysAvailable: Boolean = false,
    /** The account's language, the same on every device (BE-06): `en` or `ur`; the phone speaks it while signed in. */
    val language: String? = null,
    /** How Arabic and Urdu speak of the person, `her` or `him`; null: not said. */
    @SerialName("spoken_to_as") val spokenToAs: String? = null,
    /** The initials circle's colour, 0-7 (role.avatar), picked once by the server (BE-06, DES-08). */
    @SerialName("avatar_color") val avatarColor: Int? = null,
    /** Since 2.0.0-am (STO-A): how long recordings are kept, the same on every device; null from an older server. */
    val retention: RetentionDto? = null
)

/**
 * "Keep recordings for" and "What to delete" (contract 2.0.0-am, STO-A), from `GET /api/account` and
 * `GET /api/settings/retention`: the person's choice ([days]: 0 is Never delete, null when they never chose), what to
 * delete ([scope], "audio" or "all"), what applies now ([effectiveDays], null = never deleted), the plan's default
 * ([defaultDays], null = never) and longest ([maxDays], null = up to 3,650), the choices with whether the plan allows
 * each, the Custom… range, and how long Trash keeps them.
 */
@Serializable
data class RetentionDto(
    val days: Int? = null,
    val scope: String = SCOPE_AUDIO,
    @SerialName("effective_days") val effectiveDays: Int? = null,
    @SerialName("default_days") val defaultDays: Int? = null,
    @SerialName("max_days") val maxDays: Int? = null,
    @SerialName("never_allowed") val neverAllowed: Boolean = false,
    val options: List<RetentionOptionDto> = emptyList(),
    val custom: RetentionRangeDto? = null,
    @SerialName("trash_days") val trashDays: Int = 7,
    @SerialName("trash_hours") val trashHours: Int = 168
) {
    companion object {
        const val SCOPE_AUDIO = "audio"
        const val SCOPE_ALL = "all"
    }
}

/** One choice of "Keep recordings for" (0 = Never delete): [available] false shows the cheapest plan with it ([lowestPlan]). */
@Serializable
data class RetentionOptionDto(val days: Int, val available: Boolean = true, @SerialName("lowest_plan") val lowestPlan: String? = null)

/** The days Custom… allows now. */
@Serializable
data class RetentionRangeDto(val min: Int = 1, val max: Int = 3650)

/** `GET /api/settings/retention/preview`: what a choice would move to Trash at the next run. */
@Serializable
data class RetentionPreviewDto(
    val days: Int? = null,
    val scope: String = RetentionDto.SCOPE_AUDIO,
    val recordings: Int = 0,
    val bytes: Long = 0,
    @SerialName("trash_days") val trashDays: Int = 7
)

@Serializable
data class AccountWorkspaceDto(val id: Long? = null, val name: String? = null, val role: String? = null)

@Serializable
data class AccountDeletionDto(@SerialName("deletes_at") val deletesAt: String? = null)

/** A data export (since v1.5): one ZIP of everything the account owns; [url] works for 24 hours once ready. */
@Serializable
data class AccountExportDto(
    val id: String,
    val status: String = "making",
    val url: String? = null,
    @SerialName("expires_at") val expiresAt: String? = null
)

/**
 * Export ▸ For AI, with screens made on the server's queue (since 2.1, AIX-01; a large recording): [status] is making,
 * ready or failed; [url] is its signed link (no token) once ready, [filename] the name to save it under.
 */
@Serializable
data class AiExportDto(
    val id: String,
    val status: String = "making",
    val url: String? = null,
    val filename: String? = null,
    @SerialName("expires_at") val expiresAt: String? = null,
    val error: String? = null
)

/** The newest website build of the phone app (since v1.5, GET /downloads/android.json; the full flavor only). */
@Serializable
data class AndroidReleaseDto(
    val version: String,
    val code: Int,
    val url: String,
    val sha256: String,
    val bytes: Long,
    @SerialName("min_sdk") val minSdk: Int? = null,
    val notes: String? = null,
    @SerialName("published_at") val publishedAt: String? = null
)

/** A screen on a project's Screens tab (since v1.5): the screen and the recording it belongs to. */
@Serializable
data class ProjectScreenDto(
    val id: String,
    val index: Int = 0,
    @SerialName("at_ms") val atMs: Long = 0,
    val width: Int = 0,
    val height: Int = 0,
    val trigger: String? = null,
    @SerialName("ocr_text") val ocrText: String? = null,
    val description: String? = null,
    @SerialName("image_url") val imageUrl: String? = null,
    @SerialName("thumb_url") val thumbUrl: String? = null,
    @SerialName("session_id") val sessionId: String,
    @SerialName("session_title") val sessionTitle: String? = null,
    @SerialName("session_started_at") val sessionStartedAt: String? = null,
    /** Since 2.0.0-e: its name in the meeting pack's `screens/` folder ("S07_14-32_invoice-page.webp"); null if missing. */
    @SerialName("file_name") @Serializable(with = LenientText::class) val fileName: String? = null,
    /** Since 2.0.0-e: what was said within 15 s of it, "Speaker: text" a line; null without a transcript. */
    @Serializable(with = LenientText::class) val said: String? = null
) {
    fun screen() = ScreenDto(id, index, atMs, width, height, trigger, ocrText, description, imageUrl, thumbUrl)
}

@Serializable
data class ProjectScreensResponse(val data: List<ProjectScreenDto> = emptyList(), @SerialName("next_cursor") val nextCursor: String? = null)

/** The workspace's plan in `GET /api/config` (since v1.5); a missing feature counts as on, a null limit as none. */
@Serializable
data class PlanDto(
    val key: String? = null,
    val name: String? = null,
    val features: PlanFeaturesDto = PlanFeaturesDto(),
    val limits: PlanLimitsDto? = null,
    val used: PlanUsedDto? = null
)

@Serializable
data class PlanFeaturesDto(
    @SerialName("live_translate") val liveTranslate: Boolean = true,
    @SerialName("screen_moments") val screenMoments: Boolean = true,
    @SerialName("ai_notes") val aiNotes: Boolean = true,
    val connector: Boolean = true
)

@Serializable
data class PlanLimitsDto(
    @SerialName("monthly_minutes") val monthlyMinutes: Long? = null,
    @SerialName("storage_bytes") val storageBytes: Long? = null,
    @SerialName("retention_days") val retentionDays: Int? = null,
    val seats: Int? = null
)

@Serializable
data class PlanUsedDto(val minutes: Long? = null, @SerialName("storage_bytes") val storageBytes: Long? = null)

/** The device's workspace and its person's role there, in `GET /api/config` (since v1.5). */
@Serializable
data class ConfigWorkspaceDto(val id: Long? = null, val name: String? = null, val role: String? = null)

/** `GET /api/library/views` (since v1.5 its `folders`): how many recordings each smart folder lists on the server. */
@Serializable
data class LibraryViewsDto(val folders: Map<String, Int>? = null)

/**
 * One of the person's lists (contract 2.0.0-m): a label with its name, colour and place in the Library's chip row.
 * [key] is the name in lower case and names it in `/api/lists/{key}`; [color] is `#rrggbb` or null (made by labelling);
 * [icon] (2.0.0-ce) one of the shared icon names, or null for a coloured dot.
 */
@Serializable
data class ListDto(
    val key: String,
    val name: String,
    val color: String? = null,
    val position: Int = 0,
    val count: Int = 0,
    val icon: String? = null
)

/** `GET /api/lists` and `PUT /api/lists/order`: the lists in their order. */
@Serializable
data class ListsResponse(val data: List<ListDto> = emptyList())

/** `POST /api/lists` and `PATCH /api/lists/{key}`: the list as it is now. */
@Serializable
data class ListResponse(val data: ListDto)

/**
 * `DELETE /api/lists/{key}`: the list gone and how many recordings lost its label; since 2.0.0-ce until when
 * `POST /api/lists/{key}/restore` brings it back ([restoreUntil], a minute later).
 */
@Serializable
data class ListDeletedAnswer(val key: String, val changed: Int = 0, @SerialName("restore_until") val restoreUntil: String? = null)

/** `POST /api/lists/defaults` (2.0.0-ce): the whole row and the keys of the defaults it added. */
@Serializable
data class ListDefaultsAnswer(val data: List<ListDto> = emptyList(), val added: List<String> = emptyList())

/** `POST /api/lists/{key}/restore` (2.0.0-ce): the list back in its place, and how many recordings got its label again. */
@Serializable
data class ListRestoredAnswer(val data: ListDto, val changed: Int = 0)

/** A list's icon to set (2.0.0-ce): a shared icon's [name], or null to take it off (a coloured dot). */
data class ListIcon(val name: String?)

/**
 * Improve a transcript (contract 2.0.0-ac, RTX-01): one job per recording. `status` is waiting, running, done, failed or
 * cancelled; [progress] 0–100; [language] null = Auto; [speakers] null (Auto), 2 or 3 ("3 or more"); [minutes] the plan
 * minutes it uses, null when nothing is billed.
 */
@Serializable
data class ImproveJobDto(
    val id: String,
    @SerialName("session_id") val sessionId: String,
    val status: String,
    val progress: Int = 0,
    val language: String? = null,
    val speakers: Int? = null,
    val minutes: Int? = null,
    @SerialName("transcript_id") val transcriptId: String? = null,
    @SerialName("previous_transcript_id") val previousTranscriptId: String? = null,
    @SerialName("error_code") val errorCode: String? = null,
    @SerialName("started_at") val startedAt: String? = null,
    @SerialName("finished_at") val finishedAt: String? = null
) {
    val active: Boolean get() = status == "waiting" || status == "running"
}

/**
 * `GET /api/sessions/{id}/improve`, the same object as the session's `improve` (2.0.0-ac): the newest job, the plan minutes an Improve would
 * use now ([estimateMinutes]; null = nothing is billed, so the sheet says nothing) and whether the engine it would run on
 * takes a speakers hint ([speakersSupported]; the sheet hides Speakers when it does not).
 */
@Serializable
data class ImproveAnswer(
    val job: ImproveJobDto? = null,
    @SerialName("estimate_minutes") val estimateMinutes: Int? = null,
    @SerialName("speakers_supported") val speakersSupported: Boolean = true
)

/** One version of a recording's transcript (2.0.0-ab): the current one, or an earlier one kept until [keptUntil]. */
@Serializable
data class TranscriptVersionDto(
    @SerialName("transcript_id") val transcriptId: String,
    val current: Boolean = false,
    val language: String? = null,
    val provider: String? = null,
    @SerialName("provider_label") val providerLabel: String? = null,
    @SerialName("completed_at") val completedAt: String? = null,
    @SerialName("kept_until") val keptUntil: String? = null
)

@Serializable
data class VersionsAnswer(val versions: List<TranscriptVersionDto> = emptyList())
