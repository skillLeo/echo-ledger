package com.echoledger.mobile.madad.agreed

import android.app.Application
import android.content.Context
import android.graphics.Bitmap
import android.graphics.Color
import android.net.Uri
import androidx.activity.ComponentActivity
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.graphics.asAndroidBitmap
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.performSemanticsAction
import androidx.test.core.app.ApplicationProvider
import com.echoledger.mobile.madad.Agreed
import com.echoledger.mobile.madad.CallActions
import com.echoledger.mobile.madad.CallAround
import com.echoledger.mobile.madad.CallNow
import com.echoledger.mobile.madad.CallScreen
import com.echoledger.mobile.madad.CallTheme
import com.echoledger.mobile.madad.Names
import com.echoledger.mobile.madad.Proof
import com.echoledger.mobile.madad.SavedCall
import com.github.takahirom.roborazzi.captureScreenRoboImage
import java.io.File
import java.util.TimeZone
import kotlinx.coroutines.launch
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/** The green screen with its button in every state, and the card as the client gets it. Pictures are written when recording. */
@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w390dp-h844dp-xhdpi", application = Application::class)
class CardOnScreenTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/agreed")
    private val record = System.getProperty("roborazzi.test.record") == "true"
    private val zone = TimeZone.getDefault()

    private var language by mutableStateOf("ur")
    private var card by mutableStateOf<CardNow?>(null)
    private val taps = ArrayList<String>()

    @Before
    fun clock() = TimeZone.setDefault(TimeZone.getTimeZone("Asia/Karachi"))

    @After
    fun clockBack() = TimeZone.setDefault(zone)

    private fun word(key: String) = SavedCall.words(language).word(key)

    private fun plain(text: String) = text.filterNot { it in '\u2066'..'\u2069' }.replace('\u00A0', ' ')

    private fun reads(text: String) = SemanticsMatcher("reads $text") { node ->
        node.config.getOrNull(SemanticsProperties.Text).orEmpty().any { plain(text) in plain(it.text) }
    }

    private fun has(text: String) = compose.onAllNodes(reads(text)).fetchSemanticsNodes().isNotEmpty()

    private fun canPress(text: String) = compose.onAllNodes(reads(text) and hasClickAction()).fetchSemanticsNodes().isNotEmpty()

    private fun press(text: String) {
        compose.onAllNodes(reads(text) and hasClickAction()).onFirst().performSemanticsAction(SemanticsActions.OnClick)
        compose.waitForIdle()
    }

    private fun screen() = compose.setContent {
        key(language) {
            CallTheme(language, dark = true) {
                val tap = {}
                val send: () -> Unit = { taps += "send" }
                val actions = CallActions(
                    {},
                    back = tap,
                    languages = tap,
                    pause = tap,
                    resume = tap,
                    stop = tap,
                    sendCard = send.takeIf { card?.canGo == true },
                    card = card
                )
                CallScreen(SavedCall.at(language, SavedCall.AGREED), CallAround(hidden = true, "Madad", { SavedCall.AGREED }), actions)
            }
        }
    }

    private fun stands(name: String, now: CardNow?) {
        card = now
        compose.waitForIdle()
        if (record && now != null) captureScreenRoboImage(File(out, "screen-$name-$language.png"))
    }

    @Test
    fun `the button says that it waits, can be pressed, and says when it did not work`() {
        screen()
        for (reads in listOf("ur", "ar", "en")) {
            language = reads
            stands("saving", CardNow(canGo = false, note = CardNote.SAVING))
            assertTrue(has(word("agreed.savedFirst")))
            assertFalse(has(word("phone.sendCard")) || canPress(word("agreed.savedFirst")))
            stands("ready", CardNow(canGo = true))
            assertTrue(canPress(word("phone.sendCard")) && !has(word("agreed.savedFirst")) && !has(word("agreed.failed")))
            stands("busy", CardNow(canGo = true, busy = true))
            assertTrue(has(word("phone.sendCard")) && !canPress(word("phone.sendCard")))
            stands("failed", CardNow(canGo = true, note = CardNote.FAILED))
            assertTrue(has(word("agreed.failed")) && canPress(word("phone.sendCard")))
            stands("none", null)
            assertFalse(has(word("phone.sendCard")) || has(word("agreed.savedFirst")))
        }
    }

    @Test
    fun `what a client wrote is shown as it was typed, and nobody is named for it`() {
        screen()
        val typed = "We said <b>40%</b> & *not* 50%\nhttps://x.test/?a=1&amp;b"
        for (reads in listOf("ur", "ar", "en")) {
            language = reads
            stands("different", CardNow(true, news = PageNews(PageNews.Kind.DIFFERENT, 2, "2026-12-25T10:20:00+00:00", typed)))
            assertTrue(has(typed) && has(word("agreed.pageDifferent")) && has(word("agreed.pageWrote")))
            assertTrue("on this phone's clock", has("3:20"))
            assertFalse("no address in it can be opened", canPress(typed))
            stands("yes", CardNow(true, news = PageNews(PageNews.Kind.YES, 2, "2026-12-25T10:20:00+00:00")))
            assertTrue(has(word("agreed.pageYes")))
        }
        val turned = PageNews(PageNews.Kind.DIFFERENT, 2, null, "\u202E05 is right")
        stands("different", CardNow(true, news = turned))
        assertTrue("without the sign that turns a price round", has("05 is right"))
        assertFalse(compose.onAllNodes(reads("05 is right")).fetchSemanticsNodes().any { "\u202E" in "${it.config}" })
    }

    private class Asked : CardServer {
        var looks = 0

        override suspend fun saved() = SavedAgreement("A", "2026-12-22T08:09:32Z").also { looks++ }

        override suspend fun page(agreement: String) = AgreementPage()

        override suspend fun address(agreement: String, press: String) = AgreementAddress("https://transcript.example/m/a/1")
    }

    @Test
    fun `the call on the screen gives its deal, and the server is asked only while the green card is open`() {
        val server = Asked()
        val went = ArrayList<String>()
        val door = object : CardDoor {
            override suspend fun picture(card: AgreementCard): Uri? = null

            override fun open(picture: Uri?, text: String) = went.add(text)
        }
        val sender = CardSender(server, door, SavedCall.words("en").texts) { 0L }
        val green = SavedCall.at("ar", SavedCall.AGREED)
        var now by mutableStateOf(green.copy(card = null))
        var there by mutableStateOf(true)
        compose.setContent {
            if (there) {
                CallTheme("ar", dark = true) {
                    val card = cardOnScreen(sender, now, "ar")
                    val scope = rememberCoroutineScope()
                    val send: () -> Unit = { scope.launch { sender.send() } }
                    val actions = CallActions({}, sendCard = send.takeIf { card?.canGo == true }, card = card)
                    CallScreen(now, CallAround(hidden = true, "Madad", { 0L }), actions)
                }
            }
        }
        language = "ar"
        compose.waitForIdle()
        assertEquals("no green card, no question", 0, server.looks)
        now = green
        compose.waitForIdle()
        press(word("phone.sendCard"))
        assertTrue(went.single(), went.single().startsWith("Hi James."))
        now = green.copy(agreed = Agreed("draft", items = green.agreed.items))
        compose.waitForIdle()
        assertEquals("nothing is agreed any more", null, sender.state.value)
        now = green
        there = false
        compose.waitForIdle()
        assertEquals("the screen is gone", null, sender.state.value)
    }

    private fun picture(name: String, call: CallNow, mine: String, theirs: String, change: (Agreed) -> Agreed = { it }): Bitmap {
        val card = cardOf(DealNow(change(call.agreed), mine, theirs, "James"), SavedCall.words("en").texts)!!
        val drawn = drawCard(ApplicationProvider.getApplicationContext<Context>(), card).asAndroidBitmap()
        if (record) File(out.apply { mkdirs() }, "card-$name.png").outputStream().use { drawn.compress(Bitmap.CompressFormat.PNG, 100, it) }
        return drawn
    }

    /** How much is drawn on the card's ground between these two columns, away from its round corners. */
    private fun Bitmap.drawnIn(from: Int, to: Int): Int {
        val ground = getPixel(width / 2, 24)
        return (from until to).sumOf { x -> (40 until height - 40 step 3).count { y -> getPixel(x, y) != ground } }
    }

    @Test
    fun `the client's card in both languages is light, sharp and keeps its texts inside`() {
        val call = SavedCall.at("ar", SavedCall.AGREED)
        val long = "The new website for all three shops together with the blog, the newsletter and ${"W".repeat(60)}"
        val cards = listOf(
            picture("en-ar", call, "ar", "en"),
            picture("en-ur", call, "ur", "en"),
            picture("ar-ur", call, "ur", "ar"),
            picture("ur", call, "ur", "ur"),
            picture("en", call, "en", "en"),
            picture("sender-heard", call, "ar", "en") { agreed ->
                agreed.copy(items = agreed.items.map { it.copy(deal = it.deal!!.copy(proof = listOf(Proof("user", saidBy = "them")))) })
            },
            picture("long", call, "ar", "en") { agreed ->
                agreed.copy(items = agreed.items.map { it.copy(topic = it.topic.copy(names = Names(long, it.topic.names.ar, long))) })
            }
        )
        for (one in cards) {
            assertEquals("light, whatever this phone has on", Color.WHITE, one.getPixel(0, 0))
            // Between the line around it and the first letters only the ground is seen, on both sides.
            assertEquals(0, one.drawnIn(30, 60) + one.drawnIn(one.width - 60, one.width - 30))
        }
        assertEquals("two halves", listOf(1_312, 1_312, 1_312, 896, 896), cards.take(5).map { it.width })
        assertTrue("long words take more lines", cards.last().height > cards.first().height)
    }
}
