package com.echoledger.mobile.ui.v2.live

import android.content.res.Resources
import androidx.core.text.BidiFormatter
import androidx.core.text.TextDirectionHeuristicsCompat
import com.echoledger.mobile.R
import com.echoledger.mobile.data.LocalRecording
import com.echoledger.mobile.ui.v2.shell.sourceName
import java.util.Locale

/** "Call with Omar Khan", else the number, else the source ("WhatsApp"), in the screen's language. */
fun afterCallTitle(res: Resources, rec: LocalRecording): String = rec.title?.takeIf { it.isNotBlank() }
    ?: rec.callerName?.takeIf { it.isNotBlank() }?.let { res.getString(R.string.v2_live_call_with, it) }
    ?: rec.callerNumber?.takeIf { it.any(Char::isDigit) }?.let { res.getString(R.string.v2_live_call_with, leftToRight(res, it)) }
    ?: sourceName(res, rec.sourceApp)

/** A phone number kept left to right inside a sentence in any language ("+92 300 …" in Urdu). */
private fun leftToRight(res: Resources, number: String): String =
    BidiFormatter.getInstance(res.configuration.locales[0] ?: Locale.ROOT).unicodeWrap(number, TextDirectionHeuristicsCompat.LTR)

/**
 * Who a recording still on this phone was with, for its avatar's initials: the title typed before Keep, else the
 * caller's name; empty when nobody is known (a number only: the avatar shows the person icon).
 */
fun localPerson(rec: LocalRecording): String =
    rec.title?.takeIf { it.isNotBlank() } ?: rec.callerName?.takeIf { it.isNotBlank() }.orEmpty()

/**
 * The avatar of a recording still on this phone (FIX-07), as a Library row's: the person's initials with the source
 * app's real mark as its badge, from what the phone kept when the recording was made ([sourceApp], [person]), so a
 * waiting, uploading or failed one never falls back to a generic glyph. TalkBack hears the app.
 */
@androidx.compose.runtime.Composable
fun LocalRowAvatar(sourceApp: String, person: String) {
    val res = androidx.compose.ui.platform.LocalContext.current.resources
    com.echoledger.mobile.ui.v2.components.EchoRowAvatar(
        com.echoledger.mobile.core.SourceApp.from(sourceApp),
        person,
        com.echoledger.mobile.core.LibraryKind.fromSource(sourceApp),
        label = sourceName(res, sourceApp)
    )
}
