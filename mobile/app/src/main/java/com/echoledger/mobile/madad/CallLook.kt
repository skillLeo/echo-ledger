package com.echoledger.mobile.madad

import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.Immutable
import androidx.compose.runtime.ReadOnlyComposable
import androidx.compose.runtime.remember
import androidx.compose.runtime.staticCompositionLocalOf
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.font.FontFamily
import androidx.compose.ui.text.intl.LocaleList
import androidx.compose.ui.text.style.LineHeightStyle
import androidx.compose.ui.text.style.TextDirection
import androidx.compose.ui.unit.LayoutDirection
import androidx.compose.ui.unit.em
import com.echoledger.mobile.ui.design.ArabicNaskh
import com.echoledger.mobile.ui.design.Inter
import com.echoledger.mobile.ui.design.UrduNastaliq
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2Colors
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/*
 * How the call screens look: the app's colours with the few that only a call has, and the letters of each language. All
 * from the tokens (tokens/component/phone.json and call.json).
 */

/** The colours of a call screen: the app's own, and those of the two voices and the marks. */
@Immutable
internal class CallColors(
    val app: EchoV2Colors,
    val panel: Color,
    val me: Color,
    val them: Color,
    val warnLine: Color,
    val agreedLine: Color,
    val doubtLine: Color,
    val changed: Color
) {
    companion object {
        val Light = EchoTokens.Light.run {
            CallColors(EchoV2Colors.Light, bgPanel, speakerMe, speakerThem, callLineWarn, callLineAgreed, callLineDoubt, callWordChanged)
        }
        val Dark = EchoTokens.Dark.run {
            CallColors(EchoV2Colors.Dark, bgPanel, speakerMe, speakerThem, callLineWarn, callLineAgreed, callLineDoubt, callWordChanged)
        }
    }
}

/** The language of the call screens with its words. It can be Arabic, which the app's own menus are not. */
@Immutable
internal class CallLanguage(val code: String, val texts: CallTexts) {
    fun word(key: String, vararg fill: Pair<String, String>): String = texts.words.of(key, code, *fill)

    fun value(value: CallValue): String? = texts.values.of(value, code)

    fun day(date: String): String? = texts.values.day(date, code)
}

internal val LocalCallColors = staticCompositionLocalOf { CallColors.Dark }
internal val LocalCallLanguage = staticCompositionLocalOf<CallLanguage> { error("A call screen stands in a CallTheme") }

/** The short way to both, for the parts of a call screen. */
internal object CallLook {
    val colors: CallColors
        @Composable @ReadOnlyComposable
        get() = LocalCallColors.current

    val words: CallLanguage
        @Composable @ReadOnlyComposable
        get() = LocalCallLanguage.current
}

/** Around every call screen: its colours, and its language with the direction it is read in. */
@Composable
internal fun CallTheme(language: String, dark: Boolean, content: @Composable () -> Unit) {
    val context = LocalContext.current.applicationContext
    val words = remember(language, context) { CallLanguage(language, CallTexts.of(context)) }
    EchoV2Theme(darkTheme = dark, language = if (language == "ur") EchoLanguage.Urdu else EchoLanguage.English) {
        CompositionLocalProvider(
            LocalCallColors provides if (dark) CallColors.Dark else CallColors.Light,
            LocalCallLanguage provides words,
            LocalLayoutDirection provides if (Letters.of(language).rtl) LayoutDirection.Rtl else LayoutDirection.Ltr,
            content = content
        )
    }
}

/**
 * The letters a language is drawn in. They follow the language, never a guess from the text; "ur-Latn" is Latin. Urdu has
 * two: Nastaliq for what is said and what it means, and the plain Arabic letters for the screen's own words ([plain]).
 */
internal enum class Letters(val rtl: Boolean, val family: FontFamily) {
    LATIN(false, Inter),
    ARABIC(true, ArabicNaskh),
    URDU(true, UrduNastaliq);

    /** [style] in these letters. Urdu needs the taller line at every size, and is never smaller than its smallest role. */
    fun of(style: TextStyle, language: String): TextStyle {
        val small = EchoTokens.Phone.callUrduSmall.fontSize
        return style.copy(
            fontFamily = family,
            fontSize = if (this == URDU && style.fontSize.value < small.value) small else style.fontSize,
            lineHeight = when (this) {
                LATIN -> style.lineHeight
                ARABIC -> EchoTokens.Phone.callLineArabic.em
                URDU -> EchoTokens.Phone.callLineUrdu.em
            },
            // The room of a line is shared above and below the letters, and none of it is cut away at the edges.
            lineHeightStyle = LineHeightStyle(LineHeightStyle.Alignment.Center, LineHeightStyle.Trim.None),
            textDirection = if (rtl) TextDirection.Rtl else TextDirection.Ltr,
            localeList = language.takeIf { it.isNotEmpty() }?.let(::LocaleList)
        )
    }

    companion object {
        fun of(language: String): Letters {
            val parts = language.lowercase().split('-')
            return when {
                "latn" in parts -> LATIN
                parts[0] == "ur" -> URDU
                parts[0] in ARABIC_SCRIPT -> ARABIC
                else -> LATIN
            }
        }

        /** For titles, labels, values and buttons, as on the computer. */
        fun plain(language: String): Letters = of(language).let { if (it.rtl) ARABIC else it }

        private val ARABIC_SCRIPT = setOf("ar", "fa", "ps", "ckb")
    }
}
