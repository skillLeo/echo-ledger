package com.echoledger.mobile.ui.v2.library

import android.content.Context
import android.content.Intent
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.defaultMinSize
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.Icon
import androidx.compose.material3.LocalContentColor
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.layout.LayoutCoordinates
import androidx.compose.ui.layout.onGloballyPositioned
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.LayoutDirection
import com.echoledger.mobile.R
import com.echoledger.mobile.core.Languages
import com.echoledger.mobile.core.SourceApp
import com.echoledger.mobile.core.TranscriptText
import com.echoledger.mobile.core.ViewChecks
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.ScreenDto
import com.echoledger.mobile.data.SegmentDto
import com.echoledger.mobile.data.ViewCheckDto
import com.echoledger.mobile.share.WhatsAppShare
import com.echoledger.mobile.ui.MainViewModel
import com.echoledger.mobile.ui.SendSheet
import com.echoledger.mobile.ui.design.DropdownMenu
import com.echoledger.mobile.ui.v2.components.EchoBottomSheet
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoSectionHeader
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.ProvidePageLook
import com.echoledger.mobile.ui.v2.theme.rememberPageLook
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import java.time.OffsetDateTime
import java.time.format.DateTimeFormatter
import java.util.Locale
import kotlinx.coroutines.async
import kotlinx.coroutines.awaitAll
import kotlinx.coroutines.launch
import kotlinx.coroutines.sync.withPermit

/** The Copy ▾ menu's choices. */
enum class CopyKind { Text, WithTimestamps, WithoutTimestamps, ForAi }

/**
 * What Copy puts on the clipboard: classic's copy ([TranscriptText.copied]: the view on screen, unsure words marked in
 * the console's style, Copy for AI's note first and its screens after their lines), and for Copy for AI a short header
 * the plan asks for (title, date, people, language), in English like the note under it.
 */
object RecordingCopy {
    fun text(
        kind: CopyKind,
        item: LibraryItem,
        segments: List<SegmentDto>,
        shown: List<String?>?,
        settings: AppSettings,
        screens: List<ScreenDto>,
        speakerNames: Map<String, String> = emptyMap(),
        /** The view on screen ("roman"…), null for the original words: Copy for AI's Language line names it. */
        view: String? = null,
        /** False: no note line (several recordings copied at once have one, [forAiMany]). */
        withNote: Boolean = true,
        /** What to check in the view's lines ("Check amount"), said behind each of them. */
        checks: Map<Int, List<ViewCheckDto>> = emptyMap()
    ): String {
        val body = TranscriptText.copied(
            segments,
            { i -> shown?.getOrNull(i) },
            withTimestamps = kind == CopyKind.WithTimestamps,
            style = settings.unsureStyle,
            threshold = settings.unsureThreshold,
            noteOn = settings.unsureNote,
            forAi = kind == CopyKind.ForAi,
            screens = screens,
            withNote = withNote,
            checks = checks
        )
        return if (kind == CopyKind.ForAi) aiHeader(item, segments, speakerNames, view) + "\n\n" + body else body
    }

    /**
     * Copy for AI of several recordings (Library's selection): the note on unsure words once (none when the console
     * turned the marks off), then each recording's header and lines ([text] with `withNote = false`), a rule between.
     */
    fun forAiMany(parts: List<String>, settings: AppSettings): String {
        val body = parts.joinToString("\n\n---\n\n")
        return if (settings.unsureStyle == "off") body else TranscriptText.note(settings.unsureStyle) + "\n\n" + body
    }

    /** "Title: …", "Date: …", "People: …", "Language: …" (the view's when the text is in one): only the lines it has. */
    fun aiHeader(
        item: LibraryItem,
        segments: List<SegmentDto>,
        speakerNames: Map<String, String> = emptyMap(),
        view: String? = null
    ): String {
        val title = item.title?.takeIf { it.isNotBlank() }
        val date = item.startedAt?.let { runCatching { OffsetDateTime.parse(it) }.getOrNull() }
            ?.format(DateTimeFormatter.ofPattern("d MMM yyyy, h:mm a", Locale.ENGLISH))
        val people = segments.map { it.speaker }.distinct().map { label ->
            com.echoledger.mobile.ui.speakerName(speakerNames, label).let { if (it == "Me") "You" else it }
        }.ifEmpty { listOfNotNull("You", item.client?.name) }
        val language = com.echoledger.mobile.ui.ShowAs.languageName(view)
            ?: item.transcript?.finalLanguage?.let(Languages::label) ?: item.languageChip
        return listOfNotNull(
            title?.let { "Title: $it" },
            date?.let { "Date: $it" },
            people.takeIf { it.isNotEmpty() }?.let { "People: ${it.joinToString(", ")}" },
            language?.takeIf { it.isNotBlank() }?.let { "Language: $it" }
        ).joinToString("\n")
    }
}

/**
 * Copy on the recording page, one item in the action row's style: its icon over "Copy ⌄", the ⌄ on the word's line in
 * the word's colour. As on the desktop's split button, a tap on the icon or the word copies the text without timestamps
 * at once (the page confirms), and a tap from the ⌄ to the item's end opens the other ways to copy ([CopyChoices]). Each
 * part is its own button for screen readers. In right to left the ⌄ follows the word on its left, and so does its part.
 */
@Composable
fun RecordingCopyAction(onCopy: (CopyKind) -> Unit, modifier: Modifier = Modifier) {
    val look = rememberPageLook()
    val rtl = LocalLayoutDirection.current == LayoutDirection.Rtl
    val density = LocalDensity.current
    var open by remember { mutableStateOf(false) }
    // Where the menu's part begins, from the item's start edge: just before the ⌄, and never so late that the part is
    // under a finger wide (controlTouchMin). Null until laid out; worked out again on every layout, so a new text size
    // or language moves it with the ⌄.
    var split by remember { mutableStateOf<Float?>(null) }
    val laidOut = remember { arrayOfNulls<LayoutCoordinates>(2) }
    val gap = with(density) { EchoTokens.Space.s4.toPx() }
    val finger = with(density) { EchoTokens.Layout.controlTouchMin.toPx() }
    fun measure() {
        val box = laidOut[0]?.takeIf { it.isAttached } ?: return
        val mark = laidOut[1]?.takeIf { it.isAttached } ?: return
        val at = box.localPositionOf(mark, Offset.Zero).x
        val fromStart = if (rtl) box.size.width - (at + mark.size.width) else at
        split = (fromStart - gap).coerceAtMost(box.size.width - finger).coerceIn(0f, box.size.width.toFloat())
    }
    val main = stringResource(R.string.v2_rec_copy_main)
    val more = stringResource(R.string.v2_rec_copy_more)
    Box(
        modifier
            .defaultMinSize(minWidth = EchoTokens.Space.s64, minHeight = EchoTokens.Space.s64)
            .clip(RoundedCornerShape(EchoTokens.Phone.controlRadius))
            .onGloballyPositioned {
                laidOut[0] = it
                measure()
            }
    ) {
        CompositionLocalProvider(LocalContentColor provides EchoV2.colors.textPrimary) {
            Column(
                Modifier
                    .fillMaxWidth()
                    .clearAndSetSemantics {}
                    .padding(horizontal = EchoTokens.Space.s8, vertical = EchoTokens.Space.s8),
                horizontalAlignment = Alignment.CenterHorizontally,
                verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)
            ) {
                Icon(RecordingIcons.Copy, contentDescription = null, Modifier.size(EchoTokens.Icon.lg))
                Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s2)) {
                    Text(
                        stringResource(R.string.v2_rec_copy),
                        style = EchoV2.type.caption,
                        maxLines = 2,
                        overflow = TextOverflow.Ellipsis,
                        textAlign = TextAlign.Center,
                        modifier = Modifier.weight(1f, fill = false)
                    )
                    Icon(
                        EchoIcons.Expand,
                        contentDescription = null,
                        Modifier.size(EchoTokens.Icon.sm).onGloballyPositioned {
                            laidOut[1] = it
                            measure()
                        }
                    )
                }
            }
        }
        Row(Modifier.matchParentSize()) {
            val copyPart = Modifier
                .fillMaxHeight()
                .clickable(role = Role.Button) { onCopy(CopyKind.Text) }
                .semantics { contentDescription = main }
            val at = split
            if (at != null) Box(copyPart.width(with(density) { at.toDp() })) else Box(copyPart.weight(1f))
            Box(
                Modifier
                    .weight(1f)
                    .fillMaxHeight()
                    .clickable(role = Role.DropdownList) { open = true }
                    .semantics { contentDescription = more }
            ) {
                DropdownMenu(expanded = open, onDismissRequest = { open = false }) {
                    ProvidePageLook(look) {
                        CopyChoices(onCopy = {
                            open = false
                            onCopy(it)
                        })
                    }
                }
            }
        }
    }
}

/** Copy's other choices: Copy with timestamps, Copy without timestamps, Copy for AI (with what its header holds). */
@Composable
fun CopyChoices(onCopy: (CopyKind) -> Unit) {
    val tint = EchoV2.colors.textPrimary
    Column {
        DropdownMenuItem(
            text = { Text(stringResource(R.string.v2_rec_copy_with), style = EchoV2.type.body, color = tint) },
            onClick = { onCopy(CopyKind.WithTimestamps) }
        )
        DropdownMenuItem(
            text = { Text(stringResource(R.string.v2_rec_copy_without), style = EchoV2.type.body, color = tint) },
            onClick = { onCopy(CopyKind.WithoutTimestamps) }
        )
        DropdownMenuItem(
            text = {
                Column {
                    Text(stringResource(R.string.v2_rec_copy_ai), style = EchoV2.type.body, color = tint)
                    Text(stringResource(R.string.v2_rec_copy_ai_help), style = EchoV2.type.meta, color = EchoV2.colors.textSecondary)
                }
            },
            onClick = { onCopy(CopyKind.ForAi) }
        )
    }
}

/** The toast after a copy, in the screen's words. */
@Composable
fun copiedWords(kind: CopyKind): String = stringResource(
    when (kind) {
        CopyKind.WithTimestamps -> R.string.v2_rec_copied_with
        CopyKind.ForAi -> R.string.v2_rec_copied_ai
        else -> R.string.v2_rec_copied
    }
)

/**
 * Share: the transcript's text to any app; Share link (who may open it, downloads, how long: [V2ShareLinkSheet]); Send to a
 * teammate (classic's sheet); and, once the transcript is ready, Send to WhatsApp (or WhatsApp Business): Text only,
 * Text and voice (when the recording has audio), or a Link that works for 7 days. The logic is classic's.
 */
@Composable
fun RecordingShareSheet(
    vm: MainViewModel,
    item: LibraryItem,
    /**
     * The transcript as text for Share transcript; it may be read from the server first (the Library's ⋮). Null: it
     * could not be read, and nothing is shared (the sheet stays and says so).
     */
    shareText: suspend () -> String?,
    transcriptId: String?,
    hasAudio: Boolean,
    view: String?,
    onDismiss: () -> Unit,
    /** The page after a call (md_page): a summary that the other person says yes to. Null: there is no such line. */
    onSummary: (() -> Unit)? = null
) {
    val context = LocalContext.current
    val scope = rememberCoroutineScope()
    var linkSheet by remember { mutableStateOf(false) }
    var sendSheet by remember { mutableStateOf(false) }
    if (linkSheet) {
        V2ShareLinkSheet(vm, sessionId = item.id, clientId = null, onDismiss = onDismiss)
        return
    }
    if (sendSheet) {
        SendSheet(vm, sessionId = item.id, clientId = null, title = "this recording", onDismiss = onDismiss)
        return
    }
    val target = remember { WhatsAppShare.target(WhatsAppShare.installed(context)) }
    val say: (String) -> Unit = vm::showMessage

    // The WhatsApp choice being prepared: the sheet stays (its scope with it) until the message is handed over; closed
    // first, nothing is sent ("Not sent").
    var working by remember { mutableStateOf<String?>(null) }
    fun waitNote() {
        if (working == "voice") say(context.getString(R.string.v2_rec_wa_wait))
    }
    fun run(kind: String, block: suspend () -> Unit) {
        if (working != null) return waitNote()
        working = kind
        scope.launch {
            try {
                WhatsAppShare.attempt(context, say, block)
            } finally {
                working = null
            }
            onDismiss()
        }
    }
    fun idle(action: () -> Unit): () -> Unit = { if (working == null) action() else waitNote() }
    EchoBottomSheet(onDismiss = onDismiss, title = stringResource(R.string.v2_rec_share)) {
        suspend fun transcriptText(): String? = transcriptId?.let { vm.export(it, "txt", view)?.readText() }
        if (onSummary != null && transcriptId != null) {
            MenuRow(EchoIcons.Check, stringResource(R.string.md_af_send_summary), idle(onSummary), enabled = working == null)
        }
        ShareLines(
            whatsApp = transcriptId != null,
            business = target == WhatsAppShare.BUSINESS,
            hasAudio = hasAudio,
            working = working,
            lines = ShareLineActions(
                text = idle {
                    // The sheet stays while the text is read (its scope with it), then hands it over; a text that could
                    // not be read is said, and nothing is shared.
                    working = "share"
                    scope.launch {
                        val text = shareText()
                        working = null
                        if (text == null) {
                            say(context.getString(R.string.v2_rec_share_text_failed))
                            return@launch
                        }
                        onDismiss()
                        shareTranscript(context, item.title.orEmpty(), text)
                    }
                },
                link = idle { linkSheet = true },
                send = idle { sendSheet = true },
                whatsAppText = {
                    run("text") { transcriptText()?.let { WhatsAppShare.send(context, WhatsAppShare.textIntent(it, target), say) } }
                },
                whatsAppVoice = {
                    run("voice") {
                        val text = transcriptText() ?: return@run
                        WhatsAppShare.sendTextAndVoice(
                            context,
                            text,
                            target,
                            save = { dir -> vm.downloadAudio(item.id, "EchoLedger recording", dir) },
                            say = say
                        )
                    }
                },
                whatsAppLink = {
                    run("link") {
                        val link = vm.createShare(item.id, 7L * 24 * 3600, null, includeAudio = hasAudio)?.url ?: return@run
                        WhatsAppShare.send(context, WhatsAppShare.textIntent(link, target), say)
                    }
                },
                // The sheet stays (and says it's at work) until the file is in Downloads; a failure is said.
                saveAudio = idle {
                    working = "audio"
                    scope.launch {
                        val saved = vm.saveAudio(item.id, item.title?.takeIf { it.isNotBlank() } ?: "EchoLedger recording")
                        working = null
                        if (saved) {
                            say(context.getString(R.string.v2_rec_audio_saved))
                            onDismiss()
                        }
                    }
                }
            )
        )
    }
}

/** What the share sheet's lines do ([RecordingShareSheet] has the work; [ShareLines] the lines). */
internal class ShareLineActions(
    val text: () -> Unit,
    val link: () -> Unit,
    val send: () -> Unit,
    val whatsAppText: () -> Unit,
    val whatsAppVoice: () -> Unit,
    val whatsAppLink: () -> Unit,
    /** Save audio into Downloads, as the computer's Save audio. */
    val saveAudio: () -> Unit = {}
)

/**
 * The share sheet's lines, the phone's own (none is a command of actions.json): Share the transcript, Share link (who may
 * open it, unlike the desktop's Copy link), Send to a teammate (the website's words), and under WhatsApp (or WhatsApp
 * Business, [business]; once the transcript is ready, [whatsApp]) Text only, Text and voice ([hasAudio]) and a Link; Save audio
 * ([hasAudio]) into Downloads. While one is at work ([working]: "share", "text", "voice", "link" or "audio") it says so and
 * the others wait.
 */
@Composable
internal fun ShareLines(whatsApp: Boolean, business: Boolean, hasAudio: Boolean, working: String?, lines: ShareLineActions) {
    val loading = EchoV2.strings.loading
    val savingVoice = stringResource(R.string.v2_rec_wa_saving)
    val free = working == null
    Column(Modifier.fillMaxWidth()) {
        MenuRow(
            EchoIcons.Share,
            stringResource(R.string.v2_rec_share_text),
            lines.text,
            busy = loading.takeIf { working == "share" },
            enabled = free
        )
        MenuRow(RecordingIcons.Link, stringResource(R.string.v2_rec_share_link), lines.link, enabled = free)
        MenuRow(RecordingIcons.Send, stringResource(R.string.v2_rec_send), lines.send, enabled = free)
        if (hasAudio) {
            MenuRow(
                RecordingIcons.Export,
                stringResource(R.string.v2_rec_save_audio),
                lines.saveAudio,
                busy = loading.takeIf { working == "audio" },
                enabled = free
            )
        }
        if (whatsApp) {
            EchoSectionHeader(stringResource(if (business) R.string.v2_rec_whatsapp_business else R.string.v2_rec_whatsapp))
            MenuRow(
                EchoIcons.WhatsApp,
                stringResource(R.string.v2_rec_wa_text),
                lines.whatsAppText,
                busy = loading.takeIf { working == "text" },
                enabled = free
            )
            if (hasAudio) {
                MenuRow(
                    EchoIcons.VoiceNote,
                    stringResource(R.string.v2_rec_wa_voice),
                    lines.whatsAppVoice,
                    busy = savingVoice.takeIf { working == "voice" },
                    enabled = free
                )
            }
            MenuRow(
                RecordingIcons.Link,
                stringResource(R.string.v2_rec_wa_link),
                lines.whatsAppLink,
                busy = loading.takeIf { working == "link" },
                enabled = free
            )
        }
    }
}

/** The transcript's text to any app through Android's share sheet. */
internal fun shareTranscript(context: Context, title: String, text: String) {
    val share = Intent(Intent.ACTION_SEND).setType("text/plain")
        .putExtra(Intent.EXTRA_SUBJECT, title)
        .putExtra(Intent.EXTRA_TEXT, text.ifBlank { title })
    context.startActivity(Intent.createChooser(share, null).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK))
}

/** A call's source in a sentence ("WhatsApp"), for "Back to WhatsApp". */
fun sourceLabel(item: LibraryItem): String = item.sourceAppLabel ?: SourceApp.from(item.sourceApp).label

/**
 * Copy for AI from Library's selection: each recording with a finished transcript, in its default view once that is
 * ready (Roman Urdu), with its screens; the note once. Puts it on the clipboard and says how many were copied (0: none
 * of them had a transcript, nothing is copied).
 */
internal suspend fun copyForAi(vm: MainViewModel, context: Context, items: List<LibraryItem>, settings: AppSettings): Int {
    // A few read at once (each needs its transcript, maybe its view and screens), in the selection's order.
    val reads = kotlinx.coroutines.sync.Semaphore(COPY_AT_ONCE)
    val parts = kotlinx.coroutines.coroutineScope {
        items.map { item -> async { reads.withPermit { copyPart(vm, item, settings) } } }.awaitAll()
    }.filterNotNull()
    if (parts.isEmpty()) return 0
    copyToClipboard(context, "Transcript", RecordingCopy.forAiMany(parts, settings))
    return parts.size
}

/** How many recordings Copy for AI reads at the same time. */
internal const val COPY_AT_ONCE = 4

/** One recording's part of Copy for AI (header and lines, no note); null without a finished transcript. */
private suspend fun copyPart(vm: MainViewModel, item: LibraryItem, settings: AppSettings): String? =
    transcriptPart(vm, item, settings, CopyKind.ForAi)

/**
 * [item]'s finished transcript as [kind]'s text, in its default view (as Copy and Copy for AI give it); null when it has
 * none or it could not be read.
 */
internal suspend fun transcriptPart(vm: MainViewModel, item: LibraryItem, settings: AppSettings, kind: CopyKind): String? {
    run {
        val summary = item.transcript ?: return null
        val id = summary.finalTranscriptId?.takeIf { summary.finalStatus == "completed" } ?: return null
        val transcript = vm.transcript(id)?.takeIf { it.segments.isNotEmpty() } ?: return null
        val view = summary.views?.takeIf { it.status == "ready" }?.default?.takeIf { it != "original" }
        val views = view?.let { vm.transcriptViews(id) }
        val shown = views?.let { v ->
            when (view) {
                "roman" -> v.roman
                "urdu" -> v.urdu
                "english" -> v.english
                else -> null
            }
        }
        val screens = if ((item.screenCount ?: 0) > 0) vm.screens(item.id) else emptyList()
        return RecordingCopy.text(
            kind,
            item,
            transcript.segments,
            shown,
            settings,
            screens,
            view = view.takeIf { shown != null },
            withNote = false,
            checks = ViewChecks.of(views, view)
        )
    }
}
