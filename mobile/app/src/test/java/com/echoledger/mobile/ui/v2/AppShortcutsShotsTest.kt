package com.echoledger.mobile.ui.v2

import androidx.compose.foundation.Image
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.painterResource
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.test.performClick
import androidx.compose.ui.unit.dp
import com.echoledger.mobile.R
import com.echoledger.mobile.share.ShareChoiceBody
import com.echoledger.mobile.shortcuts.AppShortcuts
import com.echoledger.mobile.shortcuts.RecordTileOfferBody
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.EchoSheetContent
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.github.takahirom.roborazzi.captureRoboImage
import java.io.File
import org.junit.Assert.assertEquals
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * UX-24 on the phone in English and Urdu, light and dark: "Add the Record tile?" (once, after the first recording), the
 * Transcribe / Audio only question for audio shared into EchoLedger, and the icon's four shortcuts as a launcher lists
 * them (their icons and short labels). Written to docs/design/screens/phone/ux-24 when recording.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w393dp-h852dp-xhdpi")
class AppShortcutsShotsTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/ux-24")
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

    private fun variantName(d: Boolean, l: EchoLanguage) = "${if (d) "dark" else "light"}-${if (l == EchoLanguage.Urdu) "ur" else "en"}"

    /** [content] at the bottom of the screen, over the page dimmed as behind a sheet. */
    private fun sheet(content: @androidx.compose.runtime.Composable () -> Unit) = show {
        key(round) {
            EchoV2Theme(darkTheme = dark, language = language) {
                Box(Modifier.fillMaxSize().background(EchoV2.colors.bgCanvas)) {
                    Box(Modifier.fillMaxSize().background(androidx.compose.ui.graphics.Color.Black.copy(alpha = 0.32f)))
                    Box(Modifier.align(Alignment.BottomCenter)) { content() }
                }
            }
        }
    }

    private fun shoot(name: String, english: String, urdu: String) {
        variants.forEach { (d, l) ->
            dark = d
            language = l
            round++
            val words = if (l == EchoLanguage.Urdu) urdu else english
            pumpUntil("\"$words\"") { compose.onAllNodesWithText(words, substring = true).fetchSemanticsNodes().isNotEmpty() }
            if (record) compose.onRoot().captureRoboImage(File(out, "$name-${variantName(d, l)}.png").path)
        }
    }

    @Test
    fun theRecordTileOffer() {
        var added = 0
        var later = 0
        sheet {
            EchoSheetContent(stringResource(R.string.v2_tile_offer_title), onClose = {}) {
                RecordTileOfferBody(onAdd = { added++ }, onLater = { later++ })
            }
        }
        shoot("tile-offer", "Add the Record tile?", "ریکارڈ ٹائل شامل کریں؟")
        language = EchoLanguage.English
        round++
        compose.waitForIdle()
        compose.onNodeWithText("Add tile").performClick()
        compose.onNodeWithText("Not now").performClick()
        assertEquals(1 to 1, added to later)
    }

    @Test
    fun theShareQuestion() {
        val chosen = mutableListOf<Boolean>()
        sheet {
            EchoSheetContent(
                androidx.compose.ui.res.pluralStringResource(R.plurals.v2_share_in_title, 1, 1),
                onClose = {}
            ) { ShareChoiceBody(1) { chosen += it } }
        }
        shoot("share-in", "Save this audio", "یہ آڈیو محفوظ کریں")
        language = EchoLanguage.English
        round++
        compose.waitForIdle()
        compose.onNodeWithText("Transcribe").performClick()
        compose.onNodeWithText("Save audio only").performClick()
        assertEquals(listOf(true, false), chosen)
    }

    @Test
    fun theIconsShortcuts() {
        sheet {
            // As a launcher lists them over the app icon: icon and short label, Record first.
            Box(Modifier.fillMaxSize().padding(24.dp), contentAlignment = Alignment.Center) {
                Surface(shape = RoundedCornerShape(20.dp), color = EchoV2.colors.bgSurface, modifier = Modifier.width(240.dp)) {
                    Column(Modifier.padding(vertical = 8.dp)) {
                        AppShortcuts.specs.forEach { spec ->
                            Row(
                                Modifier.fillMaxWidth().padding(horizontal = 16.dp, vertical = 10.dp),
                                verticalAlignment = Alignment.CenterVertically,
                                horizontalArrangement = Arrangement.spacedBy(16.dp)
                            ) {
                                Image(painterResource(spec.icon), contentDescription = null, modifier = Modifier.size(36.dp))
                                Text(stringResource(spec.short), style = EchoV2.type.body, color = EchoV2.colors.textPrimary)
                            }
                        }
                    }
                }
            }
        }
        shoot("shortcuts", "Voice note", "وائس نوٹ")
    }
}
