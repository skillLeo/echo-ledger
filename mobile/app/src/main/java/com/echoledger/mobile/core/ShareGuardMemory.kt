package com.echoledger.mobile.core

import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.data.ServerConfig
import com.echoledger.mobile.data.SettingsStore
import com.echoledger.mobile.net.ApiClient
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
 * other device does it again. Only where the server keeps the marker (its `preferences` name it): a server without it
 * would refuse it and never say it was done, so every new install, cleared phone or restore would turn the switch on
 * again for the whole account. There this phone marks it done for itself and sends nothing.
 */
object PrivateCalls {
    const val FLAG = "ca_privacy_v2"
    const val KEY = "hide_live_words"
    const val MIGRATED = "private_calls_migrated"

    /**
     * The account's answer: its switch (on when the server says nothing, the contract's default) and its marker, null
     * where the server doesn't keep one.
     */
    data class Account(val privateCalls: Boolean, val migrated: Boolean?)

    /** What `call_rules.preferences` says; null when the server keeps no choices for the account (the flag is off). */
    fun read(preferences: JsonObject?): Account? {
        preferences ?: return null
        fun flag(key: String) = (preferences[key] as? JsonPrimitive)?.booleanOrNull
        val migrated = if (MIGRATED in preferences) flag(MIGRATED) ?: false else null
        return Account(flag(KEY) ?: true, migrated)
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
            // Only a server that keeps the marker and says it isn't done yet; otherwise marked here alone.
            if (account.migrated == false) {
                if (!value && local.privateCallsPending == null) {
                    value = true
                    notice = true
                    send += KEY to true
                }
                send += MIGRATED to true
            }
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

    /**
     * The stored settings reach the windows (EchoLedgerApp, at each read and save): the account's switch for each new
     * call ([ShareGuard.setAccountDefault]); nothing before the settings are first read (every window starts Private).
     */
    fun follow(settings: AppSettings?) {
        settings ?: return
        ShareGuard.setAccountDefault(default(settings), kept = settings.accountPrivateCalls != null)
    }
}

/** The account's switch kept in step with the server: read with each config, sent as the person turns it. */
object PrivateCallsSync {
    /**
     * After `GET /api/config`: the merge rule ([PrivateCalls.merge]) under `ca_privacy_v2`; the flag off forgets it.
     * [readFor] is the sign-in the config was read for ([AppSettings.signIns]): a config that lands after another sign-in
     * is the last account's, and is left alone.
     */
    suspend fun follow(store: SettingsStore, api: ApiClient, config: ServerConfig, readFor: Long? = null) {
        if (readFor != null && store.current().signIns != readFor) return
        val account = PrivateCalls.read(config.callRules?.preferences)
        if (config.uiFlags[PrivateCalls.FLAG] != true || account == null) {
            if (store.current().accountPrivateCalls != null) {
                store.update { it.copy(accountPrivateCalls = null, privateCallsPending = null) }
            }
            return
        }
        var send = emptyList<Pair<String, Boolean>>()
        var signIn = 0L
        store.update { local ->
            signIn = local.signIns
            if (readFor != null && local.signIns != readFor) return@update local
            val merged = PrivateCalls.merge(local, account)
            send = merged.send
            merged.settings
        }
        send(store, api, send, signIn)
    }

    /** The person turned "During calls, keep EchoLedger windows private": kept at once, then sent. */
    suspend fun turn(store: SettingsStore, api: ApiClient?, on: Boolean) {
        var signIn = 0L
        store.update {
            signIn = it.signIns
            PrivateCalls.chosen(it, on)
        }
        if (api != null) send(store, api, listOf(PrivateCalls.KEY to on), signIn)
    }

    /**
     * Each key on its own. A switch the server has is no longer waiting; one that failed waits for the next config.
     * The account-wide marker is best effort: a server that doesn't keep it refuses it, and it is not asked again here.
     * Only for the sign-in they were sent for ([signIn]): an answer that lands after another sign-in changes nothing.
     */
    private suspend fun send(store: SettingsStore, api: ApiClient, keys: List<Pair<String, Boolean>>, signIn: Long) {
        for ((key, value) in keys) {
            val sent = runCatching { api.setCallPreference(key, value) }.isSuccess
            if (sent && key == PrivateCalls.KEY) {
                store.update { if (it.signIns == signIn && it.privateCallsPending == value) it.copy(privateCallsPending = null) else it }
            }
        }
    }
}
