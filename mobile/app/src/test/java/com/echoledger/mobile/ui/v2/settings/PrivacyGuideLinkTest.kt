package com.echoledger.mobile.ui.v2.settings

import java.io.File
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Privacy & data's Learn more opens a section of the user guide by its id on the server: the heading's slug without its
 * number (web/app/Services/Help/Guides.php). The section is there, and it is the phone's.
 */
class PrivacyGuideLinkTest {
    private fun slug(title: String): String = title.replace(Regex("""^\d+[a-z]?\.\s+"""), "").lowercase()
        .replace(Regex("[^a-z0-9]+"), "-").trim('-')

    @Test
    fun learnMoreOpensTheGuidesSectionOnScreenSharePrivacyOnThePhone() {
        val guide = File("../../docs/USER_GUIDE.md").readText()
        val sections = Regex("""(?m)^## (.+)$""").findAll(guide).associate { slug(it.groupValues[1]) to it.range.last }
        val at = sections[HELP_PRIVACY_GUIDE]
        assertTrue("no section $HELP_PRIVACY_GUIDE in ${sections.keys}", at != null)
        val body = guide.substring(at!!).substringAfter('\n').substringBefore("\n## ")
        for (words in listOf("Privacy & data", "Keep EchoLedger private in screen shares during calls", "Android 14 and older")) {
            assertTrue("the section says \"$words\"", body.contains(words))
        }
    }
}
