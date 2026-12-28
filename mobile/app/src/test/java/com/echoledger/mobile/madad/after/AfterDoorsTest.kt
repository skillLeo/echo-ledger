package com.echoledger.mobile.madad.after

import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.performClick
import com.echoledger.mobile.MainActivity
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.madad.people.says
import com.echoledger.mobile.recording.LiveRecording
import com.echoledger.mobile.recording.RecordingService
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.settle
import com.echoledger.mobile.ui.v2.library.RecordingShareSheet
import com.echoledger.mobile.ui.v2.shell.ClassicScreens
import com.echoledger.mobile.ui.v2.shell.EchoV2Shell
import com.echoledger.mobile.ui.v2.shell.ShellOpen
import com.echoledger.mobile.ui.v2.shell.UiFlags
import com.echoledger.mobile.ui.v2.shell.V2Route
import com.echoledger.mobile.ui.v2.shell.pageBehind
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import java.io.File
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.put
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/** The ways into the pages after a call, with md_page on and off, and what the phone asks the server. */
class AfterDoorsTest : ScreenTest() {
    private val call = AfterSample.call("ready").call.id
    private val shell = listOf(UiFlags.SHELL, UiFlags.LIBRARY, UiFlags.LIVE, UiFlags.ASK, UiFlags.SETTINGS, UiFlags.HOME)

    @After
    fun quiet() {
        RecordingService.live.value = LiveRecording()
    }

    private fun sees(text: String) = compose.onAllNodes(says(text)).fetchSemanticsNodes().isNotEmpty()

    private fun open(on: Boolean, target: String?) {
        val flags = (shell + listOfNotNull(UiFlags.CALL_PAGE.takeIf { on })).associateWith { true }
        runBlocking { app.pairLocally(server) }
        vm.updateSettings { it.copy(uiFlags = flags) }
        pumpUntil("the switch") { vm.settings.value.uiFlags == flags }
        server.on("GET", "/api/madad/calls/$call/page", FakeServer.json(200, AfterSample.json("ready")))
        server.on("GET", "/api/madad/pages/p1/answer", FakeServer.json(200, AfterSample.json("change")))
        val none = ClassicScreens(home = {}, library = {}, live = {}, ask = {}, settings = {}, upgrade = {}, liveEntry = { _, _ -> })
        show {
            EchoV2Shell(
                vm,
                UiFlags(flags),
                darkTheme = false,
                classic = none,
                onSwitchToClassic = {},
                language = EchoLanguage.English,
                onRecordNow = { true },
                openShortcut = if (target == null) ShellOpen() else ShellOpen(target, 1)
            )
        }
        compose.waitForIdle()
    }

    @Test
    fun `the notice opens What now, and Back goes to the tabs`() {
        open(on = true, target = MainActivity.OPEN_WHAT_NOW_PREFIX + call)
        pumpUntil("the page") { sees("Nothing goes until you send it.") }
        compose.onNode(says("Back", whole = true) and hasClickAction()).performClick()
        pumpUntil("the tabs") { !sees("Nothing goes until you send it.") }
    }

    @Test
    fun `a recording that was opened from the page keeps the page behind it`() {
        val page = AfterTarget.Call(call)
        val after = V2Route.AfterCall(page)
        assertEquals(page, pageBehind(after))
        assertEquals(page, pageBehind(V2Route.Recording("r1", from = after)))
        assertEquals(page, pageBehind(V2Route.Recording("r2", from = V2Route.Project("c1", from = after))))
        assertEquals(null, pageBehind(V2Route.Recording("r1")))
        assertEquals(null, pageBehind(V2Route.Tabs))
    }

    @Test
    fun `the notice of an answer opens the change`() {
        open(on = true, target = MainActivity.OPEN_PAGE_ANSWER_PREFIX + "p1")
        pumpUntil("the change") { sees("4,500 SAR") }
    }

    @Test
    fun `with the switch off the notice opens the app and nothing is asked`() {
        open(on = false, target = MainActivity.OPEN_WHAT_NOW_PREFIX + call)
        assertFalse(sees("Nothing goes until you send it."))
        assertEquals(0, server.requestsTo("GET", "/api/madad/calls/$call/page").size)
    }

    @Test
    fun `after a call the page opens by itself over the tabs, and never over a recording`() {
        open(on = true, target = null)
        RecordingService.live.value = LiveRecording(active = true)
        compose.waitForIdle()
        WhatNow.ask(app, call, null, isCall = true, allowed = false)
        compose.waitForIdle()
        assertFalse(sees("Nothing goes until you send it."))
        RecordingService.live.value = LiveRecording()
        compose.waitForIdle()
        WhatNow.ask(app, call, null, isCall = true, allowed = false)
        pumpUntil("the page") { sees("Nothing goes until you send it.") }
    }

    private fun share(onSummary: (() -> Unit)?) = show {
        EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
            RecordingShareSheet(
                vm,
                LibraryItem(id = "S1", title = "Invented call", updatedAt = "2027-01-05T09:00:00+00:00"),
                shareText = { "" },
                transcriptId = "T1",
                hasAudio = false,
                view = null,
                onDismiss = {},
                onSummary = onSummary
            )
        }
    }

    @Test
    fun `Share on a recording has Send a summary`() {
        var opened = 0
        share { opened++ }
        compose.onNode(says("Send a summary") and hasClickAction()).performClick()
        assertEquals(1, opened)
    }

    @Test
    fun `without the switch Share is as it was`() {
        share(null)
        compose.waitForIdle()
        assertTrue(sees("Share link"))
        assertFalse(sees("Send a summary"))
    }

    @Test
    fun `the server is asked in the language of the app, and each press goes once`() {
        runBlocking { app.pairLocally(server) }
        val source = ServerAfter("ur") { app.graph.api() }
        server.on("GET", "/api/madad/calls/$call/page", FakeServer.json(200, AfterSample.json("ready", "ur")))
        server.on("POST", "/api/madad/calls/$call/page/change", FakeServer.json(200, AfterSample.json("ready", "ur")))
        server.on("GET", "/api/madad/pages/p1/file/pdf", FakeServer.json(200, "%PDF"))
        assertEquals("Ahmed", settle { source.call(call) }.call.person)
        settle { source.change(call, buildJsonObject { put("do", "yes") }) }
        val sent = server.requestsTo("POST", "/api/madad/calls/$call/page/change").single()
        assertEquals("""{"do":"yes"}""", sent.bodyText())
        for (request in server.requests.filter { "/madad/" in it.url.encodedPath }) assertEquals("ur", request.url.queryParameter("lang"))
        val file = settle { source.paper("p1", File(app.cacheDir, "after").apply { mkdirs() }) }
        assertEquals("%PDF", file.readText())
    }
}
