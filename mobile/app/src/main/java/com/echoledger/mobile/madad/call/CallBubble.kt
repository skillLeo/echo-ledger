package com.echoledger.mobile.madad.call

import androidx.compose.foundation.background
import androidx.compose.foundation.gestures.detectDragGestures
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.unit.Dp
import com.echoledger.mobile.madad.CallActions
import com.echoledger.mobile.madad.CallAround
import com.echoledger.mobile.madad.CallCommand
import com.echoledger.mobile.madad.CallFeed
import com.echoledger.mobile.madad.CallLook
import com.echoledger.mobile.madad.CallNow
import com.echoledger.mobile.madad.CallPicker
import com.echoledger.mobile.madad.CallScreen
import com.echoledger.mobile.madad.CaptionLines
import com.echoledger.mobile.madad.CheckCard
import com.echoledger.mobile.madad.Edge
import com.echoledger.mobile.madad.Letters
import com.echoledger.mobile.madad.NameAdds
import com.echoledger.mobile.madad.SignButton
import com.echoledger.mobile.madad.WithWhom
import com.echoledger.mobile.madad.Word
import com.echoledger.mobile.madad.asksWho
import com.echoledger.mobile.madad.cardText
import com.echoledger.mobile.madad.keeper.Follower
import com.echoledger.mobile.madad.noChecksText
import com.echoledger.mobile.recording.PillEvent
import com.echoledger.mobile.ui.v2.components.EchoIcons
import com.echoledger.mobile.ui.v2.components.ShareCapture
import com.echoledger.mobile.ui.v2.components.ShareCaptureButton
import com.echoledger.mobile.ui.v2.components.shareCaptureBorder
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import kotlinx.coroutines.flow.StateFlow

/** What the caption bubble needs to show a call with its checks in place of the captions of before. */
internal class CallBubble(
    val calls: StateFlow<CheckedCall?>,
    /** The language the app is read in. */
    val language: () -> String,
    /** A tap that is the recording's, as on the recording controls. */
    val tap: (PillEvent) -> Unit,
    val mark: () -> Unit,
    /** Who the call can be with; null: it is not asked here. */
    val people: CallPeople? = null,
    /** "Add this name" on a word of the captions; null: it is not offered here. */
    val names: CallNames? = null
)

/** What the bubble's window knows. */
internal class BubbleWindow(
    /** The whole screen, or the small window over the call's app. */
    val full: Boolean,
    /** How high the small one's captions are. They never move the window: a new line takes the place of the oldest. */
    val captions: Dp,
    val hidden: Boolean,
    val share: ShareCapture?,
    val elapsedMs: () -> Long,
    /** Stop waits for its second tap. */
    val stopAgain: Boolean,
    val dragBy: (Float, Float) -> Unit,
    val size: (full: Boolean) -> Unit,
    val close: () -> Unit,
    /** Whether somebody can type in it now. Else the keyboard stays with the call's app. */
    val typing: (Boolean) -> Unit = {}
)

/** The messages of [call] as the screen has them. It follows for as long as it is drawn. */
@Composable
internal fun followed(call: CheckedCall): CallNow {
    val follows = remember(call) { Follows(call) }
    DisposableEffect(follows) { onDispose(follows::close) }
    val now by follows.feed.now.collectAsState()
    return now
}

private class Follows(private val call: CheckedCall) {
    val feed: CallFeed = CallFeed { from -> call.follow(screen, from?.toLong(), LINES.takeIf { from == null }) }
    private val screen: Follower = Follower { message ->
        feed.take(message.json)
        true
    }

    init {
        call.follow(screen, lines = LINES)
    }

    fun close() {
        call.leave(screen)
        feed.close()
    }

    private companion object {
        /** So many lines of a long call are there at once when the bubble opens in the middle of it. */
        const val LINES = 200
    }
}

/** The call in the bubble: small over the call's app, or the whole screen of it. */
@Composable
internal fun CallBubbleBody(now: CallNow, bubble: CallBubble, actions: CallActions, window: BubbleWindow) {
    val people = bubble.people
    // The record takes a pick only while the call runs.
    val runs = now.state?.state == "live" || now.state?.state == "paused"
    val send = remember(actions, people, runs) { actions.asking(people?.takeIf { runs }?.let { it::open }) }
    val list = people?.now?.collectAsState()?.value
    val picker = if (people != null && list?.open == true && runs) picker(people, list, now, actions) else null
    if (people != null) Asked(people, picker != null, runs, window)
    val around = CallAround(window.hidden, ASSISTANT, window.elapsedMs, person = now.state?.fileId?.let { list?.names?.get(it) })
    if (window.full) {
        val file = now.state?.fileId
        val names = remember(bubble.names, file, runs) { bubble.names?.takeIf { runs }?.let { NameAdds(file, it::add, window.typing) } }
        Column(Modifier.fillMaxSize().background(CallLook.colors.app.bgCanvas)) {
            CallScreen(now, around, send, Modifier.weight(1f), picker, names)
            if (window.stopAgain) Warned(CallLook.words.word("phone.stopAgain"))
        }
        return
    }
    val shape = RoundedCornerShape(EchoTokens.Phone.cardRadius)
    val app = CallLook.colors.app
    Column(Modifier.fillMaxWidth().clip(shape).background(app.bgCanvas).shareCaptureBorder(window.hidden, shape)) {
        BubbleHead(now, around, send, window)
        val noChecks = now.state?.takeIf { it.state == "live" && it.checks != "on" }
        when {
            now.state?.state == "paused" -> Warned(CallLook.words.word("window.pausedStrip"))
            now.state?.captions == "reconnecting" -> Warned(CallLook.words.word("window.crashed"))
            noChecks != null -> Warned(noChecksText(noChecks))
        }
        // What needs a tap in the lines, and the sentence to read out, needs the whole screen: here it would cover the lines.
        CaptionLines(now.lines, now.state, Modifier.fillMaxWidth().height(window.captions), asks = false)
        val name = now.state?.sides?.them?.name
        val card = now.card
        val about = card?.why?.let { why -> now.lines.lastOrNull { it.line.id == why.lineId }?.line }
        val words = CallLook.words
        val text = remember(card, words, name, about, window.hidden) { card?.let { cardText(it, words, name, about, window.hidden) } }
        if (card != null && text != null) {
            Edge()
            // A warning is never cut off: what does not fit is reached by a swipe.
            Box(
                Modifier.fillMaxWidth().heightIn(max = window.captions).verticalScroll(rememberScrollState()).padding(EchoTokens.Space.s8)
            ) {
                CheckCard(card, text, send)
            }
        }
    }
}

private fun picker(people: CallPeople, list: CallPeople.Now, now: CallNow, actions: CallActions): CallPicker {
    val pick = { id: String? ->
        actions.send(CallCommand.pickFile(id))
        people.close()
    }
    return CallPicker(list.people, list.failed, now.state?.fileId, pick, { name -> people.add(name, pick) }, people::again, people::close)
}

/** The question needs the whole screen and the keyboard. After it the window is as it was. */
@Composable
private fun Asked(people: CallPeople, isAsked: Boolean, runs: Boolean, window: BubbleWindow) {
    var wasSmall by remember { mutableStateOf(false) }
    LaunchedEffect(isAsked) {
        if (isAsked) wasSmall = !window.full
        if (wasSmall) window.size(isAsked)
    }
    LaunchedEffect(runs) { if (!runs) people.close() }
    val types = isAsked && window.full
    DisposableEffect(types) {
        if (types) window.typing(true)
        onDispose { if (types) window.typing(false) }
    }
    // The window is closed, or the words of the call are hidden: the names go with them.
    DisposableEffect(people) { onDispose(people::close) }
}

/** Who it is, and the ways out. The whole of it moves the window. */
@Composable
private fun BubbleHead(now: CallNow, around: CallAround, send: CallActions, window: BubbleWindow) {
    val words = CallLook.words
    val app = CallLook.colors.app
    Row(
        Modifier
            .fillMaxWidth()
            .background(CallLook.colors.panel)
            .pointerInput(Unit) {
                detectDragGestures { change, by ->
                    change.consume()
                    window.dragBy(by.x, by.y)
                }
            }
            .padding(start = EchoTokens.Space.s12),
        horizontalArrangement = Arrangement.spacedBy(EchoTokens.Space.s4),
        verticalAlignment = Alignment.CenterVertically
    ) {
        val live = now.state?.state == "live"
        Box(Modifier.size(EchoTokens.Component.statusDotSize).background(if (live) app.record else app.textSecondary, CircleShape))
        Box(Modifier.weight(1f).asksWho(send), contentAlignment = Alignment.CenterStart) {
            WithWhom(now.state, around, send, EchoTokens.Phone.callStatus, nobody = "bar.3")
        }
        // In the call's plain letters, as the name beside it: Nastaliq would need the whole height of the bar.
        val letters = Letters.plain(words.code).of(EchoTokens.Phone.callStatus, words.code)
        window.share?.let {
            val state = words.word(if (it.hidden) "side.private" else "phone.visible")
            ShareCaptureButton(it, textStyle = letters, name = words.word("phone.hideWindow"), state = state)
        }
        SignButton(EchoIcons.Expand, words.word("L.max"), app.textPrimary) { window.size(true) }
        SignButton(EchoIcons.Close, words.word("window.close"), app.textPrimary, window.close)
    }
    Edge()
}

@Composable
private fun Warned(text: String) {
    val app = CallLook.colors.app
    Word(
        text,
        EchoTokens.Phone.callNote,
        app.warning,
        Modifier.fillMaxWidth().background(app.warningSoft).padding(horizontal = EchoTokens.Space.s12, vertical = EchoTokens.Space.s4)
    )
}

/** The name of the help on every screen of a call. */
private const val ASSISTANT = "Madad"
