package com.echoledger.mobile.ui

import android.content.Context
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.gestures.detectHorizontalDragGestures
import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.Pause
import androidx.compose.material.icons.outlined.PlayArrow
import androidx.compose.material.icons.rounded.Forward10
import androidx.compose.material.icons.rounded.Pause
import androidx.compose.material.icons.rounded.PlayArrow
import androidx.compose.material.icons.rounded.Replay10
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.FilledIconButton
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButtonDefaults
import androidx.compose.material3.Slider
import androidx.compose.material3.SliderDefaults
import androidx.compose.material3.Text
import androidx.compose.material3.minimumInteractiveComponentSize
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableLongStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.semantics.ProgressBarRangeInfo
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.progressBarRangeInfo
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.setProgress
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.media3.common.AudioAttributes
import androidx.media3.common.C
import androidx.media3.common.MediaItem
import androidx.media3.common.PlaybackException
import androidx.media3.common.Player
import androidx.media3.exoplayer.ExoPlayer
import com.echoledger.mobile.core.TranscriptText
import com.echoledger.mobile.ui.design.BarIcon
import com.echoledger.mobile.ui.design.ButtonKind
import com.echoledger.mobile.ui.design.EchoButton
import com.echoledger.mobile.ui.design.EchoFilterChip
import com.echoledger.mobile.ui.design.Spinner
import com.echoledger.mobile.ui.design.tabular
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch

/**
 * Streams a recording from its temporary signed URL (docs/API.md "GET /api/sessions/{id}" -> playback_url) with
 * Media3 ExoPlayer, which handles FLAC/Opus/WAV over HTTPS with range requests. The server decrypts on the fly;
 * nothing is written to the phone. A link that ran out while the page was open (403) is asked for again ([freshUrl]) and
 * playback goes on at the same spot, playing or paused as it was.
 */
@Stable
class RecordingPlayerState(context: Context, private val scope: kotlinx.coroutines.CoroutineScope? = null) {
    /** Asks the server for a new signed link for this recording (the page sets it); null: none can be had. */
    var freshUrl: (suspend () -> String?)? = null

    /** When the link was last asked for again (elapsed ms): a new link that also fails soon after is an error. */
    private var refreshedAt: Long? = null

    private val player: ExoPlayer = ExoPlayer.Builder(context).build().apply {
        setAudioAttributes(
            AudioAttributes.Builder().setUsage(C.USAGE_MEDIA).setContentType(C.AUDIO_CONTENT_TYPE_SPEECH).build(),
            true
        )
        addListener(object : Player.Listener {
            override fun onPlaybackStateChanged(state: Int) {
                ready = state == Player.STATE_READY || state == Player.STATE_BUFFERING
                if (state == Player.STATE_READY && duration > 0) durationMs = duration
                if (state == Player.STATE_ENDED) {
                    playing = false
                    endSlow()
                }
            }

            // Not when the sound only stops to load more.
            override fun onPlayWhenReadyChanged(playWhenReady: Boolean, reason: Int) {
                if (!playWhenReady) endSlow()
            }

            override fun onIsPlayingChanged(isPlaying: Boolean) {
                playing = isPlaying
                if (duration > 0) durationMs = duration
            }

            // Some files (an Ogg stream without an index) report their length only later.
            override fun onTimelineChanged(timeline: androidx.media3.common.Timeline, reason: Int) {
                if (duration > 0) durationMs = duration
            }

            override fun onPlayerError(error: PlaybackException) = failed(error)
        })
    }

    /** A playback error: a link that ran out is asked for again once a while, anything else is said. */
    internal fun failed(problem: PlaybackException, now: Long = android.os.SystemClock.elapsedRealtime()) {
        val fresh = freshUrl
        val scope = scope
        if (fresh == null || scope == null || !PlayerLinks.expired(problem) || !PlayerLinks.mayAskAgain(refreshedAt, now)) {
            error = CANT_PLAY
            return
        }
        refreshedAt = now
        val at = player.currentPosition.coerceAtLeast(0)
        val play = player.playWhenReady
        scope.launch {
            val url = runCatching { fresh() }.getOrNull()
            if (url == null) error = CANT_PLAY else resume(url, at, play)
        }
    }

    /** Goes on with [url] at [atMs], playing or paused as before. */
    private fun resume(url: String, atMs: Long, play: Boolean) {
        error = null
        player.setMediaItem(MediaItem.fromUri(url), atMs)
        player.prepare()
        player.playWhenReady = play
        positionMs = atMs
    }

    /** The link the player streams now (tests). */
    internal val streaming: String? get() = player.currentMediaItem?.localConfiguration?.uri?.toString()

    /** Where the player is now (tests). */
    internal val at: Long get() = player.currentPosition

    var ready by mutableStateOf(false)
        private set
    var playing by mutableStateOf(false)
        private set
    var positionMs by mutableLongStateOf(0L)
        private set
    var durationMs by mutableLongStateOf(0L)
        private set

    /** The recording's length as the library knows it, shown until the player reports its own. */
    var knownMs by mutableLongStateOf(0L)

    /** What the player shows as the whole length: never 0:00 for a recording whose length is known (since v1.5). */
    val totalMs: Long get() = if (durationMs > 0) durationMs else knownMs
    var error by mutableStateOf<String?>(null)
        private set
    var speed by mutableFloatStateOf(1f)
        private set
    var skipSilence by mutableStateOf(false)
        private set

    /** Playback speed 0.5-2x (B6). */
    fun changeSpeed(value: Float) {
        slowEndMs = null
        speed = value.coerceIn(0.5f, 2f)
        player.setPlaybackSpeed(speed)
    }

    /** Where a line that is heard again, slower, ends; null: nothing is. */
    private var slowEndMs: Long? = null

    /** "Listen again": this line once more, slower and with the same voice. It stops at its end, and the chosen speed is back. */
    fun listenAgain(startMs: Long, endMs: Long) {
        seekTo(startMs)
        // A line without a length still gets a moment to be heard.
        slowEndMs = maxOf(endMs, startMs + 1_000)
        player.setPlaybackSpeed(SLOWER)
    }

    private fun endSlow() {
        if (slowEndMs == null) return
        slowEndMs = null
        player.setPlaybackSpeed(speed)
    }

    /** How fast it plays now, and whether it is to play (tests). */
    internal val pace: Float get() = player.playbackParameters.speed
    internal val voice: Float get() = player.playbackParameters.pitch
    internal val goesOn: Boolean get() = player.playWhenReady

    /** The player's own silence skipping (B6); Media3 marks the switch as unstable API. */
    @androidx.annotation.OptIn(markerClass = [androidx.media3.common.util.UnstableApi::class])
    fun changeSkipSilence(on: Boolean) {
        skipSilence = on
        player.skipSilenceEnabled = on
    }

    /** Jumps by [deltaMs] without starting playback. */
    fun jump(deltaMs: Long) {
        endSlow()
        val target = (player.currentPosition + deltaMs).coerceAtLeast(0)
        player.seekTo(target)
        positionMs = target
    }

    fun load(url: String) {
        endSlow()
        error = null
        ready = false
        positionMs = 0
        durationMs = 0
        player.setMediaItem(MediaItem.fromUri(url))
        player.prepare()
    }

    fun toggle() {
        if (player.playbackState == Player.STATE_ENDED) player.seekTo(0)
        if (player.isPlaying) player.pause() else player.play()
    }

    fun seekTo(ms: Long) {
        endSlow()
        player.seekTo(ms.coerceAtLeast(0))
        positionMs = ms.coerceAtLeast(0)
        player.play()
    }

    fun refreshPosition() = heardTo(player.currentPosition.coerceAtLeast(0))

    /** The sound is at [ms]. A line that is heard again stops at its end, and the pause gives the speed back. */
    internal fun heardTo(ms: Long) {
        positionMs = ms
        slowEndMs?.let { if (ms >= it) player.pause() }
    }

    fun release() = player.release()

    companion object {
        const val CANT_PLAY = "This recording could not be played. Go back and open it again."

        /** How fast "Listen again" plays a line. */
        const val SLOWER = 0.8f
    }
}

/** Whether a playback error is a signed link that ran out, and how often a new one is asked for (pure). */
object PlayerLinks {
    /** A new link that fails again within this long is an error, never another ask (no loop). */
    const val ASK_AGAIN_AFTER_MS = 30_000L

    /** The server answered 403: the signed link ran out while the page was open. */
    @androidx.annotation.OptIn(markerClass = [androidx.media3.common.util.UnstableApi::class])
    fun expired(error: Throwable): Boolean = generateSequence(error) { it.cause }.take(8).any {
        it is androidx.media3.datasource.HttpDataSource.InvalidResponseCodeException && it.responseCode == 403
    }

    fun mayAskAgain(lastAt: Long?, now: Long): Boolean = lastAt == null || now - lastAt >= ASK_AGAIN_AFTER_MS
}

@Composable
fun rememberRecordingPlayer(url: String?): RecordingPlayerState {
    val context = LocalContext.current
    val scope = androidx.compose.runtime.rememberCoroutineScope()
    val state = remember { RecordingPlayerState(context.applicationContext, scope) }
    LaunchedEffect(url) { if (url != null) state.load(url) }
    LaunchedEffect(state.playing) {
        while (state.playing) {
            state.refreshPosition()
            delay(200)
        }
    }
    DisposableEffect(Unit) { onDispose { state.release() } }
    return state
}

/**
 * In the docked player's place of a recording somebody sent: [words] say why there is nothing to play. [onRetry]: only an answer
 * did not come, and it can be asked for again.
 */
@Composable
fun NothingToPlay(words: String, modifier: Modifier = Modifier, onRetry: (() -> Unit)? = null) {
    val c = LocalEchoColors.current
    Column(modifier.fillMaxWidth().background(c.surface).navigationBarsPadding()) {
        HorizontalDivider(thickness = 1.dp, color = c.border)
        Row(Modifier.padding(horizontal = Space.screen), verticalAlignment = Alignment.CenterVertically) {
            Text(
                words,
                style = LocalEchoType.current.labelM,
                color = c.textMuted,
                modifier = Modifier.weight(1f).padding(vertical = Space.s4)
            )
            onRetry?.let { EchoButton("Retry", it, kind = ButtonKind.Text) }
        }
    }
}

/**
 * The docked player (since v1.3): a thin scrubber you can tap or drag, the times in tabular digits, −10 s, a 48 dp
 * play/pause in brand, +10 s and the speed chip (one tap steps through [PLAYER_SPEEDS]). Sits at the bottom of the
 * recording page, above the system bar.
 */
@Composable
fun RecordingPlayer(state: RecordingPlayerState, modifier: Modifier = Modifier) {
    val c = LocalEchoColors.current
    val type = LocalEchoType.current
    val enabled = state.ready && state.error == null
    Column(modifier.fillMaxWidth().background(c.surface).navigationBarsPadding()) {
        HorizontalDivider(thickness = 1.dp, color = c.border)
        // P-033: the scrubber's 48 dp band takes the place of the gap above it.
        Scrubber(state, enabled, Modifier.fillMaxWidth().padding(horizontal = Space.screen))
        Row(
            Modifier.fillMaxWidth().height(64.dp).padding(horizontal = Space.s2),
            verticalAlignment = Alignment.CenterVertically
        ) {
            Text(
                "${TranscriptText.stamp(state.positionMs)} / ${TranscriptText.stamp(state.totalMs)}",
                style = type.labelM.tabular(),
                color = c.textMuted,
                modifier = Modifier.padding(start = Space.s2).weight(1f)
            )
            BarIcon(Icons.Rounded.Replay10, "Back 10 seconds", { state.jump(-10_000) }, tint = if (enabled) c.text else c.textFaint)
            Box(
                Modifier.size(48.dp).clip(CircleShape).background(if (enabled) c.accentStrong else c.surface2)
                    .clickable(enabled = enabled, role = Role.Button) { state.toggle() },
                contentAlignment = Alignment.Center
            ) {
                when {
                    state.error == null && !state.ready -> Spinner(18.dp, c.textMuted)
                    state.playing -> Icon(Icons.Rounded.Pause, contentDescription = "Pause", tint = c.onAccent)
                    else -> Icon(Icons.Rounded.PlayArrow, contentDescription = "Play", tint = if (enabled) c.onAccent else c.textFaint)
                }
            }
            BarIcon(Icons.Rounded.Forward10, "Forward 10 seconds", { state.jump(10_000) }, tint = if (enabled) c.text else c.textFaint)
            Box(Modifier.weight(1f), contentAlignment = Alignment.CenterEnd) {
                val speed = if (state.speed % 1f == 0f) "${state.speed.toInt()}×" else "${state.speed}×"
                EchoFilterChip(
                    speed,
                    active = state.speed != 1f,
                    onClick = {
                        val next = PLAYER_SPEEDS.getOrElse(PLAYER_SPEEDS.indexOf(state.speed) + 1) { PLAYER_SPEEDS.first() }
                        state.changeSpeed(next)
                    },
                    // P-033: a 48 dp target around the 32 dp chip.
                    modifier = Modifier.padding(end = Space.s2)
                        .semantics { contentDescription = "Playback speed $speed" }
                        .minimumInteractiveComponentSize()
                )
            }
        }
        state.error?.let {
            Text(it, style = type.caption, color = c.danger, modifier = Modifier.padding(horizontal = Space.screen, vertical = Space.s1))
        }
    }
}

/**
 * A 2 dp track (played part in brand) with a 12 dp thumb, in a 48 dp band you tap or drag (P-033: it was 20 dp).
 * Internal for its right-to-left test, which can't make a real player ready.
 */
@Composable
internal fun Scrubber(state: RecordingPlayerState, enabled: Boolean, modifier: Modifier) {
    val c = LocalEchoColors.current
    val fraction = if (state.totalMs > 0) (state.positionMs.toFloat() / state.totalMs).coerceIn(0f, 1f) else 0f
    // Right to left (since v1.8.1, bug P-015): the track fills from the right, so a touch counts from the right too.
    val rtl = androidx.compose.ui.platform.LocalLayoutDirection.current == androidx.compose.ui.unit.LayoutDirection.Rtl
    fun seekAt(x: Float, width: Int) {
        if (enabled && width > 0 && state.totalMs > 0) state.seekTo((ScrubberMath.fraction(x, width, rtl) * state.totalMs).toLong())
    }
    Box(
        modifier
            .height(48.dp)
            .pointerInput(enabled, state.totalMs, rtl) {
                detectTapGestures { seekAt(it.x, size.width) }
            }
            .pointerInput(enabled, state.totalMs, rtl) {
                detectHorizontalDragGestures { change, _ -> seekAt(change.position.x, size.width) }
            }
            .semantics {
                contentDescription = "Position"
                progressBarRangeInfo = ProgressBarRangeInfo(fraction, 0f..1f)
                if (enabled) {
                    setProgress { target ->
                        state.seekTo((target.coerceIn(0f, 1f) * state.totalMs).toLong())
                        true
                    }
                }
            },
        contentAlignment = Alignment.CenterStart
    ) {
        Box(Modifier.fillMaxWidth().height(2.dp).background(c.surface3))
        Box(Modifier.fillMaxWidth(fraction).height(2.dp).background(if (enabled) c.accentStrong else c.borderStrong))
        Box(Modifier.fillMaxWidth(fraction), contentAlignment = Alignment.CenterEnd) {
            Box(Modifier.size(12.dp).clip(CircleShape).background(if (enabled) c.accentStrong else c.borderStrong))
        }
    }
}

/** Where on the track a touch at [x] of [width] px is, 0..1 from the start of the recording (since v1.8.1). */
internal object ScrubberMath {
    fun fraction(x: Float, width: Int, rtl: Boolean): Float {
        if (width <= 0) return 0f
        val fromStart = (x / width).coerceIn(0f, 1f)
        return if (rtl) 1f - fromStart else fromStart
    }
}
