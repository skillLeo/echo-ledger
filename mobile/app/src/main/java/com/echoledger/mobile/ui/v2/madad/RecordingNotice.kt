package com.echoledger.mobile.ui.v2.madad

import android.content.ClipData
import android.content.ClipboardManager
import android.content.Context
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.selection.SelectionContainer
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextDirection
import androidx.compose.ui.unit.LayoutDirection
import com.echoledger.mobile.R
import com.echoledger.mobile.ui.design.ArabicNaskh
import com.echoledger.mobile.ui.design.UrduNastaliq
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoSegmented
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.systemEchoLanguage
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/**
 * The recording notice the person sends into their chat before a call (Madad, MM-17): one sentence in the other person's
 * language, so they can say yes before anything is recorded. The sentences are the design's, the same as the computer's
 * (desktop/src/v2/madad/noticeText.ts); the app never translates or sends them.
 */
object RecordingNoticeText {
    /** The choices, in the order of the plan's languages: Arabic, Urdu, English. */
    val LANGUAGES = listOf("ar", "ur", "en")

    val SENTENCES = mapOf(
        "en" to "I use an assistant that records and translates this call. Is that okay?",
        "ar" to "أستخدم مساعدًا يسجل هذه المكالمة ويترجمها. هل توافق؟",
        "ur" to "میں ایک اسسٹنٹ استعمال کرتا ہوں جو کال ریکارڈ اور ترجمہ کرتا ہے۔ ٹھیک ہے؟"
    )

    /** The sentences a native speaker has not read yet: they wait for that check before anybody sees them. */
    val NEEDS_NATIVE_CHECK = listOf("ar", "ur")

    /** Each language's own name, in its own script. */
    val NAMES = mapOf("ar" to "العربية", "ur" to "اردو", "en" to "English")

    /** The notice's language for the language the other person speaks (a code such as "ar-SA", or a name such as
     *  "urdu"): Arabic or Urdu when it is one of them, English for any other language and while it is not known. */
    fun languageFor(their: String?): String {
        val code = their.orEmpty().trim().lowercase()
        fun names(lang: String, name: String) = code == lang || code.startsWith("$lang-") || code.startsWith("${lang}_") || code == name
        return when {
            names("ar", "arabic") -> "ar"
            names("ur", "urdu") -> "ur"
            else -> "en"
        }
    }
}

private enum class Copied { NONE, OK, FAILED }

/**
 * The notice with a choice of Arabic, Urdu or English (their language first, English while it is not known) and one tap
 * that copies it. Under a sentence in another language than the app's, what it says in the app's own, as on the computer.
 */
@Composable
fun RecordingNotice(theirLanguage: String?, modifier: Modifier = Modifier) {
    val c = EchoV2.colors
    val context = LocalContext.current
    var lang by remember { mutableStateOf(RecordingNoticeText.languageFor(theirLanguage)) }
    var copied by remember { mutableStateOf(Copied.NONE) }
    // Their language became known (or changed): the notice follows it.
    LaunchedEffect(theirLanguage) {
        lang = RecordingNoticeText.languageFor(theirLanguage)
        copied = Copied.NONE
    }
    val sentence = RecordingNoticeText.SENTENCES.getValue(lang)
    val own = if (systemEchoLanguage() == EchoLanguage.Urdu) "ur" else "en"
    Column(
        modifier
            .fillMaxWidth()
            .background(c.bgSubtle, RoundedCornerShape(EchoTokens.Phone.rowRadius))
            .padding(EchoTokens.Space.s12),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)
    ) {
        Text(stringResource(R.string.md_notice_label), style = EchoV2.type.captionStrong, color = c.textSecondary)
        // Selectable: when the button cannot copy it, the person is asked to do it by hand.
        SelectionContainer { NoticeLine(sentence, lang, primary = true) }
        if (lang != own) NoticeLine(RecordingNoticeText.SENTENCES.getValue(own), own, primary = false)
        val languages = RecordingNoticeText.LANGUAGES
        EchoSegmented(
            options = languages.map { RecordingNoticeText.NAMES.getValue(it) },
            selectedIndex = languages.indexOf(lang),
            onSelect = {
                lang = languages[it]
                copied = Copied.NONE
            },
            label = stringResource(R.string.md_notice_language)
        )
        Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.End) {
            EchoButton(stringResource(R.string.md_notice_copy), {
                copied = if (copyText(context, sentence)) Copied.OK else Copied.FAILED
            }, kind = EchoButtonKind.Quiet)
        }
        val said = when (copied) {
            Copied.OK -> stringResource(R.string.md_notice_copied)
            Copied.FAILED -> stringResource(R.string.md_notice_copy_failed)
            Copied.NONE -> null
        }
        if (said != null) {
            Text(
                said,
                style = EchoV2.type.caption,
                color = c.textSecondary,
                modifier = Modifier.semantics { liveRegion = LiveRegionMode.Polite }
            )
        }
    }
}

/** A line of the notice in its own language, face and direction, whatever the phone's language. */
@Composable
private fun NoticeLine(text: String, lang: String, primary: Boolean) {
    val c = EchoV2.colors
    val style: TextStyle = when (lang) {
        "ar" -> EchoTokens.Type.arabicBody.copy(fontFamily = ArabicNaskh, textDirection = TextDirection.Rtl)
        "ur" -> EchoTokens.Type.urduBody.copy(fontFamily = UrduNastaliq, textDirection = TextDirection.Rtl)
        else -> (if (primary) EchoV2.type.contentStrong else EchoV2.type.contentCaption).copy(textDirection = TextDirection.Ltr)
    }
    val direction = if (lang == "en") LayoutDirection.Ltr else LayoutDirection.Rtl
    CompositionLocalProvider(LocalLayoutDirection provides direction) {
        Text(
            text,
            style = style,
            color = if (primary) c.textPrimary else c.textSecondary,
            textAlign = TextAlign.Start,
            modifier = Modifier.fillMaxWidth()
        )
    }
}

/** The sentence on the clipboard, for the person to paste into their chat: false when the phone would not take it. */
private fun copyText(context: Context, text: String): Boolean {
    val clipboard = context.getSystemService(Context.CLIPBOARD_SERVICE) as? ClipboardManager ?: return false
    return runCatching { clipboard.setPrimaryClip(ClipData.newPlainText(text, text)) }.isSuccess
}
