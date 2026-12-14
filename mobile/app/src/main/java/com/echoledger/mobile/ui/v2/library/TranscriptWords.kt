package com.echoledger.mobile.ui.v2.library

import androidx.compose.foundation.ExperimentalFoundationApi
import androidx.compose.foundation.text.contextmenu.builder.item
import androidx.compose.foundation.text.contextmenu.data.TextContextMenuItem
import androidx.compose.foundation.text.contextmenu.data.TextContextMenuKeys
import androidx.compose.foundation.text.contextmenu.data.TextContextMenuSession
import androidx.compose.foundation.text.contextmenu.modifier.appendTextContextMenuComponents
import androidx.compose.foundation.text.contextmenu.modifier.filterTextContextMenuComponents
import androidx.compose.foundation.text.selection.SelectionContainer
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.staticCompositionLocalOf
import androidx.compose.runtime.withFrameNanos
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.ClipEntry
import androidx.compose.ui.platform.Clipboard
import androidx.compose.ui.platform.LocalClipboard
import androidx.compose.ui.platform.NativeClipboard
import androidx.compose.ui.res.stringResource
import com.echoledger.mobile.R
import com.echoledger.mobile.core.Uncertain
import com.echoledger.mobile.data.SegmentDto
import kotlin.math.abs
import kotlinx.coroutines.launch

/**
 * What a line's selected words can do besides the system's Copy and Select all (UX-23): Share, Ask about this (null where
 * the page can't ask) and Play from here (null while the recording can't play).
 */
class WordsActions(val share: (String) -> Unit, val ask: ((String) -> Unit)?, val playFrom: ((Long) -> Unit)?)

/**
 * A line's words that a long press selects, with the text toolbar's Copy and Select all and then Share, Ask about this and
 * Play from here (from the first selected word when the line has word times: where they are in the line, not the first
 * place the same words come). The words the toolbar's own items act on come from its Copy, routed past the clipboard, so
 * nothing is copied unless Copy is tapped; the route is closed again once the toolbar has closed.
 */
@OptIn(ExperimentalFoundationApi::class)
@Composable
internal fun SelectableWords(segment: SegmentDto, actions: WordsActions, content: @Composable () -> Unit) {
    val real = LocalClipboard.current
    val words = remember(real) { WordsClipboard(real) }
    val holder = remember { CopyHolder() }
    val press = remember { WordsPress() }
    val scope = rememberCoroutineScope()
    // The words of actions.json's text.share, text.ask and player.playFromHere (a text menu's items carry no tags).
    val share = stringResource(PhoneAction.ShareText.label)
    val ask = stringResource(R.string.v2_rec_words_ask)
    val play = stringResource(PhoneAction.PlayFromHere.label)
    fun TextContextMenuSession.withWords(use: (String) -> Unit) {
        val copy = holder.copy
        if (copy == null) {
            close()
            return
        }
        words.into = { picked -> picked.trim().takeIf { it.isNotEmpty() }?.let(use) }
        copy.onClick(this)
        close()
        // Copy writes at once (or on its next turn); after that frame a Copy that wrote nothing never leaves the next
        // real Copy going to Share, Ask or Play.
        scope.launch {
            withFrameNanos { }
            words.into = null
        }
    }
    CompositionLocalProvider(LocalClipboard provides words, LocalWordsPress provides press) {
        SelectionContainer(
            Modifier
                .filterTextContextMenuComponents { component ->
                    if (component.key == TextContextMenuKeys.CopyKey) holder.copy = component as? TextContextMenuItem
                    true
                }
                .appendTextContextMenuComponents {
                    item(WordsKey.Share, share) { withWords(actions.share) }
                    actions.ask?.let { onAsk -> item(WordsKey.Ask, ask) { withWords(onAsk) } }
                    actions.playFrom?.let { onPlay ->
                        item(WordsKey.Play, play) { withWords { picked -> onPlay(TranscriptWordsTime.at(segment, picked, press.offset)) } }
                    }
                }
        ) { content() }
    }
}

/** The keys of the toolbar's own items (tests find them by these). */
enum class WordsKey { Share, Ask, Play }

private class CopyHolder {
    var copy: TextContextMenuItem? = null
}

/** Where a line's words were last pressed, as an offset in its text: the long press that selected them starts there. */
internal class WordsPress {
    var offset: Int? = null
}

/** The line's [WordsPress] for its words' text to fill in (none where the words can't be selected). */
internal val LocalWordsPress = staticCompositionLocalOf<WordsPress?> { null }

/**
 * The page's clipboard, except once after [into] is set: then what the selection's Copy writes goes to [into] instead
 * (Share, Ask about this and Play from here read the selected words that way).
 */
internal class WordsClipboard(private val real: Clipboard) : Clipboard {
    var into: ((String) -> Unit)? = null
    override val nativeClipboard: NativeClipboard get() = real.nativeClipboard
    override suspend fun getClipEntry(): ClipEntry? = real.getClipEntry()
    override suspend fun setClipEntry(clipEntry: ClipEntry?) {
        val to = into ?: return real.setClipEntry(clipEntry)
        into = null
        val clip = clipEntry?.clipData
        to(if (clip != null && clip.itemCount > 0) clip.getItemAt(0).text?.toString().orEmpty() else "")
    }
}

internal object TranscriptWordsTime {
    /**
     * Where [picked] starts in [segment]: its first word's start when the line has word times, else the line's start.
     * Where the same words come more than once, the place that holds [near] (where the long press was), else the nearest.
     */
    fun at(segment: SegmentDto, picked: String, near: Int? = null): Long {
        if (segment.words.isEmpty() || picked.isEmpty()) return segment.startMs
        val (text, ranges) = Uncertain.layout(segment.words)
        val places = generateSequence(text.indexOf(picked).takeIf { it >= 0 }) { from ->
            text.indexOf(picked, from + 1).takeIf { it >= 0 }
        }.toList()
        if (places.isEmpty()) return segment.startMs
        val offset = if (near == null) {
            places.first()
        } else {
            places.minBy { from -> distance(near, from, from + picked.length) }
        }
        return segment.words.getOrNull(ranges.indexOfFirst { offset in it })?.startMs ?: segment.startMs
    }

    /** How far [at] is from the text between [from] and [to]: 0 inside it. */
    private fun distance(at: Int, from: Int, to: Int): Int = if (at in from..to) 0 else minOf(abs(at - from), abs(at - to))
}
