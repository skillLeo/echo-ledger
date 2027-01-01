package com.echoledger.mobile.account

import com.echoledger.mobile.EchoLedgerApp
import com.echoledger.mobile.assist.AssistHub
import com.echoledger.mobile.assist.EveryCall
import com.echoledger.mobile.assist.ScreenLooks
import com.echoledger.mobile.calls.CallShotsStore
import com.echoledger.mobile.net.StorageWatch
import com.echoledger.mobile.notify.Notifications
import com.echoledger.mobile.overlay.AssistCardWindow
import com.echoledger.mobile.widget.WidgetStateStore
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext

/**
 * What the phone keeps for the person who is signed in, beside the settings
 * ([com.echoledger.mobile.data.SettingsStore.clearPairing], the first step of every sign-out) and what an open page holds.
 */
object LastPerson {
    /**
     * The second step of every sign-out, and of a sign-in over somebody else's: the Library and My views, the notices about
     * their recordings, what was kept of their storage and their minutes, a prep that waited for a call, and words they typed
     * that were not saved. Call Assistant ends with its person, also in the middle of a call ([AssistHub.personLeft]), and its
     * card goes; the recording goes on. Of the pictures picked for calls those of recordings that still wait on this phone
     * stay: they go up together. It can run twice.
     */
    suspend fun forget(app: EchoLedgerApp) {
        val graph = app.graph
        withContext(Dispatchers.Main.immediate) {
            AssistHub.personLeft()
            AssistCardWindow.personLeft()
            ScreenLooks.current()?.forget()
            graph.library.clear()
            graph.views.clear()
            Notifications.forgetAccount(app)
            StorageWatch.forget(app)
            EveryCall.Budget.of(app).forget()
            graph.unsavedLines.forget()
        }
        withContext(Dispatchers.IO) {
            val waiting = graph.recordings.all().filter { it.state != "uploaded" }.map { it.id }
            CallShotsStore.clearAccount(app, waiting.toSet())
        }
    }

    /** At the app's start: a sign-out that Android cut off between its two steps (it closed the app just then) ends now. */
    suspend fun finish(app: EchoLedgerApp) {
        if (app.graph.settings.current().paired) return
        forget(app)
        WidgetStateStore.refresh(app)
    }
}
