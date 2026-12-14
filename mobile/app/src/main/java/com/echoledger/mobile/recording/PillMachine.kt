package com.echoledger.mobile.recording

/**
 * The recording control pill (since v1.3, like the desktop's): what it shows and what each tap asks the recorder to
 * do. Pure and unit-tested; the overlay draws [PillState] and the service runs the [PillEffect]s.
 *
 * Discard now pauses at once (nothing more is recorded or uploaded) and deletes the recording when the 8-second undo
 * (as on the desktop) has run out; Undo puts things back as they were. Hiding the controls or closing captions never stops the recording.
 *
 * The menu lies over the call app's own buttons, so a stray touch must not end a call recording (since v1.3.1): it
 * closes by itself after [MENU_IDLE_TICKS] seconds without a touch (never while its More menu is open: someone is
 * reading it), and Stop takes a second tap within [STOP_CONFIRM_TICKS] seconds ("Tap again to stop recording").
 */
data class PillState(
    val mode: Mode = Mode.PILL,
    val paused: Boolean = false,
    val captions: Boolean = false,
    val elapsedMs: Long = 0L,
    val language: String = "Auto",
    /** While set, the recording is about to be deleted; Undo is offered until then. */
    val discardAtMs: Long? = null,
    /** Paused by the person before Discard now, so Undo keeps it paused. */
    val pausedBeforeDiscard: Boolean = false,
    /** A SIM call is holding this call (nothing is written meanwhile). */
    val held: Boolean = false,
    /** Why the recording may be one-sided, shown in the menu. */
    val warning: String? = null,
    /** Seconds (ticks) the open menu has gone without a touch. */
    val menuIdleTicks: Int = 0,
    /** Set after the first tap on Stop: seconds (ticks) since then; null when Stop is not waiting for its second tap. */
    val stopArmedTicks: Int? = null,
    /** An automatic call recording (since 2.0.5): the menu starts with Transcribe this call, Save audio only, Stop and delete. */
    val call: Boolean = false,
    /** What was chosen for this call on the pill ([com.echoledger.mobile.calls.CallChoice.Pick] wire); null: nothing yet. */
    val choice: String? = null,
    /** Who the recording is with (the contact or the call's name), when known. */
    val who: String? = null,
    /** Where it comes from ([com.echoledger.mobile.core.SourceApp] wire): the app's name on the pill, or a voice note. */
    val source: String? = null,
    /** Both sides of a call are being recorded (the helper's capture): the pill offers Take a screenshot. */
    val inCall: Boolean = false,
    /** The open pill's More menu (Language, the choice, Shrink, Hide, Stop and delete). */
    val more: Boolean = false,
    /** Screenshots taken with the pill during this recording. */
    val shots: Int = 0,
    /** A short line the pill shows for [PillMachine.NOTICE_TICKS] seconds; null: none. */
    val notice: Notice? = null,
    val noticeTicks: Int = 0,
    /** "Storage almost full" or "Storage full" (STO-C): the recording may not reach the account; null: nothing to say. */
    val storage: String? = null
) {
    /**
     * PILL: the small pill ("● 1:40  Omar · WhatsApp"); MENU: the open pill with its buttons (Pause, Stop, Captions,
     * Take a screenshot, More); DOT: shrunk to a dot; HIDDEN: no controls (the notification brings them back).
     */
    enum class Mode { PILL, DOT, MENU, HIDDEN }

    /** What the pill says for a moment after something happened out of sight. */
    enum class Notice { VOICE_NOTE_SAVED, SHOT_SAVED, SHOT_FAILED }

    /** A voice note (the phone's own microphone, by hand): Pause, Stop and More only. */
    val voiceNote: Boolean get() = source == com.echoledger.mobile.core.SourceApp.VOICE_NOTE.wire

    /** Transcribe or Save audio only is chosen on the pill for a call and a voice note. */
    val choosable: Boolean get() = call || voiceNote

    val discarding: Boolean get() = discardAtMs != null

    /** Stop was tapped once and waits for the second tap. */
    val stopArmed: Boolean get() = stopArmedTicks != null

    /** Seconds left to undo a discard, rounded up. */
    fun undoSeconds(nowMs: Long): Int = discardAtMs?.let { ((it - nowMs + 999) / 1000).toInt().coerceAtLeast(0) } ?: 0
}

sealed interface PillEvent {
    data object Tap : PillEvent
    data object CloseMenu : PillEvent
    data object ShrinkToDot : PillEvent
    data object HideControls : PillEvent
    data object ShowControls : PillEvent
    data object TogglePause : PillEvent
    data object ToggleCaptions : PillEvent
    data object CaptionsClosed : PillEvent
    data object NextLanguage : PillEvent
    data object Stop : PillEvent
    data class DiscardNow(val nowMs: Long) : PillEvent
    data object Undo : PillEvent
    data class Tick(val elapsedMs: Long, val nowMs: Long) : PillEvent
    data class Language(val chip: String) : PillEvent
    data class Held(val held: Boolean) : PillEvent
    data class Warning(val text: String?) : PillEvent

    /** What the pill says about the storage (STO-C). */
    data class Storage(val text: String?) : PillEvent
    data class Paused(val paused: Boolean) : PillEvent

    /** Transcribe this call or Save audio only on a call's pill (since 2.0.5): no question after the call. */
    data class Choose(val pick: com.echoledger.mobile.calls.CallChoice.Pick) : PillEvent

    /** The open pill's More button: opens or closes its menu. */
    data object More : PillEvent

    /** A touch outside the More menu closes it; the pill stays open. */
    data object CloseMore : PillEvent

    /** Take a screenshot (a call only): the pill gets out of the way and the service asks Android for one picture. */
    data object CaptureScreen : PillEvent

    /** The screenshot asked for is saved ([ok]) or not. */
    data class Captured(val ok: Boolean) : PillEvent

    /** Who the recording is with, once known (the call app's notification or the call log). */
    data class Who(val name: String?) : PillEvent

    /** Something happened out of sight (a voice note saved as a call began). */
    data class Note(val notice: PillState.Notice) : PillEvent
}

sealed interface PillEffect {
    data object Pause : PillEffect
    data object Resume : PillEffect
    data object ShowCaptions : PillEffect
    data object HideCaptions : PillEffect
    data object NextLanguage : PillEffect
    data object Stop : PillEffect
    data object Discard : PillEffect

    /** Remember the call's choice for when it ends. */
    data class Chose(val pick: com.echoledger.mobile.calls.CallChoice.Pick) : PillEffect

    /** Take one screenshot without EchoLedger's own windows (Android asks the person each time). */
    data object CaptureScreen : PillEffect
}

object PillMachine {
    /** Discard now's Undo: the phone's one time for a call's Undo ([com.echoledger.mobile.core.CallUndo]). */
    const val UNDO_MS = com.echoledger.mobile.core.CallUndo.MS

    /** The open menu closes after this many seconds without a touch; not while its More menu is open. */
    const val MENU_IDLE_TICKS = 6

    /** The second tap on Stop must come within this many seconds. */
    const val STOP_CONFIRM_TICKS = 4

    /** A notice ("Voice note saved", "Screenshot saved") shows this many seconds. */
    const val NOTICE_TICKS = 3

    fun reduce(s: PillState, e: PillEvent): Pair<PillState, List<PillEffect>> {
        val (next, effects) = step(s, e)
        // Any touch in the open menu keeps it open a while longer.
        val touched = next.mode == PillState.Mode.MENU && e !is PillEvent.Tick && e !is PillEvent.Warning && e !is PillEvent.Language &&
            e !is PillEvent.Held && e !is PillEvent.Paused && e !is PillEvent.Captured && e !is PillEvent.Who && e !is PillEvent.Note &&
            e !is PillEvent.Storage
        return (if (touched) next.copy(menuIdleTicks = 0) else next) to effects
    }

    private fun step(s: PillState, e: PillEvent): Pair<PillState, List<PillEffect>> = when (e) {
        PillEvent.Tap -> when (s.mode) {
            PillState.Mode.PILL, PillState.Mode.DOT ->
                s.copy(mode = PillState.Mode.MENU, stopArmedTicks = null, more = false) to emptyList()

            PillState.Mode.MENU -> s.copy(mode = PillState.Mode.PILL, stopArmedTicks = null, more = false) to emptyList()

            PillState.Mode.HIDDEN -> s to emptyList()
        }

        PillEvent.CloseMenu -> (
            if (s.mode == PillState.Mode.MENU) s.copy(mode = PillState.Mode.PILL, stopArmedTicks = null, more = false) else s
            ) to emptyList()

        PillEvent.More -> (if (s.mode == PillState.Mode.MENU) s.copy(more = !s.more, stopArmedTicks = null) else s) to emptyList()

        PillEvent.CloseMore -> s.copy(more = false) to emptyList()

        PillEvent.ShrinkToDot ->
            (if (s.mode == PillState.Mode.HIDDEN) s else s.copy(mode = PillState.Mode.DOT, more = false)) to emptyList()

        PillEvent.HideControls -> s.copy(mode = PillState.Mode.HIDDEN, more = false) to emptyList()

        PillEvent.ShowControls -> (if (s.mode == PillState.Mode.HIDDEN) s.copy(mode = PillState.Mode.PILL) else s) to emptyList()

        PillEvent.TogglePause -> when {
            s.discarding -> s to emptyList()
            s.paused -> s.copy(paused = false) to listOf(PillEffect.Resume)
            else -> s.copy(paused = true) to listOf(PillEffect.Pause)
        }

        PillEvent.ToggleCaptions -> if (s.captions) {
            s.copy(captions = false) to listOf(PillEffect.HideCaptions)
        } else {
            s.copy(captions = true) to listOf(PillEffect.ShowCaptions)
        }

        PillEvent.CaptionsClosed -> s.copy(captions = false) to emptyList()

        PillEvent.NextLanguage -> s to if (s.discarding) emptyList() else listOf(PillEffect.NextLanguage)

        PillEvent.Stop -> when {
            s.discarding -> s to emptyList()
            s.stopArmed -> s.copy(mode = PillState.Mode.HIDDEN, stopArmedTicks = null) to listOf(PillEffect.Stop)
            else -> s.copy(stopArmedTicks = 0) to emptyList()
        }

        is PillEvent.DiscardNow -> if (s.discarding) {
            s to emptyList()
        } else {
            s.copy(
                mode = PillState.Mode.PILL,
                more = false,
                stopArmedTicks = null,
                discardAtMs = e.nowMs + UNDO_MS,
                pausedBeforeDiscard = s.paused,
                paused = true
            ) to if (s.paused) emptyList() else listOf(PillEffect.Pause)
        }

        PillEvent.Undo -> if (!s.discarding) {
            s to emptyList()
        } else {
            s.copy(discardAtMs = null, paused = s.pausedBeforeDiscard) to
                if (s.pausedBeforeDiscard) emptyList() else listOf(PillEffect.Resume)
        }

        is PillEvent.Tick -> {
            val due = s.discardAtMs?.let { e.nowMs >= it } == true
            if (due) {
                s.copy(elapsedMs = e.elapsedMs, mode = PillState.Mode.HIDDEN, discardAtMs = null, stopArmedTicks = null, more = false) to
                    listOf(PillEffect.Discard)
            } else {
                // The More menu open: someone is reading it (TalkBack reads a line at a time), so the pill waits.
                val idle = if (s.mode == PillState.Mode.MENU && !s.more) s.menuIdleTicks + 1 else 0
                val armed = s.stopArmedTicks?.plus(1)?.takeIf { it < STOP_CONFIRM_TICKS }
                val noticeTicks = if (s.notice != null) s.noticeTicks + 1 else 0
                val notice = s.notice?.takeIf { noticeTicks < NOTICE_TICKS }
                val heard = s.copy(elapsedMs = e.elapsedMs, notice = notice, noticeTicks = if (notice != null) noticeTicks else 0)
                if (idle >= MENU_IDLE_TICKS) {
                    heard.copy(mode = PillState.Mode.PILL, menuIdleTicks = 0, stopArmedTicks = null, more = false) to emptyList()
                } else {
                    heard.copy(menuIdleTicks = idle, stopArmedTicks = armed) to emptyList()
                }
            }
        }

        is PillEvent.Language -> s.copy(language = e.chip) to emptyList()

        is PillEvent.Held -> s.copy(held = e.held) to emptyList()

        is PillEvent.Warning -> s.copy(warning = e.text) to emptyList()

        is PillEvent.Storage -> s.copy(storage = e.text) to emptyList()

        is PillEvent.Paused -> (if (s.discarding) s else s.copy(paused = e.paused)) to emptyList()

        // Stop and delete is Discard now; the other two close the menu and are kept for the call's (or voice note's) end.
        is PillEvent.Choose -> when {
            !s.choosable || s.discarding || e.pick == com.echoledger.mobile.calls.CallChoice.Pick.DELETE -> s to emptyList()

            else -> s.copy(choice = e.pick.wire, mode = PillState.Mode.PILL, stopArmedTicks = null, more = false) to
                listOf(PillEffect.Chose(e.pick))
        }

        // The pill closes so it is not in the picture; the service hides every EchoLedger window while it is taken.
        PillEvent.CaptureScreen -> if (!s.inCall || s.discarding || s.mode == PillState.Mode.HIDDEN) {
            s to emptyList()
        } else {
            s.copy(mode = if (s.mode == PillState.Mode.MENU) PillState.Mode.PILL else s.mode, more = false, stopArmedTicks = null) to
                listOf(PillEffect.CaptureScreen)
        }

        is PillEvent.Captured -> s.copy(
            shots = if (e.ok) s.shots + 1 else s.shots,
            notice = if (e.ok) PillState.Notice.SHOT_SAVED else PillState.Notice.SHOT_FAILED,
            noticeTicks = 0
        ) to emptyList()

        is PillEvent.Who -> s.copy(who = e.name?.trim()?.takeIf { it.isNotEmpty() } ?: s.who) to emptyList()

        is PillEvent.Note -> s.copy(notice = e.notice, noticeTicks = 0) to emptyList()
    }

    /** "02:14", or "1:02:14" past an hour. */
    fun clock(ms: Long): String {
        val total = (ms / 1000).coerceAtLeast(0)
        val h = total / 3600
        val m = (total % 3600) / 60
        val sec = total % 60
        return if (h > 0) "%d:%02d:%02d".format(h, m, sec) else "%02d:%02d".format(m, sec)
    }

    /** The pill's timer: "0:02", "1:40", "1:02:33" (one time format everywhere in the new design). */
    fun timer(ms: Long): String {
        val total = (ms / 1000).coerceAtLeast(0)
        val h = total / 3600
        val m = (total % 3600) / 60
        val sec = total % 60
        return if (h > 0) "%d:%02d:%02d".format(h, m, sec) else "%d:%02d".format(m, sec)
    }

    /** Where the pill may sit: snapped to the nearer edge, its top kept between [minY] and [maxY] (pixels). */
    fun snap(x: Int, y: Int, width: Int, screenWidth: Int, minY: Int, maxY: Int, margin: Int): Triple<String, Int, Int> {
        val edge = if (x + width / 2 >= screenWidth / 2) "right" else "left"
        val snappedX = if (edge == "right") screenWidth - width - margin else margin
        return Triple(edge, snappedX, y.coerceIn(minY, maxOf(minY, maxY)))
    }
}
