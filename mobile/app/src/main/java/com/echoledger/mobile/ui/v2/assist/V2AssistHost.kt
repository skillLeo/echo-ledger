package com.echoledger.mobile.ui.v2.assist

import android.content.ClipData
import android.content.ClipboardManager
import android.content.Context
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.stringResource
import com.echoledger.mobile.R
import kotlinx.coroutines.delay

/**
 * The card on an [AssistAdapter]: replays the session so far, then follows the messages through [AssistCard.reduce],
 * and sends the card's requests, the "shown" reports, the thumbs and reports, and the consent line's copy. This is what the call pill's window
 * hosts once the phone core wires it.
 */
@Composable
fun V2AssistHost(
    adapter: AssistAdapter,
    modifier: Modifier = Modifier,
    startExpanded: Boolean = false,
    /** A report on a suggestion opened or closed: its note needs the keyboard. */
    onReporting: (Boolean) -> Unit = {},
    /** Each new count closes an open report (Back, or the window losing focus). */
    closeReport: Int = 0,
    /** Over other apps: the card's Private or Visible switch ([V2AssistCard]'s share). */
    share: com.echoledger.mobile.ui.v2.components.ShareCapture? = null,
    /** Card v2 (`ca_card_v2`, V23-10): the open card is [V2AssistCardV2]; the small dot stays as it is. */
    cardV2: Boolean = false
) {
    var state by remember(adapter) {
        mutableStateOf(CardState(meetingType = adapter.meetingType, oneClick = adapter.oneClick, cardV2 = cardV2))
    }
    var expanded by remember(adapter) { mutableStateOf(startExpanded) }
    LaunchedEffect(adapter) {
        state = AssistCard.reduce(adapter.snapshot(), state)
        adapter.messages.collect { state = AssistCard.reduce(state, it) }
    }
    // The card's own steps go on the card now and into the session's history, so a card opened later shows the same.
    val own = { message: AssistMessage ->
        state = AssistCard.reduce(state, message)
        adapter.recordLocal(message)
    }
    // The plan's line goes its time after it came, whether the card is open, small, or drawn at all in between.
    val hintSerial = state.hint?.serial
    LaunchedEffect(adapter, hintSerial) {
        if (hintSerial != null) {
            delay(HintCodes.LINE_MS)
            if (state.hint?.serial == hintSerial) own(AssistMessage.HintSeen)
        }
    }
    val context = LocalContext.current
    val consent = stringResource(R.string.v2_assist_consent)
    val copied = stringResource(R.string.cv2_copied)
    // Card v2's chip lines show on its first use on this phone, until a chip or Help me now is pressed.
    val prefs = remember(context) { context.getSharedPreferences(CardV2.PREFS, Context.MODE_PRIVATE) }
    val helpSeen = remember(prefs) { prefs.getBoolean(CardV2.HELP_SEEN, false) }
    // Per session: card v2 with its flag, and for a session whose answers come with key-word marks (asked under the
    // flag), so the marks never reach the old card.
    if ((cardV2 || state.keyWords) && expanded) {
        V2AssistCardV2(
            state = state,
            onExpand = { expanded = it },
            onSend = adapter::send,
            onCopyConsent = {
                context.getSystemService(Context.CLIPBOARD_SERVICE).let { it as? ClipboardManager }
                    ?.setPrimaryClip(ClipData.newPlainText(consent, consent))
            },
            onCopyAnswer = { text ->
                context.getSystemService(Context.CLIPBOARD_SERVICE).let { it as? ClipboardManager }
                    ?.setPrimaryClip(ClipData.newPlainText(copied, text))
            },
            onHint = adapter::setHintLevel,
            modifier = modifier,
            onFeedback = { adapter.answerFeedback(it) },
            onReporting = onReporting,
            closeReport = closeReport,
            share = share,
            firstUse = !helpSeen,
            onHelpSeen = { prefs.edit().putBoolean(CardV2.HELP_SEEN, true).apply() },
            // The kind of call goes to the relay and is kept: the next one-click start begins with it.
            onMeetingType = { type ->
                adapter.setMeetingType(type)
                com.echoledger.mobile.assist.AssistQuickStart.keepType(context, type)
            },
            onShowWaiting = { own(AssistMessage.ShowWaiting) },
            onHintSeen = { own(AssistMessage.HintSeen) },
            onSeePlans = { openPlan(context) }
        )
        return
    }
    V2AssistCard(
        state = state,
        expanded = expanded,
        onExpand = { expanded = it },
        onSend = adapter::send,
        onCopyConsent = {
            context.getSystemService(Context.CLIPBOARD_SERVICE).let { it as? ClipboardManager }
                ?.setPrimaryClip(ClipData.newPlainText(consent, consent))
        },
        onShown = adapter::reportShown,
        modifier = modifier,
        onHint = adapter::setHintLevel,
        onThinking = adapter::setThinking,
        onFeedback = { adapter.answerFeedback(it) },
        onReporting = onReporting,
        closeReport = closeReport,
        share = share
    )
}

/** See plans on card v2's plan line: the app's Plan page (in Settings), over the call. */
internal fun openPlan(context: Context) {
    val open = android.content.Intent(context, com.echoledger.mobile.MainActivity::class.java)
        .putExtra(com.echoledger.mobile.MainActivity.EXTRA_OPEN, com.echoledger.mobile.MainActivity.OPEN_SETTINGS_PREFIX + "plan")
        .addFlags(android.content.Intent.FLAG_ACTIVITY_NEW_TASK or android.content.Intent.FLAG_ACTIVITY_CLEAR_TOP)
    runCatching { context.startActivity(open) }
}
