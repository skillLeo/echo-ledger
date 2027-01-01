package com.echoledger.mobile.ui

import androidx.compose.material3.Text
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.test.hasText
import com.echoledger.mobile.core.Owner
import com.echoledger.mobile.data.SecretCipher
import com.echoledger.mobile.data.SettingsStore
import com.echoledger.mobile.dictation.DictationHistory
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.awaitAppIdle
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.testsupport.signInLocally
import com.echoledger.mobile.testsupport.signInUntilRead
import com.echoledger.mobile.ui.v2.components.rememberEchoToastState
import com.echoledger.mobile.ui.v2.settings.V2SettingsScreen
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.shell.UiFlags
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import java.io.File
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/**
 * The dictated texts when the person changes, through the app's own sign-in: somebody else never finds the texts of the one
 * before, also while the phone does not know yet who has signed in. The same person finds them again, and a sign-in that
 * fails takes nothing away.
 */
class DictatedTextsTest : ScreenTest() {
    private val me = "owner@example.test"
    private val other = "other@example.test"
    private val said = "Call the supplier on Monday."
    private val none = emptyList<String>()

    /** The server says whose account it is once this opens. */
    private lateinit var answer: FakeServer.Hold

    @Before
    fun theFirstPersonDictated() {
        runBlocking { app.signInLocally(server, me, "1|eld_first") }
        DictationHistory.of(app).add("2027-01-01T08:00:00Z", said)
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(emptyList())))
        server.on("GET", "/api/clients", FakeServer.json(200, ServerFixtures.clients()))
        answer = server.hold()
        assertEquals(listOf(said), texts())
    }

    /** For a test that looks at no page: without any, each wait would look for one for ten seconds. */
    private fun noPage() = show {}

    private fun texts() = DictationHistory.of(app).all().map { it.text }

    private fun onDisk() = app.noBackupFilesDir.listFiles { file -> file.name.startsWith("dictation") }.orEmpty()
        .any { said in it.readText() }

    private fun signOut() {
        val out = vm.unpair()
        pumpUntil("signed out") { out.isCompleted }
    }

    private fun signsIn(email: String, typed: Boolean) = vm.signInUntilRead(server, answer, email, "2|eld_second", typed)

    private fun untilRead(email: String) {
        answer.open()
        pumpUntil("the sign-in to be over") { !vm.busy.value }
        assertEquals(Owner.of(server.baseUrl, email), runBlocking { app.graph.settings.current().account })
        awaitAppIdle()
    }

    /** Meanwhile the phone's key store encrypts nothing. */
    private fun whileNoKeyCanBeKept(act: () -> Unit) {
        val store = app.graph.settings
        val field = SettingsStore::class.java.getDeclaredField("cipher").apply { isAccessible = true }
        val whole = field.get(store) as SecretCipher
        val refusing = object : SecretCipher by whole {
            override fun encrypt(plain: ByteArray, context: ByteArray): ByteArray = error("no key")
        }
        field.set(store, refusing)
        act()
        field.set(store, whole)
    }

    private fun seen(words: String) = compose.onAllNodes(hasText(words)).fetchSemanticsNodes().isNotEmpty()

    @Test
    fun somebodyElseWithATypedAddressFindsNothingFromTheFirstMoment() {
        noPage()
        signOut()

        signsIn(other, typed = true)

        assertEquals(none, texts())
        assertFalse("nor is it on the phone", onDisk())
        untilRead(other)
        assertEquals(none, texts())
    }

    @Test
    fun somebodyElseWhomOnlyTheServerKnowsFindsNothingEither() {
        noPage()
        signOut()

        signsIn(other, typed = false)
        assertEquals("while the phone does not know who it is", none, texts())

        untilRead(other)
        assertEquals(none, texts())
        assertFalse("nor is it on the phone", onDisk())
    }

    @Test
    fun theSamePersonFindsTheTextsAgain() {
        noPage()
        signOut()
        signsIn(me, typed = true)
        assertEquals("the address says who it is", listOf(said), texts())
        untilRead(me)
        assertEquals(listOf(said), texts())
        signOut()

        answer = server.hold()
        server.requests.clear()
        signsIn(me, typed = false)
        assertEquals("until the server has said so, it may be somebody else", none, texts())
        untilRead(me)
        assertEquals(listOf(said), texts())
    }

    @Test
    fun anAccountThatIsReadLaterIsTakenForSomebodyElseUntilThen() {
        noPage()
        signOut()
        server.on("POST", "/api/devices/register", FakeServer.json(201, ServerFixtures.registerResponse("2|eld_second")))
        server.on("GET", "/api/account", FakeServer.json(500, """{"message":"Server error"}"""))
        vm.pair(server.baseUrl, "TEST-2345", "Phone")
        pumpUntil("the sign-in to be over") { !vm.busy.value }
        awaitAppIdle()
        assertEquals(none, texts())

        server.on("GET", "/api/account", FakeServer.json(200, """{"email":"$me"}"""))
        val sync = vm.refresh()
        pumpUntil("the next read") { sync.isCompleted }

        assertEquals("the same person after all", listOf(said), texts())
    }

    @Test
    fun aListOfAnOlderVersionIsNobodyElsesEither() {
        noPage()
        File(app.noBackupFilesDir, "dictation_history.json").writeText("""[{"at":"2026-10-25T10:00:00Z","text":"$said"}]""")
        assertEquals("until now it was open to whoever is here", listOf(said), texts())
        signOut()

        signsIn(other, typed = false)
        assertEquals("while the phone does not know who it is", none, texts())
        untilRead(other)
        assertEquals(none, texts())
    }

    @Test
    fun aSignInThatFailsTakesNothingAway() {
        noPage()
        signOut()
        server.on("POST", "/api/auth/password", FakeServer.json(422, """{"message":"Wrong.","code":"invalid_credentials"}"""))
        vm.signIn(server.baseUrl, other, "pw", null, "Phone")
        pumpUntil("the server's no") { !vm.busy.value }
        assertTrue(onDisk())

        // The server says yes, and the phone can't keep the key.
        server.on("POST", "/api/auth/password", FakeServer.json(201, ServerFixtures.registerResponse("2|eld_second")))
        whileNoKeyCanBeKept {
            vm.signIn(server.baseUrl, other, "pw", null, "Phone")
            pumpUntil("the phone's no") { !vm.busy.value }
        }
        assertNull("nobody is signed in", runBlocking { app.graph.settings.token() })
        assertTrue(onDisk())

        signsIn(me, typed = true)
        assertEquals(listOf(said), texts())
    }

    /** A browser sign-in that comes back late signs somebody else in while the page is open. */
    private fun thePageThatIsOpenEmptiesItself() {
        pumpUntil("the text on the page") { seen(said) }

        signsIn(other, typed = false)

        pumpUntil("the text to be gone from the page") { !seen(said) }
        untilRead(other)
        compose.waitForIdle()
        assertFalse(seen(said))
    }

    @Test
    fun anOpenPageShowsNoTextOfThePersonBefore() {
        show {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                CompositionLocalProvider(LocalEchoToasts provides rememberEchoToastState()) {
                    V2SettingsScreen(vm, UiFlags.Off, {}, {}, { page, _ -> Text("classic $page") }, { _, _ -> }, {}, initialPage = "voice")
                }
            }
        }
        thePageThatIsOpenEmptiesItself()
    }

    @Test
    fun theClassicPageShowsNoneEither() {
        show { SettingsScreen(vm, onSetup = {}, openPage = "voice") }
        thePageThatIsOpenEmptiesItself()
    }
}
