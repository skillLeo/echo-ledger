package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.performScrollTo
import com.echoledger.mobile.R
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.NamedRef
import com.echoledger.mobile.data.TranscriptSummary
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.library.PhoneAction
import com.echoledger.mobile.ui.v2.library.RowMenuSheet
import com.echoledger.mobile.ui.v2.library.RowPage
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.github.takahirom.roborazzi.captureScreenRoboImage
import java.io.File
import org.junit.Assert.assertEquals
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * AIX-01 on the phone, drawn: a recording's Export sheet scrolled to "For AI, with screens" and its two files (ZIP and
 * PDF), light and dark, English and Urdu, on the narrowest phone (360 dp). Written to docs/design/screens/phone/aix-01
 * when recording, otherwise only drawn.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w360dp-h780dp-xhdpi")
class AiExportShotsTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/aix-01")
    private val record = System.getProperty("roborazzi.test.record") == "true"

    private var dark by mutableStateOf(false)
    private var language by mutableStateOf(EchoLanguage.English)
    private var round by mutableIntStateOf(0)

    private val item = LibraryItem(
        id = ServerFixtures.SESSION_ID,
        sourceDevice = "desktop",
        sourceApp = "zoom",
        title = "Acme invoice review",
        client = NamedRef("01JCLIENT0000000000000000A", "Acme Holdings"),
        startedAt = "2026-12-08T10:00:00+00:00",
        durationMs = 3_725_000,
        status = "completed",
        transcript = TranscriptSummary(finalStatus = "completed", finalTranscriptId = ServerFixtures.TRANSCRIPT_ID, finalLanguage = "ur"),
        updatedAt = "2026-12-08T11:05:00+00:00"
    )

    @Test
    fun theExportSheetForAi() {
        show {
            key(round) {
                EchoV2Theme(darkTheme = dark, language = language) {
                    Box(Modifier.fillMaxSize().background(EchoV2.colors.bgCanvas)) {
                        RowMenuSheet(
                            item,
                            "Acme invoice review",
                            folders = emptyList(),
                            labels = emptyList(),
                            canTranscribe = false,
                            onOpen = {},
                            onAction = {},
                            onDismiss = {},
                            startPage = RowPage.Export
                        )
                    }
                }
            }
        }
        val drawn = mutableListOf<String>()
        val variants = listOf(
            false to EchoLanguage.English,
            true to EchoLanguage.English,
            false to EchoLanguage.Urdu,
            true to EchoLanguage.Urdu
        )
        for ((d, l) in variants) {
            dark = d
            language = l
            round++
            compose.waitForIdle()
            val r = V2Testing.resources(l)
            val pdf = hasText(r.getString(R.string.v2_rec_export_ai_pdf)) and hasClickAction()
            pumpUntil("the For AI group", 10_000) { compose.onAllNodes(pdf).fetchSemanticsNodes().isNotEmpty() }
            runCatching { compose.onAllNodes(pdf).onFirst().performScrollTo() }
            compose.waitForIdle()
            val group = hasTestTag("action:recording.exportForAi") and hasText(r.getString(PhoneAction.ExportForAi.label))
            compose.onNode(group).assertExists()
            val variant = "${if (d) "dark" else "light"}-${if (l == EchoLanguage.Urdu) "ur" else "en"}"
            if (record) captureScreenRoboImage(File(out, "export-sheet-$variant.png").path)
            drawn += variant
        }
        assertEquals(listOf("light-en", "dark-en", "light-ur", "dark-ur"), drawn)
    }
}
