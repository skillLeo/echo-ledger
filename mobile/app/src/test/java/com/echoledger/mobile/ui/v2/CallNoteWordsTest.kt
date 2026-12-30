package com.echoledger.mobile.ui.v2

import android.app.Application
import com.echoledger.mobile.ui.NoteChange
import com.echoledger.mobile.ui.v2.library.noteHeadingWord
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import java.io.File
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/**
 * The app's own words in the call notes: what a call did to something agreed before, and the headings, which the server
 * always sends in English. In Urdu they are the computer's and the website's.
 */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34], application = Application::class)
class CallNoteWordsTest {
    private val en = V2Testing.resources(EchoLanguage.English)
    private val ur = V2Testing.resources(EchoLanguage.Urdu)

    private fun urduList(path: String): Map<String, String> =
        Json.parseToJsonElement(File(path).readText()).jsonObject.mapValues { it.value.jsonPrimitive.content }

    @Test
    fun theServersKindDecidesTheWord() {
        assertEquals(NoteChange.Added, NoteChange.of("add"))
        assertEquals(NoteChange.Removed, NoteChange.of("remove"))
        assertEquals(NoteChange.Changed, NoteChange.of("modify"))
        // A kind that only a newer server knows: still a change, never a line that reads as if nothing had happened to it.
        assertEquals(NoteChange.Changed, NoteChange.of("replace"))
        // No kind (every line that is not under Changes): no word.
        assertNull(NoteChange.of(null))
        assertNull(NoteChange.of(""))
    }

    @Test
    fun theThreeWordsAreTheSameUrduAsOnTheComputer() {
        val computer = urduList("../../desktop/src/i18n/ur.json")
        for ((change, english, key) in listOf(
            Triple(NoteChange.Added, "Added", "notes_context.change_add"),
            Triple(NoteChange.Removed, "Removed", "notes_context.change_remove"),
            Triple(NoteChange.Changed, "Changed", "notes_context.change_modify")
        )) {
            assertEquals(english, en.getString(change.word))
            assertEquals(english, computer.getValue(key), ur.getString(change.word))
        }
    }

    @Test
    fun everyHeadingOfTheServerHasItsWordInTheApp() {
        val server = File("../../web/app/Models/CallNote.php").readText().substringAfter("const SECTIONS = [").substringBefore("];")
        val headings = Regex("""=> '([^']+)'""").findAll(server).map { it.groupValues[1] }.toList()
        assertEquals("the server's headings: $headings", 7, headings.size)
        val elsewhere = listOf("../../desktop/src/i18n/ur.json", "../../web/lang/ur.json").map(::urduList)
        for (heading in headings) {
            val word = noteHeadingWord(heading)
            assertNotNull(heading, word)
            assertEquals(heading, en.getString(word!!))
            assertEquals(heading, elsewhere.map { it.getValue(heading) }.distinct(), listOf(ur.getString(word)))
        }
        // One that only a newer server knows has none: it is shown as it was sent.
        assertNull(noteHeadingWord("A heading nobody knows yet"))
    }
}
