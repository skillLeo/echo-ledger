package com.echoledger.mobile.ui.v2.assistant

import android.content.res.Resources
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.text.TextStyle
import com.echoledger.mobile.R
import com.echoledger.mobile.assist.AssistHub
import com.echoledger.mobile.core.Problems
import com.echoledger.mobile.ui.v2.library.LibraryModel
import com.echoledger.mobile.ui.v2.theme.EchoV2
import com.echoledger.mobile.ui.v2.theme.screenLocale
import com.echoledger.mobile.util.AppClock
import java.time.Instant
import java.time.ZoneId
import java.time.ZonedDateTime
import java.time.format.DateTimeFormatter
import java.util.Locale

/** The Assistant page's words that aren't one string: times, and why a start didn't happen. */
object AssistantWords {
    /** "20 Dec, 14:05" (or 2:05 pm; "20 Dec 2026, …" in another year) in the screen's language with 0-9 digits. */
    fun whenOf(epochMs: Long, locale: Locale, is24: Boolean, zone: ZoneId = AppClock.zone()): String {
        val at = Instant.ofEpochMilli(epochMs).atZone(zone)
        val day = day(at, locale)
        val time = at.format(DateTimeFormatter.ofPattern(if (is24) "HH:mm" else "h:mm a", locale))
        return LibraryModel.latinDigits("$day, $time")
    }

    private fun day(at: ZonedDateTime, locale: Locale): String =
        at.format(DateTimeFormatter.ofPattern(AppClock.withYear("d MMM", at), locale))

    /** A server time (UTC) in this phone's own time zone ([zone]); null when it can't be read. */
    fun whenOf(iso: String, locale: Locale, is24: Boolean, zone: ZoneId = AppClock.zone()): String? =
        PrepRules.epochOf(iso)?.let { whenOf(it, locale, is24, zone) }

    /** "22 Dec" ("22 Dec 2026" in another year), as [whenOf] says it; null when it can't be read. */
    fun dayOf(iso: String, locale: Locale, zone: ZoneId = AppClock.zone()): String? = PrepRules.epochOf(iso)?.let {
        LibraryModel.latinDigits(day(Instant.ofEpochMilli(it).atZone(zone), locale))
    }

    /** A prep's time as the hub shows it. */
    @Composable
    fun whenOf(iso: String): String? {
        val context = LocalContext.current
        return whenOf(iso, screenLocale(), android.text.format.DateFormat.is24HourFormat(context))
    }

    /** Why a session didn't start, in the screen's language (the server's own words stay); null when it started or waits. */
    fun startProblem(res: Resources, result: AssistHub.Start): String? = when (result) {
        is AssistHub.Start.Started, AssistHub.Start.Busy -> null
        AssistHub.Start.NoRecording -> null
        AssistHub.Start.NotSetUp -> res.getString(R.string.v2_assist_error_not_set_up)
        AssistHub.Start.UpdateApp -> res.getString(R.string.v2_assist_error_update_app)
        AssistHub.Start.CantConnect -> res.getString(R.string.v2_assist_error_cant_connect)
        AssistHub.Start.CaptionsOff -> res.getString(R.string.v2_assist_captions_off)
        is AssistHub.Start.Refused -> own(res, result.words)
        is AssistHub.Start.Failed -> own(res, result.words)
    }

    /** The phone's own English sentences in the screen's language; the server's words as they came. */
    fun own(res: Resources, words: String): String = when (words) {
        AssistHub.NOT_STARTED -> res.getString(R.string.v2_assist_not_started)
        AssistHub.PRACTICE_DURING_RECORDING -> res.getString(R.string.ca_pr_during_recording)
        Problems.OFFLINE -> res.getString(R.string.v2_assist_offline)
        Problems.SERVER -> res.getString(R.string.v2_assist_server)
        Problems.SIGN_IN -> res.getString(R.string.v2_vm_sign_in_first)
        Problems.CERTIFICATE -> res.getString(R.string.v2_assist_certificate)
        else -> words
    }
}

/**
 * Words people wrote or said, or Get ready and practice wrote, in [style]: the line takes its direction from its words,
 * so an English answer keeps its full stop at the end on the Urdu screens (and its Latin face there).
 */
@Composable
internal fun Words(text: String, style: TextStyle, modifier: Modifier = Modifier, color: Color = EchoV2.colors.textPrimary) {
    Text(text, style = EchoV2.type.content(text, style), color = color, modifier = modifier)
}

/** [text] kept in its own direction inside a line of the other (where no text style can say it: a field's label). */
internal fun isolated(text: String): String = "\u2068$text\u2069"
