package com.echoledger.mobile.ui

import androidx.compose.material3.Text
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.awaitAppIdle
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.signInLocally
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.settings.V2SettingsScreen
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.UiFlags
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.async
import kotlinx.coroutines.runBlocking
import mockwebserver3.MockResponse
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/**
 * The places where the server's answer signs this phone out: a 401 to the library's sync, to Account & plan and to the
 * classic Sign-in & security, and the yes to Sign out everywhere. The answer can come late, when the person has signed out
 * or somebody else has signed in. It is about the key the question went out with: the sign-in that is here by then stays.
 */
class SignedOutByServerTest : ScreenTest() {
    private val first = "1|eld_first"
    private val second = "2|eld_second"
    private val refusal = FakeServer.json(401, """{"message":"Unauthenticated.","code":"unauthenticated"}""")
    private val account = FakeServer.json(200, """{"name":"Sample Owner","email":"other@example.test","email_verified":true}""")
    private val said = "This phone was signed out on the server. Sign in again."

    @Before
    fun theFirstSignIn() {
        runBlocking { app.signInLocally(server, "owner@example.test", first) }
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(emptyList())))
        server.on("GET", "/api/clients", FakeServer.json(200, ServerFixtures.clients()))
        server.on("GET", "/api/account", account)
        server.on("POST", "/api/auth/password", FakeServer.json(201, ServerFixtures.registerResponse(token = second)))
    }

    /** The first sign-in's question to [path] gets its [answer] once this opens; the next sign-in's gets [next] at once. */
    private fun late(method: String, path: String, answer: MockResponse, next: MockResponse): FakeServer.Hold {
        val late = server.hold()
        server.on(method, path) { request ->
            if (request.headers["Authorization"] == "Bearer $first") answer.also { late.await(60) } else next
        }
        return late
    }

    private fun askedByTheFirst(method: String, path: String): Int =
        server.requestsTo(method, path).count { it.headers["Authorization"] == "Bearer $first" }

    private fun secondSignsIn() {
        vm.signIn(server.baseUrl, "other@example.test", "pw", null, "Phone")
        pumpUntil("the second sign-in to be over") { !vm.busy.value }
        assertEquals(second, key())
    }

    /** For a test that looks at no page: without any, each wait would look for one for ten seconds. */
    private fun noPage() = show {}

    private fun key(): String? = runBlocking { app.graph.settings.token() }

    private fun signIns(): Long = runBlocking { app.graph.settings.current().signIns }

    private fun assertSecondStays() {
        awaitAppIdle()
        assertEquals(second, key())
        assertTrue(runBlocking { app.graph.settings.current().paired })
        assertNotEquals(said, vm.message.value)
    }

    private fun press(words: String) {
        val node = compose.onAllNodes(hasText(words) and hasClickAction()).onFirst()
        runCatching { node.performScrollTo() }
        node.performClick()
        compose.waitForIdle()
    }

    private fun waitFor(words: String) = pumpUntil("\"$words\"") {
        compose.onAllNodes(hasText(words)).fetchSemanticsNodes().isNotEmpty()
    }

    /** The page that asked with the first key shows its refusal; asked again, the second key's refusal signs the phone out. */
    private fun pageLeavesTheSecondSignInUntilItsOwnIsRefused(late: FakeServer.Hold, asked: Int) {
        pumpUntil("the page's question with the first key") { askedByTheFirst("GET", "/api/account") == asked }
        secondSignsIn()
        late.open()
        waitFor("This phone was signed out. Sign in again.")
        assertSecondStays()

        server.on("GET", "/api/account", refusal)
        press("Try again")
        pumpUntil("signed out") { key() == null }
        pumpUntil("no device either") { !vm.settings.value.paired }
    }

    @Test
    fun aLateNoToTheSyncLeavesTheNextSignInAlone() {
        noPage()
        val late = late("GET", "/api/library", refusal, FakeServer.json(200, ServerFixtures.libraryPage(emptyList())))
        val sync = vm.refresh()
        pumpUntil("the first sign-in's sync") { askedByTheFirst("GET", "/api/library") == 1 }
        secondSignsIn()
        late.open()
        pumpUntil("its answer") { sync.isCompleted }
        assertSecondStays()

        // Its own no signs it out, and says so.
        server.on("GET", "/api/library", refusal)
        val own = vm.refresh()
        pumpUntil("the second sign-in's sync") { own.isCompleted }
        assertNull(key())
        assertEquals(said, vm.message.value)
    }

    @Test
    fun aLateNoToTheSyncSaysNothingToWhoeverHasSignedOut() {
        noPage()
        val late = late("GET", "/api/library", refusal, refusal)
        val sync = vm.refresh()
        pumpUntil("the sync") { askedByTheFirst("GET", "/api/library") == 1 }
        val out = vm.unpair()
        pumpUntil("signed out") { out.isCompleted }
        val before = signIns()
        late.open()
        pumpUntil("its answer") { sync.isCompleted }
        awaitAppIdle()
        assertNull("the person signed out, nobody else did it", vm.message.value)
        assertEquals("signed out once", before, signIns())
    }

    @Test
    fun aLateNoToAccountAndPlanLeavesTheNextSignInAlone() {
        val late = late("GET", "/api/account", refusal, account)
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    V2SettingsScreen(vm, UiFlags.Off, {}, {}, { page, _ -> Text("classic $page") }, { _, _ -> }, {})
                }
            }
        }
        press("Account & plan")
        // Settings' own card asked first, the page second.
        pageLeavesTheSecondSignInUntilItsOwnIsRefused(late, asked = 2)
    }

    @Test
    fun aLateNoToTheClassicSignInPageLeavesTheNextSignInAlone() {
        show { AccountScreen(vm, onBack = {}) }
        waitFor("Sample Owner")
        val late = late("GET", "/api/account", refusal, account)
        press("Sign-in & security")
        pageLeavesTheSecondSignInUntilItsOwnIsRefused(late, asked = 2)
    }

    @Test
    fun aLateYesToSignOutEverywhereLeavesTheNextSignInAlone() {
        noPage()
        val path = "/api/account/sign-out-everywhere"
        val late = late("POST", path, FakeServer.empty(204), FakeServer.empty(204))
        fun everywhere() = CoroutineScope(Dispatchers.IO).async { vm.signOutEverywhere() }
        val asked = everywhere()
        pumpUntil("the first sign-in's question") { askedByTheFirst("POST", path) == 1 }
        secondSignsIn()
        late.open()
        pumpUntil("its answer") { asked.isCompleted }
        assertSecondStays()

        val own = everywhere()
        pumpUntil("the second sign-in's answer") { own.isCompleted }
        assertNull(key())
    }
}
