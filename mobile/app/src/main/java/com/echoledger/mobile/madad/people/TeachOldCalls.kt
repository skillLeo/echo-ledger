package com.echoledger.mobile.madad.people

import androidx.annotation.StringRes
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.DoneAll
import androidx.compose.material3.Icon
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import com.echoledger.mobile.R
import com.echoledger.mobile.madad.own
import com.echoledger.mobile.ui.v2.components.EchoButton
import com.echoledger.mobile.ui.v2.components.EchoButtonKind
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.EchoProgressRing
import com.echoledger.mobile.ui.v2.shell.LocalEchoToasts
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import java.io.IOException
import kotlinx.coroutines.launch

/** Does what a button stands for, and says the line it ends with, or why it did not work. */
internal typealias Press = (suspend () -> Int?) -> Unit

/** Lives as long as the page, so what was pressed still gets its word when its button is scrolled away. */
@Composable
internal fun rememberPress(): Press {
    val words by rememberUpdatedState(LocalPeopleWords.current)
    val toasts = LocalEchoToasts.current
    val scope = rememberCoroutineScope()
    return remember<Press> {
        { work ->
            scope.launch {
                val said = try {
                    work()
                } catch (e: IOException) {
                    WhyNot.of(e).line
                }
                said?.let { toasts.show(words.of(it)) }
            }
        }
    }
}

/** There is something to say about earlier calls: they can be read, are being read, or were read while the page was open. */
internal val OldCallsNow.speaks: Boolean
    get() = calls?.let { going || it.price.calls > 0 || it.failed.isNotEmpty() || (followed && it.done > 0) } == true

/** What nobody read yet and what it costs; while it is read, how far it is. */
@Composable
internal fun OldCallsOffer(old: OldCallsNow, press: Press) {
    val calls = old.calls ?: return
    CardBox(onOpen = null) {
        Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
            when {
                old.going -> Going(old, calls, press)
                calls.price.calls > 0 -> Offer(old, calls, press)
                calls.done > 0 -> Done(calls)
            }
            Rest(calls)
        }
    }
}

@Composable
private fun Offer(old: OldCallsNow, calls: OldCalls, press: Press) {
    val words = LocalPeopleWords.current
    val offer = calls.offer
    Titled(EchoIcons.PhoneCall, words.count(R.plurals.md_pe_old_calls, calls.price.calls))
    Quiet(words.of(R.string.md_pe_old_about))
    when (old.note) {
        OldNote.Dearer -> Quiet(words.of(R.string.md_pe_old_dearer), warns = true, heard = true)
        OldNote.Stopped -> Quiet(words.of(R.string.md_pe_old_stopped), heard = true)
        null -> Unit
    }
    Quiet("${words.count(R.plurals.md_pe_minutes, calls.price.minutes)} · ${usd(calls.price.usd)}")
    if (offer != null) {
        // The yes is to what stands on this button, so exactly that goes with it.
        EchoButton(
            words.drawn(words.of(R.string.md_pe_old_yes, words.count(R.plurals.md_pe_calls, offer.calls), usd(offer.usd))),
            {
                press {
                    old.read(offer)
                    null
                }
            },
            kind = EchoButtonKind.Secondary,
            enabled = !old.busy && !old.unsure
        )
    }
    val left = usd(calls.creditsLeft)
    when {
        old.unsure -> Quiet(words.of(R.string.md_pe_old_unsure), warns = true, heard = true)

        offer != null -> {
            if (offer.calls < calls.price.calls) Quiet(words.of(R.string.md_pe_old_newest))
            Quiet(words.of(R.string.md_pe_old_credits, left))
        }

        else -> Quiet(calls.off?.let { words.of(it.line()) } ?: words.of(R.string.md_pe_old_too_little, left), warns = true)
    }
}

@Composable
private fun Going(old: OldCallsNow, calls: OldCalls, press: Press) {
    val words = LocalPeopleWords.current
    Row(horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8), verticalAlignment = Alignment.CenterVertically) {
        EchoProgressRing(calls.done * 100 / (calls.done + calls.waiting).coerceAtLeast(1), size = EchoTokens.Icon.lg)
        Line(words.of(R.string.md_pe_old_going), EchoV2.type.bodyStrong)
    }
    Quiet(words.of(R.string.md_pe_old_far, "${calls.done}", "${calls.waiting}"), heard = true)
    if (calls.asked) {
        EchoButton(
            words.of(R.string.md_pe_old_stop),
            {
                press {
                    old.stop()
                    null
                }
            },
            kind = EchoButtonKind.Secondary,
            enabled = !old.busy
        )
    }
    val held = calls.off?.line() ?: when (calls.waitsFor) {
        "credits" -> R.string.md_pe_old_waits_credits
        "ai" -> R.string.md_pe_old_waits_ai
        else -> null
    }
    Quiet(words.of(held ?: R.string.md_pe_old_leave), warns = held != null)
}

/** A reason that this version does not know still says that they cannot be read now. */
@StringRes
private fun OldCalls.Off.line(): Int = (WhyNot.of(code) ?: WhyNot.NoReader).line

@Composable
private fun Done(calls: OldCalls) =
    Marked(Icons.Outlined.DoneAll, LocalPeopleWords.current.count(R.plurals.md_pe_old_done, calls.done), EchoV2.colors.success)

/** What was not read, and why. */
@Composable
private fun Rest(calls: OldCalls) {
    val words = LocalPeopleWords.current
    for (failed in calls.failed) {
        Quiet(words.count(if (failed.why == "refused") R.plurals.md_pe_old_refused else R.plurals.md_pe_old_try_again, failed.calls))
    }
    if (calls.leftOut > 0 && calls.price.calls > 0) Quiet(words.count(R.plurals.md_pe_old_left_out, calls.leftOut))
}

/** What a card says first, with its sign; [ink]: the colour of what it means. */
@Composable
internal fun Titled(icon: ImageVector, text: String, ink: Color? = null) =
    Row(horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8), verticalAlignment = Alignment.CenterVertically) {
        Icon(icon, null, Modifier.size(EchoTokens.Icon.md), tint = ink ?: EchoV2.colors.textSecondary)
        Line(text, EchoV2.type.bodyStrong, color = ink ?: EchoV2.colors.textPrimary)
    }

/** A small line; one that is [heard] is read out when it changes. */
@Composable
private fun Quiet(text: String, warns: Boolean = false, heard: Boolean = false) = Line(
    text,
    EchoV2.type.meta,
    if (heard) Modifier.semantics { liveRegion = LiveRegionMode.Polite } else Modifier,
    color = if (warns) EchoV2.colors.warning else EchoV2.colors.textSecondary
)

/** One recording at a time. What was said in it counts for nothing before the answer, and "Not sure" is an answer. */
@Composable
internal fun WhichOneIsYou(asked: WhichVoice, old: OldCallsNow, press: Press) {
    val words = LocalPeopleWords.current
    val answer = { voice: String? -> press { if (old.iAm(asked, voice)) R.string.md_pe_saved else null } }
    CardBox(onOpen = null, strong = true) {
        Column(verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s8)) {
            Titled(EchoIcons.Mic, words.of(R.string.md_pe_which))
            val call = listOfNotNull(asked.name?.ifBlank { null }?.let(::own), asked.at?.let(words::day))
            if (call.isNotEmpty()) Quiet(call.joinToString(" · "))
            // Being read once more costs money, so the sum stands on what is pressed.
            val me = if (asked.usd > 0) words.of(R.string.md_pe_which_me_paid, usd(asked.usd)) else words.of(R.string.md_pe_which_me)
            for (voice in asked.voices) Voice(me, voice, enabled = !old.busy && !old.unsure) { answer(voice.voice) }
            Quiet(words.of(R.string.md_pe_which_about))
            EchoButton(
                words.of(R.string.md_pe_which_not),
                { answer(null) },
                kind = EchoButtonKind.Quiet,
                enabled = !old.busy && !old.unsure
            )
        }
    }
}

@Composable
private fun Voice(me: String, voice: WhichVoice.Voice, enabled: Boolean, onMe: () -> Unit) {
    val c = EchoV2.colors
    val shape = RoundedCornerShape(EchoTokens.Phone.rowRadius)
    Column(
        Modifier
            .fillMaxWidth()
            .clip(shape)
            .background(c.bgSubtle)
            .border(EchoTokens.Border.hairline, c.borderDefault, shape)
            .clickable(enabled = enabled, role = Role.Button, onClick = onMe)
            .heightIn(min = EchoTokens.Layout.controlTouchMin)
            .padding(EchoTokens.Space.s12),
        verticalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4)
    ) {
        Line(me, EchoV2.type.label, color = if (enabled) c.accentText else c.textDisabled)
        for (line in voice.lines) {
            val language = line.language?.ifBlank { null } ?: shownLanguage(line.text)
            Line("“${line.text}”", EchoV2.type.body, Modifier.fillMaxWidth(), saidIn = language)
        }
    }
}
