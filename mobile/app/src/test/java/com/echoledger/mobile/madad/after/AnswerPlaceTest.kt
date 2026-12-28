package com.echoledger.mobile.madad.after

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performTextClearance
import androidx.compose.ui.test.performTextInput
import com.echoledger.mobile.madad.people.PeopleTheme
import com.echoledger.mobile.madad.people.says
import com.echoledger.mobile.net.ApiException
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.EchoToastState
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/** The answer of the other person under the finger: one change after the other, and our user's own answer to them. */
class AnswerPlaceTest : ScreenTest() {
    private val server = FakeAfter()
    private val door = FakeDoor()
    private val went = mutableListOf<String>()

    /** They listen to the recording: another page stands where this one was. */
    private var listening by mutableStateOf(false)

    private fun open() = show {
        EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
            CompositionLocalProvider(LocalEchoToasts provides EchoToastState()) {
                val stays = rememberAfterKept("p1")
                if (listening) return@CompositionLocalProvider
                PeopleTheme("en") {
                    val around = AfterAround(
                        { server },
                        door,
                        onBack = { went += "back" },
                        onProject = { went += "project $it" },
                        kept = stays
                    )
                    AnswerAfter("p1", around) { went += "back" }
                }
            }
        }
    }

    private fun button(text: String) = says(text, whole = true) and hasClickAction()

    private fun there(matcher: SemanticsMatcher) = compose.onAllNodes(matcher).fetchSemanticsNodes().isNotEmpty()

    private fun sees(text: String) = there(says(text))

    private fun wait(text: String) = pumpUntil(text) { sees(text) }

    private fun tap(text: String) {
        pumpUntil("a button: $text") { there(button(text)) }
        compose.onAllNodes(button(text))[0].performClick()
        compose.waitForIdle()
    }

    private fun chosen(name: String): JsonObject = server.last(name)["a"] as JsonObject

    @Test
    fun `one change is before and new, and one press agrees`() {
        open()
        wait("James Carter asks for 1 change")
        assertTrue(sees("Before") && sees("5,000 SAR") && sees("New") && sees("4,500 SAR"))
        assertTrue(sees("Everything else is a yes."))
        assertTrue("what the call says is for our user alone", sees("Only you see this."))
        val id = server.answer.changes.single().id
        tap("Accept, agreed")
        wait("Both said yes")
        assertEquals("accept", chosen("reply").text(id))
        assertEquals(1, server.count("reply"))
        assertEquals("nothing had to be written", 0, server.count("look"))
        tap("Send the PDF")
        pumpUntil("the share sheet") { door.opened.isNotEmpty() }
    }

    @Test
    fun `two changes come one after the other, and the answer is read before it goes`() {
        server.answer = AfterSample.two()
        server.afterReply = AfterSample.answer("offered")
        val (first, second) = server.answer.changes
        open()
        wait("1 / 2")
        assertTrue(sees(first.new))
        assertFalse("the second one waits", sees("18 January"))
        tap(first.ways.first { it.`do` == "keep" }.text)
        wait("2 / 2")
        assertTrue(sees("14 January") && sees("18 January"))
        tap(second.ways.first { it.`do` == "accept" }.text)
        wait("Your answer")
        assertEquals("nothing went out yet", 0, server.count("reply"))
        tap("Send version 2")
        wait("Waiting for James Carter")
        assertEquals("keep", chosen("reply").text(first.id))
        assertEquals("accept", chosen("reply").text(second.id))
        assertEquals("what they read is what goes", server.fair.note, server.last("reply").text("note"))
    }

    @Test
    fun `Back goes to the change before, and leaves from the first one`() {
        server.answer = AfterSample.two()
        open()
        wait("1 / 2")
        tap(server.answer.changes.first().ways.first { it.`do` == "keep" }.text)
        wait("2 / 2")
        tap("Back")
        wait("1 / 2")
        assertTrue(went.isEmpty())
        tap("Back")
        assertEquals(listOf("back"), went)
        assertEquals(0, server.count("reply"))
    }

    @Test
    fun `something else is typed and goes out after a look`() {
        server.afterReply = AfterSample.answer("offered")
        val id = server.answer.changes.single().id
        open()
        tap("Say something else")
        wait("What do you offer?")
        val field = compose.onAllNodes(hasSetTextAction())[0]
        field.performTextClearance()
        field.performTextInput("4,800")
        compose.waitForIdle()
        tap("Use this")
        wait("Your answer")
        assertEquals("4,800", ((server.last("look")["o"] as JsonObject)[id] as JsonObject).text("money"))
        tap("Send version 2")
        wait("Waiting for James Carter")
        assertEquals("offer", chosen("reply").text(id))
    }

    @Test
    fun `listening to the call loses neither an answer nor an offer`() {
        server.answer = AfterSample.two()
        val (first, second) = server.answer.changes
        open()
        wait("1 / 2")
        tap(first.ways.first { it.`do` == "keep" }.text)
        wait("2 / 2")
        tap("Say something else")
        wait("What do you offer?")
        val field = compose.onAllNodes(hasSetTextAction())[0]
        field.performTextClearance()
        field.performTextInput("4,800")
        compose.waitForIdle()
        listening = true
        compose.waitForIdle()
        assertFalse("another page is open", sees("2 / 2"))
        listening = false
        wait("2 / 2")
        assertTrue(there(hasText("4,800")))
        tap("Use this")
        wait("Your answer")
        assertEquals("keep", chosen("look").text(first.id))
        assertEquals("4,800", ((server.last("look")["o"] as JsonObject)[second.id] as JsonObject).text("money"))
    }

    @Test
    fun `a rule of our user stops it once, and only they can go on`() {
        val body = JsonObject(
            mapOf(
                "rules" to JsonArray(listOf(JsonPrimitive("Never below 5,000"))),
                "sure" to JsonPrimitive("r1"),
                "sure_text" to JsonPrimitive("I know. Send it anyway.")
            )
        )
        server.fails["reply"] = ApiException(422, "This breaks a rule of yours.", "rule", body = body)
        open()
        tap("Accept, agreed")
        wait("This breaks a rule of yours.")
        assertTrue(sees("Never below 5,000"))
        assertEquals("", server.last("reply").text("sure"))
        tap("I know. Send it anyway.")
        wait("Both said yes")
        assertEquals("r1", server.last("reply").text("sure"))
    }

    @Test
    fun `a no leads to the project or is closed`() {
        server.answer = AfterSample.answer("no")
        server.afterReply = AfterSample.answer("no").copy(screen = "ended", title = "This page is closed")
        open()
        wait("needs more time")
        tap("Open the project")
        assertEquals(listOf("project ${server.answer.projectId}"), went)
        tap("Close it")
        wait("This page is closed")
        assertEquals("close", server.last("reply").text("do"))
    }

    @Test
    fun `a page that is taken back asks once more`() {
        server.answer = AfterSample.answer("offered")
        open()
        tap("Take the page back")
        assertEquals(0, server.count("reply"))
        tap("Yes, take it back")
        pumpUntil("it is taken back") { server.count("reply") == 1 }
        assertEquals("take_back", server.last("reply").text("do"))
    }

    @Test
    fun `an agreement to sign does not open here and says so`() {
        server.broken = ApiException(404, "Not found")
        open()
        wait("This page does not open here")
        assertTrue(sees("Those open in the browser."))
    }
}
