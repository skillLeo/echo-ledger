package com.echoledger.mobile.ui

import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.padding
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.text.SpanStyle
import androidx.compose.ui.text.TextLayoutResult
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.buildAnnotatedString
import androidx.compose.ui.text.intl.LocaleList
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import com.echoledger.mobile.core.Languages
import com.echoledger.mobile.core.Uncertain
import com.echoledger.mobile.data.SegmentDto
import com.echoledger.mobile.ui.design.EchoType

/**
 * The text of one transcript line on the recording page: the word being spoken ([spoken]) highlighted, and what the
 * engine was not sure of with the wave of a live call ([UnclearNote]). A tap on an uncertain word plays from that word; a tap
 * anywhere else plays the line (the row does that). The text stays as heard.
 */
@Composable
internal fun TranscriptLine(
    segment: SegmentDto,
    spoken: Int,
    enabled: Boolean,
    override: String? = null,
    language: String? = null,
    keptOriginal: Boolean = false,
    /** Hears this line again, slower. */
    onAgain: () -> Unit = {},
    onPlay: (Long) -> Unit
) {
    // Show as: the Roman Urdu or English view of the line (labelled above the transcript), without marks. A line the view
    // could not be written for shows its original words with a small note (since v1.3).
    if (override != null) {
        val (words, unsure) = remember(override) { unsureParts(override) }
        var laid by remember { mutableStateOf<TextLayoutResult?>(null) }
        val red = Brand.Danger
        val urdu = Languages.canonical(language) == "ur"
        Column {
            Text(
                words,
                style = scriptStyle(language),
                color = Brand.Text,
                onTextLayout = { laid = it },
                modifier = Modifier.drawBehind { unsureWaves(laid, unsure, red, urdu) }
            )
            if (keptOriginal) Text("Original words: this line could not be written in the view.", fontSize = 11.sp, color = Brand.Muted)
            UnclearNote(segment, override, SMALL, Brand.Muted, onAgain.takeIf { enabled })
        }
        return
    }
    val unsure = remember(segment) { segment.words.indices.filter { Uncertain.word(segment.words[it]) } }
    val useWords = segment.words.isNotEmpty() && (spoken >= 0 || unsure.isNotEmpty())
    val (text, ranges) = remember(segment, useWords) {
        if (useWords) Uncertain.layout(segment.words) else segment.text to emptyList()
    }
    val marked = unsure.map { ranges[it] }
    val described = when {
        segment.uncertain -> "Not sure of this line"
        unsure.size == 1 -> "Not sure of 1 word"
        unsure.isNotEmpty() -> "Not sure of ${unsure.size} words"
        else -> null
    }
    Column {
        LineText(text, ranges, spoken, marked, described, enabled && unsure.isNotEmpty(), segment, language, onPlay)
        UnclearNote(segment, null, SMALL, Brand.Muted, onAgain.takeIf { enabled })
        segment.check?.let { check ->
            // The second engine's words, never its name (since v1.8.1, P-001).
            Text(
                "A second transcription heard: ${check.text}",
                color = Brand.Muted,
                fontSize = 12.sp,
                modifier = Modifier.padding(top = 2.dp)
            )
        }
    }
}

@Composable
private fun LineText(
    text: String,
    ranges: List<IntRange>,
    spoken: Int,
    marked: List<IntRange>,
    described: String?,
    tappable: Boolean,
    segment: SegmentDto,
    language: String?,
    onPlay: (Long) -> Unit
) {
    var layout by remember { mutableStateOf<TextLayoutResult?>(null) }
    val red = Brand.Danger
    val urdu = Languages.canonical(language) == "ur"
    Text(
        buildAnnotatedString {
            append(text)
            if (spoken in ranges.indices) {
                addStyle(SpanStyle(background = Brand.Warning.copy(alpha = 0.35f)), ranges[spoken].first, ranges[spoken].last + 1)
            }
        },
        // Urdu and Arabic get their own letter forms (Android's Nastaliq and Naskh fonts follow the text's locale).
        style = scriptStyle(language),
        onTextLayout = { layout = it },
        modifier = Modifier
            .then(if (described != null) Modifier.semantics { stateDescription = described } else Modifier)
            .drawBehind { unsureWaves(layout, marked, red, urdu) }
            .then(
                if (tappable) {
                    Modifier.pointerInput(segment) {
                        detectTapGestures { position ->
                            val offset = layout?.getOffsetForPosition(position) ?: return@detectTapGestures
                            onPlay(Uncertain.playFrom(segment, ranges, offset))
                        }
                    }
                } else {
                    Modifier
                }
            )
    )
}

/**
 * Transcript text (since v1.3): Urdu in the bundled Noto Nastaliq Urdu (19/38, right to left), Arabic in Noto Naskh
 * Arabic (18/30), everything else in Inter 17/28. The locale stays set so line breaking follows the language.
 */
internal fun scriptStyle(language: String?): TextStyle = when (Languages.canonical(language)) {
    "ur" -> EchoType.Bundled.transcriptUrdu.copy(localeList = LocaleList("ur"))
    "ar" -> EchoType.Bundled.transcriptArabic.copy(localeList = LocaleList("ar"))
    else -> EchoType.Bundled.transcript
}

private val SMALL = TextStyle(fontSize = 12.sp)
