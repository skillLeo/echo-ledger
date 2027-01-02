package com.echoledger.mobile.ui.v2.home

import com.echoledger.mobile.calls.SkippedCalls
import com.echoledger.mobile.core.ReadyChip
import com.echoledger.mobile.data.LibraryItem
import com.echoledger.mobile.data.LocalRecording
import com.echoledger.mobile.recording.LiveRecording
import com.echoledger.mobile.ui.v2.library.LibraryModel
import com.echoledger.mobile.ui.v2.library.RowStatus

/** The status strip (docs/v2/IA.md 1.2): recording now, ready, needs setup, calls off, or voice notes only. */
sealed interface HomeStatus {
    data class Recording(val elapsedMs: Long, val paused: Boolean) : HomeStatus
    data object Ready : HomeStatus
    data object NeedsSetup : HomeStatus
    data object CallsOff : HomeStatus
    data object VoiceOnly : HomeStatus
}

/** One item of the Get started checklist (IA 1.1); [Coach] and [Sample] only on a first day (PR-H06). */
enum class ChecklistItem { Coach, Capture, Permissions, FirstRecording, Language, Sample }

/** What needs the person (IA 1.3), each from data the phone already has. */
sealed interface NeedsAction {
    data class FailedUploads(val ids: List<String>) : NeedsAction
    data class WaitingDecision(val recording: LocalRecording) : NeedsAction
    data class Untranscribed(val count: Int) : NeedsAction
    data class FailedTranscripts(val count: Int) : NeedsAction

    /** Short calls skipped quietly in the last day (each waits a day on the phone to be restored), as the computer's Home. */
    data class Skipped(val count: Int) : NeedsAction

    /** Unread notifications that ask something of the person (ActivityBadge.needsAction), as the computer's Home. */
    data class Notifications(val count: Int) : NeedsAction
}

/** How the recent part stands: loading before the first sync, the error when offline with nothing, empty, or rows. */
enum class RecentState { Loading, Error, Empty, Ready }

/** Everything Home shows, worked out from the view model's state; no Android or Compose. */
data class HomeState(
    val status: HomeStatus,
    /** The checklist's items and whether each is done; empty once all are done (it then goes away). */
    val checklist: List<Pair<ChecklistItem, Boolean>>,
    val needsAction: List<NeedsAction>,
    val recentState: RecentState,
    val recent: List<LibraryItem>,
    val usedMinutes: Long?,
    val monthlyMinutes: Long?
)

/** The facts Home reads: the Ready check's chip and permissions, the recording, the library and the phone's queue. */
data class HomeFacts(
    val chip: ReadyChip,
    val callsPossible: Boolean,
    val captureReady: Boolean,
    val micAllowed: Boolean,
    val notificationsAllowed: Boolean,
    val live: LiveRecording,
    val library: List<LibraryItem>,
    val pending: List<LocalRecording>,
    val transcriptionLanguage: String?,
    val syncing: Boolean,
    val hasSynced: Boolean,
    val offline: Boolean,
    val usedMinutes: Long?,
    val monthlyMinutes: Long?,
    /** A first day's additions (PR-H06); null on any other day. */
    val firstDay: FirstDayInput? = null,
    /** Notifications that need the person (ActivityBadge.notifications): a failed transcript, the limit, an upgrade answer. */
    val noticesNeedingYou: Int = 0,
    /** Of [pending], the ids somebody else made on this phone: each is sent again on its own row, never with the others. */
    val someoneElses: Set<String> = emptySet()
)

object HomeModel {
    const val RECENT = 5

    fun status(f: HomeFacts): HomeStatus = when {
        f.live.active -> HomeStatus.Recording(f.live.elapsedMs, f.live.paused)
        f.chip == ReadyChip.READY -> HomeStatus.Ready
        f.chip == ReadyChip.NOT_READY -> HomeStatus.NeedsSetup
        f.chip == ReadyChip.OFF -> HomeStatus.CallsOff
        else -> HomeStatus.VoiceOnly
    }

    /**
     * The checklist until everything on it is done; the capture item only where calls can be recorded. On a first day
     * (PR-H06), for interviews Live Assist's coach first, and the sample recording last.
     */
    fun checklist(f: HomeFacts): List<Pair<ChecklistItem, Boolean>> {
        val day = f.firstDay
        val items = buildList {
            // Interviews: Live Assist's coach first, where Live Assist is on.
            if (day != null && day.useCase == UseCase.Interviews && day.coachAvailable) add(ChecklistItem.Coach to day.coach)
            if (f.callsPossible) add(ChecklistItem.Capture to f.captureReady)
            add(ChecklistItem.Permissions to (f.micAllowed && f.notificationsAllowed))
            add(ChecklistItem.FirstRecording to (f.library.any { !it.deleted } || f.pending.isNotEmpty()))
            add(ChecklistItem.Language to (f.transcriptionLanguage != null))
            if (day != null) add(ChecklistItem.Sample to day.sample)
        }
        return if (items.all { it.second }) emptyList() else items
    }

    fun needsAction(f: HomeFacts): List<NeedsAction> = buildList {
        f.pending.filter {
            it.state == "pending_decision"
        }.sortedByDescending { it.startedAt }.forEach { add(NeedsAction.WaitingDecision(it)) }
        f.pending.filter { it.state == "failed" && it.id !in f.someoneElses }.map { it.id }
            .takeIf { it.isNotEmpty() }?.let { add(NeedsAction.FailedUploads(it)) }
        val shown = f.library.filter { !it.deleted }
        shown.count { LibraryModel.status(it) == RowStatus.Untranscribed }.takeIf { it > 0 }?.let { add(NeedsAction.Untranscribed(it)) }
        shown.count { LibraryModel.status(it) == RowStatus.Failed }.takeIf { it > 0 }?.let { add(NeedsAction.FailedTranscripts(it)) }
        f.pending.count { it.state == SkippedCalls.STATE }.takeIf { it > 0 }?.let { add(NeedsAction.Skipped(it)) }
        f.noticesNeedingYou.takeIf { it > 0 }?.let { add(NeedsAction.Notifications(it)) }
    }

    fun recentState(f: HomeFacts): RecentState {
        val any = f.library.any { !it.deleted }
        return when {
            any -> RecentState.Ready
            f.syncing && !f.hasSynced -> RecentState.Loading
            f.offline -> RecentState.Error
            else -> RecentState.Empty
        }
    }

    fun state(f: HomeFacts) = HomeState(
        status = status(f),
        checklist = checklist(f),
        needsAction = needsAction(f),
        recentState = recentState(f),
        recent = f.library.filter { !it.deleted }.sortedByDescending { it.startedAt ?: it.updatedAt }.take(RECENT),
        usedMinutes = f.usedMinutes,
        monthlyMinutes = f.monthlyMinutes
    )
}
