package com.echoledger.mobile.assist

import android.content.Context
import com.echoledger.mobile.EchoLedgerApp
import com.echoledger.mobile.core.Problems
import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.ui.v2.assist.CardV2
import com.echoledger.mobile.ui.v2.assist.MeetingType
import com.echoledger.mobile.ui.v2.shell.UiFlags
import kotlinx.coroutines.launch

/**
 * Call Assistant in one step on the recording under way (the Assistant page's Start now, and since V23-10 the recording
 * notification's Get help on this call): the person's last style, key words for card v2, and on card v2 the card asks
 * what kind of call it is, beginning with the one last picked there.
 */
object AssistQuickStart {
    /** The kind of call last picked on card v2, kept on this phone. */
    fun lastType(context: Context): MeetingType? =
        MeetingType.from(context.getSharedPreferences(CardV2.PREFS, Context.MODE_PRIVATE).getString(CardV2.LAST_TYPE, null))

    /** Keeps [type] as the one to start with next time. */
    fun keepType(context: Context, type: MeetingType) {
        context.getSharedPreferences(CardV2.PREFS, Context.MODE_PRIVATE).edit().putString(CardV2.LAST_TYPE, type.wire).apply()
    }

    suspend fun start(app: EchoLedgerApp, endOther: Boolean = false): AssistHub.Start {
        val graph = app.graph
        val api = graph.api() ?: return AssistHub.Start.Failed(Problems.SIGN_IN)
        val settings = graph.settings.current()
        val cardV2 = settings.uiFlags[UiFlags.CARD_V2] == true
        // A prep armed for this call is used: after a restart its arm is read again first.
        AssistHub.rearmFromServer(api)
        return AssistHub.start(
            api,
            settings.relayPins,
            graph.scope,
            endOther = endOther,
            remembered = AssistChoice.of(settings.assistHintLevel, settings.assistThinking),
            cardV2 = cardV2,
            askType = cardV2,
            startType = if (cardV2) lastType(app) else null,
            onChosen = { choice ->
                graph.scope.launch {
                    graph.settings.update { it.copy(assistHintLevel = choice.hintLevel?.wire, assistThinking = choice.thinking?.wire) }
                }
            }
        )
    }

    /**
     * What the person reads when Get help on this call did not start a session (the start screen's words, in the app's
     * language through [res]); null when it started.
     */
    fun failureWords(res: android.content.res.Resources, result: AssistHub.Start): String? {
        fun said(words: String): String = when (words) {
            AssistHub.NOT_STARTED -> res.getString(com.echoledger.mobile.R.string.v2_assist_not_started)
            Problems.OFFLINE -> res.getString(com.echoledger.mobile.R.string.v2_assist_offline)
            Problems.SERVER -> res.getString(com.echoledger.mobile.R.string.v2_assist_server)
            Problems.SIGN_IN -> res.getString(com.echoledger.mobile.R.string.v2_vm_sign_in_first)
            Problems.CERTIFICATE -> res.getString(com.echoledger.mobile.R.string.v2_assist_certificate)
            else -> words
        }
        return when (result) {
            is AssistHub.Start.Started -> null
            AssistHub.Start.NotSetUp -> res.getString(com.echoledger.mobile.R.string.v2_assist_error_not_set_up)
            AssistHub.Start.Busy -> res.getString(com.echoledger.mobile.R.string.v2_assist_start_busy)
            AssistHub.Start.NoRecording -> res.getString(com.echoledger.mobile.R.string.v2_assist_start_needs_recording)
            is AssistHub.Start.Refused -> said(result.words)
            is AssistHub.Start.Failed -> said(result.words)
            AssistHub.Start.UpdateApp -> res.getString(com.echoledger.mobile.R.string.v2_assist_error_update_app)
            AssistHub.Start.CantConnect -> res.getString(com.echoledger.mobile.R.string.v2_assist_error_cant_connect)
            AssistHub.Start.CaptionsOff -> res.getString(com.echoledger.mobile.R.string.v2_assist_captions_off)
        }
    }

    /** One start at a time from a button that can be pressed again while it runs: a press meanwhile does nothing. */
    class OneAtATime {
        private val busy = java.util.concurrent.atomic.AtomicBoolean(false)

        /** Runs [block] in [scope] unless one is running; false when this press was ignored. */
        fun run(scope: kotlinx.coroutines.CoroutineScope, block: suspend () -> Unit): Boolean {
            if (!busy.compareAndSet(false, true)) return false
            scope.launch {
                try {
                    block()
                } finally {
                    busy.set(false)
                }
            }
            return true
        }
    }

    /** The recording notification's one Call Assistant action (V23-10). */
    enum class NoticeAction { GetHelp, ShowCard }

    /**
     * Which action the recording notification offers, by the state: Show assistant card while a session runs, Get help
     * on this call while none does; nothing without card v2 or the Assistant, or for a voice note.
     */
    fun noticeAction(settings: AppSettings, voiceNote: Boolean, running: Boolean): NoticeAction? {
        val flags = settings.uiFlags
        if (flags[UiFlags.CARD_V2] != true || flags[UiFlags.LIVE_ASSIST] != true) return null
        if (voiceNote) return null
        return if (running) NoticeAction.ShowCard else NoticeAction.GetHelp
    }
}
