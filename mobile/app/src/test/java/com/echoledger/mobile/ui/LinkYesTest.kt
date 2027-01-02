package com.echoledger.mobile.ui

import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.state.ToggleableState
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isToggleable
import androidx.compose.ui.test.onLast
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.awaitAppIdle
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.EchoToastHost
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.library.V2ShareLinkSheet
import com.echoledger.mobile.ui.v2.settings.WordsPage
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/**
 * What comes into a project by itself, and its share links: the question where a project is chosen for its words (all of this
 * phone's new recordings go into it from then on), and the switch in the project's share sheet, in both designs. Without a yes
 * nothing is said to the server; offline and with an older server nobody is asked.
 */
class LinkYesTest : ScreenTest() {
    /** What the server says of the project; null: no answer. */
    @Volatile private var members: String? = said()

    @Volatile private var takesYes = true

    /** The server takes the yes, and its answer doesn't get through. */
    @Volatile private var losesAnswer = false

    private fun said(yes: Boolean = false, waits: Int = 0, asks: Boolean = false, links: String = """{"id":"l1","active":true}""") =
        """{"people":[],"links":[$links],"link_yes":$yes,"link_waits":$waits,"link_asks":$asks}"""

    @Before
    fun projects() {
        runBlocking { app.pairLocally(server) }
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(emptyList())))
        server.on("GET", "/api/shares.*", FakeServer.json(200, """{"data":[]}"""))
        server.on("GET", "/api/sent.*", FakeServer.json(200, """{"data":[]}"""))
        server.on("GET", "/api/clients/.+/members") {
            members?.let { FakeServer.json(200, it) } ?: FakeServer.json(503, """{"message":"no"}""")
        }
        server.on("PATCH", "/api/clients/.+") { request ->
            val yes = "true" in request.bodyText()
            if (losesAnswer) {
                members = said(yes = yes)
                FakeServer.json(503, """{"message":"$REFUSED"}""")
            } else if (takesYes) {
                members = said(yes = yes, waits = if (yes) 0 else 12, asks = !yes)
                FakeServer.json(200, """{"data":{"id":"$ACME","name":"Acme Holdings","link_yes":$yes}}""")
            } else {
                FakeServer.json(500, """{"message":"$REFUSED"}""")
            }
        }
        loadProjects(""","link_yes":false""")
    }

    private fun loadProjects(field: String) {
        server.on(
            "GET",
            "/api/clients",
            FakeServer.json(200, """{"data":[{"id":"$ACME","name":"Acme Holdings"$field},{"id":"$ZED","name":"Zed Logistics"$field}]}""")
        )
        vm.refresh()
        pumpUntil("the projects") { vm.clients.value.size == 2 }
        awaitAppIdle()
    }

    private fun v2(language: EchoLanguage = EchoLanguage.English, content: @Composable () -> Unit) = show {
        EchoV2Theme(darkTheme = false, language = language) {
            val toasts = rememberEchoToastState()
            CompositionLocalProvider(LocalEchoToasts provides toasts) {
                content()
                EchoToastHost(toasts)
            }
        }
    }

    private fun words(classic: Boolean, language: EchoLanguage = EchoLanguage.English) = if (classic) {
        show { SettingsScreen(vm, onSetup = {}, openPage = "words") }
    } else {
        v2(language) {
            val settings by vm.settings.collectAsState()
            WordsPage(vm, settings, highlight = null, onBack = {})
        }
    }

    private fun sheet(classic: Boolean) = if (classic) {
        show { ShareSheet(vm, sessionId = null, clientId = ACME, title = "Acme Holdings", onDismiss = {}) }
    } else {
        v2 { V2ShareLinkSheet(vm, sessionId = null, clientId = ACME, onDismiss = {}) }
    }

    private fun isShown(words: String) = compose.onAllNodes(hasText(words, substring = true)).fetchSemanticsNodes().isNotEmpty()

    private fun awaitText(words: String) = pumpUntil("\"$words\"") {
        compose.mainClock.advanceTimeByFrame()
        isShown(words)
    }

    private fun press(words: String) {
        val node = compose.onAllNodes(hasText(words) and hasClickAction()).onLast()
        runCatching { node.performScrollTo() }
        node.performClick()
        compose.waitForIdle()
    }

    private fun choose(name: String, id: String) {
        press(name)
        pumpUntil("$name to be chosen") { vm.settings.value.clientId == id }
    }

    /** The answers are in, and the screen had its frames to show what they bring. */
    private fun settled(reads: Int) {
        pumpUntil("the answer") { server.requestsTo("GET", "/api/clients/.+/members").size >= reads }
        awaitAppIdle()
        repeat(5) { compose.mainClock.advanceTimeByFrame() }
        compose.waitForIdle()
    }

    private fun yeses(): List<Pair<String, String>> =
        server.requestsTo("PATCH", "/api/clients/.+").map { it.url.encodedPath to it.bodyText() }

    private val yesForAcme = "/api/clients/$ACME" to """{"link_yes":true}"""

    private fun isOn(): Boolean = compose.onAllNodes(isToggleable() and hasText(SWITCH, substring = true)).onLast().fetchSemanticsNode()
        .config.getOrNull(SemanticsProperties.ToggleableState) == ToggleableState.On

    private fun asksWithTheNumber(classic: Boolean) {
        members = said(waits = 12, asks = true)
        words(classic)
        choose("Acme Holdings", ACME)
        awaitText(TITLE)
        assertTrue(isShown("The project's share links then show every new one, and also the 12 that are there now."))
        assertTrue("nothing before the answer", yeses().isEmpty())
        press("Show them")
        pumpUntil("the yes") { yeses().isNotEmpty() }
        awaitAppIdle()
        assertEquals(listOf(yesForAcme), yeses())
        assertFalse(isShown(TITLE))
    }

    @Test
    fun `choosing a project for its words asks with the number, and a yes goes to the server`() = asksWithTheNumber(classic = false)

    @Test
    fun `so it does in the classic design`() = asksWithTheNumber(classic = true)

    private fun aNoKeepsTheChoice(classic: Boolean) {
        words(classic)
        choose("Acme Holdings", ACME)
        awaitText(TITLE)
        assertTrue("nothing waits yet", isShown("The project's share links then show every new one."))
        press("Cancel")
        settled(reads = 1)
        assertFalse(isShown(TITLE))
        assertEquals("the project is chosen all the same", ACME, vm.settings.value.clientId)
        assertTrue(yeses().isEmpty())
    }

    @Test
    fun `without a yes the project stays chosen and nothing is said to the server`() = aNoKeepsTheChoice(classic = false)

    @Test
    fun `nor in the classic design`() = aNoKeepsTheChoice(classic = true)

    private fun asksNothing(answer: String?) {
        members = answer
        words(classic = false)
        choose("Acme Holdings", ACME)
        settled(reads = 1)
        assertFalse(isShown(TITLE))
        assertTrue(yeses().isEmpty())
        assertEquals("and no word of it", null, vm.message.value)
    }

    @Test
    fun `nobody is asked while no share link is open`() = asksNothing(said(waits = 12, asks = true, links = ""))

    /** The yes is for the project's own links: one of a project above never shows what came by itself in here. */
    @Test
    fun `nobody is asked while only a link of a project above is open`() =
        asksNothing(said(waits = 12, asks = true, links = """{"id":"l1","active":true,"project":{"id":"$ZED","name":"Above"}}"""))

    @Test
    fun `nobody is asked again after the yes`() = asksNothing(said(yes = true))

    @Test
    fun `nobody is asked with an older server`() = asksNothing("""{"people":[],"links":[{"id":"l1","active":true}]}""")

    @Test
    fun `nobody is asked without an answer`() = asksNothing(null)

    @Test
    fun `no project asks nothing, and only the last one chosen is asked about`() {
        words(classic = false)
        choose("Acme Holdings", ACME)
        awaitText(TITLE)
        press("Cancel")
        press("No project")
        pumpUntil("no project") { vm.settings.value.clientId == null }
        settled(reads = 1)
        assertFalse(isShown(TITLE))
        server.on("GET", "/api/clients/$ACME/members") {
            Thread.sleep(400)
            FakeServer.json(200, said(waits = 3, asks = true))
        }
        choose("Acme Holdings", ACME)
        choose("Zed Logistics", ZED)
        awaitText(TITLE)
        settled(reads = 3)
        assertFalse("not the one left again", isShown("the 3 that are there now"))
        press("Show them")
        pumpUntil("the yes") { yeses().isNotEmpty() }
        assertEquals("/api/clients/$ZED", yeses().single().first)
    }

    @Test
    fun `a yes that did not get through says so`() {
        takesYes = false
        words(classic = false)
        choose("Acme Holdings", ACME)
        awaitText(TITLE)
        press("Show them")
        pumpUntil("the message") { vm.message.value != null }
        assertEquals("with the reason", REFUSED, vm.message.value)
    }

    @Test
    fun `the page says where new recordings go and who sees them there`() {
        words(classic = false)
        awaitText(WHERE_THEY_GO)
    }

    @Test
    fun `and so does the classic one`() {
        words(classic = true)
        awaitText(WHERE_THEY_GO)
    }

    @Test
    fun `with an older server it says that the links show them all`() {
        loadProjects("")
        words(classic = false)
        awaitText("go into the project you choose here, and whoever can open its share link can open them too.")
        assertFalse(isShown("only if you say so"))
    }

    @Test
    fun `in Urdu it says and asks the same`() {
        members = said(waits = 12, asks = true)
        words(classic = false, language = EchoLanguage.Urdu)
        awaitText(
            "اس فون کی نئی ریکارڈنگز، اور وہ وائس نوٹس جو آپ ایپ میں شیئر کرتے ہیں، یہاں چنے ہوئے پروجیکٹ میں جاتے ہیں۔" +
                " اس کے شیئر لنکس انہیں صرف تب دکھاتے ہیں جب آپ اجازت دیں، یہاں یا پروجیکٹ میں “شیئر” کے تحت۔"
        )
        choose("Acme Holdings", ACME)
        awaitText("خود بخود آنے والی ریکارڈنگز دکھائیں؟")
        assertTrue(isShown("اور وہ 12 بھی جو ابھی موجود ہیں۔"))
    }

    private fun theSwitchAsksAndIsTakenBack(classic: Boolean) {
        members = said(waits = 1, asks = true)
        sheet(classic)
        awaitText(SWITCH)
        assertTrue(isShown("Every new one, and also the one that is there now."))
        assertFalse(isOn())
        press(SWITCH)
        awaitText(TITLE)
        press("Cancel")
        assertFalse("a no changes nothing", isOn())
        assertTrue(yeses().isEmpty())

        press(SWITCH)
        awaitText(TITLE)
        press("Show them")
        pumpUntil("the switch to go on") {
            compose.mainClock.advanceTimeByFrame()
            isOn()
        }
        press(SWITCH)
        pumpUntil("the switch to go off") {
            compose.mainClock.advanceTimeByFrame()
            !isOn()
        }
        assertFalse("taking it back asks nothing", isShown(TITLE))
        assertEquals(listOf(yesForAcme, yesForAcme.first to """{"link_yes":false}"""), yeses())
    }

    @Test
    fun `the share sheet's switch asks before it goes on and is taken back at once`() = theSwitchAsksAndIsTakenBack(classic = false)

    @Test
    fun `so does the classic sheet's`() = theSwitchAsksAndIsTakenBack(classic = true)

    @Test
    fun `when only the answer to a yes got lost the switch shows what the server has`() {
        members = said(waits = 12, asks = true)
        losesAnswer = true
        sheet(classic = false)
        awaitText(SWITCH)
        press(SWITCH)
        awaitText(TITLE)
        press("Show them")
        pumpUntil("the switch to go on") {
            compose.mainClock.advanceTimeByFrame()
            isOn()
        }
        assertEquals(REFUSED, vm.message.value)
        assertEquals(listOf(yesForAcme), yeses())
    }

    private fun hasSwitch(answer: String?): Boolean {
        members = answer
        sheet(classic = false)
        awaitText("Make link")
        settled(reads = 1)
        return isShown(SWITCH)
    }

    @Test
    fun `making a link says nothing of a switch nobody pressed, also when the yes was taken back elsewhere`() {
        server.on(
            "POST",
            "/api/clients/$ACME/shares",
            FakeServer.json(201, """{"id":"l2","active":true,"url":"https://ledger.example.test/p/abc"}""")
        )
        assertTrue(hasSwitch(said(yes = true)))
        assertTrue(isOn())
        members = said(waits = 12, asks = true)
        press("Make link")
        awaitText("https://ledger.example.test/p/abc")
        assertTrue(yeses().isEmpty())
        assertFalse("link_yes" in server.requestsTo("POST", "/api/clients/$ACME/shares").single().bodyText())
    }

    @Test
    fun `no switch for a project nothing comes into by itself`() = assertFalse(hasSwitch(said()))

    @Test
    fun `no switch with an older server`() = assertFalse(hasSwitch("""{"people":[],"links":[]}"""))

    @Test
    fun `no switch without an answer`() = assertFalse(hasSwitch(null))

    @Test
    fun `a switch for the project of Custom words, also before the first recording`() {
        vm.updateSettings { it.copy(clientId = ACME) }
        pumpUntil("the choice") { vm.settings.value.clientId == ACME }
        assertTrue(hasSwitch(said(links = "")))
        assertTrue(isShown("Every new one."))
    }

    private companion object {
        const val ACME = "01JCLIENT0000000000000000A"
        const val ZED = "01JCLIENT0000000000000000B"
        const val WHERE_THEY_GO = "New recordings on this phone, and voice notes you share into the app, go into the project you choose " +
            "here. Its share links show them only if you say so, here or under Share in the project."
        const val REFUSED = "This project can't be changed right now."
        const val TITLE = "Show recordings that come in by themselves?"
        const val SWITCH = "Also show recordings that come in by themselves"
    }
}
