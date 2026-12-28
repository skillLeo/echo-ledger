package com.echoledger.mobile.madad

import android.app.Application
import android.view.ViewGroup
import androidx.activity.ComponentActivity
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.SemanticsNodeInteraction
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.performSemanticsAction
import androidx.compose.ui.test.performTextReplacement
import androidx.compose.ui.test.performTouchInput
import androidx.compose.ui.text.TextLayoutResult
import androidx.compose.ui.unit.dp
import androidx.core.graphics.Insets
import androidx.core.view.ViewCompat
import androidx.core.view.WindowInsetsCompat
import com.github.takahirom.roborazzi.captureScreenRoboImage
import java.io.File
import kotlinx.serialization.json.JsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/** "Add this name" on the phone, the same cases as desktop/src/madad/again/addName.test.tsx. All names are invented. */
@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w360dp-h740dp-xhdpi", application = Application::class)
class AddNameTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val live = CallState("live", sides = CallState.Sides(CallState.Side("en"), CallState.Side("ar")), checks = "on", fileId = "p_1")
    private val added = mutableListOf<Pair<String, String>>()
    private val typing = mutableListOf<Boolean>()
    private var answer: NameAdded? = null
    private var language by mutableStateOf("en")
    private var now by mutableStateOf(CallNow(live))
    private var to by mutableStateOf<String?>("p_1")
    private var isThere = false

    /** The height of the help and the bar under the captions, in dp. */
    private var under by mutableStateOf(0)

    private fun at(text: String, part: String) = text.indexOf(part).let { listOf(it, it + part.length) }

    private val known = Fact(
        "f",
        "name",
        JsonPrimitive("Zentrix"),
        state = "clear",
        inShown = at(SAID, "Zentrix"),
        inTranslation = at(MEANT, ZENTRIX),
        ref = "n-k1"
    )

    private fun line(n: Int, vararg facts: Fact) = StoredLine(
        CallLine(
            "them-$n",
            "them",
            rev = 1,
            state = "clear",
            startMs = 100_000L + n,
            lang = "en",
            shown = CallLine.Shown(SAID),
            translation = CallLine.Translation("ar", MEANT, "settled"),
            facts = facts.toList()
        )
    )

    private fun show(vararg lines: StoredLine, state: CallState = live) {
        now = CallNow(state, lines = lines.toList())
        if (isThere) return compose.waitForIdle()
        isThere = true
        compose.setContent {
            val names = NameAdds(
                to,
                { file, name ->
                    added += file to name
                    answer ?: NameAdded.Known(name, true)
                },
                { typing += it }
            )
            key(language) {
                CallTheme(language, dark = true) {
                    Column(Modifier.fillMaxSize()) {
                        CaptionLines(now.lines, now.state, Modifier.weight(1f).fillMaxWidth(), LineSays({ }, { 101_000L }), names)
                        Spacer(Modifier.height(under.dp))
                    }
                }
            }
        }
        compose.waitForIdle()
    }

    private fun words(key: String, vararg fill: Pair<String, String>) = SavedCall.words(language).word(key, *fill)
    private fun plain(text: String) = text.filter { it.code !in 0x2066..0x2069 && it.code != 0x200E && it.code != 0x200F }
    private fun reads(text: String) = SemanticsMatcher("reads $text") { node ->
        node.config.getOrNull(SemanticsProperties.Text)?.any { plain(text) in plain(it.text) } == true
    }
    private fun has(text: String) = compose.onAllNodes(reads(text)).fetchSemanticsNodes().isNotEmpty()
    private fun press(text: String) {
        compose.onAllNodes(reads(text) and hasClickAction()).onFirst().performSemanticsAction(SemanticsActions.OnClick)
        compose.waitForIdle()
    }

    /** A finger on a word of the captions, by the place where it is drawn. */
    private fun finger(word: String, row: String) = finger(word, compose.onAllNodes(reads(row), useUnmergedTree = true).onFirst())

    private fun finger(word: String, node: SemanticsNodeInteraction) {
        val laid = mutableListOf<TextLayoutResult>()
        node.performSemanticsAction(SemanticsActions.GetTextLayoutResult) { it(laid) }
        val text = laid.single().layoutInput.text.text
        val box = laid.single().getBoundingBox(text.indexOf(word) + 1)
        node.performTouchInput { down(Offset(box.center.x, box.center.y)).also { up() } }
        compose.waitForIdle()
    }

    private fun offer(name: String) = words("names.offer", "name" to name)
    private fun field() = compose.onNode(hasSetTextAction())

    @Test
    fun `a tapped word is offered as it was heard, written right, and goes to the list of the person of the call`() {
        show(line(1))
        for (code in listOf("en", "ar", "ur")) {
            added.clear()
            language = code
            compose.waitForIdle()
            finger("Orbitalis", SAID)
            assertTrue("offered beside hearing it again, $code", has(offer("Orbitalis")) && has(words("again.ask")))
            assertEquals("nothing goes out before, $code", emptyList<Any>(), added)
            press(offer("Orbitalis"))
            assertTrue(code, compose.onAllNodes(hasSetTextAction() and hasText("Orbitalis")).fetchSemanticsNodes().isNotEmpty())
            field().performTextReplacement(" Orbitalix ")
            press(words("names.add"))
            assertEquals(code, listOf("p_1" to "Orbitalix"), added)
            assertTrue(code, has(words("names.known", "name" to "Orbitalix")))
            compose.mainClock.advanceTimeBy(KNOWN_MS + 100)
            compose.waitForIdle()
            assertFalse("it goes by itself, $code", has(words("names.known", "name" to "Orbitalix")))
            assertTrue("the line stays as it was heard, $code", has(SAID))
        }
        assertEquals("the keyboard comes and goes with the field", listOf(true, false, true, false, true, false), typing)
    }

    @Test
    fun `a word of the translation is offered in its own letters`() {
        show(line(1))
        finger(ORBITALIS, MEANT)
        assertTrue(has(offer(ORBITALIS)))
    }

    @Test
    fun `it is not said to be known when the call does not read the list`() {
        answer = NameAdded.Known("Orbitalis", false)
        show(line(1))
        finger("Orbitalis", SAID)
        press(offer("Orbitalis"))
        press(words("names.add"))
        assertTrue(has(words("names.listed", "name" to "Orbitalis")))
        assertFalse(has(words("names.known", "name" to "Orbitalis")))
    }

    @Test
    fun `a name that was right as it was heard is said to be known, and the field does not come back`() {
        show(line(1))
        finger("Orbitalis", SAID)
        press(offer("Orbitalis"))
        press(words("names.add"))
        assertTrue(has(words("names.known", "name" to "Orbitalis")))
        assertTrue(compose.onAllNodes(hasSetTextAction()).fetchSemanticsNodes().isEmpty())
        assertEquals("it went out one time", listOf("p_1" to "Orbitalis"), added)
    }

    @Test
    fun `a refusal stays while only the cursor moves, and goes when another name is written`() {
        answer = NameAdded.Not("names.full")
        show(line(1))
        finger("Orbitalis", SAID)
        press(offer("Orbitalis"))
        press(words("names.add"))
        field().performSemanticsAction(SemanticsActions.SetSelection) { it(2, 2, true) }
        compose.waitForIdle()
        assertTrue(has(words("names.full")))
        field().performTextReplacement("Orbitalix")
        compose.waitForIdle()
        assertFalse(has(words("names.full")))
    }

    @Test
    fun `a refusal says why, and the word stays in the field`() {
        show(line(1))
        finger("Orbitalis", SAID)
        press(offer("Orbitalis"))
        for (why in listOf("names.number", "names.short", "names.full", "names.person", "names.over", "names.failed")) {
            answer = NameAdded.Not(why)
            field().performTextReplacement("Orbitalix")
            press(words("names.add"))
            assertTrue(why, has(words(why)))
            assertTrue(why, compose.onAllNodes(hasSetTextAction() and hasText("Orbitalix")).fetchSemanticsNodes().isNotEmpty())
        }
        added.clear()
        field().performTextReplacement("  ")
        press(words("names.add"))
        assertEquals(emptyList<Any>(), added)
    }

    @Test
    fun `without a person there is no list, and it says so`() {
        to = null
        show(line(1))
        finger("Orbitalis", SAID)
        press(offer("Orbitalis"))
        assertTrue(has(words("names.person")))
        assertTrue(compose.onAllNodes(hasSetTextAction()).fetchSemanticsNodes().isEmpty())
    }

    @Test
    fun `it goes to nobody else when another person is picked while it is written`() {
        show(line(1))
        finger("Orbitalis", SAID)
        press(offer("Orbitalis"))
        to = "p_2"
        compose.waitForIdle()
        press(words("names.add"))
        // The call refuses it then, because it is not with the first person any more (CallNamesTest).
        assertEquals(listOf("p_1" to "Orbitalis"), added)
    }

    @Test
    fun `a known name, a line that moves and a call that is over offer nothing`() {
        show(line(1, known))
        finger("Zentrix", SAID)
        assertFalse(has(offer("Zentrix")))
        val moving = line(1).let { it.copy(line = it.line.copy(state = "moving")) }
        show(moving)
        finger("Orbitalis", SAID)
        assertFalse(has(offer("Orbitalis")))
        show(line(1), state = live.copy(state = "ended"))
        finger("Orbitalis", SAID)
        assertFalse(has(offer("Orbitalis")))
    }

    @Test
    fun `the field stays where it is while new lines come`() {
        show(line(1))
        finger("Orbitalis", SAID)
        press(offer("Orbitalis"))
        val before = field().fetchSemanticsNode().positionInRoot
        show(*(1..12).map { line(it) }.toTypedArray())
        assertEquals(before, field().fetchSemanticsNode().positionInRoot)
        val drawn = compose.onAllNodes(reads(SAID)).fetchSemanticsNodes()
        assertTrue("the captions go on: ${drawn.size}", drawn.size > 1)
        assertTrue("over the field", drawn.all { it.positionInRoot.y < before.y })
        press(words("after.cancel"))
        assertTrue(compose.onAllNodes(hasSetTextAction()).fetchSemanticsNodes().isEmpty())
    }

    @Test
    fun `the field and its buttons stand over the keyboard, and the newest line is still seen`() {
        val screen = compose.activity.findViewById<ViewGroup>(android.R.id.content)
        val dp = compose.activity.resources.displayMetrics.density
        // The keyboard is higher than what stands under the captions, and lower, and then it is gone.
        for ((bar, keys) in listOf(0 to 300, 120 to 300, 245 to 300, 245 to 200, 245 to 0)) {
            under = bar
            show(*(1..12).map { line(it) }.toTypedArray())
            press(offered())
            val high = Insets.of(0, 0, 0, (keys * dp).toInt())
            val keyboard = WindowInsetsCompat.Builder().setInsets(WindowInsetsCompat.Type.ime(), high).build()
            compose.runOnUiThread { ViewCompat.dispatchApplyWindowInsets(screen, keyboard) }
            compose.waitForIdle()
            val at = "$bar dp under it, $keys dp of keyboard"
            val end = screen.height - maxOf(bar, keys) * dp
            val adds = compose.onAllNodes(reads(words("names.add")) and hasClickAction()).onFirst().fetchSemanticsNode().boundsInRoot
            assertTrue("$at: Add ends at ${adds.bottom}, the free place at $end", adds.bottom <= end + 1 && adds.height > 0)
            assertTrue("$at: no hole over the keyboard", adds.bottom > end - 40 * dp)
            val newest = compose.onAllNodes(reads(SAID)).fetchSemanticsNodes().maxOf { it.boundsInRoot.bottom }
            assertTrue("$at: the newest line is read", newest > 0 && newest <= field().fetchSemanticsNode().boundsInRoot.top)
            press(words("after.cancel"))
        }
    }

    /** Taps a word of the newest line, and gives the text of the button that offers it. */
    private fun offered(): String {
        val lines = compose.onAllNodes(reads(SAID), useUnmergedTree = true)
        val newest = lines.fetchSemanticsNodes().withIndex().maxBy { it.value.positionInRoot.y }.index
        finger("Orbitalis", lines[newest])
        return offer("Orbitalis")
    }

    @Test
    fun `which word a finger means, without the signs around it, and never a number`() {
        val karim = "\u0643\u064E\u0631\u0650\u064A\u0645\u064C"
        val text = "\u00ABOrbitalis\u00BB, 5,000 (B2B) $karim."
        assertEquals("Orbitalis", nameAt(text, 0))
        assertEquals("Orbitalis", nameAt(text, 10))
        assertNull(nameAt(text, 12))
        assertNull(nameAt(text, 14))
        assertNull(nameAt(text, 21))
        assertEquals(karim, nameAt(text, 26))
        assertNull(nameAt(text, 200))
    }

    @Test
    fun `only a name of the list that was heard so looks known`() {
        fun looks(fact: Fact): List<List<String>> {
            val painted = paintLine(line(1, fact), "en", live, old = false)
            return listOf(painted.small!!, painted.big).map { row -> row.pieces.filter { it.known }.map { it.text } }
        }
        assertEquals(listOf(listOf("Zentrix"), listOf(ZENTRIX)), looks(known))
        val none = listOf(emptyList<String>(), emptyList())
        for (other in listOf(known.copy(ref = null), known.copy(state = "unsure"), known.copy(state = "ask"), known.copy(kind = "code"))) {
            assertEquals(other.toString(), none, looks(other))
        }
        assertEquals(listOf(listOf("Zentrix"), emptyList()), looks(known.copy(missing = listOf("translation"))))
    }

    @Test
    fun `the pictures`() {
        show(line(1, known), line(2, known))
        for (code in listOf("en", "ar", "ur")) {
            language = code
            compose.waitForIdle()
            finger("Orbitalis", SAID)
            keep("offer")
            press(offer("Orbitalis"))
            keep("field")
            press(words("after.cancel"))
        }
    }

    private fun keep(what: String) {
        if (System.getProperty("roborazzi.test.record") != "true") return
        val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/names")
        captureScreenRoboImage(File(out, "${what}_$language.png"))
    }

    private companion object {
        const val SAID = "Zentrix and Orbitalis come on Sunday."
        const val ZENTRIX = "\u0632\u064A\u0646\u062A\u0631\u0643\u0633"
        const val ORBITALIS = "\u0623\u0648\u0631\u0628\u064A\u062A\u0627\u0644\u064A\u0633"
        const val MEANT = "$ZENTRIX \u0648 $ORBITALIS \u064A\u0623\u062A\u0648\u0646 \u0627\u0644\u0623\u062D\u062F."
    }
}
