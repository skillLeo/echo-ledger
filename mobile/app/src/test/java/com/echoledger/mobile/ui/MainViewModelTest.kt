package com.echoledger.mobile.ui

import android.os.Build
import android.os.Looper
import androidx.work.WorkInfo
import androidx.work.WorkManager
import androidx.work.testing.WorkManagerTestInitHelper
import com.echoledger.mobile.BuildConfig
import com.echoledger.mobile.core.PairingPayload
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.net.SignOutWorker
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.awaitJobOver
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.delaySettingsEmission
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.settle
import com.echoledger.mobile.testsupport.signInLocally
import com.echoledger.mobile.testsupport.signInUntilRead
import com.echoledger.mobile.testsupport.storeRecording
import com.echoledger.mobile.testsupport.whileItKeeps
import com.echoledger.mobile.widget.WidgetStateStore
import java.io.File
import java.time.Duration
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.async
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import mockwebserver3.MockResponse
import mockwebserver3.SocketEffect
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNotSame
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.robolectric.Shadows.shadowOf

/** The state holder behind every screen, driven against the real stores and a scripted server. */
class MainViewModelTest : AppTest() {
    private lateinit var vm: MainViewModel

    @Before
    fun createViewModel() {
        vm = MainViewModel(app).clearedAfterTest()
    }

    private val token = "7|eld_vmtoken"

    private fun serveRegistration(pins: List<String> = listOf(ServerFixtures.PIN_A, ServerFixtures.PIN_B), deviceName: String = "Pixel 9") {
        server.on("POST", "/api/devices/register", FakeServer.json(201, ServerFixtures.registerResponse(token, pins, deviceName)))
    }

    private fun serveLibrary(vararg items: String, time: String = "2026-10-24T09:05:00+00:00") {
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(items.toList(), null, time)))
        server.on("GET", "/api/clients", FakeServer.json(200, ServerFixtures.clients()))
    }

    private fun awaitMessage(): String {
        pumpUntil("a message") { vm.message.value != null }
        return vm.message.value!!
    }

    private fun awaitNotBusy() = pumpUntil("pairing to finish") { !vm.busy.value }

    private fun settings() = runBlocking { app.graph.settings.current() }

    private fun storedToken() = runBlocking { app.graph.settings.token() }

    private fun pairLocally() = runBlocking { app.pairLocally(server) }

    private fun syncNow() {
        val job = vm.refresh()
        pumpUntil("sync to finish") { job.isCompleted }
    }

    private fun workStates(recordingId: String): List<WorkInfo.State> =
        WorkManager.getInstance(app).getWorkInfosForUniqueWork("upload-$recordingId").get(10, TimeUnit.SECONDS).map { it.state }

    private fun libraryItem(id: String) = LibraryItem(id = id, updatedAt = "2026-10-24T09:00:00+00:00")

    // ---- pairing -----------------------------------------------------------------------------------------------------

    @Test
    fun `pairing with a one-time code registers the phone stores the token and syncs the library`() {
        serveRegistration()
        serveLibrary(ServerFixtures.libraryItem("01JA"), ServerFixtures.libraryItem("01JB", sourceDevice = "desktop"))

        vm.pair(server.baseUrl, "TEST-2345", "Sam's Pixel")
        val message = awaitMessage()
        pumpUntil("the library to load") { vm.library.value.size == 2 && vm.clients.value.size == 2 }

        assertTrue(message, message.startsWith("Signed in to"))
        val registration = server.requestsTo("POST", "/api/devices/register").single()
        val body = Json.parseToJsonElement(registration.bodyText()).jsonObject
        assertEquals("TEST-2345", body["pairing_code"]!!.jsonPrimitive.content)
        assertEquals("Sam's Pixel", body["name"]!!.jsonPrimitive.content)
        assertEquals("android", body["platform"]!!.jsonPrimitive.content)
        assertEquals(BuildConfig.VERSION_NAME, body["app_version"]!!.jsonPrimitive.content)
        assertEquals(Build.VERSION.RELEASE, body["os_version"]!!.jsonPrimitive.content)
        assertNull("registration is unauthenticated", registration.headers["Authorization"])

        assertEquals(token, storedToken())
        val saved = settings()
        assertEquals(server.baseUrl, saved.serverUrl)
        assertEquals(ServerFixtures.DEVICE_ID, saved.deviceId)
        assertEquals("Pixel 9", saved.deviceName)
        assertEquals(listOf(ServerFixtures.PIN_A, ServerFixtures.PIN_B), saved.pins)
        assertTrue(saved.paired)
        assertEquals(
            "the library request uses the new token",
            "Bearer $token",
            server.requestsTo("GET", "/api/library").first().headers["Authorization"]
        )
        assertFalse(vm.busy.value)
    }

    @Test
    fun `a blank phone name defaults to the manufacturer and model`() {
        serveRegistration()
        serveLibrary()

        vm.pair(server.baseUrl, "ABCD-1234", "   ")
        awaitMessage()

        val name = Json.parseToJsonElement(
            server.requestsTo("POST", "/api/devices/register").single().bodyText()
        ).jsonObject["name"]!!.jsonPrimitive.content
        assertEquals("${Build.MANUFACTURER} ${Build.MODEL}".trim(), name)
        assertTrue(name.isNotBlank())
    }

    @Test
    fun `address and code are trimmed and a trailing slash on the address is dropped`() {
        serveRegistration()
        serveLibrary()

        vm.pair("  ${server.baseUrl}/  ", "  TEST-2345 \n", "")
        awaitMessage()

        assertEquals(1, server.requestsTo("POST", "/api/devices/register").size)
        assertEquals(
            "TEST-2345",
            Json.parseToJsonElement(server.requests.first().bodyText()).jsonObject["pairing_code"]!!.jsonPrimitive.content
        )
        assertEquals(server.baseUrl, settings().serverUrl)
    }

    @Test
    fun `a wrong or used code shows the server reason and leaves the phone unpaired`() {
        server.on(
            "POST",
            "/api/devices/register",
            FakeServer.json(422, ServerFixtures.validationError("This code is invalid, expired, or already used."))
        )

        vm.pair(server.baseUrl, "ZZZZ-ZZZZ", "")
        val message = awaitMessage()
        awaitNotBusy()

        assertEquals("This code is invalid, expired, or already used.", message)
        assertFalse(settings().paired)
        assertNull(storedToken())
        assertTrue(vm.library.value.isEmpty())
    }

    @Test
    fun `a server that is not reachable gives a message and leaves the phone unpaired`() {
        val closed = FakeServer()
        val address = closed.baseUrl
        closed.close()

        vm.pair(address, "ABCD-1234", "")
        val message = awaitMessage()
        awaitNotBusy()

        assertTrue(message.isNotBlank())
        assertFalse(settings().paired)
        assertNull(storedToken())
    }

    @Test
    fun `a rate limited registration reports the server answer`() {
        server.on(
            "POST",
            "/api/devices/register",
            MockResponse.Builder().code(
                429
            ).addHeader(
                "Retry-After",
                "60"
            ).addHeader("Content-Type", "application/json").body("""{"message":"Too Many Attempts."}""").build()
        )

        vm.pair(server.baseUrl, "ABCD-1234", "")

        assertEquals("Too Many Attempts.", awaitMessage())
        assertFalse(settings().paired)
    }

    @Test
    fun `plain http to a remote host is refused before anything is sent`() {
        vm.pair("http://ledger.example.com", "ABCD-1234", "")

        assertEquals("The server address must use https://", awaitMessage())
        awaitNotBusy()
        assertFalse(settings().paired)
    }

    @Test
    fun `the untouched https placeholder is refused with a clear message`() {
        vm.pair("https://", "ABCD-1234", "")

        assertEquals("The server address must use https://", awaitMessage())
        awaitNotBusy()
    }

    @Test
    fun `an address typed without a scheme is refused with a clear message`() {
        vm.pair("ledger.example.com", "ABCD-1234", "")

        assertEquals("The server address must use https://", awaitMessage())
    }

    @Test
    fun `a pasted pairing payload pairs with the address and pins it carries`() {
        serveRegistration(pins = emptyList())
        serveLibrary()
        val payload = """{"v":1,"url":"${server.baseUrl}","code":"TEST2345","pins":["${ServerFixtures.PIN_A}"]}"""

        vm.pair("https://ignored.example.com", payload, "")
        awaitMessage()

        assertEquals(
            "TEST2345",
            Json.parseToJsonElement(
                server.requestsTo("POST", "/api/devices/register").single().bodyText()
            ).jsonObject["pairing_code"]!!.jsonPrimitive.content
        )
        val saved = settings()
        assertEquals("the typed address is ignored in favour of the payload", server.baseUrl, saved.serverUrl)
        assertEquals("the server's empty list wins over the QR's pins (the QR is older)", emptyList<String>(), saved.pins)
    }

    @Test
    fun `a server list with no readable pin keeps the pins from the QR`() {
        serveRegistration(pins = listOf("sha256/short", "nonsense"))
        serveLibrary()

        vm.pairWith(PairingPayload(server.baseUrl, "TEST2345", listOf(ServerFixtures.PIN_A)), "")
        awaitMessage()

        assertEquals(listOf(ServerFixtures.PIN_A), settings().pins)
    }

    @Test
    fun `pins delivered by the server replace the ones from the QR`() {
        serveRegistration(pins = listOf(ServerFixtures.PIN_B))
        serveLibrary()

        vm.pairWith(PairingPayload(server.baseUrl, "TEST2345", listOf(ServerFixtures.PIN_A)), "")
        awaitMessage()

        assertEquals(listOf(ServerFixtures.PIN_B), settings().pins)
    }

    @Test
    fun `a pasted text that is not a pairing payload is rejected without a request`() {
        vm.pair(server.baseUrl, """{"hello":"world"}""", "")

        assertEquals(MainViewModel.NOT_A_PAIRING_QR, awaitMessage())
        assertTrue(server.requests.isEmpty())
        assertFalse(settings().paired)
    }

    @Test
    fun `busy is set while the registration is in flight and cleared afterwards`() {
        server.on(
            "POST",
            "/api/devices/register",
            MockResponse.Builder().code(
                201
            ).addHeader(
                "Content-Type",
                "application/json"
            ).body(ServerFixtures.registerResponse(token)).headersDelay(600, TimeUnit.MILLISECONDS).build()
        )
        serveLibrary()

        vm.pair(server.baseUrl, "ABCD-1234", "")

        assertTrue("busy must be visible immediately", vm.busy.value)
        awaitMessage()
        assertFalse(vm.busy.value)
    }

    // ---- library sync ----------------------------------------------------------------------------------------------------

    @Test
    fun `refresh loads every page merges tombstones and fetches the clients`() {
        pairLocally()
        server.on("GET", "/api/library") { request ->
            if (request.url.queryParameter("cursor") == null) {
                FakeServer.json(
                    200,
                    ServerFixtures.libraryPage(
                        listOf(ServerFixtures.libraryItem("01JA"), ServerFixtures.libraryItem("01JB")),
                        "next",
                        "2026-10-24T09:05:00+00:00"
                    )
                )
            } else {
                FakeServer.json(
                    200,
                    ServerFixtures.libraryPage(
                        listOf(ServerFixtures.libraryItem("01JC"), ServerFixtures.tombstone("01JA")),
                        null,
                        "2026-10-24T09:06:00+00:00"
                    )
                )
            }
        }
        server.on("GET", "/api/clients", FakeServer.json(200, ServerFixtures.clients()))

        val job = vm.refresh()
        pumpUntil("refresh to finish") { job.isCompleted }

        assertEquals(setOf("01JB", "01JC"), vm.library.value.map { it.id }.toSet())
        assertEquals(listOf("Acme Holdings", "Zed Logistics"), vm.clients.value.map { it.name })
        assertNull(vm.message.value)
    }

    @Test
    fun `an empty pin list in the server config ends pinning and the next request goes out without the old pins`() {
        runBlocking { app.pairLocally(server, pins = listOf(ServerFixtures.PIN_A, ServerFixtures.PIN_B)) }
        val pinned = runBlocking { app.graph.api() }
        server.on("GET", "/api/config", FakeServer.json(200, ServerFixtures.config(pins = emptyList())))
        serveLibrary()

        syncNow()

        assertEquals(emptyList<String>(), settings().pins)
        assertNotSame("the API client is built again without the pins", pinned, runBlocking { app.graph.api() })
    }

    @Test
    fun `a new pin set in the server config replaces the stored one`() {
        runBlocking { app.pairLocally(server, pins = listOf(ServerFixtures.PIN_A)) }
        server.on("GET", "/api/config", FakeServer.json(200, ServerFixtures.config(pins = listOf(ServerFixtures.PIN_B))))
        serveLibrary()

        syncNow()

        assertEquals(listOf(ServerFixtures.PIN_B), settings().pins)
    }

    @Test
    fun `a pin list with no readable pin, or no config answer, keeps the stored pins`() {
        val stored = listOf(ServerFixtures.PIN_A, ServerFixtures.PIN_B)
        runBlocking { app.pairLocally(server, pins = stored) }
        server.on("GET", "/api/config", FakeServer.json(200, ServerFixtures.config(pins = listOf("sha256/short"))))
        serveLibrary()
        syncNow()
        assertEquals(stored, settings().pins)

        server.on("GET", "/api/config", FakeServer.json(503, """{"message":"down"}"""))
        syncNow()
        assertEquals(stored, settings().pins)

        // A config with no pins list (an older or broken server) says nothing about them: they stay.
        val noList = ServerFixtures.config().replace(Regex(",\\s*\"pins\": \\[[^\\]]*\\]"), "")
        check(!noList.contains("\"pins\"")) { noList }
        server.on("GET", "/api/config", FakeServer.json(200, noList))
        syncNow()
        assertEquals(stored, settings().pins)
    }

    @Test
    fun `a config read that lands after another sign-in leaves the new sign-in's pins alone`() {
        runBlocking { app.pairLocally(server, pins = listOf(ServerFixtures.PIN_A)) }
        val signedInAgain = java.util.concurrent.CountDownLatch(1)
        server.on("GET", "/api/config") {
            // Another sign-in (new pins) is saved while this read is on its way.
            runBlocking { app.graph.settings.update { s -> s.copy(pins = listOf(ServerFixtures.PIN_B), signIns = s.signIns + 1) } }
            signedInAgain.countDown()
            FakeServer.json(200, ServerFixtures.config(pins = emptyList()))
        }
        serveLibrary()

        syncNow()

        assertTrue(signedInAgain.await(5, TimeUnit.SECONDS))
        assertEquals(listOf(ServerFixtures.PIN_B), settings().pins)
    }

    @Test
    fun `going offline keeps the last synced library and says so`() {
        pairLocally()
        serveLibrary(ServerFixtures.libraryItem("01JA"))
        syncNow()
        server.on("GET", "/api/library", MockResponse.Builder().onRequestStart(SocketEffect.CloseSocket()).build())

        val job = vm.refresh()
        pumpUntil("refresh to finish") { job.isCompleted }

        assertEquals("Offline: showing the last synced library", vm.message.value)
        assertEquals(listOf("01JA"), vm.library.value.map { it.id })
    }

    @Test
    fun `a revoked device is told to pair again`() {
        pairLocally()
        server.on("GET", "/api/library", FakeServer.json(401, """{"message":"Unauthenticated."}"""))

        val job = vm.refresh()
        pumpUntil("refresh to finish") { job.isCompleted }

        assertEquals("This phone was signed out on the server. Sign in again.", vm.message.value)
    }

    @Test
    fun `refresh on an unpaired phone does nothing and sends no request`() {
        val job = vm.refresh()
        pumpUntil("refresh to finish") { job.isCompleted }

        assertTrue(server.requests.isEmpty())
        assertNull(vm.message.value)
        assertTrue(vm.clients.value.isEmpty())
    }

    @Test
    fun `refresh updates the home screen widget state`() {
        pairLocally()
        serveLibrary(ServerFixtures.libraryItem("01JA", title = "Weekly sync", preview = "We agreed on Friday"))

        val job = vm.refresh()
        pumpUntil("refresh to finish") { job.isCompleted }

        val widget = WidgetStateStore.load(app)
        assertTrue(widget.paired)
        assertEquals("Weekly sync", widget.lastTitle)
        assertEquals("We agreed on Friday", widget.lastPreview)
    }

    // ---- local recordings --------------------------------------------------------------------------------------------------

    @Test
    fun `reloadLocal lists unfinished recordings and hides uploaded ones`() {
        app.storeRecording(id = "q", state = "queued")
        app.storeRecording(id = "f", state = "failed")
        app.storeRecording(id = "p", state = "pending_decision")
        app.storeRecording(id = "u", state = "uploaded")

        vm.reloadLocal()
        pumpUntil("recordings to load") { vm.pending.value.isNotEmpty() }

        assertEquals(setOf("q", "f", "p"), vm.pending.value.map { it.id }.toSet())
    }

    @Test
    fun `A6 M12 the waiting list follows the store without reloadLocal`() {
        app.storeRecording(id = "w1", state = "queued")
        pumpUntil("the first recording") { vm.pending.value.map { it.id } == listOf("w1") }

        app.storeRecording(id = "w2", state = "uploading")
        pumpUntil("the second recording") { vm.pending.value.map { it.id }.toSet() == setOf("w1", "w2") }

        app.graph.recordings.update("w1") { it.copy(state = "uploaded") }
        pumpUntil("the uploaded one to leave the list") { vm.pending.value.map { it.id } == listOf("w2") }

        app.graph.recordings.delete("w2")
        pumpUntil("the deleted one to leave the list") { vm.pending.value.isEmpty() }
    }

    @Test
    fun `retryUpload requeues a refused recording clears its error and schedules the upload`() {
        app.storeRecording(id = "r1", state = "failed", lastError = "The artifacts.0.sha256 field format is invalid.")

        val job = vm.retryUpload("r1")
        pumpUntil("retry") { job.isCompleted }

        val rec = app.graph.recordings.get("r1")!!
        assertEquals("queued", rec.state)
        assertNull(rec.lastError)
        assertEquals(listOf(WorkInfo.State.ENQUEUED), workStates("r1"))
        pumpUntil("the waiting list to show the requeued recording") { vm.pending.value.singleOrNull()?.state == "queued" }
        assertEquals("r1", vm.pending.value.single().id)
    }

    @Test
    fun `retrying twice replaces the waiting upload instead of stacking another`() {
        app.storeRecording(id = "r1", state = "failed")

        repeat(2) {
            val job = vm.retryUpload("r1")
            pumpUntil("retry") { job.isCompleted }
        }

        val states = workStates("r1")
        assertEquals(1, states.count { it == WorkInfo.State.ENQUEUED })
        assertTrue(states.all { it == WorkInfo.State.ENQUEUED || it == WorkInfo.State.CANCELLED })
    }

    /** Review of FIX-07: a second tap, once the first has queued it or the upload has started, changes nothing. */
    @Test
    fun `retryUpload leaves an upload already on its way alone`() {
        app.storeRecording(id = "r1", state = "uploading")

        val job = vm.retryUpload("r1")
        pumpUntil("retry") { job.isCompleted }

        assertEquals("uploading", app.graph.recordings.get("r1")!!.state)
        assertTrue(workStates("r1").isEmpty())
    }

    @Test
    fun `retryPending restarts only recordings that are queued`() {
        app.storeRecording(id = "queued", state = "queued", lastError = "timeout")
        app.storeRecording(id = "failed", state = "failed")
        app.storeRecording(id = "decision", state = "pending_decision")
        app.storeRecording(id = "uploaded", state = "uploaded")

        val job = vm.retryPending()
        pumpUntil("retryPending") { job.isCompleted }

        assertEquals(listOf(WorkInfo.State.ENQUEUED), workStates("queued"))
        assertTrue(workStates("failed").isEmpty())
        assertTrue(workStates("decision").isEmpty())
        assertTrue(workStates("uploaded").isEmpty())
        assertEquals(
            "a retry keeps the recording's error text until the next attempt",
            "timeout",
            app.graph.recordings.get("queued")!!.lastError
        )
    }

    @Test
    fun `keeping a recording queues it for upload and discarding deletes it`() {
        app.storeRecording(id = "keep", state = "pending_decision")
        app.storeRecording(id = "drop", state = "pending_decision")

        val keepJob = vm.decide("keep", keep = true)
        pumpUntil("keep") { keepJob.isCompleted }
        val dropJob = vm.decide("drop", keep = false)
        pumpUntil("discard") { dropJob.isCompleted }

        assertEquals("queued", app.graph.recordings.get("keep")!!.state)
        assertEquals(listOf(WorkInfo.State.ENQUEUED), workStates("keep"))
        assertNull(app.graph.recordings.get("drop"))
        assertFalse(app.graph.recordings.encryptedFile("drop").exists())
        assertTrue(workStates("drop").isEmpty())
        pumpUntil("the waiting list to drop the discarded recording") { vm.pending.value.map { it.id } == listOf("keep") }
    }

    // ---- reading a session ----------------------------------------------------------------------------------------------------

    @Test
    fun `playbackUrl returns the signed url from the session detail`() {
        pairLocally()
        server.on(
            "GET",
            "/api/sessions/${ServerFixtures.SESSION_ID}",
            FakeServer.json(
                200,
                ServerFixtures.sessionDetail(playbackUrl = "https://ledger.example.com/api/recordings/r/audio?signature=abc")
            )
        )

        assertEquals(
            "https://ledger.example.com/api/recordings/r/audio?signature=abc",
            runBlocking {
                vm.playbackUrl(ServerFixtures.SESSION_ID)
            }
        )
    }

    @Test
    fun `playbackUrl is null when the recording is not ready or the request fails`() {
        pairLocally()
        server.on(
            "GET",
            "/api/sessions/${ServerFixtures.SESSION_ID}",
            FakeServer.json(200, ServerFixtures.sessionDetail(playbackUrl = null))
        )
        assertNull(runBlocking { vm.playbackUrl(ServerFixtures.SESSION_ID) })

        server.on("GET", "/api/sessions/${ServerFixtures.SESSION_ID}", FakeServer.json(404, """{"message":"No query results."}"""))
        assertNull(runBlocking { vm.playbackUrl(ServerFixtures.SESSION_ID) })

        server.on("GET", "/api/sessions/${ServerFixtures.SESSION_ID}", FakeServer.json(500, "{}"))
        assertNull(runBlocking { vm.playbackUrl(ServerFixtures.SESSION_ID) })

        server.on("GET", "/api/sessions/${ServerFixtures.SESSION_ID}", MockResponse.Builder().code(200).body("<html>portal</html>").build())
        assertNull(runBlocking { vm.playbackUrl(ServerFixtures.SESSION_ID) })
    }

    @Test
    fun `playbackUrl and transcript are null on an unpaired phone`() {
        assertNull(runBlocking { vm.playbackUrl("any") })
        assertNull(runBlocking { vm.transcript("any") })
        assertTrue(server.requests.isEmpty())
    }

    @Test
    fun `a screen picture whose link ran out is loaded from a new link, asked for once and only after a 403`() {
        pairLocally()
        server.on("GET", "/files/old.webp", FakeServer.json(403, """{"message":"Link expired."}"""))
        server.on("GET", "/files/gone.webp", FakeServer.json(404, """{"message":"Gone."}"""))
        server.on("GET", "/files/new.webp", FakeServer.json(200, "{}"))
        var asked = 0
        val fresh: suspend () -> String? = {
            asked++
            "${server.baseUrl}/files/new.webp"
        }

        runBlocking { vm.screenImage("${server.baseUrl}/files/old.webp", fresh) }
        assertEquals(1, asked)
        assertEquals("loaded from the new link", 1, server.requestsTo("GET", "/files/new.webp").size)

        runBlocking { vm.screenImage("${server.baseUrl}/files/gone.webp", fresh) }
        assertEquals("a missing picture is no link that ran out", 1, asked)
    }

    @Test
    fun `a recording page reads its screens again for a picture whose link ran out, and keeps the new links`() {
        pairLocally()
        val session = "01JSCREENS0000000000000000"
        fun screen(at: String) = """{"id":"sc-1","index":1,"at_ms":1000,"image_url":"$at/full.webp","thumb_url":"$at/thumb.webp"}"""
        server.on("GET", "/api/sessions/$session/screens", FakeServer.json(200, """{"data":[${screen("https://new.example")}]}"""))
        val page = com.echoledger.mobile.ui.v2.library.RecordingPage(
            vm,
            libraryItem(session),
            RecordingPlayerState(app),
            kotlinx.coroutines.CoroutineScope(kotlinx.coroutines.Dispatchers.Unconfined),
            androidx.compose.runtime.mutableStateOf(null)
        )
        page.screens = listOf(Json.decodeFromString(com.echoledger.mobile.data.ScreenDto.serializer(), screen("https://old.example")))

        assertEquals("https://new.example/thumb.webp", runBlocking { page.freshScreenLink("https://old.example/thumb.webp") })
        assertEquals("later pictures use the new links", "https://new.example/full.webp", page.screens.single().imageUrl)
        assertNull("a link of no screen on the page", runBlocking { page.freshScreenLink("https://elsewhere.example/x.webp") })
        page.player.release()
    }

    @Test
    fun `transcript returns the segments or null on failure`() {
        pairLocally()
        server.on("GET", "/api/transcripts/${ServerFixtures.TRANSCRIPT_ID}", FakeServer.json(200, ServerFixtures.transcript()))
        val transcript = runBlocking { vm.transcript(ServerFixtures.TRANSCRIPT_ID) }
        assertEquals(2, transcript!!.segments.size)

        server.on("GET", "/api/transcripts/${ServerFixtures.TRANSCRIPT_ID}", FakeServer.json(404, "{}"))
        assertNull(runBlocking { vm.transcript(ServerFixtures.TRANSCRIPT_ID) })
    }

    // ---- delete, unpair, settings -----------------------------------------------------------------------------------------------

    /**
     * For a film somebody sent the server gives no address. Save audio and Text and voice then ask for its details and for
     * nothing else, no file is made, and the reason said is the true one.
     */
    @Test
    fun `a sound without an address is neither saved nor sent on, and the reason is said`() {
        pairLocally()
        val path = "/api/sessions/${ServerFixtures.SESSION_ID}"
        val toShare = File(app.cacheDir, "to-share")
        fun said(detail: MockResponse): String? {
            server.on("GET", path, detail)
            server.requests.clear()
            val ways = listOf<suspend () -> Any?>(
                { vm.saveAudio(ServerFixtures.SESSION_ID, "Weekly call").takeIf { it } },
                { vm.downloadAudio(ServerFixtures.SESSION_ID, "EchoLedger recording", toShare) }
            )
            val words = ways.map { way ->
                vm.consumeMessage()
                assertNull(settle { way() })
                vm.message.value
            }
            assertEquals("only its details are asked for", listOf(path), server.requests.map { it.url.encodedPath }.distinct())
            val files = listOf(toShare, File(app.cacheDir, "exports")).flatMap { dir -> dir.walk().filter { it.isFile } }
            assertEquals("no file on the phone", emptyList<File>(), files)
            assertEquals("nothing in Downloads", 0, shadowOf(app.contentResolver).insertStatements.size)
            return words.distinct().single()
        }
        val film = ServerFixtures.sessionDetail(playbackUrl = null).replace("audio/ogg", "video/mp4")
        val files = film.substring(film.indexOf("\"recordings\""), film.indexOf("\"transcripts\""))
        val trashed = film.replace("\"playback_url\"", "\"audio_deleted_at\":\"2026-10-21T10:00:00+00:00\",\"playback_url\"")

        assertEquals("Only the transcript of this recording was sent to you, not its audio.", said(FakeServer.json(200, film)))
        assertEquals("Audio is in the Trash. The transcript stays.", said(FakeServer.json(200, trashed)))
        assertEquals(
            "This audio was deleted for good. The transcript stays.",
            said(FakeServer.json(200, trashed.replace(files, "\"recordings\":[],")))
        )
        val notThere = "Audio is not available (still uploading, deleted, or retention expired)."
        assertEquals(notThere, said(FakeServer.json(200, film.replace("\"status\":\"ready\"", "\"status\":\"uploading\""))))
        // Of somebody else's without a file the phone knows no more.
        assertEquals(notThere, said(FakeServer.json(200, film.replace(files, "\"recordings\":[],"))))
        // No answer says nothing about the recording; and the person who sent it may have taken it back meanwhile.
        assertEquals("The server had a problem. Try again in a minute.", said(FakeServer.json(503, "{}")))
        val cut = MockResponse.Builder().onResponseStart(SocketEffect.CloseSocket()).build()
        assertEquals("Can't reach the server. Check the connection and try again.", said(cut))
        val gone = FakeServer.json(404, """{"message":"Session not found.","code":"session_not_found"}""")
        assertEquals("This recording is no longer available.", said(gone))
    }

    /** One's own copy of a film that somebody sent has no file, and nothing of it is on its way or was deleted. */
    @Test
    fun `a copy that never had a sound says so, not that it was deleted`() {
        pairLocally()
        serveLibrary(ServerFixtures.libraryItem(ServerFixtures.SESSION_ID))
        settle { app.graph.library.refresh() }
        pumpUntil("it in the Library") { vm.library.value.any { it.id == ServerFixtures.SESSION_ID } }
        val detail = ServerFixtures.sessionDetail(playbackUrl = null)
        val files = detail.substring(detail.indexOf("\"recordings\""), detail.indexOf("\"transcripts\""))
        val copy = detail.replace(files, "\"recordings\":[],")
        fun said(status: String): String? {
            val now = copy.replace("\"status\":\"completed\"", "\"status\":\"$status\"")
            server.on("GET", "/api/sessions/${ServerFixtures.SESSION_ID}", FakeServer.json(200, now))
            vm.consumeMessage()
            assertFalse(settle { vm.saveAudio(ServerFixtures.SESSION_ID, "Weekly call") })
            return vm.message.value
        }

        assertEquals("No audio in this recording", said("completed"))
        // While it is recorded or sent up, its file may still come.
        val notThere = "Audio is not available (still uploading, deleted, or retention expired)."
        assertEquals(listOf(notThere, notThere), listOf(said("recording"), said("uploading")))
    }

    @Test
    fun `saving what a teammate sent says how many recordings are not in the copy`() {
        pairLocally()
        serveLibrary()
        fun saves(answer: String): String? {
            server.on("POST", "/api/shared-with-me/s1/save", FakeServer.json(201, answer))
            vm.consumeMessage()
            assertTrue(settle { vm.saveShared("s1") })
            return vm.message.value
        }

        assertEquals("a recording", "Saved to your library", saves("""{"session_id":"01JCOPY"}"""))
        assertEquals("all of a project", "Saved to your library", saves("""{"client_id":"01JCLIENT","left_out":0}"""))
        assertEquals(
            "Saved to your library · 2 without a transcript left out",
            saves("""{"client_id":"01JCLIENT","left_out":2}""")
        )
    }

    @Test
    fun `deleting a session asks the server and then refreshes the library`() {
        pairLocally()
        serveLibrary(ServerFixtures.libraryItem("01JA"), ServerFixtures.libraryItem("01JB"))
        syncNow()
        server.on("DELETE", "/api/sessions/01JA", FakeServer.empty(204))
        server.on(
            "GET",
            "/api/library",
            FakeServer.json(200, ServerFixtures.libraryPage(listOf(ServerFixtures.tombstone("01JA")), null, "2026-10-24T09:30:00+00:00"))
        )

        val job = vm.delete(libraryItem("01JA"))
        pumpUntil("delete") { job.isCompleted && vm.library.value.size == 1 }

        assertEquals(1, server.requestsTo("DELETE", "/api/sessions/01JA").size)
        assertEquals(listOf("01JB"), vm.library.value.map { it.id })
    }

    @Test
    fun `a failed delete reports the server reason and keeps the item`() {
        pairLocally()
        serveLibrary(ServerFixtures.libraryItem("01JA"))
        syncNow()
        server.on("DELETE", "/api/sessions/01JA", FakeServer.json(403, """{"message":"Invalid ability provided."}"""))

        val job = vm.delete(libraryItem("01JA"))
        pumpUntil("delete") { job.isCompleted }

        assertEquals("Invalid ability provided.", vm.message.value)
        assertEquals(listOf("01JA"), vm.library.value.map { it.id })
    }

    @Test
    fun `unpairing forgets the token the device the cached library and updates the widget`() {
        serveRegistration()
        serveLibrary(ServerFixtures.libraryItem("01JA"))
        vm.pair(server.baseUrl, "ABCD-1234", "")
        pumpUntil("paired") { vm.library.value.isNotEmpty() }
        runBlocking { app.graph.settings.update { it.copy(captionsEnabled = false, appLockEnabled = true) } }

        val job = vm.unpair()
        pumpUntil("unpair") { job.isCompleted }

        val saved = settings()
        assertFalse(saved.paired)
        assertNull(saved.deviceId)
        assertNull(storedToken())
        assertTrue(vm.library.value.isEmpty())
        assertFalse(java.io.File(app.noBackupFilesDir, "library.bin").exists())
        assertFalse("preferences survive unpairing", saved.captionsEnabled)
        assertTrue(saved.appLockEnabled)
        assertFalse(WidgetStateStore.load(app).paired)
        assertNull("no client may be built for an unpaired phone", runBlocking { app.graph.api() })
    }

    @Test
    fun `somebody else who signs in over a sign-in finds no recording of the person before, nor does the home screen`() {
        runBlocking {
            // English signed in and out: no change of the language draws the home screen anew.
            app.graph.settings.update { it.copy(appLanguage = "en") }
            app.signInLocally(server, "owner@example.test")
        }
        serveLibrary(ServerFixtures.libraryItem("01JA"))
        syncNow()
        assertEquals(listOf("01JA"), vm.library.value.map { it.id })
        assertEquals("Call with Acme", WidgetStateStore.load(app).lastTitle)

        // A browser sign-in that comes back late, for example.
        server.requests.clear()
        serveLibrary(ServerFixtures.libraryItem("01JB"))
        val answer = server.hold()
        vm.signInUntilRead(server, answer, "other@example.test", "8|eld_next", typed = false)
        assertTrue("not for a moment", vm.library.value.isEmpty())
        assertFalse(java.io.File(app.noBackupFilesDir, "library.bin").exists())
        assertNull(WidgetStateStore.load(app).lastTitle)

        answer.open()
        pumpUntil("their own library") { vm.library.value.isNotEmpty() }
        assertEquals(listOf("01JB"), vm.library.value.map { it.id })
        assertNull("read from its beginning", server.requestsTo("GET", "/api/library").first().url.queryParameter("since"))
    }

    @Test
    fun `unpairing forces the next pairing to use a fresh API client`() {
        pairLocally()
        val before = runBlocking { app.graph.api() }
        assertNotNull(before)

        val job = vm.unpair()
        pumpUntil("unpair") { job.isCompleted }
        runBlocking { app.pairLocally(server, token = "7|eld_second") }

        val after = runBlocking { app.graph.api() }
        assertNotNull(after)
        assertTrue(before !== after)
    }

    // ---- a sign-in that ends here ends on its server too ---------------------------------------------------------------

    private fun tellings(): List<WorkInfo> =
        WorkManager.getInstance(app).getWorkInfosForUniqueWork(SignOutWorker.NAME).get(10, TimeUnit.SECONDS)

    private fun stillToTell(): List<String> = runBlocking { app.graph.settings.endedSignIns().map { it.key } }

    /** The server's own yes or no to the key that is signed in: it has ended the sign-in itself. */
    private fun assertNothingToTell() {
        assertNull(storedToken())
        assertEquals(emptyList<String>(), stillToTell())
        assertEquals(emptyList<WorkInfo>(), tellings())
    }

    @Test
    fun `signing out without internet is over at once, and the server is told once it can be reached`() {
        pairLocally()
        server.onAny(MockResponse.Builder().onResponseStart(SocketEffect.CloseSocket()).build())

        val job = vm.unpair()
        pumpUntil("unpair") { job.isCompleted }

        assertNull(storedToken())
        assertFalse(settings().paired)
        assertTrue("nobody waited for the server", server.requests.isEmpty())
        val telling = tellings().single()
        assertEquals("with a connection", WorkInfo.State.ENQUEUED, telling.state)

        server.on("POST", "/api/devices/sign-out", FakeServer.empty(204))
        WorkManagerTestInitHelper.getTestDriver(app)!!.setAllConstraintsMet(telling.id)
        pumpUntil("the server to know") { tellings().single().state == WorkInfo.State.SUCCEEDED }
        awaitJobOver(telling.id)
        val told = server.requestsTo("POST", "/api/devices/sign-out").single()
        assertEquals("Bearer 7|eld_testtoken", told.headers["Authorization"])
        assertEquals(emptyList<String>(), stillToTell())
    }

    @Test
    fun `a sign-in over another one ends the one before, never itself`() {
        serveLibrary()
        server.on("POST", "/api/devices/sign-out", FakeServer.empty(204))
        serveRegistration()
        vm.pair(server.baseUrl, "ABCD-1234", "")
        awaitMessage()
        assertEquals("the first one takes nobody's place", emptyList<WorkInfo>(), tellings())

        server.on("POST", "/api/devices/register", FakeServer.json(201, ServerFixtures.registerResponse("8|eld_next")))
        vm.consumeMessage()
        vm.pair(server.baseUrl, "ABCD-1234", "")
        awaitMessage()
        awaitNotBusy()
        assertEquals("8|eld_next", storedToken())
        assertEquals(listOf(token), stillToTell())

        val telling = tellings().single()
        WorkManagerTestInitHelper.getTestDriver(app)!!.setAllConstraintsMet(telling.id)
        pumpUntil("the server to know") { tellings().single().state == WorkInfo.State.SUCCEEDED }
        awaitJobOver(telling.id)
        assertEquals(
            listOf("Bearer $token"),
            server.requestsTo("POST", "/api/devices/sign-out").map { it.headers["Authorization"] }
        )
        assertEquals("8|eld_next", storedToken())
    }

    @Test
    fun `where the new key can't be kept the sign-in before is over all the same, and its server hears of it`() {
        pairLocally()
        server.on("POST", "/api/devices/register", FakeServer.json(201, ServerFixtures.registerResponse("8|eld_next")))

        app.whileItKeeps(before = { if ("eld_next" in it) error("no key") }) {
            vm.pair(server.baseUrl, "ABCD-1234", "")
            awaitMessage()
            awaitNotBusy()
        }

        assertNull("nobody is signed in", storedToken())
        assertEquals(listOf("7|eld_testtoken"), stillToTell())
        assertEquals(WorkInfo.State.ENQUEUED, tellings().single().state)
    }

    @Test
    fun `of two sign-ins at the same moment the one that loses its place ends on its server too`() {
        serveLibrary()
        serveRegistration()
        // The browser's sign-in saves its key just before this one does.
        app.whileItKeeps(before = { if (it == token) runBlocking { app.pairLocally(server, "8|eld_browser") } }) {
            vm.pair(server.baseUrl, "ABCD-1234", "")
            awaitMessage()
            awaitNotBusy()
        }

        assertEquals(token, storedToken())
        assertEquals(listOf("8|eld_browser"), stillToTell())
        assertEquals(WorkInfo.State.ENQUEUED, tellings().single().state)
    }

    @Test
    fun `a sign-in the server has ended itself leaves nothing to tell`() {
        pairLocally()
        server.on("GET", "/api/library", FakeServer.json(401, """{"message":"Unauthenticated.","code":"unauthenticated"}"""))
        syncNow()
        assertNothingToTell()

        pairLocally()
        server.on("POST", "/api/account/sign-out-everywhere", FakeServer.empty(204))
        assertTrue(settle { vm.signOutEverywhere() })
        assertNothingToTell()
    }

    @Test
    fun `messages are shown once and consumed`() {
        assertNull(vm.message.value)
        vm.showMessage("Copied")
        assertEquals("Copied", vm.message.value)
        vm.showMessage("Copied with timestamps")
        assertEquals("Copied with timestamps", vm.message.value)
        vm.consumeMessage()
        assertNull(vm.message.value)
    }

    @Test
    fun `updateSettings persists the change and the settings flow follows`() {
        val job = vm.updateSettings { it.copy(appLockEnabled = true, micSource = "mic") }
        pumpUntil("settings flow") { job.isCompleted && vm.settings.value.appLockEnabled }

        assertEquals("mic", vm.settings.value.micSource)
        assertTrue(settings().appLockEnabled)
    }

    @Test
    fun `settings are Loading until the store has been read and then Loaded`() {
        runBlocking { app.graph.settings.update { it.copy(appLockEnabled = true) } }
        app.delaySettingsEmission(300)
        val slow = MainViewModel(app).clearedAfterTest()

        assertEquals(SettingsState.Loading, slow.settingsState.value)
        assertEquals("the defaults stand in while loading", AppSettings(), slow.settings.value)

        shadowOf(Looper.getMainLooper()).idleFor(Duration.ofMillis(400))
        pumpUntil("the settings to load") { slow.settingsState.value is SettingsState.Loaded }

        assertTrue((slow.settingsState.value as SettingsState.Loaded).settings.appLockEnabled)
        pumpUntil("the plain settings to follow") { slow.settings.value.appLockEnabled }
    }

    @Test
    fun `connecting Shizuku while it is not running explains what to do`() {
        vm.connectShizuku()

        assertEquals("Shizuku is not running. Start it (Wireless debugging) and try again.", vm.message.value)
    }

    @Test
    fun `the ADB command targets this package and the handoff authority`() {
        val command = vm.adbCommand()

        assertTrue(command, command.startsWith("adb shell"))
        assertTrue(command, command.contains("com.echoledger.mobile.capture.HelperMain"))
        assertTrue(command, command.contains("${app.packageName}.handoff"))
        assertTrue(command, command.contains("pm path ${app.packageName}"))
    }

    @Test
    fun `an AI feature the server has not set up says so by its code, never the server's text`() {
        pairLocally()
        val refused = """{"message":"Anthropic API key missing in API Credentials","code":"ai_unavailable"}"""
        server.on("POST", "/api/clients/c1/ask", FakeServer.json(409, refused))
        server.on("POST", "/api/sessions/s1/notes", FakeServer.json(409, refused.replace("Anthropic", "Some other")))

        assertNull(runBlocking { vm.ask("c1", "What did we agree?", "en") })
        assertEquals("The AI assistant is not set up on the server yet.", vm.message.value)
        vm.consumeMessage()
        // Not a vendor's name to replace: the code alone decides.
        assertNull(runBlocking { vm.makeNotes("s1", "en") })
        assertEquals("The AI assistant is not set up on the server yet.", vm.message.value)
    }

    /**
     * The live status asks every 5 s while something moves (refreshQuietly): the waiting calls are read with it at
     * most every 30 s, and with every full sync.
     */
    @Test
    fun `the live status reads the waiting calls at most every 30 seconds`() {
        pairLocally()
        serveLibrary()
        fun waitingReads() = server.requestsTo("GET", "/api/library").count { it.url.queryParameter("status") == "recording" }
        fun quietly() = vm.refreshQuietly().let { job -> pumpUntil("the live status") { job.isCompleted } }
        quietly()
        quietly()
        assertEquals(1, waitingReads())
        org.robolectric.shadows.ShadowSystemClock.advanceBy(java.time.Duration.ofSeconds(31))
        quietly()
        assertEquals(2, waitingReads())
        syncNow()
        pumpUntil("the full sync's read") { waitingReads() == 3 }
    }

    /**
     * The projects and the lists are the signed-in person's: signing out clears them at once, and a read or a change
     * still on its way when the person signs out (the lists, a new project) brings nothing back, so the next person
     * never sees the last one's project or label names.
     */
    @Test
    fun `the next person never sees the last ones projects or labels`() {
        pairLocally()
        serveLibrary()
        server.on(
            "GET",
            "/api/lists",
            FakeServer.json(200, """{"data":[{"key":"clients","name":"Clients","color":"#e15f56","position":0,"count":1}]}""")
        )
        syncNow()
        val first = runBlocking { vm.loadLists() }
        assertEquals(listOf("Acme Holdings", "Zed Logistics"), vm.clients.value.map { it.name })
        assertEquals(listOf("Clients"), vm.lists.value.map { it.name })
        // A read of the lists and a new project, both held on the server across the sign-out.
        val gate = server.hold()
        val asked = java.util.concurrent.atomic.AtomicInteger()
        server.on("GET", "/api/lists") {
            asked.incrementAndGet()
            gate.await()
            FakeServer.json(200, """{"data":[{"key":"clients","name":"Clients","color":"#e15f56","position":0,"count":1}]}""")
        }
        server.on("POST", "/api/clients") {
            asked.incrementAndGet()
            gate.await()
            FakeServer.json(201, """{"data":{"id":"01JNEW","name":"Acme Secret"}}""")
        }
        val io = kotlinx.coroutines.CoroutineScope(kotlinx.coroutines.Dispatchers.IO)
        val lists = io.async { vm.loadLists() }
        val project = io.async { vm.createClient("Acme Secret") }
        com.echoledger.mobile.testsupport.waitFor("both on the network") { asked.get() == 2 }
        val out = vm.unpair()
        pumpUntil("signed out") { out.isCompleted }
        assertTrue(vm.clients.value.isEmpty())
        assertTrue(vm.lists.value.isEmpty())
        gate.open()
        pumpUntil("both landed") { lists.isCompleted && project.isCompleted }
        assertTrue("no project of the last person", vm.clients.value.isEmpty())
        assertTrue("no label of the last person", vm.lists.value.isEmpty())
        assertEquals(Unit, first)
    }

    /**
     * The projects are written after a server call (a new project, a project's language from the after-call question)
     * on the main thread, where a sign-out clears them: a check and its write never have a sign-out between them. A
     * flow put in the view model's place records the thread of each write.
     */
    @Test
    fun `a project written after a server call is written on the main thread`() {
        pairLocally()
        serveLibrary()
        syncNow()
        val writers = java.util.concurrent.CopyOnWriteArrayList<Thread>()
        val field = MainViewModel::class.java.getDeclaredField("_clients").apply { isAccessible = true }

        @Suppress("UNCHECKED_CAST")
        val inner = field.get(vm) as kotlinx.coroutines.flow.MutableStateFlow<List<com.echoledger.mobile.data.ClientDto>>
        field.set(vm, RecordingFlow(inner, writers))
        server.on("POST", "/api/clients", FakeServer.json(201, """{"data":{"id":"01JNEW","name":"Karachi Cargo"}}"""))
        server.on("PATCH", "/api/clients/.+", FakeServer.empty(204))
        val io = kotlinx.coroutines.CoroutineScope(kotlinx.coroutines.Dispatchers.IO)
        val made = io.async { vm.createClient("Karachi Cargo") }
        pumpUntil("the new project") { made.isCompleted && vm.clients.value.any { it.name == "Karachi Cargo" } }
        val learn = MainViewModel::class.java.getDeclaredField("_learn").apply { isAccessible = true }

        @Suppress("UNCHECKED_CAST")
        (learn.get(vm) as kotlinx.coroutines.flow.MutableStateFlow<MainViewModel.LearnLanguage?>).value =
            MainViewModel.LearnLanguage("r-1", "01JNEW", "Always Urdu for Karachi Cargo?", "ur")
        vm.answerLearn(true)
        pumpUntil("the project's language") { vm.clients.value.any { it.id == "01JNEW" && it.language == "ur" } }
        val main = android.os.Looper.getMainLooper().thread
        assertEquals(2, writers.size)
        assertTrue("every write on the main thread: ${writers.map { it.name }}", writers.all { it == main })
    }

    /** A projects flow that records the thread of each write. */
    @OptIn(kotlinx.coroutines.ExperimentalForInheritanceCoroutinesApi::class)
    private class RecordingFlow<T>(
        private val inner: kotlinx.coroutines.flow.MutableStateFlow<T>,
        private val writers: MutableList<Thread>
    ) : kotlinx.coroutines.flow.MutableStateFlow<T> by inner {
        override var value: T
            get() = inner.value
            set(next) {
                writers += Thread.currentThread()
                inner.value = next
            }
    }
}
