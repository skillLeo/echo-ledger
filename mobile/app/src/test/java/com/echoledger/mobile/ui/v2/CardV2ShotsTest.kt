package com.echoledger.mobile.ui.v2

import android.content.res.Resources
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.performClick
import androidx.compose.ui.unit.dp
import com.echoledger.mobile.R
import com.echoledger.mobile.core.AiFeedback
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.ui.v2.assist.AssistCard
import com.echoledger.mobile.ui.v2.assist.AssistMessage
import com.echoledger.mobile.ui.v2.assist.AssistStartUi
import com.echoledger.mobile.ui.v2.assist.CardCall
import com.echoledger.mobile.ui.v2.assist.CardState
import com.echoledger.mobile.ui.v2.assist.EndStatus
import com.echoledger.mobile.ui.v2.assist.LiveMode
import com.echoledger.mobile.ui.v2.assist.ModeReason
import com.echoledger.mobile.ui.v2.assist.SuggestionKind
import com.echoledger.mobile.ui.v2.assist.V2AssistCardV2
import com.echoledger.mobile.ui.v2.assist.V2AssistStartScreen
import com.echoledger.mobile.ui.v2.components.ShareCapture
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.github.takahirom.roborazzi.captureRoboImage
import com.github.takahirom.roborazzi.captureScreenRoboImage
import java.io.File
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * Call Assistant's card v2 on the phone in pictures (docs/design/screens/phone/card-v2), at the S25's size, over a light
 * and a dark app, in English and in Urdu, as the live card draws it (with 👍, 👎 and Report under a finished answer): an
 * answer with its key words tinted and the three chips, its first use, the card waiting for a question, a mono
 * recording's line, an answer being written, the earlier answers open (each question over its latest answer), ⋯'s menu,
 * the report open, a problem's line, the call ended, captions only, the header while a recording runs (its time and who
 * the call is with, or its app); and the start screen Get help on this call opens, light and dark.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w411dp-h891dp-420dpi")
class CardV2ShotsTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/card-v2")
    private var backdrop by mutableStateOf(Color(0xFFF4F4F2))
    private var card by mutableStateOf(CardState())
    private var language by mutableStateOf(EchoLanguage.English)
    private var helpLines by mutableStateOf(false)
    private var round by mutableIntStateOf(0)
    private var call by mutableStateOf<CardCall?>(null)

    /** A question and its answer, in each language: what the other side asked, and the card's words for it. */
    private class Asked(val question: String, val answer: String)

    private val first = mapOf(
        EchoLanguage.English to Asked(
            "Can you hold the rate at 4,200 per carton if we order sixty?",
            "Yes, ⟦4,200⟧ holds for ⟦sixty cartons⟧ if payment stays at 45 days.\nDelivery to the Hyderabad godown by Thursday."
        ),
        EchoLanguage.Urdu to Asked(
            "کیا آپ ساٹھ کارٹن پر 4,200 کا ریٹ رکھ سکتے ہیں؟",
            "جی، ⟦4,200⟧ کا ریٹ ⟦ساٹھ کارٹن⟧ پر برقرار ہے اگر ادائیگی 45 دن میں ہو۔"
        )
    )

    private val second = mapOf(
        EchoLanguage.English to Asked(
            "And when can the first lot reach Hyderabad?",
            "The first ⟦thirty cartons⟧ can reach the godown by ⟦Thursday⟧, the rest on Monday."
        ),
        EchoLanguage.Urdu to Asked(
            "اور پہلی کھیپ حیدرآباد کب تک پہنچ سکتی ہے؟",
            "پہلے ⟦تیس کارٹن⟧ ⟦جمعرات⟧ تک گودام پہنچ سکتے ہیں، باقی پیر کو۔"
        )
    )

    private fun ready(rewrites: List<String> = listOf("shorter", "detailed", "deeper"), mode: LiveMode = LiveMode.Balanced) =
        AssistMessage.Ready("s1", mode, emptyList(), false, null, rewrites = rewrites, keyWords = true)

    private fun asked(turn: String, words: String) = AssistMessage.Turn(turn, other = true, text = words, final = true)

    private fun starts(id: String, turn: String) = AssistMessage.SuggestionStart(
        id,
        turn,
        SuggestionKind.Answer,
        speculative = false,
        replaces = null,
        mode = LiveMode.Balanced,
        draft = false
    )

    private fun answers(id: String, turn: String, words: String) =
        listOf(starts(id, turn), AssistMessage.Token(id, words), AssistMessage.SuggestionEnd(id, EndStatus.Done))

    /** The card after the first question and its answer, then [more]. */
    private fun answered(l: EchoLanguage, vararg more: AssistMessage) = AssistCard.reduce(
        listOf(ready(), asked("t1", first.getValue(l).question)) + answers("g1", "t1", first.getValue(l).answer) + more
    )

    /**
     * [state] in each of [languages] over a light and a dark app, as [name]-<app>-<en|ur>.png. [open] taps something
     * first with the screen's words (⋯, Report, Earlier answers); [screen] takes the whole screen, for a menu (its own
     * window over the card).
     */
    private fun shots(
        name: String,
        languages: List<EchoLanguage> = EchoLanguage.entries,
        firstTime: Boolean = false,
        screen: Boolean = false,
        open: ((Resources) -> Unit)? = null,
        /** The recording under the card, if one runs. */
        recording: (EchoLanguage) -> CardCall? = { null },
        state: (EchoLanguage) -> CardState
    ) {
        helpLines = firstTime
        show {
            key(round) {
                Box(Modifier.fillMaxSize().background(backdrop)) {
                    Box(Modifier.testTag("shot").width(411.dp).padding(12.dp)) {
                        EchoV2Theme(darkTheme = true, language = language) {
                            V2AssistCardV2(
                                card,
                                {},
                                {},
                                {},
                                {},
                                {},
                                onFeedback = { AiFeedback.Outcome.Sent },
                                share = ShareCapture(hidden = true) {},
                                firstUse = helpLines,
                                call = { call }
                            )
                        }
                    }
                }
            }
        }
        for (l in languages) {
            for ((app, colour) in listOf("light-app" to Color(0xFFF4F4F2), "dark-app" to Color(0xFF141416))) {
                language = l
                card = state(l)
                call = recording(l)
                backdrop = colour
                round++
                compose.waitForIdle()
                open?.invoke(V2Testing.resources(l))
                compose.waitForIdle()
                val file = File(out, "$name-$app-${if (l == EchoLanguage.Urdu) "ur" else "en"}.png")
                if (screen) captureScreenRoboImage(file) else compose.onNodeWithTag("shot").captureRoboImage(file)
            }
        }
    }

    private fun tap(words: String) = compose.onAllNodes(hasText(words) and hasClickAction()).onFirst().performClick()

    @Test
    fun answer() = shots("answer") { answered(it) }

    /** The card's first use: each chip's one line under the chips. */
    @Test
    fun firstUse() = shots("first-use", firstTime = true) { answered(it) }

    @Test
    fun waiting() = shots("waiting") { AssistCard.reduce(listOf(ready())) }

    @Test
    fun mono() = shots("mono") { AssistCard.reduce(listOf(ready(rewrites = listOf("shorter")))).copy(autoPaused = true) }

    /** A question asked and its answer on its way: the question, then the card saying it is writing. */
    @Test
    fun writing() = shots("writing") { AssistCard.reduce(listOf(ready(), asked("t1", first.getValue(it).question), starts("g1", "t1"))) }

    /**
     * Three questions, the first answered twice (its Shorter after it): the latest on the card, and Earlier answers (2)
     * open under it, each question over its latest answer, the newest first.
     */
    @Test
    fun earlierAnswers() = shots("earlier", open = { tap(it.getString(R.string.cv2_earlier, 2)) }) {
        val shorter = if (it ==
            EchoLanguage.Urdu
        ) {
            "جی، ⟦4,200⟧ ساٹھ کارٹن پر، 45 دن کی ادائیگی کے ساتھ۔"
        } else {
            "Yes, ⟦4,200⟧ for sixty, at 45 days."
        }
        val third = if (it == EchoLanguage.Urdu) {
            Asked("اور باقی کارٹن؟", "باقی ⟦تیس کارٹن⟧ اگلے ⟦پیر⟧ کو پہنچ جائیں گے۔")
        } else {
            Asked("And the rest of the order?", "The other ⟦thirty cartons⟧ follow on ⟦Monday⟧.")
        }
        answered(
            it,
            *(
                listOf(
                    AssistMessage.SuggestionStart("g1s", "t1", SuggestionKind.Shorter, false, "g1", LiveMode.Balanced, false),
                    AssistMessage.Token("g1s", shorter),
                    AssistMessage.SuggestionEnd("g1s", EndStatus.Done),
                    asked("t2", second.getValue(it).question)
                ) + answers("g2", "t2", second.getValue(it).answer) + asked("t3", third.question) + answers("g3", "t3", third.answer)
                ).toTypedArray()
        )
    }

    /** A recording runs: the header says its time and who the call is with ("● 12:04 · Bilal Traders"). */
    @Test
    fun recording() = shots("recording", recording = {
        CardCall(724_000, who = if (it == EchoLanguage.Urdu) "بلال ٹریڈرز" else "Bilal Traders", source = "whatsapp")
    }) { answered(it) }

    /** No one known: the call's app after the time ("● 1:05 · WhatsApp"). */
    @Test
    fun recordingApp() = shots("recording-app", recording = { CardCall(65_000, source = "whatsapp") }) {
        AssistCard.reduce(listOf(ready()))
    }

    /** ⋯ open on an answer: New answer, Answer style, Explain in, the copies, and the minutes left (the screen's top). */
    @Test
    @Config(qualifiers = "w411dp-h400dp-420dpi")
    fun menu() = shots("menu", screen = true, open = {
        compose.onNodeWithContentDescription(it.getString(R.string.cv2_more)).performClick()
    }) {
        answered(it, AssistMessage.Budget(secondsLeft = 52 * 60L, secondsTotal = 300 * 60L))
    }

    /** Report open under an answer (👍, 👎 and Report are under every finished answer). */
    @Test
    fun report() = shots("report", open = { tap(it.getString(R.string.v2_fb_report)) }) { answered(it) }

    /** The answer didn't come in time: the problem's line in the warning colour, the chips still there. */
    @Test
    fun problem() = shots("problem") {
        AssistCard.reduce(
            listOf(
                ready(),
                asked("t1", first.getValue(it).question),
                starts("g1", "t1"),
                AssistMessage.Error("provider_timeout", "timeout", retry = true, suggestionId = "g1", fatal = false)
            )
        )
    }

    /** The call ended: the card says so, its last answer's 👍, 👎 and Report stay, and the chips go. */
    @Test
    fun ended() = shots("ended") { answered(it, AssistMessage.Ended) }

    /** Captions only on this plan: the card's line says why, and no chips. */
    @Test
    fun captionsOnly() = shots("captions-only") {
        answered(it, AssistMessage.ModeChanged(LiveMode.CaptionsOnly, ModeReason.Plan))
    }

    /** The start screen Get help on this call opens: before a recording, ready to start, and on. */
    @Test
    fun startScreen() {
        var ui by mutableStateOf<AssistStartUi>(AssistStartUi.CanStart())
        var dark by mutableStateOf(false)
        show {
            key(round) {
                EchoV2Theme(darkTheme = dark, language = language) {
                    Box(Modifier.fillMaxSize().testTag("shot")) { V2AssistStartScreen(ui, {}, {}, {}, {}, {}, {}) }
                }
            }
        }
        val states = listOf(
            "needs-recording" to AssistStartUi.NeedsRecording,
            "can-start" to AssistStartUi.CanStart(),
            "on" to AssistStartUi.On(cardAllowed = true)
        )
        for ((name, state) in states) {
            for (l in EchoLanguage.entries) {
                for (d in listOf(false, true)) {
                    ui = state
                    language = l
                    dark = d
                    round++
                    compose.waitForIdle()
                    val file = "start-$name-${if (d) "dark" else "light"}-${if (l == EchoLanguage.Urdu) "ur" else "en"}.png"
                    compose.onNodeWithTag("shot").captureRoboImage(File(out, file))
                }
            }
        }
    }
}
