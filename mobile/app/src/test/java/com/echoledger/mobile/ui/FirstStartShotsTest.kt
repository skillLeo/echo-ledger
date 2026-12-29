package com.echoledger.mobile.ui

import android.content.res.Configuration
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.width
import androidx.compose.material3.MaterialTheme
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.dp
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.pumpUntil
import com.github.takahirom.roborazzi.captureRoboImage
import java.io.File
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * The first start before signing in, as a phone in English, Urdu and Arabic shows it: the welcome, the permissions (and
 * what works on the phone, further down) and the sign-in; light, dark, narrow (320 dp) and with the largest letters.
 * Written to docs/design/screens/phone/first-start when recording.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
class FirstStartShotsTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/first-start")
    private val record = System.getProperty("roborazzi.test.record") == "true"

    private data class Look(val name: String, val dark: Boolean, val width: Int, val letters: Float)

    private val looks = listOf(
        Look("393-light", false, 393, 1f),
        Look("393-dark", true, 393, 1f),
        Look("320-light", false, 320, 1f),
        Look("360-200-light", false, 360, 2f)
    )

    private var look by mutableStateOf(looks.first())

    private fun press(vararg words: String) {
        val node = compose.onAllNodes(words.map { hasText(it) }.reduce { a, b -> a or b } and hasClickAction()).onFirst()
        node.performClick()
        compose.waitForIdle()
    }

    private fun picture(step: String, language: String) {
        if (record) compose.onNodeWithTag("shot").captureRoboImage(File(out, "$step-$language-${look.name}.png"))
    }

    private fun steps(language: String) {
        compose.setContent {
            val density = LocalDensity.current
            val config = Configuration(LocalConfiguration.current).apply { fontScale = look.letters }
            CompositionLocalProvider(
                LocalDensity provides Density(density.density, look.letters),
                LocalConfiguration provides config
            ) {
                EchoLedgerTheme(themeMode = if (look.dark) "dark" else "light") {
                    key(look) {
                        val page = Modifier.width(look.width.dp).fillMaxHeight().background(MaterialTheme.colorScheme.background)
                        Box(page.testTag("shot")) { OnboardingScreen(vm) }
                    }
                }
            }
        }
        looks.forEach { next ->
            val mode = if (next.dark) "dark" else "light"
            vm.updateSettings { it.copy(themeMode = mode) }
            pumpUntil("the $mode theme") { vm.settings.value.themeMode == mode }
            look = next
            compose.waitForIdle()
            picture("1-welcome", language)
            press("Get started", "شروع کریں")
            picture("2-permissions", language)
            val works = hasText("What works on this phone") or hasText("اس فون پر کیا کیا چلتا ہے")
            compose.onAllNodes(works).onFirst().performScrollTo()
            compose.waitForIdle()
            picture("2-what-works", language)
            press("Continue", "جاری رکھیں")
            picture("3-sign-in", language)
        }
    }

    @Test
    @Config(qualifiers = "w393dp-h852dp-xhdpi")
    fun inEnglish() = steps("en")

    @Test
    @Config(qualifiers = "ur-ldrtl-w393dp-h852dp-xhdpi")
    fun inUrdu() = steps("ur")

    @Test
    @Config(qualifiers = "ar-ldrtl-w393dp-h852dp-xhdpi")
    fun inArabic() = steps("ar")
}
