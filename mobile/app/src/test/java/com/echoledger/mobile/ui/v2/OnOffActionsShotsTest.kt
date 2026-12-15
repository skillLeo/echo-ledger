package com.echoledger.mobile.ui.v2

import android.app.Application
import android.content.res.Configuration
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.test.junit4.createComposeRule
import androidx.compose.ui.test.onAllNodesWithContentDescription
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.performClick
import androidx.compose.ui.unit.Density
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.ui.v2.library.ExportFormat
import com.echoledger.mobile.ui.v2.library.OrganiseChoices
import com.echoledger.mobile.ui.v2.library.RecordingMenuActions
import com.echoledger.mobile.ui.v2.library.RecordingMenuContent
import com.echoledger.mobile.ui.v2.library.SelectionBar
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.github.takahirom.roborazzi.captureScreenRoboImage
import java.io.File
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * PIN-01 on the phone, in English and Urdu, light and dark, at the phone's text size and the largest: a pinned,
 * important and kept recording's ⋮ (Unpin, Not important, Delete with plan, each with the crossed-out icon) and a mixed
 * selection's ⋮ (both sides, each with its own icon). Written to docs/design/screens/phone/pin-01 when recording; the
 * build without PIN-01 writes the before-*.png there, this one the after-*.png.
 */
@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w393dp-h852dp-xhdpi", application = Application::class)
class OnOffActionsShotsTest {
    @get:Rule
    val compose = createComposeRule()

    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/pin-01")
    private val record = System.getProperty("roborazzi.test.record") == "true"
    private val stage =
        if (runCatching { Class.forName("com.echoledger.mobile.ui.v2.library.OnOffActions") }.isSuccess) "after" else "before"

    private var scale by mutableFloatStateOf(1f)
    private var dark by mutableStateOf(false)
    private var language by mutableStateOf(EchoLanguage.English)
    private var round by mutableIntStateOf(0)

    private val variants = listOf(
        Triple(false, EchoLanguage.English, 1f),
        Triple(true, EchoLanguage.English, 1f),
        Triple(false, EchoLanguage.Urdu, 1f),
        Triple(true, EchoLanguage.Urdu, 1f),
        Triple(false, EchoLanguage.English, 2f),
        Triple(false, EchoLanguage.Urdu, 2f)
    )

    private fun variantName(d: Boolean, l: EchoLanguage, s: Float) =
        "${if (d) "dark" else "light"}-${if (l == EchoLanguage.Urdu) "ur" else "en"}${if (s > 1f) "-200" else ""}"

    private val actions = object : RecordingMenuActions {
        override fun rename() = Unit
        override fun move() = Unit
        override fun labels() = Unit
        override fun pin(on: Boolean) = Unit
        override fun keep(on: Boolean) = Unit
        override fun important(on: Boolean) = Unit
        override fun retranscribe() = Unit
        override fun skipSilences(on: Boolean) = Unit
        override fun export(format: ExportFormat) = Unit
        override fun delete() = Unit
    }

    private fun item(on: Boolean, id: String = "01JA") = LibraryItem(
        id = id,
        title = "Call with Acme",
        startedAt = "2026-10-20T10:00:00+00:00",
        updatedAt = "2026-10-20T10:00:00+00:00",
        pinned = on,
        important = on,
        keep = on,
        opened = on
    )

    private fun scaled(content: @Composable () -> Unit) = compose.setContent {
        val base = LocalContext.current
        val config = LocalConfiguration.current
        val context = remember(scale) { base.createConfigurationContext(Configuration(config).apply { fontScale = scale }) }
        CompositionLocalProvider(LocalDensity provides Density(context), LocalConfiguration provides context.resources.configuration) {
            key(round) {
                EchoV2Theme(darkTheme = dark, language = language) {
                    Box(Modifier.fillMaxSize().background(EchoV2.colors.bgCanvas)) { content() }
                }
            }
        }
    }

    private fun each(name: String, step: () -> Unit = {}) {
        variants.forEach { (d, l, s) ->
            dark = d
            language = l
            scale = s
            round++
            compose.waitForIdle()
            step()
            compose.waitForIdle()
            // The whole screen, so the ⋮ menu's own window is in the picture too.
            if (record) captureScreenRoboImage(File(out, "$stage-$name-${variantName(d, l, s)}.png"))
        }
    }

    @Test
    fun aPinnedImportantKeptRecordingsMenu() {
        scaled {
            RecordingMenuContent(
                item(on = true),
                hasAudio = true,
                skipSilence = false,
                canExport = true,
                exporting = false,
                onExporting = {},
                actions = actions,
                onDone = {}
            )
        }
        each("recording-menu")
    }

    @Test
    fun aMixedSelectionsMenu() {
        scaled {
            SelectionBar(
                count = 2,
                allSelected = false,
                oneTitle = null,
                folders = emptyList(),
                labels = emptyList(),
                keepHours = 168,
                onClose = {},
                onSelectAll = {},
                onAction = {},
                choices = OrganiseChoices.of(listOf(item(on = true), item(on = false, id = "01JB")))
            )
        }
        each("selection-menu") {
            val more = if (language == EchoLanguage.Urdu) "مزید" else "More"
            compose.onAllNodesWithContentDescription(more).onFirst().performClick()
        }
    }
}
