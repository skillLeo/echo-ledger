package com.echoledger.mobile.assist

import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.testsupport.EndsTheApp
import com.echoledger.mobile.ui.v2.assist.AssistCard
import com.echoledger.mobile.ui.v2.assist.AssistMessage
import com.echoledger.mobile.ui.v2.assist.CardV2
import com.echoledger.mobile.ui.v2.assist.SendKind
import com.echoledger.mobile.ui.v2.shell.UiFlags
import java.util.concurrent.CopyOnWriteArrayList
import java.util.concurrent.LinkedBlockingQueue
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.jsonArray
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
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/**
 * Help on every call starts the same card v2 session as the person's own start (contract 1.10.1): on Free, whose relay
 * lists no Go deeper, the session says the card shows the upgrade line itself, so Go deeper stays on the card and its
 * press goes to the relay for the plan's line.
 */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class EveryCallStartTest {
    @get:Rule(order = Int.MIN_VALUE)
    val endsTheApp = EndsTheApp()

    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.IO)
    private val live = LinkedBlockingQueue<JsonObject>()
    private val closing = CopyOnWriteArrayList<AutoCloseable>()

    @Before
    fun setUp() = AssistHub.reset()

    @After
    fun tearDown() {
        AssistHub.reset()
        scope.cancel()
        closing.forEach { runCatching { it.close() } }
    }

    /** A Free plan's server: no preps armed, sessions on HTTP mode whose relay lists Shorter and More detail only. */
    private fun freeServer(): ApiClient {
        val api = MockWebServer()
        api.dispatcher = object : Dispatcher() {
            override fun dispatch(request: RecordedRequest): MockResponse {
                val path = request.url.encodedPath
                return when {
                    path == "/api/assist/preps" -> json(200, """{"data":[]}""")

                    path == "/api/assist/sessions" -> json(
                        201,
                        """{"session":{"id":"a1","auto_saved":true,"mode":"fast","practice":false},"transport":"http","relay":null,
                            "http":{"live_url":"${request.url.newBuilder().encodedPath("/api/assist/sessions/a1/live").build()}",
                            "ready":{"protocol":1,"session_id":"a1","mode":"fast","allowed_modes":["fast"],"resumed":false,
                            "practice":false,"rewrites":["shorter","detailed"]}},
                            "stt":null,"plan":{"modes":["fast"],"seconds_left":1200}}"""
                    )

                    path.endsWith("/live") && request.method == "POST" -> {
                        live += Json.parseToJsonElement(request.body!!.utf8()).jsonObject
                        json(200, "{}")
                    }

                    else -> json(200, "{}")
                }
            }
        }
        api.start()
        closing += api
        return ApiClient(api.url("/").toString(), emptyList(), "7|token", whose = AssistHub.whose)
    }

    private fun json(code: Int, body: String) =
        MockResponse.Builder().code(code).addHeader("Content-Type", "application/json").body(body).build()

    /** The next message to the live address that [match]es, within 5 s; null when none came. */
    private fun nextLive(match: (JsonObject) -> Boolean): JsonObject? {
        val until = System.currentTimeMillis() + 5_000
        while (System.currentTimeMillis() < until) {
            val m = live.poll(200, TimeUnit.MILLISECONDS) ?: continue
            if (match(m)) return m
        }
        return null
    }

    private fun startOnCall(cardV2: Boolean): AssistHub.Start.Started = runBlocking {
        val api = freeServer()
        AssistHub.recordingSession("rec-1")
        val settings = AppSettings(uiFlags = mapOf(UiFlags.CARD_V2 to cardV2))
        val started = EveryCall.start(api, settings, scope) {}
        assertTrue("$started", started is AssistHub.Start.Started)
        started as AssistHub.Start.Started
    }

    /** The card as the session's messages draw it, once the relay's ready came. */
    private fun cardOf(started: AssistHub.Start.Started) = runBlocking {
        val until = System.currentTimeMillis() + 5_000
        var messages = started.assist.snapshot()
        while (messages.none { it is AssistMessage.Ready } && System.currentTimeMillis() < until) {
            Thread.sleep(20)
            messages = started.assist.snapshot()
        }
        AssistCard.reduce(messages)
    }

    /**
     * On Free the session still says the card shows the upgrade line itself; HTTP mode's ready never lists `plan_limits`,
     * so Go deeper (not in its rewrites) isn't on the card there and never goes.
     */
    @Test
    fun `on Free an automatic card v2 session declares the upgrade line, and in HTTP mode has no Go deeper`() {
        val started = startOnCall(cardV2 = true)
        val settings = nextLive { it.containsKey("settings") }?.get("settings")?.jsonObject ?: error("no settings sent")
        assertEquals(listOf(AssistSettings.UPGRADE_HINT), settings["app_features"]!!.jsonArray.map { it.jsonPrimitive.content })

        val card = cardOf(started)
        assertFalse(card.upgradeHint)
        assertFalse("no Go deeper in HTTP mode on Free", CardV2.chipsShown(card.rewrites, card.controls, card.upgradeHint).deeper)
        started.assist.send(SendKind.Deeper)
        assertNull("Go deeper was not sent", nextLive { it["type"]?.jsonPrimitive?.content == "deeper" })
        AssistHub.end()
    }

    @Test
    fun `without card v2 the automatic session says nothing of it and has no Go deeper on Free`() {
        val started = startOnCall(cardV2 = false)
        val settings = nextLive { it.containsKey("settings") }?.get("settings")?.jsonObject ?: error("no settings sent")
        assertNull(settings["app_features"])

        val card = cardOf(started)
        assertFalse(card.upgradeHint)
        assertFalse(CardV2.chipsShown(card.rewrites, card.controls, card.upgradeHint).deeper)
        started.assist.send(SendKind.Deeper)
        assertNull("Go deeper was not sent", nextLive { it["type"]?.jsonPrimitive?.content == "deeper" })
        AssistHub.end()
    }
}
