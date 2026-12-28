package com.echoledger.mobile.madad.call

import com.echoledger.mobile.madad.ear.EarLanguages
import com.echoledger.mobile.madad.ear.SideLanguages
import com.echoledger.mobile.madad.keeper.Recorded

/** The languages the live engine's own translations can be in (docs/MADAD_API.md, `ear1`). */
private val INTO = setOf("ar", "ur", "en")

/**
 * What our user speaks; null: nobody knows. They may speak a language of their own and have it translated, so the call's says
 * something about them only when they read it too.
 */
internal fun oursOf(now: Recorded): String? = now.speaks?.takeIf { it == now.reads }

/** A language as the server takes one in a ticket (`CallTicketController`). */
private val NAMED = Regex("[a-z]{2,3}(-[A-Z][a-z]{3})?(-([A-Z]{2}|[0-9]{3}))?")

/**
 * [language] for a call's ticket; null: nobody knows. Any language is named, also one that Madad has no ear for: the server
 * opens each one alone, and one that nobody named could be any of them.
 */
internal fun inTicket(language: String?): String? = language?.takeIf { it in INTO && NAMED.matches(it) }

/**
 * What the call's streams are asked for: the other people's words in the language our user reads, and ours in theirs.
 * Theirs is the one the call is set to, else the one our user reads: exactly as the record of the call has both sides
 * ([com.echoledger.mobile.madad.keeper.KeptCall]) and as the computer asks, because the engine never says into which
 * language it translated. Null: it can't write one of the two, and the relay translates every line.
 */
internal fun languagesOf(now: Recorded): EarLanguages? {
    val into = now.speaks ?: now.reads
    if (into !in INTO || now.reads !in INTO) return null
    val ours = oursOf(now)
    return EarLanguages(
        me = SideLanguages(ours, now.picked && ours != null, into),
        them = SideLanguages(now.speaks, now.picked && now.speaks != null, now.reads)
    )
}
