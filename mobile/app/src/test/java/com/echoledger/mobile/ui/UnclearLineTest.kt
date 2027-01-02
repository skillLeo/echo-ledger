package com.echoledger.mobile.ui

import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.junit4.createComposeRule
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.test.core.app.ApplicationProvider
import com.echoledger.mobile.data.SegmentDto
import com.echoledger.mobile.data.WordDto
import com.echoledger.mobile.testsupport.EndsTheApp
import com.echoledger.mobile.ui.v2.library.LineUi
import com.echoledger.mobile.ui.v2.library.TranscriptRow
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** What stays unclear in a saved recording, and "Listen again": one line, slower, with the same voice. All words are invented. */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class UnclearLineTest {
    @get:Rule(order = Int.MIN_VALUE)
    val endsTheApp = EndsTheApp()

    @get:Rule
    val compose = createComposeRule()

    private fun line(text: String, sure: Double = 0.9, uncertain: Boolean = false) =
        SegmentDto(2, "Client", 1_000, 4_000, text, listOf(WordDto(text, 1_000, 4_000, sure)), uncertain = uncertain)

    private fun player(use: RecordingPlayerState.() -> Unit) {
        val player = RecordingPlayerState(ApplicationProvider.getApplicationContext())
        player.changeSpeed(1.5f)
        player.use()
        player.release()
    }

    @Test
    fun `it plays the line slower with the same voice, stops at its end and gives the speed back`() = player {
        listenAgain(1_000, 4_000)
        assertEquals(listOf(0.8f, 1f), listOf(pace, voice))
        assertEquals("the speed our user chose stays chosen", 1.5f, speed)
        assertEquals(1_000L, positionMs)
        heardTo(3_900)
        assertTrue(goesOn)
        heardTo(4_050)
        assertFalse(goesOn)
        assertEquals(1.5f, pace)
        // Played on from there, it does not stop again.
        toggle()
        heardTo(4_300)
        assertTrue(goesOn)
    }

    @Test
    fun `what is played after it is neither slow nor stopped`() {
        for (next in listOf<RecordingPlayerState.() -> Unit>({ seekTo(9_000) }, { jump(8_000) }, { changeSpeed(1.5f) })) {
            player {
                listenAgain(1_000, 4_000)
                next()
                assertEquals(1.5f, pace)
                heardTo(9_500)
                assertTrue(goesOn)
            }
        }
    }

    @Test
    fun `a second press starts the line anew, and a line without a length gets a moment`() = player {
        listenAgain(1_000, 4_000)
        heardTo(2_000)
        listenAgain(1_000, 1_000)
        assertEquals(1_000L, positionMs)
        assertEquals(0.8f, pace)
        heardTo(1_900)
        assertTrue(goesOn)
        heardTo(2_000)
        assertFalse(goesOn)
    }

    @Test
    fun `the words of a view stand without their brackets, and are found again`() {
        val (text, words) = unsureParts("Send the [?proforma] to [?Omer]")
        assertEquals("Send the proforma to Omer", text)
        assertEquals(listOf("proforma", "Omer"), words.map { text.substring(it) })
        assertEquals("Good" to emptyList<IntRange>(), unsureParts("Good"))
    }

    @Test
    fun `only a line with something unclear on it is offered again, and only a whole line says so`() {
        var heard = 0
        val lines = listOf(
            line("proforma", 0.4) to null,
            line("forty", uncertain = true) to null,
            line("Good") to null,
            // The view's own words are sure.
            line("Yes", 0.4) to "Yes"
        )
        compose.setContent {
            EchoLedgerTheme("light") {
                Column {
                    for ((line, view) in lines) TranscriptLine(line, -1, true, override = view, onAgain = { heard++ }) { }
                }
            }
        }
        compose.onAllNodesWithText("Listen again").assertCountEquals(2)
        compose.onNodeWithText("Not heard clearly").assertExists()
        val finger = 48 * compose.density.density - 1
        for (node in compose.onAllNodesWithText("Listen again").fetchSemanticsNodes()) {
            assertTrue("${node.size}", node.size.width >= finger && node.size.height >= finger)
        }
        compose.onAllNodesWithText("Listen again")[0].performClick()
        compose.runOnIdle { assertEquals(1, heard) }
    }

    @Test
    fun `the new page offers the same, and nothing while it cannot play`() {
        var plays by mutableStateOf(true)
        val heard = mutableListOf<String>()
        val lines = listOf(
            line("proforma", 0.4) to null,
            line("forty", uncertain = true) to null,
            line("Good") to null,
            line("Yes") to "[?Yes] sir"
        )
        compose.setContent {
            EchoV2Theme(darkTheme = false, language = EchoLanguage.English) {
                CompositionLocalProvider(LocalListenAgain provides { heard += it.text }) {
                    // As in the list of the page: a line has all the height it wants.
                    Column(Modifier.verticalScroll(rememberScrollState())) {
                        lines.forEachIndexed { i, (line, view) ->
                            val row = LineUi(i, line, "Sana", true, view, keptOriginal = false, active = false, found = false, spoken = -1)
                            TranscriptRow(row, canPlay = plays, onPlay = { }, onActions = { })
                        }
                    }
                }
            }
        }
        compose.onAllNodesWithText("Listen again").assertCountEquals(3)
        compose.onAllNodesWithText("Not heard clearly").assertCountEquals(1)
        compose.onNodeWithText("Yes sir", substring = true).assertExists()
        val finger = 48 * compose.density.density - 1
        for (node in compose.onAllNodesWithText("Listen again").fetchSemanticsNodes()) {
            assertTrue("${node.size}", node.size.width >= finger && node.size.height >= finger)
        }
        compose.onAllNodesWithText("Listen again")[1].performClick()
        compose.runOnIdle { assertEquals(listOf("forty"), heard) }
        plays = false
        compose.onAllNodesWithText("Listen again").assertCountEquals(0)
        compose.onAllNodesWithText("Not heard clearly").assertCountEquals(1)
    }
}
