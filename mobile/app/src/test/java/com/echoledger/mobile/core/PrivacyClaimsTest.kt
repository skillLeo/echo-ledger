package com.echoledger.mobile.core

import java.io.File
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * The phone never promises more privacy than it gives: a private window is hidden in a screen share, but people in the
 * room, a camera or another app can still see the screen. So no sentence says that only the person sees something, or
 * that it is invisible, in any language: a Private window's line says "hidden from screen shares", as on the desktop.
 */
class PrivacyClaimsTest {
    private val forbidden = listOf(
        Regex("""only\s+you\s+(can\s+)?see""", RegexOption.IGNORE_CASE),
        Regex("""invisible""", RegexOption.IGNORE_CASE),
        // Urdu: "only you see" / "only you can see", with up to two words between ("صرف آپ اسے دیکھ سکتے ہیں").
        Regex("""صرف\s+آپ\s+(?:\S+\s+){0,2}دیکھ"""),
        Regex("""صرف\s+آپ\s+کو\s+نظر""")
    )

    private fun strings(): Map<String, String> = File("src/main/res").listFiles { f -> f.name.startsWith("values") }.orEmpty()
        .flatMap { dir -> dir.listFiles { f -> f.extension == "xml" }.orEmpty().toList() }
        .flatMap { file ->
            Regex("""<string name="([^"]+)"[^>]*>(.*?)</string>""", RegexOption.DOT_MATCHES_ALL).findAll(file.readText())
                .map { "${file.parentFile.name}/${it.groupValues[1]}" to it.groupValues[2] }.toList()
        }.toMap()

    @Test
    fun noPhoneStringClaimsOnlyThePersonSeesItOrThatItIsInvisible() {
        val all = strings()
        assertTrue("the phone's strings were found", all.size > 500)
        val claims = all.filter { (_, text) -> forbidden.any { it.containsMatchIn(text) } }.keys
        assertEquals(emptySet<String>(), claims)
    }

    /** A Private window's line says what it does, the same words as the desktop's: hidden from screen shares. */
    @Test
    fun aPrivateWindowsLineSaysHiddenFromScreenShares() {
        val all = strings()
        assertEquals("Private · hidden from screen shares", all["values/share_private_line"])
        assertEquals("نجی · اسکرین شیئرز سے چھپا ہوا", all["values-ur/share_private_line"])
    }

    /** As on the desktop, the v2 screens' code says neither, comments included, so the words never come back by copy. */
    @Test
    fun noV2SourceSaysOnlyYouCanSeeOrInvisible() {
        val sources = File("src/main/java/com/echoledger/mobile/ui/v2").walkTopDown().filter { it.extension == "kt" }.toList()
        assertTrue("the v2 sources were found", sources.size > 50)
        val found = sources.flatMap { file ->
            file.readLines().mapIndexedNotNull { i, line ->
                "${file.name}:${i + 1}".takeIf { forbidden.any { it.containsMatchIn(line) } }
            }
        }
        assertEquals(emptyList<String>(), found)
    }

    @Test
    fun theRuleCatchesTheOldSentence() {
        val old = "Suggestions appear on a card over your call while the other person talks. Only you see it, and it is hidden."
        assertTrue(forbidden.any { it.containsMatchIn(old) })
        assertTrue(forbidden.any { it.containsMatchIn("یہ صرف آپ دیکھتے ہیں") })
        assertTrue("a word between", forbidden.any { it.containsMatchIn("صرف آپ اسے دیکھ سکتے ہیں") })
        assertTrue(forbidden.any { it.containsMatchIn("Only you can see the card") })
    }

    @Test
    fun theLiveAssistStartSaysPrivateCardHiddenInAScreenShare() {
        val all = strings()
        assertEquals(
            "Suggestions appear on a private card over your call while the other person talks, hidden when you share your screen.",
            all["values/v2_assist_start_intro"]
        )
    }
}
