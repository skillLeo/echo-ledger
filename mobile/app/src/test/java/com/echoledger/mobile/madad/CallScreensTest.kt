package com.echoledger.mobile.madad

import android.app.Application
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.geometry.Rect
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsNode
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.getUnclippedBoundsInRoot
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasScrollToIndexAction
import androidx.compose.ui.test.isSelected
import androidx.compose.ui.test.junit4.v2.createComposeRule
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.performScrollToIndex
import androidx.compose.ui.test.performSemanticsAction
import androidx.compose.ui.text.TextLayoutResult
import com.echoledger.mobile.ui.design.Inter
import com.echoledger.mobile.ui.design.UrduNastaliq
import kotlinx.serialization.json.JsonNull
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

/** The four screens of a call, fed by the saved story and by lines of their own. */
@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w360dp-h740dp-mdpi", application = Application::class)
class CallScreensTest {
    @get:Rule
    val compose = createComposeRule()

    private val sent = ArrayList<CallCommand>()
    private val taps = ArrayList<String>()
    private var now by mutableStateOf(CallNow())
    private var hidden by mutableStateOf(true)
    private var language by mutableStateOf("ur")
    private var actions: CallActions by mutableStateOf(actions())

    private fun actions(full: Boolean = true): CallActions {
        fun tap(name: String): (() -> Unit)? = if (full) ({ taps += name }) else null
        return CallActions(
            send = { sent += it },
            back = tap("back"),
            adjust = tap("adjust"),
            languages = tap("languages"),
            mark = tap("mark"),
            pause = tap("pause"),
            resume = tap("resume"),
            stop = tap("stop"),
            openAndCall = tap("open"),
            sendCard = tap("send card"),
            hear = if (full) ({ taps += "hear" }) else null
        )
    }

    private fun show(call: CallNow, reads: String = "ur") {
        now = call
        language = reads
        compose.setContent {
            CallTheme(language, dark = true) {
                CallScreen(now, CallAround(hidden, "Madad", { 128_000L }, myVoice = true, theirVoice = false), actions)
            }
        }
    }

    private fun words(key: String, vararg fill: Pair<String, String>) = SavedCall.words(language).word(key, *fill)

    /** The words as they are read, without the invisible marks around numbers and names. */
    private fun plain(text: String) = text.filterNot { it in '\u2066'..'\u2069' }.replace('\u00A0', ' ')

    private fun reads(text: String) = SemanticsMatcher("reads $text") { node ->
        node.config.getOrNull(SemanticsProperties.Text).orEmpty().any { plain(text) in plain(it.text) }
    }

    private fun has(text: String) = compose.onAllNodes(reads(text)).fetchSemanticsNodes().isNotEmpty()

    private fun box(text: String): Rect = compose.onAllNodes(reads(text)).onFirst().fetchSemanticsNode().boundsInRoot

    /** A tap, on what lies below the fold too. */
    private fun tap(what: SemanticsMatcher) {
        compose.onAllNodes(what and hasClickAction()).onFirst().performSemanticsAction(SemanticsActions.OnClick)
        compose.waitForIdle()
    }

    private fun tap(text: String) = tap(reads(text))

    /** A line of the other side with one price in both texts. */
    private fun line(id: String, state: String, text: String = "السعر 4,000 ريال اليوم", start: Long = 1_000): CallLine {
        val read = "آج قیمت 4,000 ریال ہے"
        fun place(row: String) = row.indexOf("4,000").let { listOf(it, it + 5) }
        val price = Fact("$id/f1", "amount", JsonPrimitive(4000), "riyal", null, state, inShown = place(text), inTranslation = place(read))
        return CallLine(
            id = id,
            side = "them",
            rev = 1,
            state = "settled",
            startMs = start,
            lang = "ar",
            shown = CallLine.Shown(text),
            translation = CallLine.Translation("ur", read, "settled"),
            facts = listOf(price)
        )
    }

    private val live = CallState("live", sides = CallState.Sides(CallState.Side("ur"), CallState.Side("ar", "احمد")), app = "WhatsApp")

    @Test
    fun `everything that can be tapped is as large as a finger needs, in every language and at every moment`() {
        show(SavedCall.at("ur", SavedCall.BEFORE))
        val moments = SavedCall.run { listOf(BEFORE, TALK, PRICE, NOT_SURE, DAY_OFF, CLOCKS, READ_BACK, AGREED) }
        for (reads in listOf("ur", "ar", "en")) {
            for (ms in moments) {
                language = reads
                now = SavedCall.at(reads, ms)
                compose.waitForIdle()
                val all = compose.onAllNodes(hasClickAction()).fetchSemanticsNodes()
                assertTrue("$reads at $ms", all.size >= 3)
                for (node in all) {
                    // The part below the fold of a scrolled place is measured, not what is seen of it.
                    assertTrue("$reads at $ms: ${node.config} is ${node.size}", node.size.width >= 48 && node.size.height >= 48)
                }
            }
        }
    }

    @Test
    fun `before a call it says what was agreed, what to say first and which voices are heard`() {
        show(SavedCall.at("ur", SavedCall.BEFORE))
        assertTrue(has(words("before.lastAgreed")) && has("ویب سائٹ") && has("ریال"))
        assertTrue("the sentence in their language, and its meaning", has("أستخدم مساعدًا يسجل المكالمة") && has("میں ایک اسسٹنٹ"))
        assertTrue(has(words("phone.good")) && has(words("phone.notHeardYet")))
        assertFalse("no bar before the call", has(words("bar.9")))
        tap("Google Meet")
        assertEquals(listOf("open"), taps)
    }

    @Test
    fun `the head names the app of the call whole or not at all, and only in a call`() {
        show(CallNow(live.copy(app = "Zoom")))
        assertTrue(has("${words("phone.recording")} 2:08 · Zoom"))
        now = CallNow(live.copy(app = "The meeting room of the company"))
        compose.waitForIdle()
        assertTrue(has("${words("phone.recording")} 2:08") && !has("meeting"))
        now = CallNow(live.copy(state = "before", app = "Zoom"))
        compose.waitForIdle()
        assertTrue(has(words("L.none")) && !has("· Zoom"))
    }

    /** Latin letters are wider than the Arabic ones around them, so each length has its own answer in each language. */
    @Test
    fun `whatever the app's name is, the head never cuts it`() {
        show(CallNow(live))
        for (lang in listOf("ur", "ar", "en")) {
            language = lang
            for (letters in 1..24) {
                now = CallNow(live.copy(app = "Meeting rooms of a company".take(letters).trim()))
                compose.waitForIdle()
                val head = compose.onAllNodes(reads("2:08")).onFirst().fetchSemanticsNode().layouts().single()
                assertFalse("$lang, $letters letters", head.isLineEllipsized(0))
            }
        }
    }

    @Test
    fun `a few lines stand right above the help, not at the top`() {
        show(CallNow(live, lines = listOf(StoredLine(line("them-1", "clear")))))
        val room = box(words("level.whenNeeded")).top - box("آج قیمت").bottom
        assertTrue("$room dp between them", room in 0f..160f)
    }

    @Test
    fun `a new line comes into sight, unless an older one is being read`() {
        fun lines(n: Int) = (1..n).map { StoredLine(line("them-$it", "clear", "الجملة رقم $it مع 4,000 ريال", it * 1_000L)) }
        show(CallNow(live, lines = lines(20)))
        fun seen(n: Int) = has("رقم $n مع")
        assertTrue("it opens at the newest", seen(20))
        now = CallNow(live, lines = lines(21))
        compose.waitForIdle()
        assertTrue("the new one is there", seen(21))

        compose.onNode(hasScrollToIndexAction()).performScrollToIndex(12)
        compose.waitForIdle()
        assertTrue(seen(9) && !seen(21))
        now = CallNow(live, lines = lines(22))
        compose.waitForIdle()
        assertTrue("nothing moves under the finger", seen(9) && !seen(22))
    }

    @Test
    fun `no word moves when it becomes clear, gets a mark or a note comes`() {
        fun call(state: String, mark: CallMark? = null, moments: List<Moment> = emptyList()): CallNow {
            val marks = mark?.let { mapOf("them-1/f1" to it) }.orEmpty()
            return CallNow(live, lines = listOf(StoredLine(line("them-1", state), marks = marks, moments = moments)))
        }
        show(call("held"))
        fun placed(): List<String> = compose.onAllNodes(reads("4,000"), useUnmergedTree = true).fetchSemanticsNodes().flatMap { node ->
            node.layouts().map { "${node.boundsInRoot} ${it.size} ${it.getBoundingBox(it.layoutInput.text.indexOf('4'))}" }
        }
        val first = placed()
        assertTrue(first.isNotEmpty())
        val looks = listOf(call("checking"), call("ask"), call("unsure"), call("not_checked"), call("clear")) +
            CallMark.entries.map { call("clear", it) } +
            call("clear", moments = listOf(Moment.Corrected("them-1/f1"), Moment.Cleared("them-1/f1", changed = true)))
        for (look in looks) {
            now = look
            compose.waitForIdle()
            // "Now 4,000" may come under the line; what stood there stays where it was.
            assertEquals("${look.lines.single()}", first, placed().take(first.size))
        }
    }

    private fun SemanticsNode.layouts(): List<TextLayoutResult> = ArrayList<TextLayoutResult>().also {
        config.getOrNull(SemanticsActions.GetTextLayoutResult)?.action?.invoke(it)
    }

    @Test
    fun `an Urdu call is read from the right, an English one from the left`() {
        val call = SavedCall.at("ur", SavedCall.TALK)
        show(call)
        assertTrue(box(words("bar.9")).left < box(words("bar.2")).left)
        language = "en"
        compose.waitForIdle()
        assertTrue(box(words("bar.9")).left > box(words("bar.2")).left)
    }

    @Test
    fun `what is said is in Nastaliq, and the words of the screen are in plain letters`() {
        show(SavedCall.at("ur", SavedCall.PRICE))
        fun letters(text: String) = compose.onAllNodes(reads(text), useUnmergedTree = true).onFirst().fetchSemanticsNode()
            .layouts().first().layoutInput.style.fontFamily
        assertEquals(UrduNastaliq, letters(now.say!!.meaning!!.text))
        assertEquals(PlexArabic, letters(now.say!!.text!!))
        for (key in listOf("L.sayT", "L.another", "bar.9", "phone.wasAgreed")) assertEquals(key, PlexArabic, letters(words(key)))
        language = "en"
        compose.waitForIdle()
        assertEquals(Inter, letters(words("bar.9")))
        // The other side's name is written in Arabic letters in this story.
        val name = compose.onAllNodes(reads("جيمس"), useUnmergedTree = true).onFirst().fetchSemanticsNode().layouts().first()
        assertEquals(listOf(PlexArabic), name.layoutInput.text.spanStyles.map { it.item.fontFamily })
    }

    @Test
    fun `only you stands there only while the screen really is hidden, and so does a private rule`() {
        val card = CallCard(
            "card-9",
            6,
            "amber",
            "check.your_rule",
            isPrivate = true,
            vars = CallJson.decodeFromString(
                """{"op":"at_least","limit":{"kind":"amount","value":4500},"now":{"kind":"amount","value":4000}}"""
            ),
            proof = listOf(Proof("rule", text = "Never below 4,500"))
        )
        show(CallNow(live, card = card))
        assertTrue(has(words("phone.onlyYou")) && has("4,500"))
        hidden = false
        compose.waitForIdle()
        assertFalse(has(words("phone.onlyYou")))
        assertFalse("the number of the rule", has("4,500") || has("4,000"))
        assertTrue(has(words("card.checkRule")))
        assertFalse("nor that it is broken", has(words("card.yourRule")))
        compose.onNode(hasContentDescription(words("L.vis"))).assertExists()
    }

    @Test
    fun `a tap on a heard value says which one was right`() {
        show(SavedCall.at("ur", SavedCall.NOT_SURE))
        val why = now.card!!.why!!
        tap("50%")
        assertEquals(listOf(CallCommand.pick(why, 1)), sent)
        val data = """{"line_id":"${why.lineId}","fact_id":"${why.factId}","reading":1}"""
        val message = """{"v":1,"command":"fact.pick","command_id":"k-1","call":"c_1","data":$data}"""
        assertEquals(message, sent.single().message("c_1", "k-1"))
    }

    @Test
    fun `under a warning the sentence to say and its meaning are seen without a scroll`() {
        show(SavedCall.at("ur", SavedCall.PRICE))
        for (code in listOf("ur", "ar", "en")) {
            language = code
            now = SavedCall.at(code, SavedCall.PRICE)
            compose.waitForIdle()
            val bar = box(words("bar.7")).top
            for (text in listOf(now.say!!.text!!, now.say!!.meaning!!.text)) {
                val ends = compose.onAllNodes(reads(text)).onFirst().getUnclippedBoundsInRoot().bottom.value
                assertTrue("$code: it ends at $ends, the bar begins at $bar", ends <= bar)
            }
            // The newest line stays on the screen with them.
            val line = compose.onAllNodes(reads(now.lines.last().line.shown.text)).onFirst().getUnclippedBoundsInRoot()
            assertTrue("$code: the newest line begins at ${line.top}", line.top.value >= box(words("phone.onlyYou")).bottom)
        }
    }

    @Test
    fun `a warning is answered once, wrong or not important, and only a warning`() {
        show(SavedCall.at("ur", SavedCall.PRICE))
        val card = now.card!!
        assertTrue("amber or red", card.level == "amber" || card.level == "red")
        tap(words("card.wrong"))
        tap(words("card.wrong"))
        tap(hasContentDescription(words("L.notImp")))
        assertEquals(listOf(CallCommand.wrong(card.id)), sent)
        val message = """{"v":1,"command":"card.wrong","command_id":"k-1","call":"c_1","data":{"card_id":"${card.id}"}}"""
        assertEquals(message, sent.single().message("c_1", "k-1"))

        now = now.copy(card = card.copy(id = "the-next"))
        compose.waitForIdle()
        tap(hasContentDescription(words("L.notImp")))
        assertEquals("the next warning can be answered again", CallCommand.notImportant("the-next"), sent.last())

        for (level in listOf("green", "teal")) {
            now = now.copy(card = card.copy(id = level, level = level))
            compose.waitForIdle()
            assertFalse("$level is no warning", has(words("card.wrong")))
            tap(hasContentDescription(words("phone.closeCard")))
            assertEquals(CallCommand.closeCard(level), sent.last())
        }
    }

    @Test
    fun `the buttons of a card, a sentence and the level say what they do`() {
        show(SavedCall.at("ur", SavedCall.PRICE))
        val card = now.card!!
        val say = now.say!!
        assertTrue("the sentence in their language and its meaning", has("ديسمبر") && has("دسمبر"))
        tap(words("L.another"))
        tap(hasContentDescription(words("L.notImp")))
        assertEquals(listOf(CallCommand.another(say.id), CallCommand.notImportant(card.id)), sent)
        tap(words("L.hear"))
        assertEquals(listOf("hear"), taps)

        sent.clear()
        now = now.copy(card = null, say = null)
        compose.waitForIdle()
        compose.onNode(reads(words("level.whenNeeded")) and isSelected()).assertExists()
        tap(words("level.everyLine"))
        tap(words("bar.7"))
        tap(words("L.whatT"))
        assertEquals(listOf(CallCommand.level("every_line"), CallCommand.READ_BACK, CallCommand.ASK), sent)
        val question = """{"v":1,"command":"say.ask","command_id":"k-1","call":"c_1","data":{"text":""}}"""
        assertEquals("any good answer to their newest line", question, CallCommand.ASK.message("c_1", "k-1"))
    }

    /** The relay writes every new sentence, and only the recording that still runs can be stopped or marked. */
    @Test
    fun `no button stands there that nobody would answer`() {
        show(SavedCall.at("ur", SavedCall.PRICE))
        val asked = now.copy(card = null, say = null)
        val running = now.state!!
        fun stands(state: CallState, call: CallNow = asked) {
            now = call.copy(state = state)
            compose.waitForIdle()
        }
        val sentence = now
        for (state in listOf(running.copy(sentences = "off"), running.copy(checks = "off"), running.copy(checks = "paused"))) {
            stands(state)
            assertTrue("$state", !has(words("L.whatT")) && has(words("bar.6")) && has(words("level.whenNeeded")))
            stands(state, sentence)
            assertTrue("the sentence itself stays", has("ديسمبر") && !has(words("L.another")))
        }
        stands(running, asked.copy(lines = emptyList()))
        assertFalse("nobody said anything yet", has(words("L.whatT")))
        for (over in listOf("after", "ended")) {
            stands(running.copy(state = over))
            for (word in listOf(
                "L.whatT",
                "bar.6",
                "level.whenNeeded",
                "bar.8",
                "bar.9",
                "bar.7"
            )) {
                assertFalse("$over: $word", has(words(word)))
            }
        }
        stands(running)
        assertTrue(listOf("L.whatT", "bar.6", "level.whenNeeded", "bar.8", "bar.9", "bar.7").all { has(words(it)) })
    }

    /** The words for suggested answers that are used up, with or without the second sentence. */
    private fun usedUp(goesOn: Boolean = true) = words("strip.usedUp") + if (goesOn) " " + words("strip.goOn") else ""

    @Test
    fun `suggested answers that are used up are said in the place of their button, and no line above moves`() {
        val used = live.copy(sentences = "off", sentencesWhy = "used_up")
        val lines = listOf(StoredLine(line("them-1", "clear")))
        show(CallNow(live, lines = lines))
        for (reads in listOf("ur", "ar", "en")) {
            language = reads
            now = CallNow(live, lines = lines)
            compose.waitForIdle()
            val (ask, mark, price) = listOf(words("L.whatT"), words("bar.6"), "السعر").map { box(it) }
            assertFalse(reads, has(words("strip.usedUp")))

            now = CallNow(used, lines = lines)
            compose.waitForIdle()
            assertTrue(reads, has(usedUp()))
            assertFalse("$reads: nobody is asked any more", has(words("L.whatT")))
            assertEquals("$reads: the line stays", price, box("السعر"))
            assertEquals("$reads: the mark stays in its row", mark.center.y, box(words("bar.6")).center.y, 1f)
            assertEquals("$reads: in the button's row", ask.center.y, box(usedUp()).center.y, 1f)
        }
        tap(words("bar.6"))
        assertEquals("mark works as before", listOf("mark"), taps)
        assertEquals(emptyList<CallCommand>(), sent)
    }

    @Test
    fun `that captions and checks go on is said only while they do, and nothing of it after the call`() {
        val used = live.copy(sentences = "off", sentencesWhy = "used_up")
        show(CallNow(used))
        assertTrue(has(usedUp()))
        val stopped = listOf(
            used.copy(checks = "paused"),
            used.copy(checks = "off"),
            used.copy(captions = "off"),
            used.copy(state = "paused")
        )
        for (state in stopped) {
            now = CallNow(state)
            compose.waitForIdle()
            assertTrue("$state", has(usedUp(goesOn = false)) && !has(words("strip.goOn")))
        }
        now = CallNow(live.copy(sentences = "off"))
        compose.waitForIdle()
        assertFalse("nobody can write one for now: that is not used up", has(words("strip.usedUp")))
        assertFalse("and a button with nothing behind it is not drawn", has(words("L.whatT")))
        for (state in listOf("before", "after", "ended")) {
            now = CallNow(used.copy(state = state))
            compose.waitForIdle()
            assertFalse(state, has(words("strip.usedUp")))
        }
        now = CallNow(live)
        compose.waitForIdle()
        assertTrue("the next call has its button", has(words("L.whatT")))
    }

    @Test
    fun `a sentence that stands there stays, and the button for another one says that they are used up`() {
        val price = SavedCall.at("ur", SavedCall.PRICE)
        show(price)
        assertTrue(has(words("L.another")))
        now = price.copy(state = price.state!!.copy(sentences = "off", sentencesWhy = "used_up"))
        compose.waitForIdle()
        assertTrue("the sentence and its meaning stay", has("ديسمبر") && has("دسمبر"))
        assertTrue(has(words("strip.usedUp")))
        assertFalse(has(words("L.another")))
        now = price.copy(state = price.state.copy(sentences = "off"))
        compose.waitForIdle()
        assertFalse(has(words("strip.usedUp")) || has(words("L.another")))
    }

    @Test
    fun `a screen reader says by itself only once that they are used up`() {
        val used = live.copy(sentences = "off", sentencesWhy = "used_up")
        fun tells(): LiveRegionMode? {
            val place = compose.onAllNodes(reads(words("strip.usedUp"))).fetchSemanticsNodes().single()
            return place.config.getOrNull(SemanticsProperties.LiveRegion)
        }
        show(CallNow(used))
        assertEquals(LiveRegionMode.Polite, tells())
        now = SavedCall.at("ur", SavedCall.PRICE).copy(state = used)
        compose.waitForIdle()
        now = CallNow(used)
        compose.waitForIdle()
        assertNull("back after a card: no second time", tells())
    }

    @Test
    fun `checks that are used up say so, and another pause says that it is for now`() {
        val used = live.copy(checks = "paused", checksWhy = "used_up")
        show(CallNow(used))
        for (reads in listOf("ur", "ar", "en")) {
            language = reads
            now = CallNow(used)
            compose.waitForIdle()
            assertTrue(reads, has(words("strip.checksUsedUp") + " " + words("strip.captionsGoOn")))
            assertFalse(reads, has(words("strip.noChecks")))
            for (state in listOf(used.copy(checksWhy = null), live.copy(checks = "off"))) {
                now = CallNow(state)
                compose.waitForIdle()
                assertTrue("$reads $state", has(words("strip.noChecks")) && !has(words("strip.checksUsedUp")))
            }
        }
        // The captions say more, a call that is over is not checked any more, and more of them end it.
        for (state in listOf(used.copy(captions = "off"), used.copy(state = "paused"), used.copy(state = "after"), live)) {
            now = CallNow(state)
            compose.waitForIdle()
            assertFalse("$state", has(words("strip.checksUsedUp")) || has(words("strip.noChecks")))
        }
        now = CallNow(used.copy(sentences = "off", sentencesWhy = "used_up"))
        compose.waitForIdle()
        assertTrue("each in its own place", has(words("strip.checksUsedUp")) && has(usedUp(goesOn = false)))
    }

    /** The words for suggested answers that are used up, with or without the second sentence. */
    private fun usedUp(goesOn: Boolean = true) = words("strip.usedUp") + if (goesOn) " " + words("strip.goOn") else ""

    @Test
    fun `suggested answers that are used up are said in the place of their button, and no line above moves`() {
        val used = live.copy(sentences = "off", sentencesWhy = "used_up")
        val lines = listOf(StoredLine(line("them-1", "clear")))
        show(CallNow(live, lines = lines))
        for (reads in listOf("ur", "ar", "en")) {
            language = reads
            now = CallNow(live, lines = lines)
            compose.waitForIdle()
            val (ask, mark, price) = listOf(words("L.whatT"), words("bar.6"), "السعر").map { box(it) }
            assertFalse(reads, has(words("strip.usedUp")))

            now = CallNow(used, lines = lines)
            compose.waitForIdle()
            assertTrue(reads, has(usedUp()))
            assertFalse("$reads: nobody is asked any more", has(words("L.whatT")))
            assertEquals("$reads: the line stays", price, box("السعر"))
            assertEquals("$reads: the mark stays in its row", mark.center.y, box(words("bar.6")).center.y, 1f)
            assertEquals("$reads: in the button's row", ask.center.y, box(usedUp()).center.y, 1f)
        }
        tap(words("bar.6"))
        assertEquals("mark works as before", listOf("mark"), taps)
        assertEquals(emptyList<CallCommand>(), sent)
    }

    @Test
    fun `that captions and checks go on is said only while they do, and nothing of it after the call`() {
        val used = live.copy(sentences = "off", sentencesWhy = "used_up")
        show(CallNow(used))
        assertTrue(has(usedUp()))
        val stopped = listOf(
            used.copy(checks = "paused"),
            used.copy(checks = "off"),
            used.copy(captions = "off"),
            used.copy(state = "paused")
        )
        for (state in stopped) {
            now = CallNow(state)
            compose.waitForIdle()
            assertTrue("$state", has(usedUp(goesOn = false)) && !has(words("strip.goOn")))
        }
        now = CallNow(live.copy(sentences = "off"))
        compose.waitForIdle()
        assertFalse("nobody can write one for now: that is not used up", has(words("strip.usedUp")))
        assertFalse("and a button with nothing behind it is not drawn", has(words("L.whatT")))
        for (state in listOf("before", "after", "ended")) {
            now = CallNow(used.copy(state = state))
            compose.waitForIdle()
            assertFalse(state, has(words("strip.usedUp")))
        }
        now = CallNow(live)
        compose.waitForIdle()
        assertTrue("the next call has its button", has(words("L.whatT")))
    }

    @Test
    fun `a sentence that stands there stays, and the button for another one says that they are used up`() {
        val price = SavedCall.at("ur", SavedCall.PRICE)
        show(price)
        assertTrue(has(words("L.another")))
        now = price.copy(state = price.state!!.copy(sentences = "off", sentencesWhy = "used_up"))
        compose.waitForIdle()
        assertTrue("the sentence and its meaning stay", has("ديسمبر") && has("دسمبر"))
        assertTrue(has(words("strip.usedUp")))
        assertFalse(has(words("L.another")))
        now = price.copy(state = price.state.copy(sentences = "off"))
        compose.waitForIdle()
        assertFalse(has(words("strip.usedUp")) || has(words("L.another")))
    }

    @Test
    fun `a screen reader says by itself only once that they are used up`() {
        val used = live.copy(sentences = "off", sentencesWhy = "used_up")
        fun tells(): LiveRegionMode? {
            val place = compose.onAllNodes(reads(words("strip.usedUp"))).fetchSemanticsNodes().single()
            return place.config.getOrNull(SemanticsProperties.LiveRegion)
        }
        show(CallNow(used))
        assertEquals(LiveRegionMode.Polite, tells())
        now = SavedCall.at("ur", SavedCall.PRICE).copy(state = used)
        compose.waitForIdle()
        now = CallNow(used)
        compose.waitForIdle()
        assertNull("back after a card: no second time", tells())
    }

    @Test
    fun `reading it back can be said with a tap, and only while it is being read`() {
        show(SavedCall.at("ur", SavedCall.READ_BACK))
        assertTrue(has(words("card.readBack")))
        compose.onNode(reads(words("bar.7")) and hasClickAction()).assertIsNotEnabled()
        tap(words("bar.13"))
        tap(words("agreed.stop"))
        assertEquals(listOf(CallCommand.I_SAID_IT, CallCommand.STOP_READING), sent)
        now = now.copy(agreed = now.agreed.copy(state = "waiting_them"))
        compose.waitForIdle()
        assertFalse(has(words("bar.13")))
    }

    @Test
    fun `with its sentence closed it can still be said and still be stopped`() {
        val read = SavedCall.at("ur", SavedCall.READ_BACK)
        show(read.copy(say = null))
        tap(words("bar.13"))
        tap(words("agreed.stop"))
        assertEquals(listOf(CallCommand.I_SAID_IT, CallCommand.STOP_READING), sent)
        now = read.copy(say = Say("say-2", text = "نعم", lang = "ar"))
        compose.waitForIdle()
        assertTrue("beside another sentence too", has(words("bar.13")) && has(words("agreed.stop")))
        now = read
        compose.waitForIdle()
        assertEquals("never twice", 1, compose.onAllNodes(reads(words("bar.13"))).fetchSemanticsNodes().size)
    }

    @Test
    fun `when the other side read it back, it says whose yes is missing`() {
        show(CallNow(live, agreed = Agreed("waiting_me")))
        assertTrue(has(words("phone.yourYes")))
        tap(words("agreed.stop"))
        assertEquals(listOf(CallCommand.STOP_READING), sent)
    }

    @Test
    fun `their yes can be said by hand only while nobody else can hear it`() {
        val waiting = CallNow(live, agreed = Agreed("waiting_them"))
        show(waiting)
        assertTrue(has(words("agreed.waiting", "name" to "احمد")))
        assertFalse("the second listener hears it", has(words("agreed.iHeardYes")))
        for (checks in listOf("paused", "off")) {
            sent.clear()
            now = waiting.copy(state = live.copy(checks = checks))
            compose.waitForIdle()
            tap(words("agreed.iHeardYes"))
            assertEquals(checks, listOf(CallCommand.THEY_SAID_YES), sent)
        }
        for (state in listOf("draft", "reading_back", "agreed")) {
            now = CallNow(live.copy(checks = "off"), agreed = Agreed(state))
            compose.waitForIdle()
            assertFalse(state, has(words("agreed.iHeardYes")))
        }
    }

    @Test
    fun `what was missed is told with who said it and when, and never from a line that is gone`() {
        val lines =
            listOf(StoredLine(line("them-1", "clear", start = 522_000)), StoredLine(line("them-2", "clear", start = 530_000), gone = true))
        val points = listOf(Say.Point("them-1", "وہ پوچھ رہے ہیں کہ کام کب شروع ہوگا۔"), Say.Point("them-2", "یہ نہیں"))
        show(CallNow(live, say = Say("say-1", "missed", "ur", points = points), lines = lines))
        assertTrue(has(words("phone.missed")) && has("احمد · 8:42") && has(points[0].text))
        assertFalse(has(points[1].text))
        now = now.copy(say = now.say!!.copy(points = points.drop(1)))
        compose.waitForIdle()
        assertTrue("with nothing to tell, the usual help stands there", has(words("L.whatT")) && !has(words("phone.missed")))
    }

    @Test
    fun `the green screen shows both languages, and steps aside when somebody speaks again`() {
        show(SavedCall.at("ur", SavedCall.AGREED))
        assertTrue(has(words("W.agreed")) && has(words("phone.sendCard")))
        assertTrue("in both languages", has("ویب سائٹ") && has("الموقع"))
        val last = now.lines.last().line
        now = now.copy(lines = now.lines + StoredLine(line("them-99", "clear", start = last.startMs + 9_000)))
        compose.waitForIdle()
        assertTrue("the words are in sight again", has("آج قیمت"))
        assertTrue("and the card is still there", has(words("card.agreed")) && has(words("phone.sendCard")))
        tap(words("phone.sendCard"))
        assertEquals(listOf("send card"), taps)
        actions = actions(full = false)
        compose.waitForIdle()
        assertFalse("with nobody to open it there is no button", has(words("phone.sendCard")))
    }

    /** An item keeps its old deal beside a new offer. */
    @Test
    fun `the green screen stands only over what is agreed now`() {
        val done = SavedCall.at("ur", SavedCall.AGREED)
        show(done.copy(agreed = done.agreed.copy(state = "waiting_them")))
        assertFalse("not as a card under the captions either", has(words("W.agreed")) || has(words("card.agreed")))
        now = done
        compose.waitForIdle()
        assertTrue(has(words("W.agreed")))
    }

    @Test
    fun `a yes our user gave by hand is never shown as the words of the other side`() {
        val done = SavedCall.at("ur", SavedCall.AGREED)
        val value = Proof("this_call", lineId = "them-1", startMs = 900_000, saidBy = "them", quote = "أربعة آلاف للموقع", quoteLang = "ar")
        val byHand = Proof("user", saidBy = "them", text = "I heard their yes", at = "2026-12-25T11:11:52+03:00")
        val items = done.agreed.items.map { item -> item.copy(deal = item.deal?.let { it.copy(proof = listOf(value, byHand)) }) }
        show(done.copy(card = done.card!!.copy(proof = listOf(value, byHand)), agreed = done.agreed.copy(items = items)))
        assertTrue(has(words("agreed.heardByYou")))
        assertFalse("the line with the value is no yes", has("أربعة آلاف للموقع"))
    }

    @Test
    fun `nothing to fix is not said while something is open`() {
        val ready = CallNow(live.copy(pack = CallState.Pack("ready", 7, 7)), lines = listOf(StoredLine(line("them-1", "clear"))))
        show(ready)
        assertTrue(has(words("L.okQuiet")))
        val doubt = CallLine.Doubt(listOf(0, 3))
        val doubted = line("them-2", "clear", start = 3_000).run { copy(translation = translation!!.copy(doubt = listOf(doubt))) }
        val others = listOf(
            ready.copy(state = ready.state!!.copy(captions = "reconnecting")),
            ready.copy(state = ready.state.copy(captions = "off")),
            ready.copy(unknownCard = true),
            ready.copy(lines = ready.lines + StoredLine(line("them-2", "ask", start = 3_000))),
            ready.copy(lines = ready.lines + StoredLine(doubted))
        )
        for ((i, call) in others.withIndex()) {
            now = call
            compose.waitForIdle()
            assertFalse("$i", has(words("L.okQuiet")))
        }
        now = others[1]
        compose.waitForIdle()
        assertTrue("captions that are off are not simply missing", has(words("phone.captionsOff")))
        now = ready.copy(lines = ready.lines + StoredLine(line("them-2", "ask", start = 3_000), gone = true))
        compose.waitForIdle()
        assertTrue("a line that was taken back doubts nothing", has(words("L.okQuiet")))
    }

    @Test
    fun `nothing to fix is said only when the file is read and every check runs`() {
        val ready = live.copy(pack = CallState.Pack("ready", 7, 7))
        show(CallNow(ready))
        assertTrue(has(words("L.okQuiet")))
        val others = listOf(
            live,
            live.copy(pack = CallState.Pack("reading", 3, 7)),
            ready.copy(checks = "paused"),
            ready.copy(checks = "off"),
            ready.copy(level = "captions"),
            ready.copy(state = "paused")
        )
        for (state in others) {
            now = CallNow(state)
            compose.waitForIdle()
            assertFalse("$state", has(words("L.okQuiet")))
        }
        assertTrue("a pause is said", has(words("window.pausedStrip")))
        assertTrue("Resume stands where Pause was", has(words("bar.11")) && !has(words("bar.8")))
        now = CallNow(ready.copy(captions = "reconnecting"))
        compose.waitForIdle()
        assertTrue(has(words("window.crashed")))
    }

    @Test
    fun `nothing can be paused or ended before a call and after it`() {
        show(CallNow(live))
        for (key in listOf("bar.8", "bar.9")) assertTrue(key, has(words(key)))
        for (state in listOf(null, live.copy(state = "ended"), live.copy(state = "after"))) {
            now = CallNow(state)
            compose.waitForIdle()
            for (key in listOf("bar.8", "bar.9", "bar.11")) assertFalse("$key, ${state?.state}", has(words(key)))
        }
    }

    @Test
    fun `what is not checked is said in the place of nothing to fix`() {
        val ready = live.copy(fileId = "p_sara", pack = CallState.Pack("ready", 7, 7))
        val said = listOf(
            ready to "L.okQuiet",
            live to "strip.noFile",
            live.copy(fileId = "p_sara") to "strip.fileNotRead",
            ready.copy(pack = CallState.Pack("none")) to "strip.fileNotRead",
            ready.copy(pack = CallState.Pack("reading", 3, 7)) to "strip.fileNotRead",
            ready.copy(looks = "off") to "strip.notAll",
            ready.copy(sentences = "off") to "L.okQuiet",
            ready.copy(checks = "paused") to "strip.noChecks"
        )
        show(CallNow(ready))
        for ((lang, case) in listOf("en", "ar", "ur").flatMap { lang -> said.map { lang to it } }) {
            language = lang
            now = CallNow(case.first)
            compose.waitForIdle()
            assertEquals("$lang ${case.first}", listOf(case.second), said.map { it.second }.distinct().filter { has(words(it)) })
        }
    }

    @Test
    fun `a button with nothing behind it is not drawn`() {
        actions = actions(full = false)
        show(SavedCall.at("ur", SavedCall.TALK))
        for (key in listOf("bar.2", "bar.6", "bar.8", "bar.9")) assertFalse(key, has(words(key)))
        assertTrue(compose.onAllNodes(hasContentDescription(words("phone.back"))).fetchSemanticsNodes().isEmpty())
        now = SavedCall.at("ur", SavedCall.PRICE)
        compose.waitForIdle()
        assertFalse("a proof nobody can play is only read", has(words("L.hear")))
        assertTrue(has("14:32"))
    }

    @Test
    fun `a line that is taken back keeps its place and is not read out`() {
        val lines = listOf(StoredLine(line("them-1", "clear")), StoredLine(line("them-2", "clear", start = 5_000)))
        show(CallNow(live, lines = lines))
        fun places() = compose.onAllNodes(reads("السعر")).fetchSemanticsNodes().map { it.boundsInRoot }
        val before = places()
        assertEquals(2, before.size)
        now = CallNow(live, lines = listOf(lines[0], lines[1].copy(gone = true)))
        compose.waitForIdle()
        assertEquals(before.minBy { it.top }, places().single())
    }

    @Test
    fun `a value that was never said leaves no colour and no crash`() {
        val said = line("them-1", "clear")
        show(CallNow(live, lines = listOf(StoredLine(said.copy(facts = said.facts.map { it.copy(value = JsonNull) })))))
        assertTrue(has("آج قیمت"))
        now = CallNow(null)
        compose.waitForIdle()
        assertNull(now.state)
        assertTrue("before the first message there is still a screen", has(words("L.win")))
    }
}
