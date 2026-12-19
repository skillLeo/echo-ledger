package com.echoledger.mobile.core

import com.echoledger.mobile.data.AppSettings
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.booleanOrNull

/**
 * "During calls, keep EchoLedger windows private": the account's `hide_live_words` (docs/API.md "Choices that follow the
 * account", read from `call_rules.preferences` of `GET /api/config`, sent with `PATCH /api/call-rules/preferences`), as
 * the desktop's V23-11 keeps it (behind `ca_privacy_v2`). Pure.
 *
 * The merge rule: the account's value is this phone's default for each new call, and only for new calls
 * ([ShareGuard.setAccountDefault]); a sync in the middle of a call never changes a window, and a window the person showed
 * or hid on itself keeps that choice until it closes or its call ends. A value the person changed here that is still
 * waiting to be sent ([AppSettings.privateCallsPending]) wins over the account's until the server has it.
 *
 * The one-time turn-on (`private_calls_migrated`, account-wide): someone whose live words were shown gets the switch on
 * once, and is told so; marked done either way (here and on the account), so a later choice is never overridden and no
 * other device does it again.
 */
object PrivateCalls {
    const val FLAG = "ca_privacy_v2"
    const val KEY = "hide_live_words"
    const val MIGRATED = "private_calls_migrated"

    /** The account's answer: its switch (on when the server says nothing, the contract's default) and its marker. */
    data class Account(val privateCalls: Boolean, val migrated: Boolean)

    /** What `call_rules.preferences` says; null when the server keeps no choices for the account (the flag is off). */
    fun read(preferences: JsonObject?): Account? {
        preferences ?: return null
        fun flag(key: String, default: Boolean) = (preferences[key] as? JsonPrimitive)?.booleanOrNull ?: default
        return Account(flag(KEY, true), flag(MIGRATED, false))
    }

    /** What this phone keeps after the account's answer, and the keys to send (each on its own). */
    data class Merged(val settings: AppSettings, val send: List<Pair<String, Boolean>>)

    fun merge(local: AppSettings, account: Account): Merged {
        val send = mutableListOf<Pair<String, Boolean>>()
        // A change made here and not yet sent keeps this phone's value; it is sent again.
        var value = local.privateCallsPending ?: account.privateCalls
        local.privateCallsPending?.let { send += KEY to it }
        var migrated = local.privateCallsMigrated
        var notice = local.privateCallsNotice
        if (!migrated) {
            migrated = true
            if (!account.migrated && !value) {
                value = true
                notice = true
                send += KEY to true
            }
            if (!account.migrated) send += MIGRATED to true
        }
        return Merged(
            local.copy(accountPrivateCalls = value, privateCallsMigrated = migrated, privateCallsNotice = notice),
            send.distinctBy { it.first }.map { (k, _) -> k to (if (k == KEY) value else true) }
        )
    }

    /** The person turned the switch: kept here at once, and waiting to be sent until the server has it. */
    fun chosen(local: AppSettings, on: Boolean): AppSettings =
        local.copy(accountPrivateCalls = on, privateCallsPending = on, privateCallsNotice = false)

    /** The default each new call's windows start with: the account's switch, or Private where it isn't kept. */
    fun default(settings: AppSettings): Boolean = settings.accountPrivateCalls ?: true
}
