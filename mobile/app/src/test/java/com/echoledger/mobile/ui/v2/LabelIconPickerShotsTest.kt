package com.echoledger.mobile.ui.v2

import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performTextInput
import com.echoledger.mobile.data.ListDto
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.EchoLabelEditorSheet
import com.echoledger.mobile.ui.v2.library.labelEditorWords
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.github.takahirom.roborazzi.captureScreenRoboImage
import java.io.File
import org.junit.Assert.assertEquals
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * The label editor's icon picker (labels_v2) on the narrowest phone (360 dp), light and dark, English and Urdu: Edit
 * label with Urgent's flame chosen among the shared list's groups (editor-*.png), then a search's matches ("phone", and
 * Urdu's "کال"; search-*.png). Written to docs/design/screens/phone/label-icons when recording, otherwise only drawn.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w360dp-h780dp-xhdpi")
class LabelIconPickerShotsTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/label-icons")
    private val record = System.getProperty("roborazzi.test.record") == "true"

    private var dark by mutableStateOf(false)
    private var language by mutableStateOf(EchoLanguage.English)
    private var round by mutableIntStateOf(0)

    private val variants = listOf(
        false to EchoLanguage.English,
        true to EchoLanguage.English,
        false to EchoLanguage.Urdu,
        true to EchoLanguage.Urdu
    )

    private fun shown(tag: String) = compose.onAllNodes(hasTestTag(tag)).fetchSemanticsNodes().isNotEmpty()

    @Test
    fun theEditorsIconPickerAndASearch() {
        show {
            key(round) {
                EchoV2Theme(darkTheme = dark, language = language) {
                    EchoLabelEditorSheet(
                        initial = ListDto("urgent", "Urgent", color = "#e15f56", icon = "flame"),
                        existing = listOf("Urgent"),
                        usedColours = listOf("#e15f56"),
                        words = labelEditorWords(editing = true),
                        onDismiss = {},
                        onSave = { _, _, _ -> }
                    )
                }
            }
        }
        val drawn = mutableListOf<String>()
        for ((d, l) in variants) {
            dark = d
            language = l
            round++
            compose.waitForIdle()
            pumpUntil("the picker") { shown("label-icon-flame") }
            // The sheet scrolled down to the whole grid, the search above it.
            compose.onNode(hasTestTag("label-icons")).performScrollTo()
            compose.waitForIdle()
            val variant = "${if (d) "dark" else "light"}-${if (l == EchoLanguage.Urdu) "ur" else "en"}"
            if (record) captureScreenRoboImage(File(out, "editor-$variant.png").path)
            compose.onNode(hasTestTag("label-icons-search")).performTextInput(if (l == EchoLanguage.Urdu) "کال" else "phone")
            pumpUntil("the matches") { shown("label-icon-phone-call") && !shown("label-icon-flame") }
            compose.waitForIdle()
            if (record) captureScreenRoboImage(File(out, "search-$variant.png").path)
            drawn += variant
        }
        assertEquals(listOf("light-en", "dark-en", "light-ur", "dark-ur"), drawn)
    }
}
