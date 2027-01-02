package com.echoledger.mobile.ui.v2.live

import android.content.Context
import android.content.res.Resources
import androidx.core.text.BidiFormatter
import androidx.core.text.TextDirectionHeuristicsCompat
import com.echoledger.mobile.R
import com.echoledger.mobile.calls.CallChoice
import com.echoledger.mobile.calls.SavedAfterClose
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
fun localPerson(rec: LocalRecording): String = rec.title?.takeIf { it.isNotBlank() } ?: rec.callerName?.takeIf { it.isNotBlank() }.orEmpty()

/**
 * Why a recording waits for a choice, when there is more to say than that it waits. Of one that [someoneElses] made on this phone
 * only what became of its Delete.
 */
fun whyWaiting(context: Context, rec: LocalRecording, someoneElses: Boolean = false): Int? = if (!someoneElses &&
    SavedAfterClose.has(context, rec.id)
) {
    R.string.v2_rec_saved_after_close
} else {
    CallChoice.chooseAgainWords(rec)
}

/**
 * The line of a recording that waits for a choice: that EchoLedger was closed in the middle of it and saved it afterwards,
 * or that its Delete was lost, else that it waits for Keep or Discard.
 */
fun waitingWords(context: Context, rec: LocalRecording, someoneElses: Boolean = false): Int =
    whyWaiting(context, rec, someoneElses) ?: R.string.v2_home_waiting_decision
