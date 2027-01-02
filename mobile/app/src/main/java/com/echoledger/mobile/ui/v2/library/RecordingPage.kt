package com.echoledger.mobile.ui.v2.library

import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import com.echoledger.mobile.core.ItemStatus
import com.echoledger.mobile.core.Problems
import com.echoledger.mobile.core.RecordingSteps
import com.echoledger.mobile.core.ViewChecks
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.ScreenDto
import com.echoledger.mobile.data.SessionMarkerDto
import com.echoledger.mobile.data.SoundKept
import com.echoledger.mobile.data.TranscriptDto
import com.echoledger.mobile.data.TranscriptViewsDto
import com.echoledger.mobile.data.ViewCheckDto
import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.ui.MainViewModel
import com.echoledger.mobile.ui.RecordingPlayerState
import com.echoledger.mobile.ui.ShowAs
import com.echoledger.mobile.ui.TranscriptVersion
import com.echoledger.mobile.ui.previousVersionId
import com.echoledger.mobile.ui.rememberRecordingPlayer
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch

/**
 * What the v2 recording page knows and does, the same as classic's recording page (SessionScreen): the transcript of the
 * chosen version (and its load failure), the recording's details (playback, bookmarks, speaker names), opening it marks
 * it opened, a search match's moment plays once ready, the page follows a recording on its way, and the Show as views
 * (Roman Urdu, Urdu, English) are asked for and written on demand. The logic is classic's, copied, so both pages behave
 * alike; only the drawing is v2's.
 */
@Stable
class RecordingPage internal constructor(
    private val vm: MainViewModel,
    item: LibraryItem,
    val player: RecordingPlayerState,
    private val scope: CoroutineScope,
    private val url: androidx.compose.runtime.MutableState<String?>
) {
    /** The recording as the Library has it now (its status and transcript change while it is open). */
    var item by mutableStateOf(item)
    var transcript by mutableStateOf<TranscriptDto?>(null)
    var loaded by mutableStateOf(false)
    var loadFailed by mutableStateOf(false)
    var attempt by mutableIntStateOf(0)

    /** The recording's temporary playback address (null: no audio, or not read yet). */
    var playbackUrl: String?
        get() = url.value
        set(value) {
            url.value = value
        }

    /** Where its sound is, as its details say; null: not read yet. */
    var sound by mutableStateOf<SoundKept?>(null)

    /** Why its details did not come (the words of Problems); null: they did, or are on their way. */
    var detailProblem by mutableStateOf<String?>(null)
    var bookmarks by mutableStateOf<List<SessionMarkerDto>>(emptyList())

    /** The names given to the speakers. Before [namesKnown], a speaker without one here may well have one. */
    var speakerNames by mutableStateOf<Map<String, String>>(emptyMap())
        private set
    var namesKnown by mutableStateOf(false)
        private set
    var namesFailed by mutableStateOf(false)
        private set

    /** The names as the server just gave them; null when they could not be read, and then the ones known so far stay. */
    fun takeNames(names: Map<String, String>?) {
        if (names != null) {
            speakerNames = names
            namesKnown = true
        }
        namesFailed = !namesKnown
    }

    /** Try again in Speakers, after the names could not be read. */
    suspend fun readNamesAgain() {
        namesFailed = false
        takeNames(vm.sessionDetail(item.id)?.speakerNames)
    }

    /** The primary recording file's size in bytes (Details), null until read. */
    var fileBytes by mutableStateOf<Long?>(null)
    var pendingSeek by mutableStateOf<Long?>(null)
    var shownTitle by mutableStateOf(item.title)
    var version by mutableStateOf(TranscriptVersion.CURRENT)
    internal var detailFor by mutableStateOf<Pair<String, Int>?>(null)
    var screens by mutableStateOf<List<ScreenDto>>(emptyList())

    /**
     * A screen picture's signed link that ran out while the page was open (403): the screens are read again (later
     * pictures use their new links too) and the same picture's new link comes back; null when it can't be had.
     */
    suspend fun freshScreenLink(link: String): String? {
        val old = screens.firstOrNull { it.imageUrl == link || it.thumbUrl == link } ?: return null
        val read = vm.screens(item.id).sortedBy { it.atMs }.takeIf { it.isNotEmpty() } ?: return null
        screens = read
        val now = read.firstOrNull { it.id == old.id } ?: return null
        return if (old.imageUrl == link) now.imageUrl else now.thumbUrl ?: now.imageUrl
    }
    var showAs by mutableStateOf(ShowAs.ORIGINAL)
    var views by mutableStateOf<TranscriptViewsDto?>(null)

    /** The recording's Improve (RTX-01): the job as the server last said, Start, Try again and Cancel. */
    val improver = ImproveTracker(vm, item.id) { this.item.language }

    /** Upload · Transcribe · Improve while it is on its way (current version only). */
    val steps: RecordingSteps.Steps? get() = RecordingSteps.of(item, transcript.takeIf { version == TranscriptVersion.CURRENT })

    /** Nothing was heard: no player, no sharing, no failure card. */
    val noAudio: Boolean get() = ItemStatus.of(item) == ItemStatus.NO_AUDIO || transcript?.errorCode == "no_audio"

    /** The transcript is final and ready: copy, find and export work on it. */
    val canCopy: Boolean get() = transcript?.let { it.status !in IN_PROGRESS && it.status != "failed" && it.segments.isNotEmpty() } == true

    /** The finished final transcript's id, for export; null while there is none. */
    val exportId: String? get() = transcript?.takeIf { it.status == "completed" && it.kind == "final" }?.id

    /** The view on screen as its key, for copy and export in that view; null for the original words. */
    val viewKey: String? get() = showAs.key.takeIf { ShowAs.lines(transcript?.segments.orEmpty(), showAs, views) != null }

    /** The text of each line in the chosen view (null for a line, or all, in the original words). */
    val shown: List<String?>? get() = ShowAs.lines(transcript?.segments.orEmpty(), showAs, views)

    /** What to check in the lines shown ("Check amount"), by line; empty for the original words. */
    val checks: Map<Int, List<ViewCheckDto>> get() = ViewChecks.of(views, viewKey)

    /** The line under the playhead, or -1 before anything played. */
    val activeIndex: Int get() {
        val segments = transcript?.segments.orEmpty()
        return if (player.playing || player.positionMs > 0) segments.indexOfLast { it.startMs <= player.positionMs } else -1
    }

    /** Asks for the recording anew; not its [words]: those that stand there stay, only the details did not come. */
    fun retry(words: Boolean = true) {
        loaded = !words
        detailProblem = null
        attempt++
    }

    /**
     * Show as (since v1.2): the view of the transcript, written by the server the first time it is asked for. That costs, so only
     * a press orders it; otherwise ([pressed] false) the page looks whether it is made or on its way, and else shows its own words.
     */
    fun chooseView(view: ShowAs, pressed: Boolean = true) {
        showAs = view
        val id = transcript?.id ?: return
        if (view == ShowAs.ORIGINAL || views?.status == "ready") return
        val asked = words
        scope.launch {
            var state = vm.transcriptViews(id)
            if (pressed && (state == null || state.status == "none" || state.status == "failed")) {
                // Refused: the server keeps why, and the line under the menu says it.
                state = vm.makeTranscriptViews(id) ?: vm.transcriptViews(id) ?: state
            }
            // Other words came in meanwhile: this is no view of them.
            if (asked != words) return@launch
            views = state
            if (state == null || (!pressed && state.status == "none")) showAs = ShowAs.ORIGINAL
        }
    }

    /** Asks how far the view on its way is. An answer about other words than those of now comes too late. */
    suspend fun readViews() {
        val id = transcript?.id ?: return
        val asked = words
        val read = vm.transcriptViews(id) ?: return
        if (asked == words) views = read
    }

    /** Counts the words the page has had: a view belongs to one transcript as it was at one moment. */
    private var words = 0

    /**
     * The transcript as it is after its words were changed (Edit line, a fix taken). A view made before that has the old
     * words, so it is asked for again; the changed line shows in its own script until the new view is written.
     */
    fun takeChanged(changed: TranscriptDto) {
        words++
        transcript = changed
        views = null
        if (showAs != ShowAs.ORIGINAL) chooseView(showAs, pressed = false)
    }

    /** What the recording shows by [now], sent by the server in the place of an edit: newer words, or another version. */
    fun takeNewer(now: TranscriptDto) {
        if (now.id == transcript?.id) {
            if (now.segments != transcript?.segments) takeChanged(now)
            return
        }
        version = TranscriptVersion.CURRENT
        takeRead(now)
        sentAsNow = now.id
    }

    /** The version the server sent as the one of now ([takeNewer]), perhaps before the Library hears of it. */
    private var sentAsNow by mutableStateOf<String?>(null)

    /** The page shows the recording's text of now, and not a version that is only looked at. */
    val isOfNow: Boolean get() = transcript?.id.let { it != null && (it == item.transcript?.finalTranscriptId || it == sentAsNow) }

    /** What came of a fix of the version [of]. An answer about one that the page does not show any more changes nothing on it. */
    fun takeFix(of: String, came: ApiClient.EditedLine, accepted: Boolean) {
        if (transcript?.id != of) return
        when (came) {
            is ApiClient.EditedLine.Newer -> takeNewer(came.now)

            is ApiClient.EditedLine.Saved -> {
                // After Dismiss the words are others too when another device changed them meanwhile.
                val others = accepted || came.transcript.segments != transcript?.segments
                if (others) takeChanged(came.transcript) else transcript = came.transcript
            }
        }
    }

    /** What came of an edited line, perhaps long after its sheet was closed. A version that is only looked at by now stays. */
    fun takeLine(came: MainViewModel.LineCame) {
        val now = came.now ?: return
        when (transcript?.id) {
            // Still being read: that may be the text from before.
            null -> retry()

            now.id, came.line.line.transcriptId -> takeNewer(now)
        }
    }

    /**
     * The transcript as the server has it now. Another one (Current and Previous, the better one after Improve) starts in
     * its own words, as on the computer, and then opens in its default view.
     */
    fun takeRead(read: TranscriptDto?) {
        if (read?.id != transcript?.id) {
            words++
            views = null
            showAs = ShowAs.ORIGINAL
            sentAsNow = null
        }
        transcript = read
    }

    /** Plays from [ms] once the recording can play (at once when it can). */
    fun playFrom(ms: Long) {
        if (player.ready) {
            player.seekTo(ms)
            if (!player.playing) player.toggle()
        } else {
            pendingSeek = ms
        }
    }

    companion object {
        /** How often the page asks again while a recording is on its way (classic's LIVE_PAGE_REFRESH_MS). */
        const val REFRESH_MS = 5_000L

        val IN_PROGRESS = setOf("pending", "submitted", "processing", "awaiting_device")
    }
}

/** The recording page's state for [item], loaded and kept up to date as classic's page does. */
@Composable
fun rememberRecordingPage(vm: MainViewModel, item: LibraryItem, startAtMs: Long? = null): RecordingPage {
    val scope = rememberCoroutineScope()
    val url = remember(item.id) { mutableStateOf<String?>(null) }
    val player = rememberRecordingPlayer(url.value)
    player.knownMs = item.durationMs ?: 0L
    val p = remember(item.id) { RecordingPage(vm, item, player, scope, url).also { it.pendingSeek = startAtMs } }
    p.item = item
    // A playback link that ran out while the page was open: a new one, and playback goes on at the same spot.
    player.freshUrl = remember(item.id) { suspend { vm.playbackUrl(item.id) } }
    // Opening the page counts as opening the recording (the unopened dot goes away here and on the server).
    LaunchedEffect(item.id) { vm.markOpened(item) }
    // The final transcript's id and status are keys too, so the page loads it as soon as the server has it.
    LaunchedEffect(item.id, p.attempt, p.version, item.transcript?.finalTranscriptId, item.transcript?.finalStatus) {
        val previous = previousVersionId(item).takeIf { p.version == TranscriptVersion.PREVIOUS }
        val id = previous ?: item.transcript?.finalTranscriptId ?: item.transcript?.liveTranscriptId
        // Asked anew with its words still loaded: only the details did not come.
        val keepsWords = p.loaded && p.detailFor != item.id to p.attempt && p.transcript?.id == id
        if (!keepsWords) p.takeRead(id?.let { vm.transcript(it) })
        // Only a finished transcript that does not arrive is a load failure; otherwise its status says more.
        p.loadFailed = id != null && p.transcript == null && (previous != null || item.transcript?.finalStatus == "completed")
        p.loaded = true
        if (p.detailFor == item.id to p.attempt) return@LaunchedEffect
        p.detailFor = item.id to p.attempt
        val read = vm.readDetail(item.id)
        p.detailProblem = read.exceptionOrNull()?.let { Problems.recording(it) }
        val detail = read.getOrNull()
        p.playbackUrl = detail?.playbackUrl
        p.sound = detail?.sound
        p.bookmarks = detail?.markers.orEmpty().sortedBy { it.atMs }
        p.takeNames(detail?.speakerNames)
        p.fileBytes = detail?.recordings?.let { files -> (files.firstOrNull { it.role == "primary" } ?: files.firstOrNull())?.sizeBytes }
            ?.takeIf { it > 0 }
    }
    LaunchedEffect(item.id) { vm.lineCame.collect { if (it.line.recording == item.id) p.takeLine(it) } }
    // The recording's screens (meeting assets): read when the Library says it has any, or doesn't say.
    LaunchedEffect(item.id) { if (item.screenCount != 0) p.screens = vm.screens(item.id).sortedBy { it.atMs } }
    // Opened from a search match: play from that moment once the recording is ready.
    LaunchedEffect(player.ready, p.pendingSeek) {
        val target = p.pendingSeek
        if (player.ready && target != null) {
            player.seekTo(target)
            p.pendingSeek = null
        }
    }
    // The page follows a recording on its way by itself (the Library's live refresh does not run while it is open).
    val following = p.steps?.working == true
    LaunchedEffect(item.id, following) {
        while (following) {
            delay(RecordingPage.REFRESH_MS)
            vm.refreshQuietly()
            val shown = p.transcript
            if (p.version == TranscriptVersion.CURRENT && shown != null && shown.status in RecordingPage.IN_PROGRESS) {
                vm.transcript(shown.id)?.let { p.transcript = it }
            }
        }
    }
    // Improve (RTX-01): the newest job when the page opens, then how far it is every few seconds while it runs; once it is
    // done the Library and the page read the better transcript.
    FollowImprove(p.improver) {
        vm.refreshQuietly().join()
        p.retry()
    }
    // A view being written is asked for again until it is ready.
    LaunchedEffect(p.showAs, p.views?.status, p.transcript?.id) {
        // Asked again until it is written, then the lines swap to it.
        while (p.showAs != ShowAs.ORIGINAL && p.views?.status == "making") {
            delay(ShowAs.POLL_MS)
            p.readViews()
        }
    }
    // Once a view it waited for is written, the server gives an automatic Urdu-script title in Roman Urdu: read it again.
    var waitedForView by remember(item.id) { mutableStateOf(false) }
    LaunchedEffect(p.views?.status) {
        when (p.views?.status) {
            "making" -> waitedForView = true

            "ready" -> if (waitedForView) {
                waitedForView = false
                val before = p.shownTitle
                vm.refreshQuietly().join()
                val now = vm.library.value.firstOrNull { it.id == p.item.id }?.title
                if (now != null && p.shownTitle == before) p.shownTitle = now
            }
        }
    }
    // Open in the default view (Roman Urdu for Urdu): at once when it is made, else as soon as it is (U19).
    LaunchedEffect(p.transcript?.id) { ShowAs.autoView(p.transcript?.views)?.let { p.chooseView(it, pressed = false) } }
    return p
}
