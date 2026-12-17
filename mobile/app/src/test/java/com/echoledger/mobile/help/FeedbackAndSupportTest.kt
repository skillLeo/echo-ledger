package com.echoledger.mobile.help

import android.app.Application
import androidx.test.core.app.ApplicationProvider
import com.echoledger.mobile.R
import com.echoledger.mobile.core.AppFeedback
import com.echoledger.mobile.data.ApiJson
import com.echoledger.mobile.data.ServerConfig
import com.echoledger.mobile.data.SupportDto
import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.ui.v2.help.HelpResult
import java.util.concurrent.LinkedBlockingQueue
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import mockwebserver3.Dispatcher
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import mockwebserver3.RecordedRequest
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/**
 * Send feedback (`POST /api/v1/feedback`: an idea, a problem or anything else, with the app's version) and WhatsApp
 * support (`GET /api/config` `support`), against a scripted server.
 */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34], application = Application::class)
class FeedbackAndSupportTest {
    private lateinit var server: MockWebServer
    private val requests = LinkedBlockingQueue<RecordedRequest>()
    private var answer: (RecordedRequest) -> MockResponse = { json(201, """{"id":"fb_1"}""") }
    private val context get() = ApplicationProvider.getApplicationContext<Application>()
    private var support: SupportDto? = null
    private lateinit var help: PhoneHelpSource

    private fun json(code: Int, body: String) =
        MockResponse.Builder().code(code).addHeader("Content-Type", "application/json").body(body).build()

    @Before
    fun setUp() {
        server = MockWebServer()
        server.dispatcher = object : Dispatcher() {
            override fun dispatch(request: RecordedRequest): MockResponse {
                requests += request
                return answer(request)
            }
        }
        server.start()
        help = PhoneHelpSource(
            { ApiClient(server.url("/").toString(), emptyList(), "7|token") },
            DeviceReports(context),
            support = { support },
            appVersion = "2.1.0"
        )
    }

    @After
    fun tearDown() = server.close()

    private fun next(): RecordedRequest = requests.poll(5, TimeUnit.SECONDS) ?: error("no request")

    private fun JsonObject.text(key: String) = get(key)?.jsonPrimitive?.content

    @Test
    fun `the feedback body has the kind, the trimmed message cut to 2000 and the version`() {
        val body = AppFeedback.body(AppFeedback.Kind.Problem, "  " + "m".repeat(2_500) + "  ", "2.1.0")
        assertEquals(setOf("message", "kind", "app_version"), body.keys)
        assertEquals("problem", body.text("kind"))
        assertEquals(AppFeedback.MESSAGE_MAX, body.text("message")!!.length)
        assertEquals("2.1.0", body.text("app_version"))
        // No version: the field is left out, never sent empty.
        assertEquals(setOf("message", "kind"), AppFeedback.body(AppFeedback.Kind.Idea, "Dark mode for the widget", null).keys)
        assertEquals(listOf("idea", "problem", "other"), AppFeedback.Kind.entries.map { it.wire })
    }

    @Test
    fun `feedback is posted with the phone's sign-in`() = runBlocking {
        assertTrue(help.feedback(AppFeedback.Kind.Idea, " Dark mode for the widget ") is HelpResult.Ok)
        val request = next()
        assertEquals("POST", request.method)
        assertEquals("/api/v1/feedback", request.url.encodedPath)
        assertEquals("Bearer 7|token", request.headers["Authorization"])
        val sent = Json.parseToJsonElement(request.body!!.utf8()).jsonObject
        assertEquals("idea", sent.text("kind"))
        assertEquals("Dark mode for the widget", sent.text("message"))
        assertEquals("2.1.0", sent.text("app_version"))
    }

    @Test
    fun `too much feedback, a refused message and no connection are said in plain words`() = runBlocking {
        answer = { json(429, """{"code":"too_many_attempts","message":"Too Many Attempts."}""") }
        val many = help.feedback(AppFeedback.Kind.Other, "x") as HelpResult.Failed
        assertEquals(R.string.v2_appfb_too_many, many.message)
        assertNull(many.words)

        answer = { json(422, """{"code":"validation_failed","message":"The message field is required."}""") }
        val refused = help.feedback(AppFeedback.Kind.Other, "x") as HelpResult.Failed
        assertEquals(R.string.v2_appfb_failed, refused.message)
        assertFalse(refused.offline)

        val closed = server.port
        server.close()
        val away = PhoneHelpSource({ ApiClient("http://127.0.0.1:$closed", emptyList(), "7|token") }, DeviceReports(context))
        val offline = away.feedback(AppFeedback.Kind.Idea, "x") as HelpResult.Failed
        assertTrue(offline.offline)
    }

    @Test
    fun `WhatsApp support is offered only with a web link from the server`() {
        assertNull(help.whatsApp())
        support = SupportDto(whatsapp = "+92 310 1111571", whatsappUrl = null)
        assertNull("no link, no row", help.whatsApp())
        support = SupportDto(whatsapp = "+92 310 1111571", whatsappUrl = "intent://send#Intent;end")
        assertNull("only a web link opens", help.whatsApp())
        support = SupportDto(whatsapp = "+92 310 1111571", whatsappUrl = "https://wa.me/923101111571")
        assertEquals(SupportDto("+92 310 1111571", "https://wa.me/923101111571"), help.whatsApp())
    }

    @Test
    fun `only WhatsApp's own https pages open, with no sign-in in the link`() {
        listOf(
            "https://wa.me/923101111571",
            "https://www.wa.me/923101111571",
            "https://api.whatsapp.com/send?phone=923101111571",
            "https://whatsapp.com/",
            "  https://WA.ME/923101111571  "
        ).forEach { url ->
            support = SupportDto("+92 310 1111571", url)
            assertTrue(url, help.whatsApp() != null)
        }
        listOf(
            "http://wa.me/923101111571",
            "https://example.com/923101111571",
            "https://wa.me.example.com/923101111571",
            "https://notwa.me/923101111571",
            "https://user@wa.me/923101111571",
            "https://user:secret@wa.me/923101111571",
            "https://example.com\\@wa.me/",
            "javascript:alert(1)",
            "intent://send#Intent;end",
            "https://",
            "https://wa.me/" + "9".repeat(600)
        ).forEach { url ->
            support = SupportDto("+92 310 1111571", url)
            assertNull(url, help.whatsApp())
        }
    }

    @Test
    fun `the config carries the support block, and an older server's none`() {
        val raw = javaClass.classLoader!!.getResourceAsStream("fixtures/server/config_200_android.json")!!.use { String(it.readBytes()) }
        val base = ApiJson.parseToJsonElement(raw).jsonObject
        assertNull(ApiJson.decodeFromJsonElement(ServerConfig.serializer(), base).support)
        val withSupport = JsonObject(
            base + (
                "support" to ApiJson.parseToJsonElement(
                    """{"whatsapp":"+92 310 1111571","whatsapp_url":"https://wa.me/923101111571"}"""
                )
                )
        )
        assertEquals(
            SupportDto("+92 310 1111571", "https://wa.me/923101111571"),
            ApiJson.decodeFromJsonElement(ServerConfig.serializer(), withSupport).support
        )
        val empty = JsonObject(base + ("support" to ApiJson.parseToJsonElement("""{"whatsapp":null,"whatsapp_url":null}""")))
        assertEquals(SupportDto(null, null), ApiJson.decodeFromJsonElement(ServerConfig.serializer(), empty).support)
    }
}
