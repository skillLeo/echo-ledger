package com.echoledger.mobile.recording

import com.echoledger.mobile.EchoLedgerApp
import com.echoledger.mobile.core.Owner
import com.echoledger.mobile.notify.Notifications
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.collectLatest
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.launch

/**
 * Whether the recording under way may say who it is with: only to the person it began under ([Owner.mayRead]), and to nobody
 * while nobody is signed in. The pill, the recording's notice and the assistant's card ask here. Looked at from outside: the
 * recording knows nothing of it, goes on as it is, and keeps its caller for its own person.
 */
internal object RunningCall {
    private val named = MutableStateFlow(true)
    val namesCaller: StateFlow<Boolean> = named.asStateFlow()

    /** Follows, for the process, what this phone records and who is signed in. */
    fun follow(app: EchoLedgerApp) = app.graph.scope.launch {
        RecordingService.live.map { it.active }.distinctUntilChanged().collectLatest { records ->
            named.value = true
            if (!records) return@collectLatest
            var owner: RecordingOwner? = null
            app.graph.settings.settings.collect { now ->
                val whose = owner ?: RecordingOwner(now).also { owner = it }
                val account = whose.account(now)
                val theirs = now.reader != null && (!whose.left(now) || Owner.mayRead(account, now.reader))
                val before = named.value
                named.value = theirs
                if (before && !theirs) Notifications.recordingNamesNobody(app)
            }
        }
    }
}
