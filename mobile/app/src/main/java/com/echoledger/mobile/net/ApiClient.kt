package com.echoledger.mobile.net

import com.echoledger.mobile.data.ActivityResponse
import com.echoledger.mobile.data.AiExportDto
import com.echoledger.mobile.data.ApiJson
import com.echoledger.mobile.data.AuthStartDto
import com.echoledger.mobile.data.BinResponse
import com.echoledger.mobile.data.BulkAnswer
import com.echoledger.mobile.data.ClientDto
import com.echoledger.mobile.data.ClientResponse
import com.echoledger.mobile.data.ClientsResponse
import com.echoledger.mobile.data.CodeSentDto
import com.echoledger.mobile.data.CompleteAnswer
import com.echoledger.mobile.data.CreateSessionRequest
import com.echoledger.mobile.data.CreateSessionResponse
import com.echoledger.mobile.data.DeletedProjectAnswer
import com.echoledger.mobile.data.DeviceTranscript
import com.echoledger.mobile.data.FilingRuleDto
import com.echoledger.mobile.data.FilingRuleResponse
import com.echoledger.mobile.data.FilingRulesResponse
import com.echoledger.mobile.data.FinishSessionRequest
import com.echoledger.mobile.data.ImproveJobDto
import com.echoledger.mobile.data.LibraryResponse
import com.echoledger.mobile.data.LiveTranslateToken
import com.echoledger.mobile.data.OpenSessionRequest
import com.echoledger.mobile.data.ProjectMembersResponse
import com.echoledger.mobile.data.RecordingUpload
import com.echoledger.mobile.data.RegisterResponse
import com.echoledger.mobile.data.RequestLinkDto
import com.echoledger.mobile.data.RequestLinkResponse
import com.echoledger.mobile.data.RequestLinksResponse
import com.echoledger.mobile.data.RequestSettings
import com.echoledger.mobile.data.SavedSharedAnswer
import com.echoledger.mobile.data.SearchResponse
import com.echoledger.mobile.data.SecurityResponse
import com.echoledger.mobile.data.SentAnswer
import com.echoledger.mobile.data.ServerConfig
import com.echoledger.mobile.data.SessionDetailDto
import com.echoledger.mobile.data.ShareLinkDto
import com.echoledger.mobile.data.ShareListResponse
import com.echoledger.mobile.data.SharedItemDto
import com.echoledger.mobile.data.SharedResponse
import com.echoledger.mobile.data.SignUpNextDto
import com.echoledger.mobile.data.StorageDto
import com.echoledger.mobile.data.SttTokenResponse
import com.echoledger.mobile.data.TranscriptDto
import com.echoledger.mobile.data.TranscriptViewsDto
import com.echoledger.mobile.data.UnreadAnswer
import com.echoledger.mobile.data.UploadState
import com.echoledger.mobile.data.UsageReport
import com.echoledger.mobile.madad.agreed.AgreementAddress
import com.echoledger.mobile.madad.agreed.AgreementPage
import com.echoledger.mobile.madad.agreed.SavedAgreement
import com.echoledger.mobile.madad.agreed.ServerAnswer
import com.echoledger.mobile.readonly.OpenReadOnlyRequest
import com.echoledger.mobile.readonly.ReadOnlyOpened
import java.io.File
import java.io.IOException
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.delay
import kotlinx.coroutines.withContext
import kotlinx.serialization.KSerializer
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.buildJsonArray
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import kotlinx.serialization.json.put
import okhttp3.HttpUrl.Companion.toHttpUrl
import okhttp3.HttpUrl.Companion.toHttpUrlOrNull
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import okhttp3.Request
import okhttp3.RequestBody.Companion.asRequestBody
import okhttp3.RequestBody.Companion.toRequestBody
import okhttp3.Response

class NotPairedException : IOException("This phone is not signed in to an EchoLedger server.")

/** A server id that may go into a request path as one segment. */
private val SAFE_ID = Regex("[A-Za-z0-9_-]{1,128}")

/** The formats of Export ▸ For AI, with screens (since 2.1, AIX-01). */
val AI_EXPORT_FORMATS = listOf("ai_zip", "ai_pdf")

/** How often a queued export for AI is asked after, and for how long at most. */
const val AI_EXPORT_POLL_MS = 2_000L
const val AI_EXPORT_WAIT_MS = 15 * 60_000L

/** An export for AI that the server could not make ([Reason.Failed], its words in [serverWords]), took too long, or whose link was not on this server. */
class AiExportException(val reason: Reason, val serverWords: String? = null) :
    IOException("The export for AI could not be made ($reason).") {
    enum class Reason { Failed, TooSlow, OffServer }
}

const val HTTPS_ONLY = "The server address must use https://"

/** The longest name of a caller the server reads. */
private const val WHO_NAME = 300

/** How long telling the server of a sign-out may take. */
private const val SIGN_OUT_MS = 15_000L

/** The header that tells the server this app's version (it keeps the device's app version up to date). */
const val APP_VERSION_HEADER = "X-App-Version"

/** Adds [APP_VERSION_HEADER] to every request to the server ([base]'s host only, never another host's). */
internal fun appVersion(base: String): okhttp3.Interceptor {
    val host = base.toHttpUrlOrNull()?.host
    return okhttp3.Interceptor { chain ->
        val request = chain.request()
        if (host == null || request.url.host != host) {
            chain.proceed(request)
        } else {
            chain.proceed(request.newBuilder().header(APP_VERSION_HEADER, com.echoledger.mobile.BuildConfig.VERSION_NAME).build())
        }
    }
}
const val EMPTY_ANSWER = "The server sent an empty answer. Try again in a minute."
const val UNREADABLE_ANSWER = "The server sent an answer this app cannot read. If this Wi-Fi has a sign-in page, open it first; " +
    "otherwise update EchoLedger."

/** The names a recording's speakers have (`PUT /api/sessions/{id}/speakers`). */
@kotlinx.serialization.Serializable
data class SpeakerNamesResponse(@kotlinx.serialization.SerialName("speaker_names") val speakerNames: Map<String, String> = emptyMap())

/** A server answer other than 2xx/401: `code` is the machine-readable reason, `retryAfterSeconds` the `Retry-After` delay. */
class ApiException(
    val status: Int,
    message: String,
    val code: String? = null,
    val retryAfterSeconds: Long? = null,
    /** The plan an answer names (since v1.6.2: `promo_other_plan`). */
    val planKey: String? = null,
    /** The session a `409 session_active` names (Live Assist, 1.9.0-k). */
    val sessionId: String? = null,
    /** The name an answer gives (`409 list_exists`: the person's list of that name, contract 2.0.0-m). */
    val name: String? = null,
    /** The whole answer (since 2.0.0-l: `error_codes`, `accepts`, `until`), or null when it was not JSON. */
    val body: kotlinx.serialization.json.JsonObject? = null,
    /** A `403 budget_exceeded` (2.0.0-j): the minutes the transcripts need and the minutes left this month. */
    val minutesNeeded: Long? = null,
    val minutesLeft: Long? = null
) : IOException(message)

/**
 * Typed client for docs/API.md over a pinned OkHttp client (pins apply to the server host only).
 */
class ApiClient(
    baseUrl: String,
    pins: List<String>,
    private val token: String?,
    client: OkHttpClient? = null,
    /** The pairing this client speaks for: its speech tokens and keys carry it, and only its own usage reports go. */
    val account: com.echoledger.mobile.data.UsageAccount? = null,
    /**
     * Who was here before its key was read ([com.echoledger.mobile.assist.AssistHub.whose]). Once they have left, Call Assistant
     * starts nothing with it, whoever is here by then; nor with a client of which nobody said that (null).
     */
    val whose: Int? = null,
    /** These sessions were deleted, to Trash or for good: what the phone still keeps for them goes too. */
    private val deleted: (List<String>) -> Unit = {}
) {
    private val base = baseUrl.trimEnd('/')

    val http: OkHttpClient = (
        client?.newBuilder() ?: OkHttpClient.Builder()
            .connectTimeout(10, TimeUnit.SECONDS)
            .readTimeout(60, TimeUnit.SECONDS)
            .writeTimeout(120, TimeUnit.SECONDS)
            .apply { Pins.pinnerFor(base, pins)?.let { certificatePinner(it) } }
        )
        .addInterceptor(appVersion(base))
        .build()

    init {
        require(base.startsWith("https://") || Pins.isLocalDev(base)) { HTTPS_ONLY }
    }

    private fun url(path: String) = "$base/api/${path.trimStart('/')}"

    /** The server's origin: scheme, host and port (what the picture cache is kept under). */
    val origin: String by lazy {
        base.toHttpUrlOrNull()?.let { "${it.scheme}://${it.host}:${it.port}" } ?: base
    }

    /**
     * A device, browser or passkey id from the server as one path segment: only `[A-Za-z0-9_-]{1,128}`, so an id can
     * never reach another path (`../`, `/`, `?`, `#`, `%`).
     */
    private fun segment(id: String): String {
        require(SAFE_ID.matches(id)) { "Not an id: the server sent something else." }
        return id
    }

    private fun request(path: String): Request.Builder {
        val builder = Request.Builder().url(url(path)).header("Accept", "application/json")
        token?.let { builder.header("Authorization", "Bearer $it") }
        return builder
    }

    private suspend fun <T> call(req: Request, serializer: KSerializer<T>?, allowEmpty: Boolean = false, client: OkHttpClient = http): T? =
        withContext(Dispatchers.IO) { client.newCall(req).execute().use { resp -> parse(resp, serializer, allowEmpty) } }

    /**
     * A success with an empty or unreadable body (a proxy page, a cut connection) is an [IOException] with words for
     * people, never a null or a parser exception that callers do not expect (since v1.3: those crashed the app).
     */
    private fun <T> parse(resp: Response, serializer: KSerializer<T>?, allowEmpty: Boolean = false): T? {
        val body = resp.body.string()
        if (resp.isSuccessful) {
            if (serializer == null) return null
            if (body.isBlank()) {
                if (allowEmpty) return null
                throw IOException(EMPTY_ANSWER)
            }
            return try {
                ApiJson.decodeFromString(serializer, body)
            } catch (e: kotlinx.serialization.SerializationException) {
                throw IOException(UNREADABLE_ANSWER, e)
            } catch (e: IllegalArgumentException) {
                throw IOException(UNREADABLE_ANSWER, e)
            }
        }
        val json = runCatching { ApiJson.parseToJsonElement(body).jsonObject }.getOrNull()
        val message = json?.get("message")?.let { (it as? JsonPrimitive)?.contentOrNull }
        val code = json?.get("code")?.let { (it as? JsonPrimitive)?.contentOrNull }
        // A 401 means the token is gone, except signing in's "otp_required" (since v1.5): ask for the code instead.
        if (resp.code == 401 && code != "otp_required") throw NotPairedException()
        val retryAfter = resp.header("Retry-After")?.trim()?.toLongOrNull()?.coerceAtLeast(0)
        val plan = json?.get("plan")?.let { (it as? JsonPrimitive)?.contentOrNull }
        val session = json?.get("session_id")?.let { (it as? JsonPrimitive)?.contentOrNull }
        val name = json?.get("name")?.let { (it as? JsonPrimitive)?.contentOrNull }
        val needed = json?.get("minutes_needed")?.let { (it as? JsonPrimitive)?.contentOrNull?.toLongOrNull() }
        val left = json?.get("minutes_left")?.let { (it as? JsonPrimitive)?.contentOrNull?.toLongOrNull() }
        throw ApiException(
            resp.code,
            message ?: "Request failed (${resp.code})",
            code,
            retryAfter,
            plan,
            session,
            name,
            body = json,
            minutesNeeded = needed,
            minutesLeft = left
        )
    }

    private val jsonType = "application/json".toMediaType()

    /** `POST /api/auth/password` (since v1.5): this phone signs in to an account; [otp] when it has two-factor sign-in. */
    suspend fun signInWithPassword(
        email: String,
        password: String,
        otp: String?,
        name: String,
        appVersion: String,
        osVersion: String,
        installId: String? = null
    ): RegisterResponse {
        val body = buildJsonObject {
            put("email", email)
            put("password", password)
            otp?.takeIf { it.isNotBlank() }?.let { put("otp", it) }
            put("name", name)
            put("platform", "android")
            put("app_version", appVersion)
            put("os_version", osVersion)
            installId?.let { put("install_id", it) }
        }.toString().toRequestBody(jsonType)
        return call(request("auth/password").post(body).build(), RegisterResponse.serializer())!!
    }

    /** `POST /api/auth/device/token` (since v1.5): the browser sign-in's one-time code and the PKCE verifier. */
    suspend fun deviceToken(
        code: String,
        verifier: String,
        name: String,
        appVersion: String,
        osVersion: String,
        installId: String? = null
    ): RegisterResponse {
        val body = buildJsonObject {
            put("code", code)
            put("code_verifier", verifier)
            put("name", name)
            put("platform", "android")
            put("app_version", appVersion)
            put("os_version", osVersion)
            installId?.let { put("install_id", it) }
        }.toString().toRequestBody(jsonType)
        return call(request("auth/device/token").post(body).build(), RegisterResponse.serializer())!!
    }

    suspend fun account(): com.echoledger.mobile.data.AccountDto =
        call(request("account").get().build(), com.echoledger.mobile.data.AccountDto.serializer())!!

    /**
     * `POST /api/devices/missed-recordings` (since v1.8, contract 1.8.0-c): a call this phone saw but did not record; the
     * server's id for it ([payload] from [com.echoledger.mobile.calls.MissedRecordings.payload]).
     */
    suspend fun reportMissedRecording(payload: kotlinx.serialization.json.JsonObject): String = call(
        request("devices/missed-recordings").post(payload.toString().toRequestBody(jsonType)).build(),
        com.echoledger.mobile.data.MissedRecordingAnswer.serializer()
    )!!.data.id

    /** `POST /api/devices/report` (since v1.5): the device check, only when the person taps Send to my admin. */
    suspend fun reportDevice(facts: com.echoledger.mobile.core.PhoneFacts, rows: List<com.echoledger.mobile.core.CheckRow>) {
        val body = buildJsonObject {
            put("platform", "android")
            put("app_version", facts.appVersion.take(32))
            put("brand", facts.brand.take(64))
            put("model", facts.model.take(64))
            put("os_version", facts.release.take(64))
            put(
                "checks",
                buildJsonArray {
                    rows.forEach { row ->
                        add(
                            buildJsonObject {
                                put("key", row.key)
                                put("state", row.state.wire)
                                put("detail", row.detail.take(300))
                            }
                        )
                    }
                }
            )
        }.toString().toRequestBody(jsonType)
        call(request("devices/report").post(body).build(), null as KSerializer<Unit>?, allowEmpty = true)
    }

    suspend fun signOutEverywhere() {
        call(request("account/sign-out-everywhere").post("{}".toRequestBody(jsonType)).build(), null as KSerializer<Unit>?)
    }

    /**
     * `POST /api/devices/sign-out` (since 2.0.0-dj): ends the sign-in this client's key belongs to. True once it has ended:
     * `204`, or the server's own 401, which says that it had before. Everything else says nothing about it: a firewall's page,
     * an older server's 405, a redirect (none is followed). [limitMs]: for the whole of it.
     */
    suspend fun signOut(limitMs: Long = SIGN_OUT_MS): Boolean = withContext(Dispatchers.IO) {
        val once = http.newBuilder().callTimeout(limitMs, TimeUnit.MILLISECONDS).followRedirects(false).followSslRedirects(false).build()
        once.newCall(request("devices/sign-out").post("{}".toRequestBody(jsonType)).build()).execute().use { resp ->
            resp.code == 204 || (resp.code == 401 && codeOf(resp.body.string()) == "unauthenticated")
        }
    }

    private fun codeOf(body: String): String? = runCatching { ApiJson.parseToJsonElement(body).jsonObject["code"] }.getOrNull()
        ?.let { (it as? JsonPrimitive)?.contentOrNull }

    /** `DELETE /api/account` (since v1.5), confirmed with the password or a two-factor code; when it will be deleted. */
    suspend fun deleteAccount(password: String?, otp: String?): String? {
        val body = buildJsonObject {
            password?.takeIf { it.isNotEmpty() }?.let { put("password", it) }
            otp?.takeIf { it.isNotBlank() }?.let { put("otp", it) }
        }.toString().toRequestBody(jsonType)
        return call(request("account").delete(body).build(), com.echoledger.mobile.data.AccountDeletionDto.serializer())?.deletesAt
    }

    /** `POST /api/account/export {…proof}`: Export my data asks who it is first, as deleting the account does (2.0.0-bq). */
    suspend fun startExport(proof: com.echoledger.mobile.data.Proof): com.echoledger.mobile.data.AccountExportDto = call(
        request("account/export").post(jsonBody { proof.into(this) }).build(),
        com.echoledger.mobile.data.AccountExportDto.serializer()
    )!!

    suspend fun exportStatus(id: String): com.echoledger.mobile.data.AccountExportDto =
        call(request("account/export/$id").get().build(), com.echoledger.mobile.data.AccountExportDto.serializer())!!

    /** The newest website build of the phone app (since v1.5; a public page, so no token): null while none is published. */
    suspend fun androidRelease(): com.echoledger.mobile.data.AndroidReleaseDto? = withContext(Dispatchers.IO) {
        val req = Request.Builder().url("$base/downloads/android.json").header("Accept", "application/json").get().build()
        http.newCall(req).execute().use { resp ->
            if (resp.code == 404) null else parse(resp, com.echoledger.mobile.data.AndroidReleaseDto.serializer())
        }
    }

    /** Whether [url] is on this server (same scheme, host and port): updates are downloaded only from there. */
    fun onServer(url: String): Boolean {
        val server = runCatching { base.toHttpUrl() }.getOrNull() ?: return false
        val other = runCatching { url.toHttpUrl() }.getOrNull() ?: return false
        return other.scheme == server.scheme && other.host == server.host && other.port == server.port
    }

    suspend fun register(code: String, name: String, appVersion: String, osVersion: String, installId: String? = null): RegisterResponse {
        val body = buildJsonObject {
            put("pairing_code", code)
            put("name", name)
            put("platform", "android")
            put("app_version", appVersion)
            put("os_version", osVersion)
            installId?.let { put("install_id", it) }
        }.toString().toRequestBody(jsonType)
        return call(request("devices/register").post(body).build(), RegisterResponse.serializer())!!
    }

    /** `GET /api/auth/options` (since v1.5, Phase 1C): what the sign-in screen offers here. */
    suspend fun authOptions(): com.echoledger.mobile.data.AuthOptionsDto =
        call(request("auth/options").get().build(), com.echoledger.mobile.data.AuthOptionsDto.serializer())!!

    /** `GET /api/me/entitlements` (since v1.6): the plan, its features and limits; an older server answers 404. */
    suspend fun entitlements(): com.echoledger.mobile.data.EntitlementsDto =
        call(request("me/entitlements").get().build(), com.echoledger.mobile.data.EntitlementsDto.serializer())!!

    /** `POST /api/upgrade-requests` (since v1.6): asks the server's owner for [plan]; one pending at a time. */
    suspend fun requestUpgrade(
        plan: String,
        message: String?,
        promoCode: String? = null,
        /** Since 2.0.0-ap: the person ticked that older recordings will move to Trash (else `422 needs_confirm`). */
        confirmRetention: Boolean = false
    ): com.echoledger.mobile.data.UpgradeRequestDto {
        val body = buildJsonObject {
            put("plan", plan)
            message?.takeIf { it.isNotBlank() }?.let { put("message", it.take(1000)) }
            promoCode?.trim()?.takeIf { it.isNotEmpty() }?.let { put("promo_code", it) }
            if (confirmRetention) put("confirm_retention", true)
        }.toString().toRequestBody(jsonType)
        return call(request("upgrade-requests").post(body).build(), com.echoledger.mobile.data.UpgradeRequestDto.serializer())!!
    }

    /** `GET /api/v1/plan-change?plan=` (since 2.0.0-ap): what moving to [plan] would do; changes nothing. Older servers: 404. */
    suspend fun planChange(plan: String): com.echoledger.mobile.data.PlanChangeDto {
        val key = java.net.URLEncoder.encode(plan, Charsets.UTF_8.name())
        return call(request("v1/plan-change?plan=$key").get().build(), com.echoledger.mobile.data.PlanChangeResponse.serializer())!!.data
    }

    /** `POST /api/v1/plan-change/cancel` (since 2.0.0-ap): cancels the change waiting to start; the request, now declined. */
    suspend fun cancelPlanChange(): com.echoledger.mobile.data.UpgradeRequestDto? = call(
        request("v1/plan-change/cancel").post("{}".toRequestBody(jsonType)).build(),
        com.echoledger.mobile.data.UpgradeRequestResponse.serializer()
    )?.data

    /** `GET /api/upgrade-requests/latest`: the newest request in full, or null when there is none (404). */
    suspend fun latestUpgradeRequest(): com.echoledger.mobile.data.UpgradeRequestDto? = try {
        call(request("upgrade-requests/latest").get().build(), com.echoledger.mobile.data.UpgradeRequestDto.serializer())
    } catch (e: ApiException) {
        if (e.status == 404) null else throw e
    }

    /** `POST /api/upgrade-requests/{id}/proofs` (since v1.7): one receipt, a picture or a PDF of at most 5 MB. */
    suspend fun uploadProof(requestId: String, name: String, mime: String, bytes: ByteArray): com.echoledger.mobile.data.ProofDto {
        val body = okhttp3.MultipartBody.Builder().setType(okhttp3.MultipartBody.FORM)
            .addFormDataPart("file", name, bytes.toRequestBody(mime.toMediaType()))
            .build()
        return call(
            request("upgrade-requests/$requestId/proofs").post(body).build(),
            com.echoledger.mobile.data.ProofResponse.serializer()
        )!!.data
    }

    suspend fun deleteProof(requestId: String, proofId: String) {
        call(request("upgrade-requests/$requestId/proofs/$proofId").delete().build(), null as KSerializer<Unit>?, allowEmpty = true)
    }

    /** A receipt's picture (`variant` thumb or full), with this device's token. */
    suspend fun proofImage(requestId: String, proofId: String, variant: String = "thumb"): ByteArray = withContext(Dispatchers.IO) {
        http.newCall(request("upgrade-requests/$requestId/proofs/$proofId?variant=$variant").get().build()).execute().use { resp ->
            if (!resp.isSuccessful) throw java.io.IOException("The receipt could not be loaded (${resp.code}).")
            resp.body.bytes()
        }
    }

    /** `POST /api/upgrade-requests/{id}/paid` (since v1.7): sends the receipts and/or the bank's transaction ID. */
    suspend fun markPaid(requestId: String, reference: String?, payerName: String?): com.echoledger.mobile.data.UpgradeRequestDto {
        val body = buildJsonObject {
            reference?.trim()?.takeIf { it.isNotEmpty() }?.let { put("payment_reference", it.take(64)) }
            payerName?.trim()?.takeIf { it.isNotEmpty() }?.let { put("payer_name", it.take(120)) }
        }.toString().toRequestBody(jsonType)
        return call(
            request("upgrade-requests/$requestId/paid").post(body).build(),
            com.echoledger.mobile.data.UpgradeRequestDto.serializer()
        )!!
    }

    /** `POST /api/upgrade-requests/{id}/cancel` (since v1.7). */
    suspend fun cancelUpgradeRequest(requestId: String): com.echoledger.mobile.data.UpgradeRequestDto = call(
        request("upgrade-requests/$requestId/cancel").post("{}".toRequestBody(jsonType)).build(),
        com.echoledger.mobile.data.UpgradeRequestDto.serializer()
    )!!

    /** `POST /api/promo-codes/check` (since v1.6.2): `422 invalid_promo_code` or `promo_other_plan` (with `plan`) are ApiExceptions. */
    suspend fun checkPromo(code: String, plan: String?): com.echoledger.mobile.data.PromoCheckDto {
        val body = buildJsonObject {
            put("code", code.trim())
            plan?.let { put("plan", it) }
        }.toString().toRequestBody(jsonType)
        return call(request("promo-codes/check").post(body).build(), com.echoledger.mobile.data.PromoCheckDto.serializer())!!
    }

    /** `PUT /api/me/transcription-key` (since v1.6, the Free plan): this person's own Groq key, checked by the server. */
    suspend fun setTranscriptionKey(key: String): com.echoledger.mobile.data.TranscriptionKeyDto {
        val body = buildJsonObject {
            put("provider", "groq")
            put("key", key.trim())
        }.toString().toRequestBody(jsonType)
        return call(request("me/transcription-key").put(body).build(), com.echoledger.mobile.data.TranscriptionKeyDto.serializer())!!
    }

    suspend fun deleteTranscriptionKey() {
        call(request("me/transcription-key").delete().build(), null as KSerializer<Unit>?)
    }

    /** `POST /api/auth/start` (since v1.6): the email first; whether it has an account and what it can use. */
    suspend fun authStart(email: String): AuthStartDto {
        val body = buildJsonObject { put("email", email) }.toString().toRequestBody(jsonType)
        return call(request("auth/start").post(body).build(), AuthStartDto.serializer())!!
    }

    /** `POST /api/auth/code` (since v1.6): emails a 6-digit code ([purpose] `sign_in` or `sign_up`). */
    suspend fun authCode(email: String, purpose: String): CodeSentDto {
        val body = buildJsonObject {
            put("email", email)
            put("purpose", purpose)
        }.toString().toRequestBody(jsonType)
        return call(request("auth/code").post(body).build(), CodeSentDto.serializer())!!
    }

    /** What `POST /api/auth/code/verify` answers: signed in, or (a new email) the profile step's token. */
    sealed interface CodeResult {
        data class SignedIn(val response: RegisterResponse) : CodeResult

        data class NewAccount(val next: SignUpNextDto) : CodeResult
    }

    /** `POST /api/auth/code/verify` (since v1.6): the emailed code (and the two-factor code once asked). */
    suspend fun authCodeVerify(
        email: String,
        code: String,
        otp: String?,
        name: String,
        appVersion: String,
        osVersion: String,
        installId: String?
    ): CodeResult {
        val body = buildJsonObject {
            put("email", email)
            put("code", code)
            otp?.takeIf { it.isNotBlank() }?.let { put("otp", it) }
            put("name", name)
            put("platform", "android")
            put("app_version", appVersion)
            put("os_version", osVersion)
            installId?.let { put("install_id", it) }
        }.toString().toRequestBody(jsonType)
        val answer = call(request("auth/code/verify").post(body).build(), kotlinx.serialization.json.JsonObject.serializer())!!
        return if (answer.containsKey("token")) {
            CodeResult.SignedIn(ApiJson.decodeFromJsonElement(RegisterResponse.serializer(), answer))
        } else {
            CodeResult.NewAccount(ApiJson.decodeFromJsonElement(SignUpNextDto.serializer(), answer))
        }
    }

    /**
     * `POST /api/auth/sign-up` (since v1.6): the new account, on the default plan, and this phone signed in to it. The form
     * offers Create account only with both ticks, the Terms and "I am 18 or older" (`adult`; an older server does not read it).
     */
    suspend fun authSignUp(
        signUpToken: String,
        name: String,
        deviceName: String,
        appVersion: String,
        osVersion: String,
        installId: String?
    ): RegisterResponse {
        val body = buildJsonObject {
            put("sign_up_token", signUpToken)
            put("name", name)
            put("accept_terms", true)
            put("adult", true)
            put("device_name", deviceName)
            put("platform", "android")
            put("app_version", appVersion)
            put("os_version", osVersion)
            installId?.let { put("install_id", it) }
        }.toString().toRequestBody(jsonType)
        return call(request("auth/sign-up").post(body).build(), RegisterResponse.serializer())!!
    }

    suspend fun config(): ServerConfig = call(request("config").get().build(), ServerConfig.serializer())!!

    /**
     * `GET /api/clients`; with [archived], the archived projects too (`?archived=1`, since 2.0.0-ai, UX-09: an older
     * server leaves the parameter unread and sends its usual list). [ClientsResponse.archiveKnown] says whether the
     * projects carry `archived_at` (null included), which only a server that can archive sends.
     */
    suspend fun clients(archived: Boolean = false): ClientsResponse {
        val raw = call(request(if (archived) "clients?archived=1" else "clients").get().build(), JsonObject.serializer())!!
        val answer = try {
            ApiJson.decodeFromJsonElement(ClientsResponse.serializer(), raw)
        } catch (e: kotlinx.serialization.SerializationException) {
            throw IOException(UNREADABLE_ANSWER, e)
        } catch (e: IllegalArgumentException) {
            throw IOException(UNREADABLE_ANSWER, e)
        }
        val known = (raw["data"] as? JsonArray).orEmpty().any { (it as? JsonObject)?.containsKey("archived_at") == true }
        return answer.copy(archiveKnown = known)
    }

    /**
     * `POST /api/clients/{id}/archive` or `…/unarchive` (since 2.0.0-ai, UX-09), no body: archives a project with every
     * subproject in it, or brings it back with them and every archived project above it. Both are idempotent and answer
     * the project; `404 client_not_found` for one the person did not make, `403 not_allowed` for a viewer.
     */
    suspend fun setProjectArchived(id: String, archived: Boolean): ClientDto = call(
        request("clients/${segment(id)}/${if (archived) "archive" else "unarchive"}").post(ByteArray(0).toRequestBody(jsonType)).build(),
        ClientResponse.serializer()
    )!!.data

    suspend fun sttToken(
        useCase: String,
        channels: List<String>,
        clientId: String?,
        sessionId: String? = null,
        language: String? = null,
        fallback: Boolean = false,
        refused: String? = null
    ): SttTokenResponse {
        val body = buildJsonObject {
            put("use_case", useCase)
            sessionId?.let { put("session_id", it) }
            // The recording's language chip (since v1.1.2); left out, the server uses the session's or the client's.
            language?.let { put("language", it) }
            put("channels", buildJsonArray { channels.forEach { add(kotlinx.serialization.json.JsonPrimitive(it)) } })
            clientId?.let { put("client_id", it) }
            put("sample_rate", 16_000)
            // CA-A9 (2.0.0-ba): the phone speaks Soniox's stream, and asks for it after a busy AssemblyAI.
            put("protocols", buildJsonArray { SttCapacity.PROTOCOLS.forEach { add(kotlinx.serialization.json.JsonPrimitive(it)) } })
            if (fallback) put("fallback", SttCapacity.FALLBACK)
            // The phone goes on at another engine when one is full, and names the one that refused its last stream.
            put("changes_engine", true)
            refused?.let { put("refused", it) }
            // API 2.0.0-bx: the phone reports every grant it is given (0 ms for one it never used, a run a crash cut short
            // once the app starts again), so the server may count a grant with no report.
            put("reports_all", true)
        }.toString().toRequestBody(jsonType)
        return waitsLong(call(request("stt/token").post(body).build(), SttTokenResponse.serializer())!!).copy(account = account)
    }

    /** Where the server looks for an engine with room, the sound of a stream may wait for one long. */
    private fun waitsLong(token: SttTokenResponse) = token.copy(
        grants = token.grants.map { it.copy(longWait = token.otherEngine != null, fallsBack = token.fallsBack) }
    )

    /** `POST /api/live-translate/token` (since v1.3, Phase B): a short-lived Soniox key for Live Translate. */
    suspend fun liveTranslateToken(
        mode: String,
        targetLanguage: String,
        languageHints: List<String>,
        continueOverBudget: Boolean = false
    ): LiveTranslateToken {
        val body = buildJsonObject {
            put("mode", mode)
            if (continueOverBudget) put("continue_over_budget", true)
            put("target_language", targetLanguage)
            put("language_hints", buildJsonArray { languageHints.forEach { add(kotlinx.serialization.json.JsonPrimitive(it)) } })
            // API 2.0.0-bx: every key is reported, as every speech token's grant is (sttToken).
            put("reports_all", true)
            // API 2.0.0-ck: the key goes with the connection (SttCapacity.SONIOX_HEADER).
            put("protocols", buildJsonArray { add(kotlinx.serialization.json.JsonPrimitive(SttCapacity.SONIOX_HEADER)) })
        }.toString().toRequestBody(jsonType)
        return call(request("live-translate/token").post(body).build(), LiveTranslateToken.serializer())!!.copy(account = account)
    }

    /** [takenOut] as in [finishSession]: the server finishes an open session that it finds under the same reference. */
    suspend fun createSession(req: CreateSessionRequest, takenOut: Boolean = false): CreateSessionResponse {
        val body = withProject(ApiJson.encodeToJsonElement(CreateSessionRequest.serializer(), req), takenOut)
        return call(request("sessions").post(body).build(), CreateSessionResponse.serializer())!!
    }

    suspend fun recordingStatus(id: String): RecordingUpload = call(request("recordings/$id").get().build(), RecordingUpload.serializer())!!

    suspend fun uploadChunk(recordingId: String, index: Int, bytes: ByteArray, sha256Hex: String): UploadState {
        val req = request("recordings/$recordingId/chunks")
            .header("Upload-Chunk-Index", index.toString())
            .header("Upload-Chunk-Sha256", sha256Hex)
            .post(bytes.toRequestBody("application/octet-stream".toMediaType()))
            .build()
        return call(req, UploadState.serializer())!!
    }

    /** Returns the upload status after `complete`: `ready`, or `assembling` while the server is still verifying. */
    suspend fun complete(recordingId: String): String = call(
        request("recordings/$recordingId/complete").post(ByteArray(0).toRequestBody(null)).build(),
        CompleteAnswer.serializer(),
        allowEmpty = true // a v1 server answers 202 without a body
    )?.status ?: "assembling"

    /** Opens a session for live captions (status `recording`, no artifacts; since v1.1). */
    suspend fun openSession(req: OpenSessionRequest): CreateSessionResponse {
        val body = ApiJson.encodeToString(OpenSessionRequest.serializer(), req).toRequestBody(jsonType)
        return call(request("sessions").post(body).build(), CreateSessionResponse.serializer())!!
    }

    /** Opens a call that keeps nothing ("Read only"); [clientRef] is of this one start. */
    suspend fun openReadOnly(clientRef: String): ReadOnlyOpened {
        val body = ApiJson.encodeToString(OpenReadOnlyRequest.serializer(), OpenReadOnlyRequest(clientRef)).toRequestBody(jsonType)
        return call(request("sessions").post(body).build(), ReadOnlyOpened.serializer())!!
    }

    /** Finishes an open session with its artifacts and returns the upload slots (idempotent; since v1.1). */
    suspend fun finishSession(id: String, req: FinishSessionRequest, takenOut: Boolean = false): CreateSessionResponse {
        val body = withProject(ApiJson.encodeToJsonElement(FinishSessionRequest.serializer(), req), takenOut)
        return call(request("sessions/$id/finish").post(body).build(), CreateSessionResponse.serializer())!!
    }

    /**
     * [request] as it goes out. [takenOut] says `client_id: null` in it, where a project left out leaves the server's as it is, and
     * that a person picked it (2.0.0-dv): then no contact who called and no rule files it again. An older server takes the null.
     */
    private fun withProject(request: JsonElement, takenOut: Boolean): okhttp3.RequestBody {
        val none = mapOf("client_id" to JsonNull, "client_picked" to JsonPrimitive(true))
        val said = if (takenOut) JsonObject(request.jsonObject + none) else request
        return said.toString().toRequestBody(jsonType)
    }

    /** Reports one streaming period (idempotent on `report_id`; since v1.1), under its token's grant since API 2.0.0-bx. */
    suspend fun reportUsage(report: UsageReport) {
        // Whose report it is stays on the phone.
        val body = ApiJson.encodeToString(UsageReport.serializer(), report.copy(account = null)).toRequestBody(jsonType)
        call(request("usage").post(body).build(), null as KSerializer<Unit>?)
    }

    /** ADM-01 (`POST /api/v1/stt/refusals`): the speech provider refused a live session ([kind] `no_credit` or `bad_key`) → `204`. */
    suspend fun reportSttRefusal(kind: String, source: String = SttRefusals.SOURCE) {
        val body = buildJsonObject {
            put("kind", kind)
            put("source", source)
        }.toString().toRequestBody(jsonType)
        call(request("v1/stt/refusals").post(body).build(), null as KSerializer<Unit>?)
    }

    /**
     * `POST /api/v1/ai-feedback`: a thumbs up or down, or a report, on an AI answer ([com.echoledger.mobile.core.AiFeedback])
     * → `201 {id}`; the saved feedback's id, or null when the answer gives none.
     */
    suspend fun sendAiFeedback(report: com.echoledger.mobile.core.AiFeedback.Report): String? {
        val body = com.echoledger.mobile.core.AiFeedback.body(report).toString().toRequestBody(jsonType)
        val answer =
            call(request("v1/ai-feedback").post(body).build(), kotlinx.serialization.json.JsonObject.serializer(), allowEmpty = true)
        return com.echoledger.mobile.core.AiFeedback.idOf(answer)
    }

    /**
     * `POST /api/v1/feedback` (Help's Send feedback): [kind], the message and this app's version → `201 {id}`; the saved
     * feedback's id, or null when the answer gives none. `429` when too much was sent, `422` for an empty message.
     */
    suspend fun sendFeedback(kind: com.echoledger.mobile.core.AppFeedback.Kind, message: String, appVersion: String?): String? {
        val body = com.echoledger.mobile.core.AppFeedback.body(kind, message, appVersion).toString().toRequestBody(jsonType)
        val answer =
            call(request("v1/feedback").post(body).build(), kotlinx.serialization.json.JsonObject.serializer(), allowEmpty = true)
        return com.echoledger.mobile.core.AiFeedback.idOf(answer)
    }

    suspend fun postTranscript(sessionId: String, transcript: DeviceTranscript) {
        val body = ApiJson.encodeToString(DeviceTranscript.serializer(), transcript).toRequestBody(jsonType)
        call(request("sessions/$sessionId/transcripts").post(body).build(), null as KSerializer<Unit>?)
    }

    /** `GET /api/library`; [status] `recording` lists the calls still waiting for Keep or Discard, which a sync leaves out. */
    suspend fun library(since: String?, cursor: String?, status: String? = null): LibraryResponse {
        val builder = url("library").toHttpUrl().newBuilder().addQueryParameter("limit", "100")
        since?.let { builder.addQueryParameter("since", it) }
        status?.let { builder.addQueryParameter("status", it) }
        cursor?.let { builder.addQueryParameter("cursor", it) }
        val req = Request.Builder().url(builder.build()).header("Accept", "application/json")
            .apply { token?.let { header("Authorization", "Bearer $it") } }.get().build()
        return call(req, LibraryResponse.serializer())!!
    }

    /** `GET /api/sessions/{id}/screens` (since v1.5): the recording's screen moments in time order. */
    suspend fun screens(sessionId: String): List<com.echoledger.mobile.data.ScreenDto> =
        call(request("sessions/$sessionId/screens").get().build(), com.echoledger.mobile.data.ScreensResponse.serializer())!!.data

    /** The smart folders' counts on the server (since v1.5); null from an older server. */
    suspend fun libraryFolderCounts(): Map<String, Int>? =
        call(request("library/views").get().build(), com.echoledger.mobile.data.LibraryViewsDto.serializer())!!.folders

    /** `GET /api/clients/{id}/screens` (since v1.5): a project's screens, newest recording first, 60 per page. */
    suspend fun projectScreens(
        clientId: String,
        includeSubfolders: Boolean,
        cursor: String?
    ): com.echoledger.mobile.data.ProjectScreensResponse {
        val target = "$base/api/clients/$clientId/screens".toHttpUrl().newBuilder()
            .addQueryParameter("include_subfolders", if (includeSubfolders) "1" else "0")
            .apply { cursor?.let { addQueryParameter("cursor", it) } }
            .build()
        val req = Request.Builder().url(target).header("Accept", "application/json")
            .apply { token?.let { header("Authorization", "Bearer $it") } }.get().build()
        return call(req, com.echoledger.mobile.data.ProjectScreensResponse.serializer())!!
    }

    suspend fun deleteScreen(sessionId: String, screenId: String) {
        call(request("sessions/$sessionId/screens/$screenId").delete().build(), null as KSerializer<Unit>?)
    }

    /**
     * `POST /api/sessions/{id}/screens` (since v1.5): one picture at [atMs] of the recording. The same picture again is the
     * same screen (the server knows it by [sha256]); 403 `feature_not_in_plan` without screen moments in the plan.
     */
    suspend fun uploadScreen(
        sessionId: String,
        name: String,
        mime: String,
        bytes: ByteArray,
        atMs: Long,
        width: Int,
        height: Int,
        sha256: String,
        trigger: String = "manual"
    ): com.echoledger.mobile.data.ScreenDto {
        val body = okhttp3.MultipartBody.Builder().setType(okhttp3.MultipartBody.FORM)
            .addFormDataPart("image", name, bytes.toRequestBody(mime.toMediaType()))
            .addFormDataPart("at_ms", atMs.toString())
            .addFormDataPart("width", width.toString())
            .addFormDataPart("height", height.toString())
            .addFormDataPart("trigger", trigger)
            .addFormDataPart("sha256", sha256)
            .build()
        val req = request("sessions/$sessionId/screens").post(body).build()
        return call(req, com.echoledger.mobile.data.ScreenResponse.serializer())!!.data
    }

    /** A screen's picture from its signed link (no token: the link carries its own signature). */
    suspend fun screenImage(url: String): ByteArray = withContext(Dispatchers.IO) {
        http.newCall(Request.Builder().url(url).get().build()).execute().use { resp ->
            // Its status kept: a 403 is a signed link that ran out, which the caller can ask for again.
            if (!resp.isSuccessful) throw ApiException(resp.code, "The screen could not be loaded (${resp.code}).")
            resp.body.bytes()
        }
    }

    /** `GET /api/sessions/{id}/pack` (since v1.5): the meeting pack, a PDF or a ZIP, in [view]. */
    suspend fun meetingPack(sessionId: String, format: String, view: String?): Pair<ByteArray, String> = withContext(Dispatchers.IO) {
        val url = url("sessions/$sessionId/pack").toHttpUrl().newBuilder().addQueryParameter("format", format)
            .apply { view?.let { addQueryParameter("view", it) } }.build()
        val req = Request.Builder().url(url).apply { token?.let { header("Authorization", "Bearer $it") } }.get().build()
        http.newCall(req).execute().use { resp ->
            if (!resp.isSuccessful) parse(resp, null as KSerializer<Unit>?)
            val name = ExportNames.fromDisposition(resp.header("Content-Disposition")) ?: "Meeting pack.$format"
            resp.body.bytes() to name
        }
    }

    /** A smart folder the phone cannot work out from its own copy (since v1.5: `imported`, `shared`), first 100. */
    suspend fun libraryFolder(folder: String): LibraryResponse {
        val url = url("library").toHttpUrl().newBuilder().addQueryParameter("folder", folder).addQueryParameter("limit", "100").build()
        val req = Request.Builder().url(url).header("Accept", "application/json")
            .apply { token?.let { header("Authorization", "Bearer $it") } }.get().build()
        return call(req, LibraryResponse.serializer())!!
    }

    /** `GET /api/links/resolve` (since v1.5): what a share, project or request link is for this phone; null = open the web page. */
    suspend fun resolveLink(link: String): com.echoledger.mobile.data.ResolvedLinkDto? = runCatching {
        val url = url("links/resolve").toHttpUrl().newBuilder().addQueryParameter("url", link).build()
        val req = Request.Builder().url(url).header("Accept", "application/json")
            .apply { token?.let { header("Authorization", "Bearer $it") } }.get().build()
        call(req, com.echoledger.mobile.data.ResolvedLinkDto.serializer())
    }.getOrNull()

    /** [limitMs]: for the whole of it, where somebody waits for it; null: as long as any request may take. */
    suspend fun transcript(id: String, limitMs: Long? = null): TranscriptDto {
        val client = limitMs?.let { http.newBuilder().callTimeout(it, TimeUnit.MILLISECONDS).build() } ?: http
        return call(request("transcripts/$id").get().build(), TranscriptDto.serializer(), client = client)!!
    }

    /**
     * `POST /api/transcripts/{id}/suggestions/{n}` (since 1.4): accept (the words change) or dismiss a suggested fix. Since
     * 2.0.0-do never in a version that the recording does not show any more.
     */
    suspend fun decideSuggestion(id: String, suggestion: Int, accept: Boolean): EditedLine {
        val body = buildJsonObject { put("accept", accept) }.toString().toRequestBody(jsonType)
        return edited(request("transcripts/$id/suggestions/$suggestion").post(body).build())
    }

    /** What came of a line's new words, typed or a suggested fix. */
    sealed interface EditedLine {
        /** They are saved: the transcript as it is afterwards, with `learn` for a recording in a project (since v1.4). */
        data class Saved(val transcript: TranscriptDto) : EditedLine

        /** Nothing is saved ([com.echoledger.mobile.core.Problems.NEWER_TEXT]): what the recording shows [now]. */
        data class Newer(val now: TranscriptDto) : EditedLine
    }

    /**
     * `PATCH /api/transcripts/{id}` (since v1.1): line [index]'s new words. [was] (since 2.0.0-dk): the words that stood there
     * when the person began, so that newer ones of another device are never written over.
     */
    suspend fun editLine(id: String, index: Int, text: String, was: String): EditedLine {
        val edit = buildJsonObject {
            put("index", index)
            put("text", text)
            put("was", was)
        }
        val body = buildJsonObject { put("edits", kotlinx.serialization.json.JsonArray(listOf(edit))) }.toString().toRequestBody(jsonType)
        return edited(request("transcripts/$id").patch(body).build())
    }

    private suspend fun edited(request: Request): EditedLine = try {
        EditedLine.Saved(call(request, TranscriptDto.serializer())!!)
    } catch (e: ApiException) {
        EditedLine.Newer(transcriptOfNow(e) ?: throw e)
    }

    private fun transcriptOfNow(e: ApiException): TranscriptDto? {
        if (e.status != 409 || e.code !in com.echoledger.mobile.core.Problems.NEWER_TEXT) return null
        val now = e.body?.get("transcript") ?: return null
        return runCatching { ApiJson.decodeFromJsonElement(TranscriptDto.serializer(), now) }.getOrNull()
    }

    suspend fun sessionDetail(id: String): SessionDetailDto = call(request("sessions/$id").get().build(), SessionDetailDto.serializer())!!

    suspend fun deleteSession(id: String) {
        call(request("sessions/$id").delete().build(), null as KSerializer<Unit>?)
        deleted(listOf(id))
    }

    /** `GET /api/transcripts/{id}/views` (since v1.2): the Show as views and their state. */
    suspend fun transcriptViews(transcriptId: String): TranscriptViewsDto =
        call(request("transcripts/$transcriptId/views").get().build(), TranscriptViewsDto.serializer())!!

    /** `POST /api/transcripts/{id}/views` (since v1.2): starts making the Show as views. */
    suspend fun makeTranscriptViews(transcriptId: String): TranscriptViewsDto =
        call(request("transcripts/$transcriptId/views").post("{}".toRequestBody(jsonType)).build(), TranscriptViewsDto.serializer())!!

    /** `POST /api/sessions/{id}/retranscribe` (since v1.2): "Re-transcribe as <language>"; null = Auto. */
    suspend fun retranscribe(sessionId: String, language: String?) {
        val body = buildJsonObject { put("language", language) }.toString().toRequestBody(jsonType)
        call(request("sessions/$sessionId/retranscribe").post(body).build(), null as KSerializer<Unit>?)
    }

    /**
     * `POST /api/sessions/{id}/improve` (contract 2.0.0-ab): [language] a code or "auto"; [speakers] 2, 3 or null (Auto).
     * Answers with the job started, or the one already waiting or running for this recording.
     */
    suspend fun improve(sessionId: String, language: String, speakers: Int?): ImproveJobDto {
        val body = buildJsonObject {
            put("language", language)
            if (speakers == null) put("speakers", "auto") else put("speakers", speakers)
        }.toString().toRequestBody(jsonType)
        return call(
            request("sessions/$sessionId/improve").post(body).build(),
            com.echoledger.mobile.data.ImproveAnswer.serializer()
        )!!.job!!
    }

    /** `GET /api/sessions/{id}/improve`: the newest Improve of the recording (or null), its estimate and whether Speakers apply. */
    suspend fun improveStatus(sessionId: String): com.echoledger.mobile.data.ImproveAnswer =
        call(request("sessions/$sessionId/improve").get().build(), com.echoledger.mobile.data.ImproveAnswer.serializer())!!

    /** `DELETE /api/sessions/{id}/improve`: stops it; the transcript stays as it was. */
    suspend fun cancelImprove(sessionId: String): ImproveJobDto? =
        call(request("sessions/$sessionId/improve").delete().build(), com.echoledger.mobile.data.ImproveAnswer.serializer())!!.job

    /** `GET /api/sessions/{id}/versions`: the transcript and its earlier versions, the current one first. */
    suspend fun transcriptVersions(sessionId: String): List<com.echoledger.mobile.data.TranscriptVersionDto> =
        call(request("sessions/$sessionId/versions").get().build(), com.echoledger.mobile.data.VersionsAnswer.serializer())!!.versions

    /** `POST /api/sessions/{id}/versions/{transcript}/use`: that version becomes the transcript again. */
    suspend fun useTranscriptVersion(sessionId: String, transcriptId: String): List<com.echoledger.mobile.data.TranscriptVersionDto> = call(
        request("sessions/$sessionId/versions/$transcriptId/use").post("{}".toRequestBody(jsonType)).build(),
        com.echoledger.mobile.data.VersionsAnswer.serializer()
    )!!.versions

    /** `GET /api/search` (since v1.1): every recording's title and transcript. */
    suspend fun search(query: String, tag: String? = null, bookmarked: Boolean = false): SearchResponse {
        val builder = url("search").toHttpUrl().newBuilder().addQueryParameter("q", query.trim())
        tag?.let { builder.addQueryParameter("tag", it) }
        if (bookmarked) builder.addQueryParameter("bookmarked", "1")
        val req = Request.Builder().url(builder.build()).header("Accept", "application/json")
            .apply { token?.let { header("Authorization", "Bearer $it") } }.get().build()
        return call(req, SearchResponse.serializer())!!
    }

    /** `GET /api/transcripts/{id}/export`: the file and the name the server gives it; [view] a Show as view (since v1.2). */
    suspend fun export(transcriptId: String, format: String, view: String? = null): Pair<ByteArray, String> = withContext(Dispatchers.IO) {
        val target = url("transcripts/${segment(transcriptId)}/export").toHttpUrl().newBuilder().addQueryParameter("format", format)
            .apply { view?.let { addQueryParameter("view", it) } }.build()
        val req = Request.Builder().url(target).apply { token?.let { header("Authorization", "Bearer $it") } }.get().build()
        http.newCall(req).execute().use { resp ->
            if (!resp.isSuccessful) parse(resp, null as KSerializer<Unit>?)
            val name = ExportNames.fromDisposition(resp.header("Content-Disposition")) ?: "transcript.$format"
            resp.body.bytes() to name
        }
    }

    /**
     * Export ▸ For AI, with screens (since 2.1, AIX-01): `GET /api/transcripts/{id}/export?format=ai_zip|ai_pdf`, the
     * transcript with its screens as one file, saved into [dir] under the server's name and streamed to disk. A small
     * recording's file comes at once. A large one is made on the server's queue (`202`): [onQueued] is told, then
     * `GET /api/ai-exports/{id}` is asked every [pollMs] until it is ready (fetched from its signed link without the
     * token, and only from this server) or failed, for at most [waitMs]. Its failures are [AiExportException]s.
     */
    suspend fun exportForAi(
        transcriptId: String,
        format: String,
        dir: File,
        pollMs: Long = AI_EXPORT_POLL_MS,
        waitMs: Long = AI_EXPORT_WAIT_MS,
        onQueued: () -> Unit = {}
    ): File {
        require(format in AI_EXPORT_FORMATS) { "Not an export for AI: $format" }
        val fallback = "transcript (for AI).${if (format == "ai_pdf") "pdf" else "zip"}"
        val target = url("transcripts/${segment(transcriptId)}/export").toHttpUrl().newBuilder().addQueryParameter("format", format).build()
        val req = Request.Builder().url(target).apply { token?.let { header("Authorization", "Bearer $it") } }.get().build()
        var queued: AiExportDto? = null
        val now = withContext(Dispatchers.IO) {
            http.newCall(req).execute().use { resp ->
                if (resp.code == 202) {
                    queued = parse(resp, AiExportDto.serializer())
                    null
                } else {
                    if (!resp.isSuccessful) parse(resp, null as KSerializer<Unit>?)
                    saveBody(resp, dir, ExportNames.fromDisposition(resp.header("Content-Disposition")) ?: fallback)
                }
            }
        }
        if (now != null) return now
        var job = queued ?: throw IOException(UNREADABLE_ANSWER)
        onQueued()
        var waited = 0L
        while (true) {
            when (job.status) {
                "ready" -> {
                    val link = job.url ?: throw IOException(UNREADABLE_ANSWER)
                    if (!onServer(link)) throw AiExportException(AiExportException.Reason.OffServer)
                    val name = job.filename?.let(ExportNames::clean) ?: fallback
                    return withContext(Dispatchers.IO) {
                        // A signed link: it needs no token, and none is sent.
                        http.newCall(Request.Builder().url(link).get().build()).execute().use { resp ->
                            if (!resp.isSuccessful) parse(resp, null as KSerializer<Unit>?)
                            saveBody(resp, dir, ExportNames.fromDisposition(resp.header("Content-Disposition")) ?: name)
                        }
                    }
                }

                "failed" -> throw AiExportException(AiExportException.Reason.Failed, job.error)
            }
            if (waited >= waitMs) throw AiExportException(AiExportException.Reason.TooSlow)
            delay(pollMs)
            waited += pollMs
            job = call(request("ai-exports/${segment(job.id)}").get().build(), AiExportDto.serializer())!!
        }
    }

    /** Writes [resp]'s body to [name] in [dir] through a `.part` file, so a cut download leaves no half file. */
    private fun saveBody(resp: Response, dir: File, name: String): File {
        dir.mkdirs()
        val file = File(dir, name)
        val part = File(dir, "$name.part")
        try {
            resp.body.byteStream().use { input -> part.outputStream().use { input.copyTo(it) } }
            if (file.exists()) file.delete()
            if (!part.renameTo(file)) throw IOException("The export could not be saved on this phone.")
        } catch (e: Exception) {
            part.delete()
            throw e
        }
        return file
    }

    /** `POST /api/sessions/{id}/shares`: the new link with its URL (shown once). */
    suspend fun createShare(sessionId: String, expiresIn: Long, password: String?, includeAudio: Boolean): ShareLinkDto {
        val body = buildJsonObject {
            put("expires_in", expiresIn)
            password?.takeIf { it.isNotEmpty() }?.let { put("password", it) }
            put("include_audio", includeAudio)
        }.toString().toRequestBody(jsonType)
        return call(request("sessions/$sessionId/shares").post(body).build(), ShareLinkDto.serializer())!!
    }

    suspend fun shares(sessionId: String): ShareListResponse =
        call(request("sessions/$sessionId/shares").get().build(), ShareListResponse.serializer())!!

    suspend fun revokeShare(id: String) {
        call(request("shares/$id").delete().build(), null as KSerializer<Unit>?)
    }

    /**
     * `PATCH /api/sessions/{id}` (since v1.1): pin, client folder or labels. Only the arguments given are sent;
     * [clearClient] sends `client_id: null` (no client).
     */
    suspend fun updateSession(
        id: String,
        pinned: Boolean? = null,
        clientId: String? = null,
        clearClient: Boolean = false,
        labels: List<String>? = null,
        keep: Boolean? = null,
        title: String? = null,
        important: Boolean? = null
    ) {
        val body = buildJsonObject {
            title?.let { put("title", it) }
            pinned?.let { put("pinned", it) }
            important?.let { put("important", it) }
            keep?.let { put("keep", it) }
            if (clearClient) put("client_id", kotlinx.serialization.json.JsonNull) else clientId?.let { put("client_id", it) }
            labels?.let { list -> put("labels", buildJsonArray { list.forEach { add(kotlinx.serialization.json.JsonPrimitive(it)) } }) }
        }.toString().toRequestBody(jsonType)
        call(request("sessions/$id").patch(body).build(), null as KSerializer<Unit>?)
    }

    /**
     * `PATCH /api/sessions/{id}` with the end of a call (contract 2.0.0-z): `ended_at` (ISO 8601 UTC) and `duration_ms`, so
     * every device shows it waiting at once. The server keeps the first one (a retry is safe); an older one answers 200
     * and stores nothing.
     */
    suspend fun endCall(sessionId: String, endedAt: String, durationMs: Long) {
        val body = buildJsonObject {
            put("ended_at", endedAt)
            put("duration_ms", durationMs)
        }.toString().toRequestBody(jsonType)
        call(request("sessions/$sessionId").patch(body).build(), null as KSerializer<Unit>?)
    }

    // ---- Lists (contract 2.0.0-m) ----------------------------------------------------------------------------------

    private fun listPath(key: String) = "lists/" + java.net.URLEncoder.encode(key, "UTF-8").replace("+", "%20")

    /** `GET /api/lists`: the person's lists in the chip row's order. */
    suspend fun lists(): List<com.echoledger.mobile.data.ListDto> =
        call(request("lists").get().build(), com.echoledger.mobile.data.ListsResponse.serializer())!!.data

    /** `POST /api/lists`: an empty list at the end of the row, in [color] (`#rrggbb`), with [icon] (2.0.0-ce) when given. */
    suspend fun createList(name: String, color: String?, icon: String? = null): com.echoledger.mobile.data.ListDto {
        val body = buildJsonObject {
            put("name", name)
            color?.let { put("color", it) }
            icon?.let { put("icon", it) }
        }.toString().toRequestBody(jsonType)
        return call(request("lists").post(body).build(), com.echoledger.mobile.data.ListResponse.serializer())!!.data
    }

    /**
     * `PATCH /api/lists/{key}`: a new name (on every recording of the person at once), colour and/or icon (2.0.0-ce; a
     * [com.echoledger.mobile.data.ListIcon] of null takes it off).
     */
    suspend fun updateList(
        key: String,
        name: String? = null,
        color: String? = null,
        icon: com.echoledger.mobile.data.ListIcon? = null
    ): com.echoledger.mobile.data.ListDto {
        val body = buildJsonObject {
            name?.let { put("name", it) }
            color?.let { put("color", it) }
            icon?.let { put("icon", it.name?.let(::JsonPrimitive) ?: kotlinx.serialization.json.JsonNull) }
        }.toString().toRequestBody(jsonType)
        return call(request(listPath(key)).patch(body).build(), com.echoledger.mobile.data.ListResponse.serializer())!!.data
    }

    /** `DELETE /api/lists/{key}`: the label comes off every recording and the list goes; the recordings stay. */
    suspend fun deleteList(key: String): com.echoledger.mobile.data.ListDeletedAnswer =
        call(request(listPath(key)).delete().build(), com.echoledger.mobile.data.ListDeletedAnswer.serializer())!!

    /** `POST /api/lists/defaults` (2.0.0-ce, labels_v2): adds the default labels the person lacks. */
    suspend fun addDefaultLists(): com.echoledger.mobile.data.ListDefaultsAnswer {
        val body = "{}".toRequestBody(jsonType)
        return call(request("lists/defaults").post(body).build(), com.echoledger.mobile.data.ListDefaultsAnswer.serializer())!!
    }

    /** `POST /api/lists/{key}/restore` (2.0.0-ce): Undo after Delete, within its minute, from any device. */
    suspend fun restoreList(key: String): com.echoledger.mobile.data.ListRestoredAnswer {
        val body = "{}".toRequestBody(jsonType)
        return call(request(listPath(key) + "/restore").post(body).build(), com.echoledger.mobile.data.ListRestoredAnswer.serializer())!!
    }

    /** `PUT /api/lists/order`: every list's key once, in the new order. */
    suspend fun orderLists(keys: List<String>): List<com.echoledger.mobile.data.ListDto> {
        val body = buildJsonObject {
            put("keys", buildJsonArray { keys.forEach { add(kotlinx.serialization.json.JsonPrimitive(it)) } })
        }.toString().toRequestBody(jsonType)
        return call(request("lists/order").put(body).build(), com.echoledger.mobile.data.ListsResponse.serializer())!!.data
    }

    // ---- Saved views (contract 2.0.0-p) ----------------------------------------------------------------------------

    /** `GET /api/views`: the person's views in their order, and their version. */
    suspend fun views(): com.echoledger.mobile.data.SavedViewsAnswer =
        call(request("views").get().build(), com.echoledger.mobile.data.SavedViewsAnswer.serializer())!!

    /** `POST /api/views`: a new view at the end of My views; the same [body]'s `client_ref` again answers the one it made. */
    suspend fun createView(body: kotlinx.serialization.json.JsonObject): com.echoledger.mobile.data.SavedViewAnswer = call(
        request("views").post(body.toString().toRequestBody(jsonType)).build(),
        com.echoledger.mobile.data.SavedViewAnswer.serializer()
    )!!

    /**
     * `PATCH /api/call-rules/preferences`: one choice kept for the account (docs/API.md "Choices that follow the account"),
     * e.g. `hide_live_words`; the others keep their value.
     */
    suspend fun setCallPreference(key: String, value: Boolean) {
        val body = kotlinx.serialization.json.buildJsonObject { put(key, kotlinx.serialization.json.JsonPrimitive(value)) }
        call(
            request("call-rules/preferences").patch(body.toString().toRequestBody(jsonType)).build(),
            null as KSerializer<Unit>?,
            allowEmpty = true
        )
    }

    /** `PATCH /api/views/{id}`: the fields in [body] change, the others stay. */
    suspend fun updateView(id: String, body: kotlinx.serialization.json.JsonObject): com.echoledger.mobile.data.SavedViewAnswer = call(
        request("views/" + java.net.URLEncoder.encode(id, "UTF-8")).patch(body.toString().toRequestBody(jsonType)).build(),
        com.echoledger.mobile.data.SavedViewAnswer.serializer()
    )!!

    /** `DELETE /api/views/{id}`. */
    suspend fun deleteView(id: String): com.echoledger.mobile.data.SavedViewDeleted = call(
        request("views/" + java.net.URLEncoder.encode(id, "UTF-8")).delete().build(),
        com.echoledger.mobile.data.SavedViewDeleted.serializer()
    )!!

    /** `PUT /api/views/order`: every view's id once, in the new order. */
    suspend fun orderViews(ids: List<String>): com.echoledger.mobile.data.SavedViewsAnswer {
        val body = buildJsonObject {
            put("ids", buildJsonArray { ids.forEach { add(kotlinx.serialization.json.JsonPrimitive(it)) } })
        }.toString().toRequestBody(jsonType)
        return call(request("views/order").put(body).build(), com.echoledger.mobile.data.SavedViewsAnswer.serializer())!!
    }

    /** `POST /api/sessions/bulk` (since v1.1): one action for up to 200 recordings; how many changed. */
    suspend fun bulk(ids: List<String>, action: String, clientId: String? = null, label: String? = null): Int {
        val body = buildJsonObject {
            put("ids", buildJsonArray { ids.forEach { add(kotlinx.serialization.json.JsonPrimitive(it)) } })
            put("action", action)
            put("client_id", clientId?.let { kotlinx.serialization.json.JsonPrimitive(it) } ?: kotlinx.serialization.json.JsonNull)
            label?.let { put("label", it) }
        }.toString().toRequestBody(jsonType)
        val changed = call(request("sessions/bulk").post(body).build(), BulkAnswer.serializer())!!.changed
        if (action == "delete") deleted(ids)
        return changed
    }

    /** `POST /api/sessions/{id}/transcribe` (2.0.0-j): starts the first transcript of an audio-only recording. */
    suspend fun transcribeSession(sessionId: String): com.echoledger.mobile.data.SessionTranscribeAnswer = call(
        request("sessions/$sessionId/transcribe").post("{}".toRequestBody(jsonType)).build(),
        com.echoledger.mobile.data.SessionTranscribeAnswer.serializer()
    )!!

    private fun idsBody(ids: List<String>) = buildJsonObject {
        put("ids", buildJsonArray { ids.forEach { add(kotlinx.serialization.json.JsonPrimitive(it)) } })
    }.toString().toRequestBody(jsonType)

    /** `POST /api/sessions/transcribe-estimate` (2.0.0-j): the plan minutes transcribing [ids] would use; no side effects. */
    suspend fun transcribeEstimate(ids: List<String>): com.echoledger.mobile.data.TranscribeEstimateAnswer = call(
        request("sessions/transcribe-estimate").post(idsBody(ids)).build(),
        com.echoledger.mobile.data.TranscribeEstimateAnswer.serializer()
    )!!

    /** `POST /api/sessions/transcribe` (2.0.0-j): "Transcribe selected", all or nothing for the month's minutes. */
    suspend fun transcribeSessions(ids: List<String>): com.echoledger.mobile.data.TranscribeManyAnswer =
        call(request("sessions/transcribe").post(idsBody(ids)).build(), com.echoledger.mobile.data.TranscribeManyAnswer.serializer())!!

    /** `POST /api/sessions/export` (since v1.1): the finished transcripts of many recordings in one zip file. */
    suspend fun exportSessions(ids: List<String>, format: String): Pair<ByteArray, String> = withContext(Dispatchers.IO) {
        val body = buildJsonObject {
            put("ids", buildJsonArray { ids.forEach { add(kotlinx.serialization.json.JsonPrimitive(it)) } })
            put("format", format)
        }.toString().toRequestBody(jsonType)
        val req = Request.Builder().url(url("sessions/export")).apply {
            token?.let { header("Authorization", "Bearer $it") }
        }.post(body).build()
        http.newCall(req).execute().use { resp ->
            if (!resp.isSuccessful) parse(resp, null as KSerializer<Unit>?)
            val name = ExportNames.fromDisposition(resp.header("Content-Disposition")) ?: "EchoLedger transcripts.zip"
            resp.body.bytes() to name
        }
    }

    /** `POST /api/clients` (since v1.1): a new client folder. */
    suspend fun createClient(name: String): ClientDto {
        val body = buildJsonObject { put("name", name) }.toString().toRequestBody(jsonType)
        return call(request("clients").post(body).build(), ClientResponse.serializer())!!.data
    }

    /** `PATCH /api/clients/{id}` with the client's default language (since v1.1.2); null = the console default. */
    suspend fun setClientLanguage(id: String, language: String?) {
        val body = buildJsonObject {
            if (language == null) put("language", kotlinx.serialization.json.JsonNull) else put("language", language)
        }.toString().toRequestBody(jsonType)
        call(request("clients/$id").patch(body).build(), null as KSerializer<Unit>?)
    }

    // ---- Projects, filing rules and sharing (since v1.5) ----------------------------------------------------------

    /** `POST /api/clients` with a parent: a new project, inside [parentId] when given. */
    suspend fun createProject(name: String, parentId: String?, look: com.echoledger.mobile.data.ProjectLookEdit? = null): ClientDto {
        val body = buildJsonObject {
            put("name", name)
            parentId?.let { put("parent_id", it) }
            // The redesigned New project (2.0.0-cd): its icon, colour and line, each only when chosen.
            look?.icon?.let { put("icon", it) }
            look?.colorToken?.let { put("color_token", it) }
            look?.description?.trim()?.takeIf { it.isNotEmpty() }?.let { put("description", it) }
        }.toString().toRequestBody(jsonType)
        return call(request("clients").post(body).build(), ClientResponse.serializer())!!.data
    }

    /** `PATCH /api/clients/{id}`: rename, move ([toTop] moves it to the top level) and/or pin a project. */
    suspend fun updateProject(
        id: String,
        name: String? = null,
        parentId: String? = null,
        toTop: Boolean = false,
        pinned: Boolean? = null
    ): ClientDto {
        val body = buildJsonObject {
            name?.let { put("name", it) }
            pinned?.let { put("pinned", it) }
            if (toTop) put("parent_id", kotlinx.serialization.json.JsonNull) else parentId?.let { put("parent_id", it) }
        }.toString().toRequestBody(jsonType)
        return call(request("clients/$id").patch(body).build(), ClientResponse.serializer())!!.data
    }

    /** `PATCH /api/clients/{id}` (since 2.0.0-cd): a project's icon, colour and one-line description. */
    suspend fun setProjectLook(id: String, edit: com.echoledger.mobile.data.ProjectLookEdit): ClientDto {
        val body = buildJsonObject {
            put("icon", edit.icon?.let { JsonPrimitive(it) } ?: kotlinx.serialization.json.JsonNull)
            put("color_token", edit.colorToken?.let { JsonPrimitive(it) } ?: kotlinx.serialization.json.JsonNull)
            val description = edit.description?.trim()?.takeIf { it.isNotEmpty() }
            put("description", description?.let { JsonPrimitive(it) } ?: kotlinx.serialization.json.JsonNull)
        }.toString().toRequestBody(jsonType)
        return call(request("clients/$id").patch(body).build(), ClientResponse.serializer())!!.data
    }

    /**
     * `PUT /api/sessions/{id}/speakers`: names for the recording's speakers ("Client" → "Ali", "" takes a name away; one
     * that is left out stays as it is); with [rememberForProject] they also become the names of its project's next
     * recordings. At least one name. The names it now has.
     */
    suspend fun renameSpeakers(sessionId: String, names: Map<String, String>, rememberForProject: Boolean = false): Map<String, String> {
        val body = buildJsonObject {
            put("names", buildJsonObject { names.forEach { (key, name) -> put(key, name) } })
            if (rememberForProject) put("remember_for_client", true)
        }.toString().toRequestBody(jsonType)
        return call(request("sessions/$sessionId/speakers").put(body).build(), SpeakerNamesResponse.serializer())!!.speakerNames
    }

    /** `DELETE /api/clients/{id}`: its recordings go to No project, its subfolders up a level. */
    suspend fun deleteProject(id: String): DeletedProjectAnswer =
        call(request("clients/$id").delete().build(), DeletedProjectAnswer.serializer())!!

    suspend fun filingRules(clientId: String): List<FilingRuleDto> =
        call(request("clients/$clientId/rules").get().build(), FilingRulesResponse.serializer())!!.data

    suspend fun addFilingRule(clientId: String, kind: String, value: String): FilingRuleDto {
        val body = buildJsonObject {
            put("kind", kind)
            put("value", value)
        }.toString().toRequestBody(jsonType)
        return call(request("clients/$clientId/rules").post(body).build(), FilingRuleResponse.serializer())!!.data
    }

    suspend fun deleteFilingRule(clientId: String, ruleId: Long) {
        call(request("clients/$clientId/rules/$ruleId").delete().build(), null as KSerializer<Unit>?)
    }

    /**
     * A share link of a recording ([sessionId]) or a project ([clientId]): [audience] `public`, `password` or `people`
     * ([people] are emails), [allowDownload], and when it ends ([expiresAt] ISO, null = never). The URL is shown once.
     */
    suspend fun createShareLink(
        sessionId: String?,
        clientId: String?,
        audience: String,
        password: String?,
        people: List<String>,
        allowDownload: Boolean,
        expiresAt: String?
    ): ShareLinkDto {
        val body = buildJsonObject {
            put("audience", audience)
            if (audience == "password") password?.let { put("password", it) }
            if (audience == "people") put("people", buildJsonArray { people.forEach { add(kotlinx.serialization.json.JsonPrimitive(it)) } })
            put("allow_download", allowDownload)
            expiresAt?.let { put("expires_at", it) }
        }.toString().toRequestBody(jsonType)
        val path = if (clientId != null) "clients/$clientId/shares" else "sessions/$sessionId/shares"
        return call(request(path).post(body).build(), ShareLinkDto.serializer())!!
    }

    /**
     * `GET /api/clients/{id}/members` (since 2.0.0-bp): who can open one of your projects, the sends and open links of
     * the projects it sits in counted; `404 not_found` on an older server.
     */
    suspend fun projectMembers(clientId: String): ProjectMembersResponse =
        call(request("clients/$clientId/members").get().build(), ProjectMembersResponse.serializer())!!

    /** Whether nobody but our user can open this project. An answer that does not say both of it is no yes. */
    suspend fun onlyMine(clientId: String): Boolean {
        val said = call(request("clients/$clientId/members").get().build(), JsonObject.serializer())!!
        return listOf("people", "links").all { (said[it] as? JsonArray)?.isEmpty() == true }
    }

    /** `GET /api/shares`: every link the person made, a recording's or a project's, newest first (Shared › My links). */
    suspend fun allShares(): ShareListResponse = call(request("shares").get().build(), ShareListResponse.serializer())!!

    /** `GET /api/shares?client_id=`: a project's links. */
    suspend fun projectShares(clientId: String): ShareListResponse =
        call(request("shares?client_id=$clientId").get().build(), ShareListResponse.serializer())!!

    /** Send a recording ([sessionId]) or a project ([clientId]) to teammates by email; how many got it. */
    suspend fun sendToTeammates(sessionId: String?, clientId: String?, to: List<String>, note: String?): Int {
        val body = buildJsonObject {
            put("to", buildJsonArray { to.forEach { add(kotlinx.serialization.json.JsonPrimitive(it)) } })
            note?.takeIf { it.isNotBlank() }?.let { put("note", it) }
        }.toString().toRequestBody(jsonType)
        val path = if (clientId != null) "clients/$clientId/send" else "sessions/$sessionId/send"
        return call(request(path).post(body).build(), SentAnswer.serializer())!!.sent
    }

    /** `GET /api/sent` (since v1.5): what you sent of this recording or project. */
    suspend fun sentOf(sessionId: String?, clientId: String?): List<com.echoledger.mobile.data.SentItemDto> {
        val query = if (clientId != null) "client_id=$clientId" else "session_id=$sessionId"
        return call(request("sent?$query").get().build(), com.echoledger.mobile.data.SentListResponse.serializer())!!.data
    }

    /** `DELETE /api/sent/{id}` (since v1.5): stop sharing what you sent; a copy they saved stays theirs. */
    suspend fun stopSharing(id: String) {
        call(request("sent/$id").delete().build(), null as KSerializer<Unit>?)
    }

    suspend fun sharedWithMe(): List<SharedItemDto> = call(request("shared-with-me").get().build(), SharedResponse.serializer())!!.data

    suspend fun saveShared(id: String): SavedSharedAnswer =
        call(request("shared-with-me/$id/save").post("{}".toRequestBody(jsonType)).build(), SavedSharedAnswer.serializer())!!

    suspend fun removeShared(id: String) {
        call(request("shared-with-me/$id").delete().build(), null as KSerializer<Unit>?)
    }

    suspend fun requestLinks(): List<RequestLinkDto> =
        call(request("request-links").get().build(), RequestLinksResponse.serializer())!!.data

    /** [settings] only while request_messages is on (2.0.0-cc); without them the server keeps its defaults. */
    suspend fun createRequestLink(title: String, clientId: String?, expiresAt: String?, settings: RequestSettings? = null): RequestLinkDto {
        val body = buildJsonObject {
            put("title", title)
            put("client_id", clientId?.let { kotlinx.serialization.json.JsonPrimitive(it) } ?: kotlinx.serialization.json.JsonNull)
            expiresAt?.let { put("expires_at", it) }
            settings?.let { putRequestSettings(it) }
        }.toString().toRequestBody(jsonType)
        return call(request("request-links").post(body).build(), RequestLinkResponse.serializer())!!.data
    }

    /** `PATCH /api/request-links/{id}` (2.0.0-cc): a link's message settings. */
    suspend fun updateRequestLink(id: String, settings: RequestSettings): RequestLinkDto {
        val body = buildJsonObject { putRequestSettings(settings) }.toString().toRequestBody(jsonType)
        return call(request("request-links/$id").patch(body).build(), RequestLinkResponse.serializer())!!.data
    }

    private fun kotlinx.serialization.json.JsonObjectBuilder.putRequestSettings(settings: RequestSettings) {
        put("message_max_chars", settings.messageMaxChars)
        put("voice_note_max_minutes", settings.voiceNoteMaxMinutes)
        put("name_required", settings.nameRequired)
        put("email_required", settings.emailRequired)
    }

    suspend fun revokeRequestLink(id: String) {
        call(request("request-links/$id").delete().build(), null as KSerializer<Unit>?)
    }

    // ---- Request submissions (since 2.0.0-cc, flag request_messages) -----------------------------------------------

    /** `GET /api/request-submissions`: newest first; [clientId] a project's, or `none` for the Library's Submissions. */
    suspend fun submissions(clientId: String?, cursor: String?): com.echoledger.mobile.data.SubmissionsPage {
        val target = url("request-submissions").toHttpUrl().newBuilder()
            .apply {
                clientId?.let { addQueryParameter("client_id", it) }
                cursor?.let { addQueryParameter("cursor", it) }
            }
            .build()
        val req = Request.Builder().url(target).header("Accept", "application/json")
            .apply { token?.let { header("Authorization", "Bearer $it") } }.get().build()
        return call(req, com.echoledger.mobile.data.SubmissionsPage.serializer())!!
    }

    suspend fun submission(id: String): com.echoledger.mobile.data.SubmissionDto =
        call(request("request-submissions/$id").get().build(), com.echoledger.mobile.data.SubmissionResponse.serializer())!!.data

    /** Moves the whole submission to [clientId] (null: back to No project), or only [partIds]. */
    suspend fun moveSubmission(id: String, clientId: String?, partIds: List<String>?): com.echoledger.mobile.data.SubmissionDto {
        val body = buildJsonObject {
            put("client_id", clientId?.let { JsonPrimitive(it) } ?: kotlinx.serialization.json.JsonNull)
            partIds?.let { ids -> put("part_ids", buildJsonArray { ids.forEach { add(JsonPrimitive(it)) } }) }
        }.toString().toRequestBody(jsonType)
        val req = request("request-submissions/$id/move").post(body).build()
        return call(req, com.echoledger.mobile.data.SubmissionResponse.serializer())!!.data
    }

    /** Takes one part out to Trash for 7 days. */
    suspend fun removeSubmissionPart(id: String, part: String): com.echoledger.mobile.data.SubmissionDto {
        val req = request("request-submissions/$id/parts/$part").delete().build()
        return call(req, com.echoledger.mobile.data.SubmissionResponse.serializer())!!.data
    }

    suspend fun restoreSubmissionPart(id: String, part: String): com.echoledger.mobile.data.SubmissionDto {
        val req = request("request-submissions/$id/parts/$part/restore").post("{}".toRequestBody(jsonType)).build()
        return call(req, com.echoledger.mobile.data.SubmissionResponse.serializer())!!.data
    }

    suspend fun deleteSubmission(id: String) {
        call(request("request-submissions/$id").delete().build(), null as KSerializer<Unit>?)
    }

    /**
     * `GET /api/request-submissions/{id}/zip`: the message and the originals, written straight into [dir] under the
     * server's file name (no folder in it). Never held in memory: a ZIP holds every original, each up to the link's size.
     */
    suspend fun submissionZip(id: String, dir: File): File = withContext(Dispatchers.IO) {
        http.newCall(request("request-submissions/$id/zip").get().build()).execute().use { resp ->
            if (!resp.isSuccessful) parse(resp, null as KSerializer<Unit>?)
            val name = ExportNames.fromDisposition(resp.header("Content-Disposition"))
                ?.replace('/', '_')?.replace('\\', '_')
                ?.takeUnless { it.isBlank() || it.all { c -> c == '.' } }
            saveBody(resp, dir, name ?: "Submission.zip")
        }
    }

    // ---- People & projects (behind md_people, docs/MADAD_API.md) -------------------------------------------------

    /** `GET /api/madad/projects`: everybody our user talks with. */
    suspend fun people(): com.echoledger.mobile.madad.people.PeopleAnswer =
        call(request("madad/projects").get().build(), com.echoledger.mobile.madad.people.PeopleAnswer.serializer())!!

    /** `GET /api/madad/projects/{project}`: what is known about one of them, each fact with its proof. */
    suspend fun person(id: String): com.echoledger.mobile.madad.people.PersonAnswer = call(
        request("madad/projects/${segment(id)}").get().build(),
        com.echoledger.mobile.madad.people.PersonAnswer.serializer()
    )!!

    /** `POST /api/madad/projects/{project}/names`: a name for the words of this project. Gives it as the list has it. */
    suspend fun addName(file: String, name: String): com.echoledger.mobile.madad.call.AddedName {
        val body = buildJsonObject { put("name", name) }
        val request = request("madad/projects/${segment(file)}/names").post(body.toString().toRequestBody(jsonType)).build()
        return call(request, com.echoledger.mobile.madad.call.AddedName.serializer())!!
    }

    /** `POST /api/madad/facts/{fact}/answer`: right, fix (with [text]) or not_important. */
    suspend fun answerFact(fact: String, answer: String, text: String? = null) {
        val body = buildJsonObject {
            put("answer", answer)
            text?.let { put("text", it) }
        }
        val request = request("madad/facts/${segment(fact)}/answer").post(body.toString().toRequestBody(jsonType)).build()
        call(request, null as KSerializer<Unit>?)
    }

    /** `GET /api/madad/projects/{project}/speak`: whether its people, and our user, are men or women, as far as it was said. */
    suspend fun speak(id: String): com.echoledger.mobile.madad.people.SpeakAnswer = call(
        request("madad/projects/${segment(id)}/speak").get().build(),
        com.echoledger.mobile.madad.people.SpeakAnswer.serializer()
    )!!

    /** `PUT …/speak {name, spoken_to_as}`: `her`, `him`, or null, not said. */
    suspend fun sayForm(id: String, name: String, form: String?): com.echoledger.mobile.madad.people.SpeakAnswer {
        val body = buildJsonObject {
            put("name", name)
            put("spoken_to_as", form)
        }
        return call(
            request("madad/projects/${segment(id)}/speak").put(body.toString().toRequestBody(jsonType)).build(),
            com.echoledger.mobile.madad.people.SpeakAnswer.serializer()
        )!!
    }

    /** `GET /api/madad/projects/{project}/sources`: what the file was taught from, the newest first. */
    suspend fun sources(id: String): com.echoledger.mobile.madad.people.SourcesAnswer = call(
        request("madad/projects/${segment(id)}/sources").get().build(),
        com.echoledger.mobile.madad.people.SourcesAnswer.serializer()
    )!!

    /** `POST …/sources/text`: pasted text as one more source. The same text again within 10 minutes is the same source. */
    suspend fun addSourceText(id: String, text: String) {
        val body = buildJsonObject { put("text", text) }.toString().toRequestBody(jsonType)
        call(request("madad/projects/${segment(id)}/sources/text").post(body).build(), null as KSerializer<Unit>?)
    }

    /** `POST …/try`: what a call would show if the other side said this. */
    suspend fun trySentence(id: String, text: String): com.echoledger.mobile.madad.people.Tried {
        val request = request("madad/projects/${segment(id)}/try").post(sentOnce(buildJsonObject { put("text", text) })).build()
        return call(request, com.echoledger.mobile.madad.people.Tried.serializer())!!
    }

    /** `GET …/old-calls`: earlier calls that nobody read, what reading them costs and how far it is. */
    suspend fun oldCalls(id: String): com.echoledger.mobile.madad.people.OldCalls =
        call(request(oldCallsPath(id)).get().build(), com.echoledger.mobile.madad.people.OldCallsAnswer.serializer())!!.data

    /** `POST …/old-calls/read`: the yes to exactly these [calls] for this sum. It costs more by now: 409, and nothing is read. */
    suspend fun readOldCalls(id: String, calls: Int, usd: Double): com.echoledger.mobile.madad.people.OldCalls {
        val yes = buildJsonObject {
            put("calls", calls)
            put("usd", usd)
        }
        return toOldCalls(id, "read", yes)
    }

    /** `POST …/old-calls/stop`: what is read stays. */
    suspend fun stopOldCalls(id: String): com.echoledger.mobile.madad.people.OldCalls = toOldCalls(id, "stop", buildJsonObject {})

    /** `POST …/old-calls/voice`: which voice of a recording is our user's; [voice] null is "Not sure". */
    suspend fun myVoice(id: String, recording: String, voice: String?, usd: Double): com.echoledger.mobile.madad.people.OldCalls {
        val answer = buildJsonObject {
            put("recording_id", recording)
            put("voice", voice)
            put("usd", usd)
        }
        return toOldCalls(id, "voice", answer)
    }

    private fun oldCallsPath(id: String) = "madad/projects/${segment(id)}/old-calls"

    private suspend fun toOldCalls(id: String, what: String, body: JsonObject) = call(
        request("${oldCallsPath(id)}/$what").post(sentOnce(body)).build(),
        com.echoledger.mobile.madad.people.OldCallsAnswer.serializer()
    )!!.data

    /** A body that costs money: where a line breaks after it began to go out, the network code does not send it a second time. */
    private fun sentOnce(json: JsonObject): okhttp3.RequestBody {
        val body = json.toString().toRequestBody(jsonType)
        return object : okhttp3.RequestBody() {
            override fun contentType() = body.contentType()

            override fun contentLength() = body.contentLength()

            override fun isOneShot() = true

            override fun writeTo(sink: okio.BufferedSink) = body.writeTo(sink)
        }
    }

    // ---- The page after a call (behind md_page, docs/MADAD_API.md, AG-13) -----------------------------------------

    /** A page of `/api/madad/…` in the app's [language]; with a [press] it is sent, once. */
    suspend fun <T> pageAfterCall(path: List<String>, language: String, answer: KSerializer<T>, press: JsonObject? = null): T {
        val request = request("madad/${path.joinToString("/", transform = ::segment)}?lang=${segment(language)}")
        return call((if (press == null) request.get() else request.post(sentOnce(press))).build(), answer)!!
    }

    /** `GET /api/madad/pages/{page}/file/pdf`: the page on paper, into [dir]. */
    suspend fun pageAfterCallPdf(page: String, language: String, dir: File): File = withContext(Dispatchers.IO) {
        val paper = request("madad/pages/${segment(page)}/file/pdf?lang=${segment(language)}").get().build()
        http.newCall(paper).execute().use { resp ->
            if (!resp.isSuccessful) parse(resp, null as KSerializer<Unit>?)
            saveBody(resp, dir, ExportNames.fromDisposition(resp.header("Content-Disposition")) ?: "page.pdf")
        }
    }

    // ---- Client workspaces (since 1.4) -------------------------------------------------------------------------

    /** `GET /api/clients/{id}/workspace`: brief, memory, call notes, files and the AI budget. */
    suspend fun workspace(id: String): com.echoledger.mobile.data.WorkspaceDto =
        call(request("clients/$id/workspace").get().build(), com.echoledger.mobile.data.WorkspaceResponse.serializer())!!.data

    /** `GET /api/clients/{id}/overview` (2.0.0-cd): a project's summary from its brief and memory, and its counts. */
    suspend fun projectOverview(id: String): com.echoledger.mobile.data.ProjectOverviewDto =
        call(request("clients/$id/overview").get().build(), com.echoledger.mobile.data.ProjectOverviewResponse.serializer())!!.data

    /** `PATCH /api/clients/{id}` with `keep_forever` (STO-A): retention never deletes the project's recordings. */
    suspend fun setProjectKeepForever(id: String, on: Boolean): ClientDto {
        val body = buildJsonObject { put("keep_forever", on) }.toString().toRequestBody(jsonType)
        return call(request("clients/${segment(id)}").patch(body).build(), ClientResponse.serializer())!!.data
    }

    /** `PATCH /api/clients/{id}` with `link_yes` (2.0.0-dt): its share links also show what came into it by itself. */
    suspend fun setProjectLinkYes(id: String, yes: Boolean): ClientDto {
        val body = buildJsonObject { put("link_yes", yes) }.toString().toRequestBody(jsonType)
        return call(request("clients/${segment(id)}").patch(body).build(), ClientResponse.serializer())!!.data
    }

    /** `PATCH /api/clients/{id}` with `ai_notes`: call notes and memory after each call for this client. */
    suspend fun setClientAiNotes(id: String, on: Boolean) {
        val body = buildJsonObject { put("ai_notes", on) }.toString().toRequestBody(jsonType)
        call(request("clients/$id").patch(body).build(), null as KSerializer<Unit>?)
    }

    /** `PUT /api/clients/{id}/brief`: a person's edit (never rewritten by itself afterwards). */
    suspend fun updateBrief(id: String, sections: com.echoledger.mobile.data.BriefSections): com.echoledger.mobile.data.BriefDto {
        val payload = buildJsonObject {
            put("sections", ApiJson.encodeToJsonElement(com.echoledger.mobile.data.BriefSections.serializer(), sections))
        }
        val body = payload.toString().toRequestBody(jsonType)
        return call(request("clients/$id/brief").put(body).build(), com.echoledger.mobile.data.BriefResponse.serializer())!!.data
    }

    /** `POST /api/clients/{id}/brief/refresh`: write the brief again from the files (or calls), on the server's queue. */
    suspend fun refreshBrief(id: String) {
        call(request("clients/$id/brief/refresh").post("{}".toRequestBody(jsonType)).build(), null as KSerializer<Unit>?, allowEmpty = true)
    }

    suspend fun addMemory(id: String, kind: String, text: String): com.echoledger.mobile.data.MemoryItemDto {
        val body = buildJsonObject {
            put("kind", kind)
            put("text", text)
        }.toString().toRequestBody(jsonType)
        return call(request("clients/$id/memory").post(body).build(), com.echoledger.mobile.data.MemoryItemResponse.serializer())!!.data
    }

    suspend fun updateMemory(id: String, item: String, text: String? = null, pinned: Boolean? = null) {
        val body = buildJsonObject {
            text?.let { put("text", it) }
            pinned?.let { put("pinned", it) }
        }.toString().toRequestBody(jsonType)
        call(request("clients/$id/memory/$item").patch(body).build(), null as KSerializer<Unit>?)
    }

    suspend fun deleteMemory(id: String, item: String) {
        call(request("clients/$id/memory/$item").delete().build(), null as KSerializer<Unit>?, allowEmpty = true)
    }

    /** `POST /api/clients/{id}/files` (multipart): a PDF, Word, Excel, text or Markdown file or a photo of a paper, for the brief and Ask. */
    suspend fun uploadClientFile(id: String, name: String, mime: String, bytes: ByteArray): com.echoledger.mobile.data.ClientFileDto {
        val body = okhttp3.MultipartBody.Builder().setType(okhttp3.MultipartBody.FORM)
            .addFormDataPart("file", name, bytes.toRequestBody(mime.toMediaType()))
            .build()
        return call(request("clients/$id/files").post(body).build(), com.echoledger.mobile.data.ClientFileResponse.serializer())!!.data
    }

    /** `POST /api/clients/{id}/files` with pasted instructions. */
    suspend fun addInstructions(id: String, name: String, text: String): com.echoledger.mobile.data.ClientFileDto {
        val body = buildJsonObject {
            put("name", name)
            put("text", text)
        }.toString().toRequestBody(jsonType)
        return call(request("clients/$id/files").post(body).build(), com.echoledger.mobile.data.ClientFileResponse.serializer())!!.data
    }

    suspend fun deleteClientFile(id: String, file: String) {
        call(request("clients/$id/files/$file").delete().build(), null as KSerializer<Unit>?, allowEmpty = true)
    }

    /** `POST /api/clients/{id}/ask`: a short answer with citations ("en" or "roman_urdu"). */
    suspend fun ask(id: String, question: String, language: String): com.echoledger.mobile.data.AskAnswerDto {
        val body = buildJsonObject {
            put("question", question)
            put("language", language)
        }.toString().toRequestBody(jsonType)
        return call(request("clients/$id/ask").post(body).build(), com.echoledger.mobile.data.AskResponse.serializer())!!.data
    }

    /** `POST /api/sessions/{id}/ask` (since 2.0.0-o): Ask about one recording; the same answer as a project's. */
    suspend fun askRecording(id: String, question: String, language: String): com.echoledger.mobile.data.AskAnswerDto =
        askAt("sessions/$id/ask", question, language)

    /** `POST /api/ask` (since 2.0.0-o): Ask across all of the person's own recordings. */
    suspend fun askEverywhere(question: String, language: String): com.echoledger.mobile.data.AskAnswerDto =
        askAt("ask", question, language)

    private suspend fun askAt(path: String, question: String, language: String): com.echoledger.mobile.data.AskAnswerDto {
        val body = buildJsonObject {
            put("question", question)
            put("language", language)
        }.toString().toRequestBody(jsonType)
        return call(request(path).post(body).build(), com.echoledger.mobile.data.AskResponse.serializer())!!.data
    }

    /** `GET /api/clients/{id}/bundle`: "Copy for AI" text. */
    suspend fun bundle(id: String, notes: Int = 5): String =
        call(request("clients/$id/bundle?notes=$notes").get().build(), com.echoledger.mobile.data.BundleResponse.serializer())!!.data.text

    /** `GET /api/sessions/{id}/notes`, or null when the recording has no notes yet. */
    suspend fun sessionNotes(id: String): com.echoledger.mobile.data.CallNotesDto? = try {
        call(request("sessions/$id/notes").get().build(), com.echoledger.mobile.data.CallNotesResponse.serializer())!!.data
    } catch (e: ApiException) {
        if (e.code == "notes_not_found") null else throw e
    }

    /** `POST /api/sessions/{id}/notes`: write the notes (again) on the server's queue. */
    suspend fun makeNotes(id: String, language: String): com.echoledger.mobile.data.CallNotesDto {
        val body = buildJsonObject { put("language", language) }.toString().toRequestBody(jsonType)
        return call(request("sessions/$id/notes").post(body).build(), com.echoledger.mobile.data.CallNotesResponse.serializer())!!.data
    }

    /** `GET /api/activity` (since v1.1): the activity centre, newest first; since 2.0.0-r only a [group]'s items. */
    suspend fun activity(limit: Int = 30, group: String? = null): ActivityResponse {
        val target = url("activity").toHttpUrl().newBuilder().addQueryParameter("limit", limit.toString())
            .apply { group?.let { addQueryParameter("group", it) } }.build()
        return call(
            Request.Builder().url(target).apply {
                token?.let { header("Authorization", "Bearer $it") }
            }.get().build(),
            ActivityResponse.serializer()
        )!!
    }

    /** `GET /api/activity/groups` (since 2.0.0-r): the groups with an unresolved item (uploads that didn't finish). */
    suspend fun activityGroups(): com.echoledger.mobile.data.ActivityGroupsResponse =
        call(request("activity/groups").get().build(), com.echoledger.mobile.data.ActivityGroupsResponse.serializer())!!

    /** `GET /api/badge` (since 2.0.0-r): Activity's one number, the same in every app. */
    suspend fun badge(): com.echoledger.mobile.data.BadgeRead = withContext(Dispatchers.IO) {
        http.newCall(request("badge").get().build()).execute().use { resp ->
            val badge = parse(resp, com.echoledger.mobile.data.BadgeDto.serializer())!!
            // The server's clock (its Date header): this phone's may be minutes out. Without one, this phone's.
            com.echoledger.mobile.data.BadgeRead(badge, resp.headers.getDate("Date")?.toInstant() ?: java.time.Instant.now())
        }
    }

    /** `POST /api/activity/retry-all` (since 2.0.0-r): asks the person's devices to retry their failed uploads. */
    suspend fun retryAll(group: String = "upload_failed"): com.echoledger.mobile.data.RetryAllAnswer {
        val body = buildJsonObject { put("group", group) }.toString().toRequestBody(jsonType)
        return call(request("activity/retry-all").post(body).build(), com.echoledger.mobile.data.RetryAllAnswer.serializer())!!
    }

    /** `POST /api/activity/read` (since v1.1): those ids, or everything when null. */
    suspend fun markActivityRead(ids: List<String>? = null): Int {
        val body = buildJsonObject {
            ids?.let { list -> put("ids", buildJsonArray { list.forEach { add(kotlinx.serialization.json.JsonPrimitive(it)) } }) }
        }.toString().toRequestBody(jsonType)
        return call(request("activity/read").post(body).build(), UnreadAnswer.serializer())!!.unreadCount
    }

    /**
     * `POST /api/assist/sessions` (Live Assist, docs/API_ASSIST.md): a session of this phone, linked to its recording
     * ([recordingSessionId]) or a practice. `409 session_active` when one runs already. [transports]: what this phone can
     * use (contract 1.9.0-q: `relay`, `http`); the server answers which one the session uses.
     */
    suspend fun startAssist(
        prepId: String?,
        mode: String?,
        recordingSessionId: String?,
        practice: Boolean,
        transports: List<String> = listOf("relay", "http")
    ): com.echoledger.mobile.data.AssistStartDto {
        val body = buildJsonObject {
            prepId?.let { put("prep_id", it) }
            mode?.let { put("mode", it) }
            put("platform", "android")
            recordingSessionId?.let { put("recording_session_id", it) }
            put("practice", practice)
            put("transports", buildJsonArray { transports.forEach { add(kotlinx.serialization.json.JsonPrimitive(it)) } })
        }.toString().toRequestBody(jsonType)
        return call(request("assist/sessions").post(body).build(), com.echoledger.mobile.data.AssistStartDto.serializer())!!
    }

    /**
     * Live Assist HTTP mode (contract 1.9.0-q): one app message ([json]) POSTed to the session's `http.live_url`, whose
     * answer is a stream of server-sent events. Null when [liveUrl] is not on this server (the device token never goes
     * to another host) or not https (plain http only to a local test server, as for the API itself).
     */
    fun assistLive(liveUrl: String, json: String): okhttp3.Call? {
        val live = liveUrl.toHttpUrlOrNull() ?: return null
        val api = base.toHttpUrlOrNull() ?: return null
        if (live.host != api.host || live.port != api.port || live.scheme != api.scheme) return null
        val req = Request.Builder().url(live)
            .header("Accept", "text/event-stream")
            .apply { token?.let { header("Authorization", "Bearer $it") } }
            .post(json.toRequestBody(jsonType))
            .build()
        return liveHttp.newCall(req)
    }

    /**
     * The API's client (its pins kept) that never follows a redirect: the meeting's words go to this server or nowhere,
     * and a profile picture is read from it alone.
     */
    private val liveHttp: OkHttpClient by lazy { http.newBuilder().followRedirects(false).followSslRedirects(false).build() }

    /** `POST /api/assist/sessions/{id}/token`: new relay grant (tokens last at most 15 minutes). */
    suspend fun assistToken(id: String): com.echoledger.mobile.data.AssistTokenDto = call(
        request("assist/sessions/$id/token").post("{}".toRequestBody(jsonType)).build(),
        com.echoledger.mobile.data.AssistTokenDto.serializer()
    )!!

    /**
     * `POST /api/madad/calls/{session}/ticket` (docs/MADAD_API.md): the ticket that lets this call's sound be checked, and
     * the server's own time in the answer (this phone's clock may be hours out). Each language only when it is known, and
     * whose file it is only when our user picked; [again] goes along when that pick is told a second time.
     */
    suspend fun callTicket(
        session: String,
        me: String? = null,
        them: String? = null,
        person: com.echoledger.mobile.madad.relay.Person = com.echoledger.mobile.madad.relay.Person.AsBefore,
        again: com.echoledger.mobile.madad.relay.Again? = null
    ): Pair<com.echoledger.mobile.madad.relay.CallTicketAnswer, Long?> = withContext(Dispatchers.IO) {
        val langs = buildJsonObject {
            me?.let { put("me", it) }
            them?.let { put("them", it) }
        }
        val body = jsonBody {
            when (person) {
                com.echoledger.mobile.madad.relay.Person.AsBefore -> Unit
                com.echoledger.mobile.madad.relay.Person.Nobody -> put("file_id", JsonNull)
                is com.echoledger.mobile.madad.relay.Person.Is -> put("file_id", person.id)
            }
            again?.let {
                put("file_v", it.fileV)
                put("file_ms", it.agoMs)
            }
            if (langs.isNotEmpty()) put("langs", langs)
        }
        liveHttp.newCall(request("madad/calls/${segment(session)}/ticket").post(body).build()).execute().use { resp ->
            val ticket = parse(resp, com.echoledger.mobile.madad.relay.CallTicketAnswer.serializer())!!
            ticket to resp.headers.getDate("Date")?.time
        }
    }

    /** `POST /api/madad/calls/who` (docs/MADAD_API.md): whose file the call may belong to. In the body, so no log has a name. */
    suspend fun callWho(name: String?, app: String?): com.echoledger.mobile.madad.call.WhoAnswer {
        val body = buildJsonObject {
            name?.let { put("name", it.take(WHO_NAME)) }
            app?.let { put("app", it) }
        }
        val asked = request("madad/calls/who").post(body.toString().toRequestBody(jsonType)).build()
        return call(asked, com.echoledger.mobile.madad.call.WhoAnswer.serializer())!!
    }

    /** `POST /api/madad/calls/{session}/ear1` (docs/MADAD_API.md): this call's streams with their translation. */
    suspend fun callEar(session: String, body: JsonObject): SttTokenResponse = waitsLong(
        call(
            request("madad/calls/${segment(session)}/ear1").post(body.toString().toRequestBody(jsonType)).build(),
            SttTokenResponse.serializer()
        )!!
    )

    /** `PUT /api/madad/calls/{session}/lines` (docs/MADAD_API.md): the last record of every line of a call that is over. */
    suspend fun callLines(session: String, body: String) {
        call(request("madad/calls/${segment(session)}/lines").put(body.toRequestBody(jsonType)).build(), null as KSerializer<Unit>?)
    }

    /** `GET /api/madad/calls/{session}/agreement` (docs/MADAD_API.md): what both sides agreed in this call; null: nothing is saved. */
    internal suspend fun callAgreement(session: String): SavedAgreement? = try {
        call(
            request("madad/calls/${segment(session)}/agreement").get().build(),
            ServerAnswer.serializer(SavedAgreement.serializer())
        )!!.data
    } catch (e: ApiException) {
        if (e.status == 404) null else throw e
    }

    /** `GET /api/madad/agreements/{agreement}/links`: whether the client's page is open, and what came back. */
    internal suspend fun agreementPage(agreement: String): AgreementPage = call(
        request("madad/agreements/${segment(agreement)}/links").get().build(),
        ServerAnswer.serializer(AgreementPage.serializer())
    )!!.data

    /** `POST /api/madad/agreements/{agreement}/links`: an address for the client. The same [press] asked again gets the same one. */
    internal suspend fun agreementAddress(agreement: String, press: String): AgreementAddress = call(
        request("madad/agreements/${segment(agreement)}/links").post(jsonBody { put("client_ref", press) }).build(),
        ServerAnswer.serializer(AgreementAddress.serializer())
    )!!.data

    /** `POST /api/assist/sessions/{id}/turns`: final turns in a batch (a repeated `client_ref` is ignored). */
    suspend fun assistTurns(id: String, rows: List<com.echoledger.mobile.assist.TurnRow>) {
        val body = buildJsonObject {
            put(
                "turns",
                buildJsonArray {
                    rows.forEach { row ->
                        add(
                            buildJsonObject {
                                put("client_ref", row.clientRef)
                                put("channel", if (row.other) "other" else "me")
                                put("start_ms", row.startMs)
                                put("end_ms", row.endMs)
                                put("text", row.text)
                                row.language?.let { put("language", it) }
                                put("is_question", row.isQuestion)
                            }
                        )
                    }
                }
            )
        }.toString().toRequestBody(jsonType)
        call(request("assist/sessions/$id/turns").post(body).build(), null as KSerializer<Unit>?)
    }

    /**
     * `POST /api/assist/sessions/{id}/suggestions/{suggestionId}/action`: shown (with its render time and, when known,
     * `e2e_ms`: the other side's last voiced moment to the first word painted), used, dismissed.
     */
    suspend fun assistAction(id: String, suggestionId: String, action: String, renderMs: Long?, e2eMs: Long? = null) {
        val body = buildJsonObject {
            put("action", action)
            renderMs?.let { put("render_ms", it) }
            e2eMs?.let { put("e2e_ms", it) }
        }.toString().toRequestBody(jsonType)
        call(request("assist/sessions/$id/suggestions/$suggestionId/action").post(body).build(), null as KSerializer<Unit>?)
    }

    /** `POST /api/assist/sessions/{id}/end`: the report is made; the recording goes on. */
    suspend fun endAssist(id: String) {
        call(request("assist/sessions/$id/end").post("{}".toRequestBody(jsonType)).build(), null as KSerializer<Unit>?)
    }

    // ---- Get ready (docs/API_ASSIST.md "Preps" and "Get ready", 1.9.0-t) ---------------------------------------
    // Each answer comes back as the server sent it (the object itself or under `data`); the assistant's model reads it.
    // Refusals are codes with the server's numbers (`limit`, `value`, `lowest_plan`) in ApiException.body.

    /** `GET /api/assist/preps?status=`: the person's preps, all of them without [status]. */
    suspend fun assistPreps(status: String?): kotlinx.serialization.json.JsonElement? {
        val url = url("assist/preps").toHttpUrl().newBuilder().apply { status?.let { addQueryParameter("status", it) } }.build()
        val req = Request.Builder().url(url).header("Accept", "application/json")
            .apply { token?.let { header("Authorization", "Bearer $it") } }.get().build()
        return call(req, kotlinx.serialization.json.JsonElement.serializer(), allowEmpty = true)
    }

    /** `GET /api/assist/preps/{id}`: one prep with its bubbles' words, its result, its pack and its documents' text. */
    suspend fun assistPrep(id: String): kotlinx.serialization.json.JsonElement? =
        call(request("assist/preps/${segment(id)}").get().build(), kotlinx.serialization.json.JsonElement.serializer(), allowEmpty = true)

    /** `POST /api/assist/preps`: a new prep (its meeting type and brief fields as [fields]). */
    suspend fun assistPrepCreate(fields: kotlinx.serialization.json.JsonObject): kotlinx.serialization.json.JsonElement? = call(
        request("assist/preps").post(fields.toString().toRequestBody(jsonType)).build(),
        kotlinx.serialization.json.JsonElement.serializer(),
        allowEmpty = true
    )

    /** `PATCH /api/assist/preps/{id}` with only [fields] (`my_name`, `use_project`, `scheduled_at`, `status`…). */
    suspend fun assistPrepPatch(id: String, fields: kotlinx.serialization.json.JsonObject): kotlinx.serialization.json.JsonElement? = call(
        request("assist/preps/${segment(id)}").patch(fields.toString().toRequestBody(jsonType)).build(),
        kotlinx.serialization.json.JsonElement.serializer(),
        allowEmpty = true
    )

    /** `POST /api/assist/preps/{id}/arm` → `{"armed_until"}`: armed for the call that starts next. */
    suspend fun assistPrepArm(id: String): kotlinx.serialization.json.JsonElement? = call(
        request("assist/preps/${segment(id)}/arm").post("{}".toRequestBody(jsonType)).build(),
        kotlinx.serialization.json.JsonElement.serializer(),
        allowEmpty = true
    )

    /** `POST /api/assist/preps/{id}/items` `{"section", "text"}`: a typed bubble. */
    suspend fun assistPrepItemText(id: String, section: String, text: String): kotlinx.serialization.json.JsonElement? {
        val body = buildJsonObject {
            put("section", section)
            put("text", text)
        }.toString().toRequestBody(jsonType)
        return call(
            request("assist/preps/${segment(id)}/items").post(body).build(),
            kotlinx.serialization.json.JsonElement.serializer(),
            allowEmpty = true
        )
    }

    /** `POST /api/assist/preps/{id}/items/file` multipart `{section, file}`: a document or a photo in a box. */
    suspend fun assistPrepItemFile(
        id: String,
        section: String,
        name: String,
        mime: String,
        file: java.io.File
    ): kotlinx.serialization.json.JsonElement? {
        val body = okhttp3.MultipartBody.Builder().setType(okhttp3.MultipartBody.FORM)
            .addFormDataPart("section", section)
            .addFormDataPart("file", name, file.asRequestBody(mime.toMediaType()))
            .build()
        return call(
            request("assist/preps/${segment(id)}/items/file").post(body).build(),
            kotlinx.serialization.json.JsonElement.serializer(),
            allowEmpty = true
        )
    }

    /** `POST /api/assist/preps/{id}/items/voice` multipart `{section, audio}`: a voice note, answered with its words. */
    suspend fun assistPrepItemVoice(
        id: String,
        section: String,
        audio: java.io.File,
        mime: String
    ): kotlinx.serialization.json.JsonElement? {
        val body = okhttp3.MultipartBody.Builder().setType(okhttp3.MultipartBody.FORM)
            .addFormDataPart("section", section)
            .addFormDataPart("audio", audio.name, audio.asRequestBody(mime.toMediaType()))
            .build()
        return call(
            request("assist/preps/${segment(id)}/items/voice").post(body).build(),
            kotlinx.serialization.json.JsonElement.serializer(),
            allowEmpty = true
        )
    }

    /** `POST /api/assist/preps/{id}/items/saved` `{"section", "library_file_id"}`: a copy of the saved CV's words. */
    suspend fun assistPrepItemSaved(id: String, section: String, libraryFileId: String): kotlinx.serialization.json.JsonElement? {
        val body = buildJsonObject {
            put("section", section)
            put("library_file_id", libraryFileId)
        }.toString().toRequestBody(jsonType)
        return call(
            request("assist/preps/${segment(id)}/items/saved").post(body).build(),
            kotlinx.serialization.json.JsonElement.serializer(),
            allowEmpty = true
        )
    }

    /** `PATCH /api/assist/preps/{id}/items/{item}`: `{"text"}` (a fixed transcript) or `{"section"}`. */
    suspend fun assistPrepItemPatch(
        id: String,
        item: String,
        fields: kotlinx.serialization.json.JsonObject
    ): kotlinx.serialization.json.JsonElement? = call(
        request("assist/preps/${segment(id)}/items/${segment(item)}").patch(fields.toString().toRequestBody(jsonType)).build(),
        kotlinx.serialization.json.JsonElement.serializer(),
        allowEmpty = true
    )

    /**
     * `DELETE /api/assist/preps/{id}`: the prep with its bubbles and their originals, at once. The person's project files
     * and saved CVs stay, and sessions started from it keep their reports.
     */
    suspend fun assistPrepDelete(id: String) {
        call(request("assist/preps/${segment(id)}").delete().build(), null as KSerializer<Unit>?, allowEmpty = true)
    }

    /**
     * `POST /api/assist/preps/{id}/voice-words` multipart `{audio}` (1.10.2): spoken words for a field, `{"text"}`.
     * Nothing is added to the prep and nothing is kept; it takes one of the month's voice notes.
     */
    suspend fun assistPrepVoiceWords(id: String, audio: java.io.File, mime: String): kotlinx.serialization.json.JsonElement? {
        val body = okhttp3.MultipartBody.Builder().setType(okhttp3.MultipartBody.FORM)
            .addFormDataPart("audio", audio.name, audio.asRequestBody(mime.toMediaType()))
            .build()
        return call(
            request("assist/preps/${segment(id)}/voice-words").post(body).build(),
            kotlinx.serialization.json.JsonElement.serializer(),
            allowEmpty = true
        )
    }

    /** `DELETE /api/assist/preps/{id}/items/{item}`, with its original. */
    suspend fun assistPrepItemDelete(id: String, item: String) {
        call(request("assist/preps/${segment(id)}/items/${segment(item)}").delete().build(), null as KSerializer<Unit>?, allowEmpty = true)
    }

    /** `POST /api/assist/preps/{id}/prepare` `{"tier"?}`: Get ready, on the server's queue (`202`). */
    suspend fun assistPrepPrepare(id: String, tier: String?) {
        val body = buildJsonObject { tier?.let { put("tier", it) } }.toString().toRequestBody(jsonType)
        call(request("assist/preps/${segment(id)}/prepare").post(body).build(), null as KSerializer<Unit>?, allowEmpty = true)
    }

    /** `POST /api/assist/preps/{id}/correct` `{"text"}`: "Something wrong? Tell me" (`202`). */
    suspend fun assistPrepCorrect(id: String, text: String) {
        val body = buildJsonObject { put("text", text) }.toString().toRequestBody(jsonType)
        call(request("assist/preps/${segment(id)}/correct").post(body).build(), null as KSerializer<Unit>?, allowEmpty = true)
    }

    /** `POST /api/assist/preps/{id}/answers/{n}` `{"text"}`: prepared answer [n] in the person's own words. */
    suspend fun assistPrepAnswer(id: String, n: Int, text: String) {
        val body = buildJsonObject { put("text", text) }.toString().toRequestBody(jsonType)
        call(
            request("assist/preps/${segment(id)}/answers/${n.coerceAtLeast(0)}").post(body).build(),
            null as KSerializer<Unit>?,
            allowEmpty = true
        )
    }

    /** `POST /api/assist/library` multipart `{file}`: a CV saved for next time (`201`, the saved CV). */
    suspend fun assistLibrarySave(name: String, mime: String, file: java.io.File): kotlinx.serialization.json.JsonElement? {
        val body = okhttp3.MultipartBody.Builder().setType(okhttp3.MultipartBody.FORM)
            .addFormDataPart("file", name, file.asRequestBody(mime.toMediaType()))
            .build()
        return call(request("assist/library").post(body).build(), kotlinx.serialization.json.JsonElement.serializer(), allowEmpty = true)
    }

    /** `GET /api/assist/library`: the saved CVs. */
    suspend fun assistLibrary(): kotlinx.serialization.json.JsonElement? =
        call(request("assist/library").get().build(), kotlinx.serialization.json.JsonElement.serializer(), allowEmpty = true)

    /** `GET /api/me/entitlements` as the server sent it: Get ready's limits (`limits.prep`) and `call_assistant`. */
    suspend fun entitlementsJson(): kotlinx.serialization.json.JsonElement? =
        call(request("me/entitlements").get().build(), kotlinx.serialization.json.JsonElement.serializer(), allowEmpty = true)

    /** `GET /api/clients/{id}/workspace` as the server sent it: the project's brief and memory for the relay's `memory`. */
    suspend fun workspaceJson(id: String): kotlinx.serialization.json.JsonElement? = call(
        request("clients/${segment(id)}/workspace").get().build(),
        kotlinx.serialization.json.JsonElement.serializer(),
        allowEmpty = true
    )

    /** `GET /api/help/guides?q=` (contract 2.0.0-d): the user guide's sections, or those matching [query], best first. */
    suspend fun helpGuides(query: String?): com.echoledger.mobile.data.HelpGuidesDto {
        val url = url("help/guides").toHttpUrl().newBuilder().apply { query?.let { addQueryParameter("q", it) } }.build()
        val req = Request.Builder().url(url).header("Accept", "application/json")
            .apply { token?.let { header("Authorization", "Bearer $it") } }.get().build()
        return call(req, com.echoledger.mobile.data.HelpGuidesDto.serializer())!!
    }

    /** `GET /api/help/guides/{id}`: one guide's Markdown (`404` for an unknown id). */
    suspend fun helpGuide(id: String): com.echoledger.mobile.data.HelpGuideDto = call(
        request("help/guides/${java.net.URLEncoder.encode(id, "UTF-8")}").get().build(),
        com.echoledger.mobile.data.HelpGuideDto.serializer()
    )!!

    /** `GET /api/help/whats-new?platform=`: the platform's last releases with notes, newest first. */
    suspend fun whatsNew(platform: String): com.echoledger.mobile.data.WhatsNewDto =
        call(request("help/whats-new?platform=$platform").get().build(), com.echoledger.mobile.data.WhatsNewDto.serializer())!!

    /** `POST /api/support/messages` → `202`: to the server's support address; the last device report only when asked. */
    suspend fun sendSupportMessage(subject: String, message: String, includeDeviceReport: Boolean) {
        val body = buildJsonObject {
            put("subject", subject.take(120))
            put("message", message.take(5000))
            put("include_device_report", includeDeviceReport)
        }.toString().toRequestBody(jsonType)
        call(request("support/messages").post(body).build(), null as KSerializer<Unit>?, allowEmpty = true)
    }

    /** `PUT /api/account/ui` (since 2.0.0-a): "Switch back to classic" ([classic] true) or its undo; the new flags. */
    suspend fun setClassicUi(classic: Boolean): com.echoledger.mobile.data.UiChoiceDto {
        val body = buildJsonObject { put("classic", classic) }.toString().toRequestBody(jsonType)
        return call(request("account/ui").put(body).build(), com.echoledger.mobile.data.UiChoiceDto.serializer())!!
    }

    /**
     * `PUT /api/account/ui` with `{"design": …}` (since 2.0.0-g): "Try the new design" ([design] `"v2"`), "Switch back to
     * classic" (`"classic"`) or back to the default (null); the new flags and `ui_design`. `422 design_not_available`
     * when there is nothing to try.
     */
    suspend fun setDesign(design: String?): com.echoledger.mobile.data.UiChoiceDto {
        val body = buildJsonObject { put("design", design) }.toString().toRequestBody(jsonType)
        return call(request("account/ui").put(body).build(), com.echoledger.mobile.data.UiChoiceDto.serializer())!!
    }

    /** `GET /api/bin` (since v1.1): recordings in Trash (kept for the server's `trash.keep_hours`). */
    suspend fun bin(): BinResponse = call(request("bin").get().build(), BinResponse.serializer())!!

    /** `POST /api/sessions/{id}/restore` (since v1.1): out of the undo bin. */
    suspend fun restoreSession(id: String) {
        call(request("sessions/$id/restore").post(ByteArray(0).toRequestBody(jsonType)).build(), null as KSerializer<Unit>?)
    }

    /** `POST /api/sessions/{id}/opened` (since v1.3): this user has opened the recording (the dot goes away everywhere). */
    suspend fun markOpened(id: String) {
        call(request("sessions/$id/opened").post(ByteArray(0).toRequestBody(jsonType)).build(), null as KSerializer<Unit>?)
    }

    /** `DELETE /api/sessions/{id}/opened` (2.0.0-t): unread again for this user (the dot comes back everywhere). */
    suspend fun markUnopened(id: String) {
        call(request("sessions/$id/opened").delete().build(), null as KSerializer<Unit>?)
    }

    /**
     * `POST /api/sessions/opened` (2.0.0-y): [ids] (1 to 200) read for this user; the answer says which it did and which it
     * can't find. An older server answers 405, or a 2xx with no `done` ([com.echoledger.mobile.data.OpenedAnswer.done] null).
     */
    suspend fun markOpenedMany(ids: List<String>): com.echoledger.mobile.data.OpenedAnswer =
        call(request("sessions/opened").post(idsBody(ids)).build(), com.echoledger.mobile.data.OpenedAnswer.serializer(), allowEmpty = true)
            ?: com.echoledger.mobile.data.OpenedAnswer()

    /**
     * `DELETE /api/sessions/opened` (2.0.0-y): [ids] (1 to 200) unread again. An older server takes it for a recording with
     * the id "opened" and deletes nothing: 404, or 403 for someone who may not record.
     */
    suspend fun markUnopenedMany(ids: List<String>): com.echoledger.mobile.data.OpenedAnswer = call(
        request("sessions/opened").delete(idsBody(ids)).build(),
        com.echoledger.mobile.data.OpenedAnswer.serializer(),
        allowEmpty = true
    ) ?: com.echoledger.mobile.data.OpenedAnswer()

    /** `DELETE /api/bin/{id}` (since v1.1): erase now instead of when Trash time ends. */
    suspend fun eraseFromBin(id: String) {
        call(request("bin/$id").delete().build(), null as KSerializer<Unit>?)
        deleted(listOf(id))
    }

    /** `GET /api/storage` (since v1.1): the storage meter. */
    suspend fun storage(): StorageDto = call(request("storage").get().build(), StorageDto.serializer())!!

    /**
     * `GET /api/v1/storage` (contract 2.0.0-al): the person's storage, level and hours left. Null from an older server
     * (404 or 405), which has none of it: the app then shows nothing new.
     */
    suspend fun storageInfo(): com.echoledger.mobile.data.StorageInfoDto? = try {
        ownLinks(call(request("v1/storage").get().build(), com.echoledger.mobile.data.StorageAnswer.serializer())!!.data)
    } catch (e: ApiException) {
        if (e.status == 404 || e.status == 405) null else throw e
    }

    /** `GET /api/v1/storage/addons` (2.0.0-an): the running and upcoming add-ons. Null from an older server. */
    suspend fun storageAddons(): com.echoledger.mobile.data.StorageAddonsDto? = try {
        call(request("v1/storage/addons").get().build(), com.echoledger.mobile.data.StorageAddonsAnswer.serializer())!!.data
    } catch (e: ApiException) {
        if (e.status == 404 || e.status == 405) null else throw e
    }

    /**
     * `POST /api/v1/storage/free-up` (2.0.0-al): what each choice frees ([preview]), or does it and answers the new
     * storage. [oldAudioDays] null skips old audio; the server keeps its own size for large imports.
     */
    suspend fun freeUp(
        preview: Boolean,
        oldAudioDays: Int?,
        largeImports: Boolean,
        emptyTrash: Boolean
    ): com.echoledger.mobile.data.FreeUpDto {
        val body = jsonBody {
            put("preview", preview)
            put("old_audio_days", oldAudioDays)
            put("large_imports", largeImports)
            put("empty_trash", emptyTrash)
        }
        val done = call(request("v1/storage/free-up").post(body).build(), com.echoledger.mobile.data.FreeUpAnswer.serializer())!!.data
        return done.copy(storage = done.storage?.let(::ownLinks))
    }

    /** The storage with its Get more storage page kept only when it is on this server (STO-D); never another site. */
    private fun ownLinks(info: com.echoledger.mobile.data.StorageInfoDto) =
        info.copy(getMoreUrl = com.echoledger.mobile.core.StorageRules.getMoreLink(info.getMoreUrl, base))

    /** `POST /api/sessions/{id}/audio/restore` (2.0.0-al): the audio back from the Trash; `409 audio_gone` once erased. */
    suspend fun restoreAudio(id: String): com.echoledger.mobile.data.AudioRestoreAnswer = call(
        request("sessions/${segment(id)}/audio/restore").post("{}".toRequestBody(jsonType)).build(),
        com.echoledger.mobile.data.AudioRestoreAnswer.serializer()
    )!!.let { it.copy(storage = it.storage?.let(::ownLinks)) }

    /** `GET /api/security` (since v1.1): paired devices and the recent audit log. */
    suspend fun security(): SecurityResponse = call(request("security").get().build(), SecurityResponse.serializer())!!

    /** `PATCH /api/devices/{id}` (since v1.6): a new name for one of this person's devices. */
    suspend fun renameDevice(id: String, name: String) {
        val body = buildJsonObject { put("name", name.trim().take(60)) }.toString().toRequestBody(jsonType)
        call(request("devices/${segment(id)}").patch(body).build(), null as KSerializer<Unit>?, allowEmpty = true)
    }

    /** `DELETE /api/devices/{id}` (since v1.1): revokes another paired device. */
    suspend fun revokeDevice(id: String) {
        call(request("devices/${segment(id)}").delete().build(), null as KSerializer<Unit>?)
    }

    /** `POST /api/vocabulary/keyterms`: for the client, or for every recording without one. */
    suspend fun addKeyterm(term: String, clientId: String?) {
        val body = buildJsonObject {
            put("term", term)
            clientId?.let { put("client_id", it) }
        }.toString().toRequestBody(jsonType)
        call(request("vocabulary/keyterms").post(body).build(), null as KSerializer<Unit>?)
    }

    /** `POST /api/vocabulary/replacements` (since v1.1): "Always write [from] as [to]" as whole words, for the project. */
    suspend fun addReplacement(from: String, to: String, clientId: String?): com.echoledger.mobile.data.ReplacementSavedDto {
        val body = buildJsonObject {
            put("from", from)
            put("to", to)
            put("match_case", false)
            put("whole_word", true)
            clientId?.let { put("client_id", it) }
        }.toString().toRequestBody(jsonType)
        return call(request("vocabulary/replacements").post(body).build(), com.echoledger.mobile.data.ReplacementSavedDto.serializer())!!
    }

    // ---- Account and security from the apps (contract 2.0.0-l) -------------------------------------------------

    private fun jsonBody(build: kotlinx.serialization.json.JsonObjectBuilder.() -> Unit) =
        buildJsonObject(build).toString().toRequestBody(jsonType)

    private suspend fun noAnswer(req: Request) {
        call(req, null as KSerializer<Unit>?, allowEmpty = true)
    }

    /** `GET /api/account/security`: the ways in, browsers, devices of every workspace and the latest events. */
    suspend fun accountSecurity(): com.echoledger.mobile.data.AccountSecurityDto =
        call(request("account/security").get().build(), com.echoledger.mobile.data.AccountSecurityDto.serializer())!!

    /** `POST /api/account/proof-code` → 202: a 6-digit code to the current address, for an account without a password or two-step. */
    suspend fun sendProofCode() = noAnswer(request("account/proof-code").post("{}".toRequestBody(jsonType)).build())

    /** `PATCH /api/account {"name"}`: the account as it is now. */
    suspend fun updateName(name: String): com.echoledger.mobile.data.AccountDto =
        call(request("account").patch(jsonBody { put("name", name.trim()) }).build(), com.echoledger.mobile.data.AccountDto.serializer())!!

    /** `PATCH /api/account {language}` (BE-06): the account's language, `en` or `ur`, for every device. */
    suspend fun updateLanguage(language: String): com.echoledger.mobile.data.AccountDto =
        call(request("account").patch(jsonBody { put("language", language) }).build(), com.echoledger.mobile.data.AccountDto.serializer())!!

    /** `PATCH /api/account {spoken_to_as}`: how Arabic and Urdu speak of the person, `her`, `him`, or null, not said. */
    suspend fun updateForm(form: String?): com.echoledger.mobile.data.AccountDto =
        call(request("account").patch(jsonBody { put("spoken_to_as", form) }).build(), com.echoledger.mobile.data.AccountDto.serializer())!!

    /** `GET /api/settings/retention` (contract 2.0.0-am, STO-A): Keep recordings for and What to delete. */
    suspend fun retention(): com.echoledger.mobile.data.RetentionDto =
        call(request("settings/retention").get().build(), com.echoledger.mobile.data.RetentionDto.serializer())!!

    /**
     * `PUT /api/settings/retention {days}`: 1–3,650, 0 for Never delete, null for the plan's default; the retention as it
     * is now.
     */
    suspend fun setRetentionDays(days: Int?): com.echoledger.mobile.data.RetentionDto = call(
        request("settings/retention").put(jsonBody { put("days", days) }).build(),
        com.echoledger.mobile.data.RetentionDto.serializer()
    )!!

    /** `PUT /api/settings/retention {scope}`: "audio" (keep transcripts) or "all"; the retention as it is now. */
    suspend fun setRetentionScope(scope: String): com.echoledger.mobile.data.RetentionDto = call(
        request("settings/retention").put(jsonBody { put("scope", scope) }).build(),
        com.echoledger.mobile.data.RetentionDto.serializer()
    )!!

    /** `GET /api/settings/sidebar` (contract 2.0.0-cg, while `sidebar_custom` is on): the bottom bar's tabs. */
    suspend fun sidebar(): com.echoledger.mobile.data.SidebarDto =
        call(request("settings/sidebar").get().build(), com.echoledger.mobile.data.SidebarDto.serializer())!!

    /** `PUT /api/settings/sidebar {phone_tabs}`: only the bottom bar's tabs; the computer's sidebar stays as it is. */
    suspend fun setPhoneTabs(tabs: List<String>): com.echoledger.mobile.data.SidebarDto = call(
        request("settings/sidebar").put(
            jsonBody { put("phone_tabs", kotlinx.serialization.json.JsonArray(tabs.map { kotlinx.serialization.json.JsonPrimitive(it) })) }
        ).build(),
        com.echoledger.mobile.data.SidebarDto.serializer()
    )!!

    /** `GET /api/settings/retention/preview?days&scope`: what [days] and [scope] would move to Trash at the next run. */
    suspend fun retentionPreview(days: Int, scope: String): com.echoledger.mobile.data.RetentionPreviewDto = call(
        request("settings/retention/preview?days=$days&scope=${segment(scope)}").get().build(),
        com.echoledger.mobile.data.RetentionPreviewDto.serializer()
    )!!

    /** `POST /api/account/avatar`, multipart `image` (a JPEG made on the phone, at most 5 MB). */
    suspend fun uploadAvatar(jpeg: ByteArray): com.echoledger.mobile.data.AvatarDto {
        val body = okhttp3.MultipartBody.Builder().setType(okhttp3.MultipartBody.FORM)
            .addFormDataPart("image", "avatar.jpg", jpeg.toRequestBody("image/jpeg".toMediaType()))
            .build()
        return call(request("account/avatar").post(body).build(), com.echoledger.mobile.data.AvatarDto.serializer())!!
    }

    /** `DELETE /api/account/avatar` → 204. */
    suspend fun removeAvatar() = noAnswer(request("account/avatar").delete().build())

    /**
     * A person's picture from its signed address (no token: the signature is the permission), on this server only;
     * null when the signature expired (403) or the version was replaced (404): the caller keeps its copy or initials.
     */
    suspend fun avatarImage(url: String): ByteArray? = withContext(Dispatchers.IO) {
        if (!onServer(url)) return@withContext null
        val req = Request.Builder().url(url).get().build()
        // Never a redirect: a picture is read from this server or not at all.
        liveHttp.newCall(req).execute().use { resp -> if (resp.isSuccessful) resp.body.bytes() else null }
    }

    /** `POST /api/account/email {"email", …proof}` → 202: the address waiting for its code. */
    suspend fun startEmailChange(email: String, proof: com.echoledger.mobile.data.Proof): com.echoledger.mobile.data.PendingEmailDto = call(
        request("account/email").post(
            jsonBody {
                put("email", email.trim())
                proof.into(this)
            }
        ).build(),
        com.echoledger.mobile.data.PendingEmailDto.serializer()
    )!!

    /** `POST /api/account/email/confirm {"code"}`: the account with its new address. */
    suspend fun confirmEmailChange(code: String): com.echoledger.mobile.data.AccountDto = call(
        request("account/email/confirm").post(jsonBody { put("code", code.trim()) }).build(),
        com.echoledger.mobile.data.AccountDto.serializer()
    )!!

    /** `DELETE /api/account/email` → 204: the waiting change is cancelled. */
    suspend fun cancelEmailChange() = noAnswer(request("account/email").delete().build())

    /**
     * `PUT /api/account/password` → 204. [current] when the account has a password; an account made with Google sets
     * its first one with [proof] (an email code or an authenticator code). With two-step on, [proof] carries the code.
     */
    suspend fun changePassword(current: String?, new: String, proof: com.echoledger.mobile.data.Proof?, signOutOthers: Boolean) = noAnswer(
        request("account/password").put(
            jsonBody {
                if (current.isNullOrEmpty()) put("current", kotlinx.serialization.json.JsonNull) else put("current", current)
                put("new", new)
                put("sign_out_others", signOutOthers)
                proof?.copy(password = null)?.into(this)
            }
        ).build()
    )

    /** `PATCH /api/account/devices/{id} {"name"}`: a device of any of the person's workspaces. */
    suspend fun renameAccountDevice(id: String, name: String) =
        noAnswer(request("account/devices/${segment(id)}").patch(jsonBody { put("name", name.trim()) }).build())

    /** `DELETE /api/account/devices/{id}` → 204 (`409 current_device` for this phone). */
    suspend fun signOutAccountDevice(id: String) = noAnswer(request("account/devices/${segment(id)}").delete().build())

    /** `DELETE /api/account/browsers/{id}` → 204. */
    suspend fun signOutBrowser(id: String) = noAnswer(request("account/browsers/${segment(id)}").delete().build())

    /** `DELETE /api/account/google {…proof}` → 204 (`409 last_sign_in_method`). */
    suspend fun unlinkGoogle(proof: com.echoledger.mobile.data.Proof) =
        noAnswer(request("account/google").delete(jsonBody { proof.into(this) }).build())

    /** `POST /api/account/passkeys/options {…proof}`: the creation options for Credential Manager (5 minutes). */
    suspend fun passkeyOptions(proof: com.echoledger.mobile.data.Proof): com.echoledger.mobile.data.PasskeyOptionsDto = call(
        request("account/passkeys/options").post(jsonBody { proof.into(this) }).build(),
        com.echoledger.mobile.data.PasskeyOptionsDto.serializer()
    )!!

    /** `POST /api/account/passkeys {"ceremony", "name", "credential"}` → 201. */
    suspend fun savePasskey(
        ceremony: String,
        name: String,
        credential: kotlinx.serialization.json.JsonObject
    ): com.echoledger.mobile.data.AddedPasskeyDto = call(
        request("account/passkeys").post(
            jsonBody {
                put("ceremony", ceremony)
                put("name", name.trim())
                put("credential", credential)
            }
        ).build(),
        com.echoledger.mobile.data.AddedPasskeyDto.serializer()
    )!!

    /** `PATCH /api/account/passkeys/{id} {"name"}`. */
    suspend fun renamePasskey(id: String, name: String) =
        noAnswer(request("account/passkeys/${segment(id)}").patch(jsonBody { put("name", name.trim()) }).build())

    /** `DELETE /api/account/passkeys/{id} {…proof}` → 204. */
    suspend fun removePasskey(id: String, proof: com.echoledger.mobile.data.Proof) =
        noAnswer(request("account/passkeys/${segment(id)}").delete(jsonBody { proof.into(this) }).build())

    /** `POST /api/account/two-factor {…proof}`: the secret to add to an authenticator app (nothing saved yet). */
    suspend fun startTwoFactor(proof: com.echoledger.mobile.data.Proof): com.echoledger.mobile.data.TwoFactorSetupDto = call(
        request("account/two-factor").post(jsonBody { proof.into(this) }).build(),
        com.echoledger.mobile.data.TwoFactorSetupDto.serializer()
    )!!

    /** `POST /api/account/two-factor/confirm {"ceremony", "code"}`: two-step is on; the recovery codes, shown once. */
    suspend fun confirmTwoFactor(ceremony: String, code: String): com.echoledger.mobile.data.RecoveryCodesDto = call(
        request("account/two-factor/confirm").post(
            jsonBody {
                put("ceremony", ceremony)
                put("code", code.trim().replace(" ", ""))
            }
        ).build(),
        com.echoledger.mobile.data.RecoveryCodesDto.serializer()
    )!!

    /** `POST /api/account/two-factor/recovery-codes {"otp"}`: new codes; the old ones stop working. */
    suspend fun newRecoveryCodes(otp: String): com.echoledger.mobile.data.RecoveryCodesDto = call(
        request("account/two-factor/recovery-codes").post(jsonBody { com.echoledger.mobile.data.Proof(otp = otp).into(this) }).build(),
        com.echoledger.mobile.data.RecoveryCodesDto.serializer()
    )!!

    /** `DELETE /api/account/two-factor {"otp"}` → 204 (an authenticator or recovery code, never a password alone). */
    suspend fun turnOffTwoFactor(otp: String) =
        noAnswer(request("account/two-factor").delete(jsonBody { com.echoledger.mobile.data.Proof(otp = otp).into(this) }).build())
}

/** File names of exports (`Content-Disposition`), safe for the phone's storage. */
object ExportNames {
    fun fromDisposition(header: String?): String? {
        if (header == null) return null
        var plain: String? = null
        var extended: String? = null
        for (part in header.split(';').map { it.trim() }) {
            when {
                part.startsWith("filename*=") -> extended = java.net.URLDecoder.decode(
                    part.removePrefix("filename*=").trim('"').substringAfter("''").replace("+", "%2B"),
                    "UTF-8"
                )

                part.startsWith("filename=") -> plain = part.removePrefix("filename=").trim('"')
            }
        }
        return clean(extended ?: plain ?: return null)
    }

    /**
     * [name] without what a file system refuses or a path could be made of, one space at a time, with no dots or spaces at
     * either end in any mix (". .x" is "x", never the hidden ".x"; nothing Windows cuts off); a Windows device name gets
     * "_" in front. Null when nothing is left ("", ".", "..", dots and spaces alone). The same rules as the desktop app's
     * and the web's ZIP names.
     */
    fun clean(name: String): String? {
        val kept = name.filterNot { it in "/\\:*?\"<>|" || it.isISOControl() }.replace(SPACES, " ")
        // Dots and spaces taken off together until neither is at an end: cleaning the result again changes nothing.
        val trimmed = kept.trim { it == '.' || it.isWhitespace() }
        return when {
            trimmed.isEmpty() -> null
            DEVICE_NAME.containsMatchIn(trimmed) -> "_$trimmed"
            else -> trimmed
        }
    }

    private val SPACES = Regex("[\\s\\p{Z}]+")

    /** Names Windows keeps for devices, with any extension: no file can be saved under them. */
    private val DEVICE_NAME = Regex("^(?:con|prn|aux|nul|com[0-9]|lpt[0-9])(?:\\.|$)", RegexOption.IGNORE_CASE)
}
