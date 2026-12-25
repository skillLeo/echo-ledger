package com.echoledger.mobile.madad

import android.app.Application
import androidx.activity.ComponentActivity
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isSelected
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.performSemanticsAction
import androidx.compose.ui.test.performTextReplacement
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/** "Who is this call with?" on the phone: the search, the pick, somebody new, and how it looks in every language. */
@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w360dp-h740dp-xhdpi", application = Application::class)
class PickPageTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val did = mutableListOf<String>()
    private var adds: suspend (String) -> Added = { Added.DONE }

    private val some = listOf(
        CallPerson("p_1", "James \u00B7 Harbor Foods", why = "pick.why.number"),
        CallPerson(
            "p_2",
            "\u0645\u062D\u0645\u0648\u062F \u0627\u06CC\u0646\u0688 \u0633\u0646\u0632 \u0679\u0631\u06CC\u0688\u0631\u0632"
        ),
        CallPerson("p_3", "\u0645\u0637\u0628\u0639\u0629 \u0627\u0644\u0646\u0648\u0631"),
        CallPerson("p_4", "Website and Mobile app for the whole of the Harbor Foods group", team = true)
    )

    private fun picker(people: List<CallPerson>? = some, failed: Boolean = false, picked: String? = null) = CallPicker(
        people,
        failed,
        picked,
        pick = { did += "pick $it" },
        add = {
            did += "add $it"
            adds(it)
        },
        again = { did += "again" },
        close = { did += "close" }
    )

    private class Look(val name: String, val language: String, val picker: CallPicker, val dark: Boolean = true, val scale: Float = 1f) {
        override fun toString() = "$name, $language, $scale"
    }

    private var look by mutableStateOf<Look?>(null)

    private fun phone(one: Look): PhoneLook {
        val around = CallAround(hidden = true, assistant = "Madad", elapsedMs = { SavedCall.TALK })
        return PhoneLook(one.name, one.language, SavedCall.at(one.language, SavedCall.TALK), around, one.dark, one.scale, one.picker)
    }

    private fun show(one: Look) {
        val first = look == null
        look = one
        if (first) compose.setContent { look?.let { key(it) { Drawn(phone(it)) } } }
        compose.waitForIdle()
    }

    private fun word(key: String, vararg vars: Pair<String, String>) = SavedCall.words("en").word(key, *vars)

    private fun count(what: SemanticsMatcher) = compose.onAllNodes(what).fetchSemanticsNodes().size

    private fun tap(text: String) {
        compose.onNode(hasText(text, substring = true) and hasClickAction()).performSemanticsAction(SemanticsActions.OnClick)
        compose.waitForIdle()
    }

    private fun type(text: String) {
        compose.onNode(hasSetTextAction()).performTextReplacement(text)
        compose.waitForIdle()
    }

    @Test
    fun `the search finds a name, and a tap picks it or nobody`() {
        show(Look("pick", "en", picker(picked = "p_1")))
        assertEquals(1, count(isSelected()))
        assertEquals("the reason stands beside the suggestion", 1, count(hasText(word("pick.why.number"))))
        type("harbor")
        assertEquals(1, count(hasText("James", substring = true)))
        assertEquals(1, count(hasText("Website and Mobile app", substring = true)))
        assertEquals(0, count(hasText("\u0645\u0637\u0628\u0639\u0629", substring = true)))
        tap("James")
        tap(word("L.noFile"))
        assertEquals(listOf("pick p_1", "pick null"), did)
    }

    @Test
    fun `somebody new needs a name, is made once, and a no says why`() {
        show(Look("pick", "en", picker()))
        tap(word("L.newFile"))
        assertEquals(1, count(hasText(word("pick.typeName"))))
        type("  Ana  ")
        assertEquals("what is typed answers it", 0, count(hasText(word("pick.typeName"))))
        assertEquals(1, count(hasText("Nobody found", substring = true)))
        adds = { Added.TAKEN }
        tap(word("pick.add", "name" to own("Ana")))
        assertEquals(1, count(hasText("You already have", substring = true)))
        adds = { Added.FAILED }
        tap(word("pick.add", "name" to own("Ana")))
        assertEquals(1, count(hasText(word("after.notSaved"))))
        adds = { Added.DONE }
        tap(word("pick.add", "name" to own("Ana")))
        assertEquals(listOf("add Ana", "add Ana", "add Ana"), did)

        // One who is in the list already is not made a second time.
        did.clear()
        type("james \u00B7 harbor FOODS")
        tap(word("L.newFile"))
        assertEquals(1, count(hasText("You already have", substring = true)))
        assertEquals(emptyList<String>(), did)
    }

    @Test
    fun `a list that is on its way, did not come or is empty says so`() {
        show(Look("wait", "en", picker(people = null)))
        assertEquals(1, count(hasText(word("pick.loading"))))
        show(Look("failed", "en", picker(people = null, failed = true)))
        tap(word("pick.again"))
        show(Look("empty", "en", picker(people = emptyList())))
        assertEquals(1, count(hasText("No people or projects yet", substring = true)))
        compose.onNode(SemanticsMatcher("back") { it.config.toString().contains(word("phone.back")) } and hasClickAction())
            .performSemanticsAction(SemanticsActions.OnClick)
        assertEquals(listOf("again", "close"), did)
    }

    @Test
    fun `every look in every language, dark and light, with letters twice as large`() {
        val looks = listOf("ur", "ar", "en").flatMap { language ->
            val states = listOf(
                "pick" to picker(picked = "p_1"),
                "pick-nobody" to picker(),
                "pick-wait" to picker(people = null),
                "pick-failed" to picker(people = null, failed = true),
                "pick-empty" to picker(people = emptyList())
            )
            states.flatMap { (name, picker) ->
                listOf(Look(name, language, picker), Look(name, language, picker, scale = 2f), Look(name, language, picker, dark = false))
            }
        }
        show(looks.first())
        val measure = LookMeasure(compose)
        val wrong = looks.flatMap { one ->
            show(one)
            phone(one).keep()
            measure.findings().map { "$one: $it" }
        }
        assertEquals("", wrong.joinToString("\n"))
        assertTrue(looks.size == 45)
        assertFalse(did.any { it.startsWith("pick") })
    }
}
