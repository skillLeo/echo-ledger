package com.echoledger.mobile.madad

import android.content.res.Configuration
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.unit.Density
import com.github.takahirom.roborazzi.captureScreenRoboImage
import java.io.File

/** The call screen at one moment, as a picture of it is asked for: whose language, dark or light, how large the letters. */
internal class PhoneLook(
    val name: String,
    val language: String,
    val call: CallNow,
    val around: CallAround,
    val dark: Boolean = true,
    val scale: Float = 1f,
    val picker: CallPicker? = null
) {
    override fun toString() = "$name, $language, ${percent()} %"

    /** Drawn when recording only, by the name the page of all looks sorts it by. */
    fun keep() {
        if (System.getProperty("roborazzi.test.record") != "true") return
        val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/every-look")
        val size = if (scale > 1f) "360-${percent()}" else "360"
        captureScreenRoboImage(File(out, "phoneCall_${name}_${size}_${if (dark) "dark" else "light"}_$language.png"))
    }

    private fun percent() = (scale * 100).toInt()
}

@Composable
internal fun Drawn(look: PhoneLook) {
    val config = Configuration(LocalConfiguration.current).apply { fontScale = look.scale }
    val density = Density(LocalContext.current.createConfigurationContext(config))
    CompositionLocalProvider(LocalDensity provides density, LocalConfiguration provides config) {
        CallTheme(look.language, look.dark) { CallScreen(look.call, look.around, EVERYTHING, picker = look.picker) }
    }
}

private val NOTHING = {}
private val EVERYTHING = CallActions({}, NOTHING, NOTHING, NOTHING, NOTHING, NOTHING, NOTHING, NOTHING, NOTHING, hear = {})
