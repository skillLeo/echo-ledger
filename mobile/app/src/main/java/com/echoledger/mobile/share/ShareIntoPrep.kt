package com.echoledger.mobile.share

import android.content.Context
import android.content.Intent
import android.content.res.Resources
import android.net.Uri
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.core.content.IntentCompat
import com.echoledger.mobile.R
import com.echoledger.mobile.ui.v2.assistant.AssistantIcons
import com.echoledger.mobile.ui.v2.assistant.AssistantWords
import com.echoledger.mobile.ui.v2.assistant.Attachment
import com.echoledger.mobile.ui.v2.assistant.Attachments
import com.echoledger.mobile.ui.v2.assistant.BoxSpec
import com.echoledger.mobile.ui.v2.assistant.CallKind
import com.echoledger.mobile.ui.v2.assistant.GetReady
import com.echoledger.mobile.ui.v2.assistant.Prep
import com.echoledger.mobile.ui.v2.assistant.PrepRules
import com.echoledger.mobile.ui.v2.assistant.PrepSession
import com.echoledger.mobile.ui.v2.assistant.Who
import com.echoledger.mobile.ui.v2.assistant.isolated
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoSectionHeader
import com.echoledger.mobile.ui.v2.components.EchoSettingRow
import com.echoledger.mobile.ui.v2.components.EchoSkeletonList
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.screenLocale
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow

/**
 * "Share to EchoLedger" for Get ready (V23-24): text, a PDF, a Word file or a photo shared from another app, added to
 * one of the person's own upcoming preps, or to a new interview or client meeting. Only other apps' content:// files
 * are read: never a file:// path, and never a file from one of this app's own providers ([Attachments.own]), which
 * another app could otherwise get uploaded with this app's own permission. Text comes as words.
 */
object ShareIntake {
    /** What was shared: words, or files with the type the sender gave. */
    sealed interface Shared {
        data class Words(val text: String) : Shared {
            override fun toString(): String = "Words(${text.length} characters)"
        }

        /** The files to add; [dropped] were left out as this app's own ([Attachments.own]). */
        data class Files(val files: List<SharedFile>, val dropped: Int = 0) : Shared

        /** Only files this app doesn't read ([Attachments.own]): "I couldn't read this file". */
        data class Refused(val count: Int) : Shared
    }

    data class SharedFile(val uri: Uri, val mime: String)

    /** A type a box takes: PDF, Word, text, Markdown, or a photo the server reads (JPEG, PNG or WebP). */
    fun accepted(mime: String?): Boolean {
        val m = mime?.let(ShareIntentParser::bareType) ?: return false
        return m in Attachments.TYPES || m == "image/jpg"
    }

    /** [parse] with this app's own package and providers. */
    fun parse(intent: Intent?, context: Context): Shared? =
        parse(intent) { Attachments.own(it, context.packageName, Attachments.ownAuthorities(context)) }

    /**
     * The shared words or files, or null when there is nothing a box can take. A file [own] says is this app's own (a
     * file:// path, one of its providers) is left out; when only such files came, the share is [Shared.Refused].
     */
    fun parse(intent: Intent?, own: (Uri) -> Boolean): Shared? {
        if (intent == null) return null
        val type = intent.type?.let(ShareIntentParser::bareType)
        val streams: List<Uri> = when (intent.action) {
            Intent.ACTION_SEND -> listOfNotNull(IntentCompat.getParcelableExtra(intent, Intent.EXTRA_STREAM, Uri::class.java))
            Intent.ACTION_SEND_MULTIPLE -> IntentCompat.getParcelableArrayListExtra(intent, Intent.EXTRA_STREAM, Uri::class.java).orEmpty()
            else -> return null
        }
        val files = streams.filterNot(own)
        val dropped = streams.size - files.size
        if (files.isNotEmpty()) {
            // A file's own type is checked again as it is copied; the share's type is what the sender says of all of them.
            return if (accepted(type) || type == "*/*" ||
                type?.endsWith("/*") == true
            ) {
                Shared.Files(files.map { SharedFile(it, type ?: "") }, dropped)
            } else {
                null
            }
        }
        if (dropped > 0) return Shared.Refused(dropped)
        val text = intent.getCharSequenceExtra(Intent.EXTRA_TEXT)?.toString()?.trim()
        if (type == "text/plain" && !text.isNullOrEmpty()) return Shared.Words(text)
        return null
    }
}

/** Where a share goes: one of the person's upcoming preps, or a new one of [kind]. */
data class ShareTarget(val prep: Prep?, val kind: CallKind) {
    val boxes: List<BoxSpec> get() = PrepRules.boxesOf(kind)
}

/** The share sheet's steps. */
sealed interface ShareStep {
    data object Loading : ShareStep

    /** Add to: the upcoming preps ([preps]), New interview, New client meeting. */
    data class Choose(val preps: List<Prep>) : ShareStep

    /** Which part? the target's boxes. */
    data class Part(val target: ShareTarget) : ShareStep

    data object Adding : ShareStep

    data object Added : ShareStep

    data class Failed(val words: String) : ShareStep
}

/**
 * The share sheet's work (pure of Android's windows, so tests drive it): reads the person's upcoming preps (theirs
 * only: the server lists no one else's), then adds what was shared to the box chosen; a new prep is made only once
 * a box was chosen. Copies of shared files are deleted once sent or refused.
 */
class ShareIntoPrep(private val data: GetReady, private val res: Resources) {
    private val state = MutableStateFlow<ShareStep>(ShareStep.Loading)
    val step: StateFlow<ShareStep> = state.asStateFlow()

    /** The plan's prep limits (the file and photo sizes), read with the list. */
    private var planLimits: com.echoledger.mobile.ui.v2.assistant.PrepLimits? = null

    /** Add to: the person's Coming up (as the Assistant page lists it: scheduled, armed, and drafts with something in them). */
    suspend fun load() {
        if (planLimits == null) planLimits = runCatching { data.plan().prepLimits }.getOrNull()
        state.value = ShareStep.Choose(runCatching { PrepRules.comingUp(data.preps(null)) }.getOrDefault(emptyList()).take(MAX_PREPS))
    }

    /**
     * The largest file (or [photo]) [target] takes, in bytes: its prep's limits, else the plan's; with neither read,
     * [MAX_MB_UNKNOWN], so no shared file is copied whole into the cache whatever its size (the server checks its own).
     */
    fun maxBytes(target: ShareTarget, photo: Boolean): Long {
        val limits = target.prep?.limits ?: planLimits
        return ((if (photo) limits?.photoMb else limits?.fileMb) ?: MAX_MB_UNKNOWN) * 1024 * 1024
    }

    fun choose(target: ShareTarget) {
        state.value = ShareStep.Part(target)
    }

    /** Back from Which part? to Add to. */
    suspend fun back() = load()

    /**
     * Adds [words] or [files] (copies, each deleted afterwards) to [section] of [target]; files one after another, stopping
     * at the first the server refuses.
     */
    suspend fun add(target: ShareTarget, section: String, words: String?, files: List<Attachment>) {
        state.value = ShareStep.Adding
        try {
            val prep = target.prep ?: data.create(
                PrepRules.draftOf(target.kind, Who.Client)
            )
            words?.let { text ->
                val most = prep.limits?.itemChars?.toInt()
                data.addText(prep.id, section, if (most != null && most > 0) text.take(most) else text)
            }
            for (file in files) Attachments.send(file) { data.addFile(prep.id, section, it) }
            state.value = ShareStep.Added
        } catch (e: CancellationException) {
            throw e
        } catch (e: Exception) {
            state.value = ShareStep.Failed(PrepRules.refusalWords(res, e, null) { PrepSession.fallback(res, e) })
        } finally {
            files.forEach { it.file.delete() }
        }
    }

    fun failed(words: String) {
        state.value = ShareStep.Failed(words)
    }

    companion object {
        /** The upcoming preps the sheet lists. */
        const val MAX_PREPS = 10

        /** The largest shared file copied when no limits could be read, in MB. */
        const val MAX_MB_UNKNOWN = 50L
    }
}

/**
 * The share sheet's body: Add to (upcoming preps, New interview, New client meeting), then Which part?, then Adding…
 * and Added. [onChoose] takes the target, [onPart] its box.
 */
@Composable
fun ColumnScope.ShareChooserBody(
    step: ShareStep,
    onChoose: (ShareTarget) -> Unit,
    onPart: (ShareTarget, String) -> Unit,
    onDone: () -> Unit,
    whenOf: @Composable (String) -> String? = { null }
) {
    val c = EchoV2.colors
    val pad = Modifier.fillMaxWidth().padding(horizontal = EchoTokens.Layout.pagePaddingMobile)
    when (step) {
        ShareStep.Loading -> {
            Text(stringResource(R.string.ca_share_loading), style = EchoV2.type.meta, color = c.textSecondary, modifier = pad)
            EchoSkeletonList(2, avatar = false)
        }

        is ShareStep.Choose -> Column(Modifier.testTag(SHARE_CHOOSE_TAG)) {
            EchoSectionHeader(stringResource(R.string.ca_share_add_to))
            step.preps.forEach { p ->
                val kind = CallKind.ofMeeting(p.meetingType)
                val kindName = stringResource(kind.nameRes)
                val title = p.title.trim().ifEmpty { kindName }
                // As Coming up says it: the time first (a narrow row never cuts it off), and an untitled draft's first
                // file, else when it was saved; times and names in their own direction on the Urdu screens.
                val at = p.scheduledAt?.let { whenOf(it) }?.let(::isolated)
                val saved = p.updatedAt?.let { AssistantWords.dayOf(it, screenLocale()) }
                    ?.let { stringResource(R.string.ca_saved_on, isolated(it)) }
                val sub = PrepRules.comingUpMeta(p, kindName, whenOf = { at }, saved = { saved }, own = ::isolated)
                    .joinToString(" · ")
                    .ifEmpty { null }
                EchoSettingRow(title, subtitle = sub, icon = AssistantIcons.of(kind), content = true, onClick = {
                    onChoose(ShareTarget(p, kind))
                })
            }
            EchoSettingRow(
                stringResource(R.string.ca_share_new_interview),
                icon = AssistantIcons.Interview,
                onClick = { onChoose(ShareTarget(null, CallKind.Interview)) },
                modifier = Modifier.testTag(SHARE_NEW_INTERVIEW_TAG)
            )
            EchoSettingRow(
                stringResource(R.string.ca_share_new_client),
                icon = AssistantIcons.Client,
                onClick = { onChoose(ShareTarget(null, CallKind.Client)) },
                modifier = Modifier.testTag(SHARE_NEW_CLIENT_TAG)
            )
        }

        is ShareStep.Part -> Column(Modifier.testTag(SHARE_PART_TAG)) {
            EchoSectionHeader(stringResource(R.string.ca_share_which_box))
            step.target.boxes.forEach { box ->
                EchoSettingRow(stringResource(box.label), onClick = { onPart(step.target, box.section) })
            }
        }

        ShareStep.Adding -> Text(
            stringResource(R.string.ca_share_adding),
            style = EchoV2.type.body,
            color = c.textSecondary,
            modifier = pad.padding(vertical = EchoTokens.Space.s16).semantics { liveRegion = LiveRegionMode.Polite }
        )

        ShareStep.Added, is ShareStep.Failed -> Column(
            pad.padding(vertical = EchoTokens.Space.s8).testTag(SHARE_DONE_TAG),
            verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s16)
        ) {
            val words = if (step is ShareStep.Failed) step.words else stringResource(R.string.ca_share_added)
            Text(
                words,
                style = EchoV2.type.body,
                color = if (step is ShareStep.Failed) c.danger else c.textPrimary,
                modifier = Modifier.semantics { liveRegion = LiveRegionMode.Polite }
            )
            EchoButton(
                stringResource(R.string.ca_share_done),
                onDone,
                Modifier.fillMaxWidth(),
                icon = if (step is ShareStep.Failed) null else EchoIcons.Check
            )
        }
    }
}

const val SHARE_CHOOSE_TAG = "share-prep-choose"
const val SHARE_PART_TAG = "share-prep-part"
const val SHARE_DONE_TAG = "share-prep-done"
const val SHARE_NEW_INTERVIEW_TAG = "share-prep-new-interview"
const val SHARE_NEW_CLIENT_TAG = "share-prep-new-client"
