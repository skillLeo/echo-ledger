package com.echoledger.mobile.ui.v2.assistant

import android.Manifest
import android.app.DatePickerDialog
import android.app.TimePickerDialog
import android.content.ClipData
import android.content.ClipboardManager
import android.content.Context
import android.content.pm.PackageManager
import android.net.Uri
import android.widget.Toast
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.PickVisualMediaRequest
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.saveable.Saver
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.platform.LocalContext
import androidx.core.content.ContextCompat
import androidx.core.os.ConfigurationCompat
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.compose.LifecycleEventEffect
import com.echoledger.mobile.EchoLedgerApp
import com.echoledger.mobile.R
import com.echoledger.mobile.assist.AssistChoice
import com.echoledger.mobile.assist.AssistHub
import com.echoledger.mobile.assist.PracticeFrom
import com.echoledger.mobile.assist.PracticeQuestion
import com.echoledger.mobile.assist.PrepContext
import com.echoledger.mobile.core.Problems
import com.echoledger.mobile.recording.RecordingService
import com.echoledger.mobile.ui.showRefusingObscuredTouches
import com.echoledger.mobile.ui.v2.components.PhotoAnswer
import com.echoledger.mobile.ui.v2.components.rememberPhotoCamera
import com.echoledger.mobile.ui.v2.live.LiveEntry
import com.echoledger.mobile.ui.v2.shell.UiFlags
import java.io.File
import java.util.Calendar
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.async
import kotlinx.coroutines.cancel
import kotlinx.coroutines.isActive
import kotlinx.coroutines.job
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import kotlinx.coroutines.withTimeoutOrNull

/** What the Assistant page shows over the tab: a prep, or a practice. */
sealed interface AssistantPage {
    class PrepOpen(val session: PrepSession) : AssistantPage

    /** A practice; [from]: the prep page it was started from (back to it when it's done). */
    class PracticeOpen(val controller: PracticeController, val from: PrepSession?, val prepId: String?) : AssistantPage

    /** Check my setup (V23-27). */
    data object SetupCheck : AssistantPage
}

/**
 * The Assistant page on the phone (V23-24): the hub's data, the prep and practice pages it opens, and what they ask
 * of the phone (files, photos, the camera, the microphone, the time pickers, starting a session). A session starts on
 * the call recording now; with none, a prep waits for the call ("Ready for your call"); a practice never starts while
 * something records.
 */
class AssistantHost internal constructor(
    private val context: Context,
    private val scope: CoroutineScope,
    private val onOpen: (LiveEntry) -> Unit,
    internal val data: GetReady = ApiGetReady { graphOf(context)?.api() }
) : HubActions,
    PrepHost {
    private val prefs = AssistantPrefs(context)
    private val res get() = context.resources

    var hub by mutableStateOf(HubUi(chosen = prefs.lastKind, howSeen = prefs.howSeen))
        private set
    var page by mutableStateOf<AssistantPage?>(null)
        private set
    var start by mutableStateOf(StartUi())
        private set
    var projects by mutableStateOf<List<Pair<String, String>>>(emptyList())
        private set

    /** `ca_tiers` as the tab last read it. */
    var tiersOn = false

    /** The screen's language for the practice's own words (`en` | `ur`). */
    var uiLanguage = "en"

    private var plan: AssistantPlan? = null
    private var profileName = ""
    private var pageScope: CoroutineScope? = null

    /** The last start asked (to do again once the session elsewhere is ended). */
    private var lastAsk: (() -> Unit)? = null

    // ---- what the page asks the activity for (set by [rememberAssistantHost]) -------------------------------------------

    internal var pickFiles: (() -> Unit)? = null
    internal var pickPhoto: (() -> Unit)? = null
    internal var takePhoto: ((File) -> Unit)? = null
    internal var askMicrophone: (() -> Unit)? = null

    /** The box a file, a photo or the camera was asked for, until that answers. */
    private var pendingSection: String? = null

    /** The page to open again: Android closed it behind a picker, the camera or its question ([saver], [comeBack]). */
    private var returning: Place? = null

    /** What was answered before that page was open again: done on it then (null: it didn't open). */
    private val afterReturn = mutableListOf<(PrepSession?) -> Unit>()
    private var afterMicrophone: (() -> Unit)? = null

    /** The microphone was asked for this quick question's spoken answer (its refusal is said under it, not a voice note's). */
    private var afterMicrophoneQuick: String? = null

    // ---- the hub ----------------------------------------------------------------------------------------------------

    /** Coming up, Past sessions, the plan, the projects and the profile's name. */
    fun refresh() {
        val whose = AssistHub.whose
        hub = hub.copy(comingUp = null, past = null, failed = false)
        scope.launch {
            // Every prep, as the desktop reads them: Coming up is the scheduled and armed ones and the drafts with
            // something in them; the arms on this phone are rebuilt from their times (a restart loses none).
            val all = async { runCatching { data.preps(null) } }
            val past = async { runCatching { data.preps("done").take(5) } }
            val c = all.await()
            val p = past.await()
            c.getOrNull()?.let { list -> AssistHub.rearm(list.mapNotNull(PrepRules::armWindow), whose) }
            hub = hub.copy(
                comingUp = c.getOrNull()?.let { PrepRules.comingUp(it).take(COMING_UP) } ?: if (p.isSuccess) emptyList() else null,
                past = p.getOrNull() ?: emptyList(),
                failed = c.isFailure && p.isFailure
            )
        }
        scope.launch {
            runCatching { data.plan() }.getOrNull()?.let { p ->
                plan = p
                hub = hub.copy(free = p.planKey == "free", liveInPlan = p.liveInPlan)
                // Minutes left (time added, or another plan): Help on every call tries again this month.
                if (p.liveLeft) com.echoledger.mobile.assist.EveryCall.Budget.of(context).minutesLeft()
                (page as? AssistantPage.PrepOpen)?.session?.planCame(p)
            }
        }
        scope.launch {
            graphOf(context)?.settings?.current()?.let { hub = hub.copy(everyCall = it.assistEveryCall) }
        }
        scope.launch {
            val api = graphOf(context)?.api() ?: return@launch
            runCatching { api.clients() }.getOrNull()?.let { list -> projects = list.data.map { it.id to it.name } }
            if (profileName.isEmpty()) {
                profileName = runCatching { api.account().name }.getOrNull()?.trim()?.split(Regex("\\s+"))?.firstOrNull().orEmpty()
            }
        }
    }

    override fun choose(kind: CallKind) {
        prefs.lastKind = kind
        hub = hub.copy(chosen = kind, problem = null)
        openPage(kind, null)
    }

    override fun open(prep: Prep) {
        hub = hub.copy(problem = null)
        scope.launch {
            try {
                val fresh = data.prep(prep.id)
                openPage(CallKind.ofMeeting(fresh.meetingType), fresh)
            } catch (_: Exception) {
                hub = hub.copy(problem = res.getString(R.string.ca_open_failed))
            }
        }
    }

    /**
     * Coming up's Start (only on a prep that waits for its call): on the call recording now, else it waits for the next
     * call on this phone again, from its own window; nothing changes on the server.
     */
    override fun start(prep: Prep) {
        if (hub.starting != null) return
        val whose = AssistHub.whose
        hub = hub.copy(starting = prep.id, problem = null)
        scope.launch {
            try {
                if (AssistHub.onCall.value) {
                    val result = startOnCall(prep.id, prep.mode, endOther = false)
                    started(result, onHub = true)
                } else {
                    val now = System.currentTimeMillis()
                    val window = PrepRules.armWindow(prep)?.takeIf { it.untilMs > now }
                    if (window != null) {
                        AssistHub.arm(window.prepId, window.fromMs, window.untilMs, whose)
                    } else {
                        // Its wait is over: armed again on the server, from now.
                        val until = runCatching { data.arm(prep.id) }.getOrNull() ?: (now + PrepSession.ARM_WAIT_MS)
                        AssistHub.arm(prep.id, now, until, whose)
                    }
                    refresh()
                }
            } catch (e: Exception) {
                hub = hub.copy(problem = PrepSession.fallback(res, e))
            } finally {
                hub = hub.copy(starting = null)
            }
        }
    }

    override fun helpNow(endOther: Boolean) {
        if (hub.helping) return
        hub = hub.copy(helping = true, problem = null)
        scope.launch {
            val result = startOnCall(null, null, endOther)
            hub = hub.copy(helping = false, busy = result is AssistHub.Start.Busy)
            started(result, onHub = true)
        }
    }

    override fun howSeen(practice: Boolean) {
        prefs.howSeen = true
        hub = hub.copy(howSeen = true)
        if (practice) choose(CallKind.Practice)
    }

    override fun retry() = refresh()

    /** Check my setup over the tab (V23-27); Back takes it away. */
    override fun checkSetup() {
        closePage()
        page = AssistantPage.SetupCheck
    }

    /** Check my setup's Back: the hub again. */
    fun closeCheck() {
        if (page == AssistantPage.SetupCheck) closePage()
    }

    /**
     * Coming up's Delete, once the person said so: the prep goes on the server (its notes, files and voice notes; their
     * project files and saved CVs stay, and calls started from it keep their reports), and it no longer waits for its
     * call on this phone. Coming up is read again quietly, so the next prep takes its place.
     */
    override fun delete(prep: Prep) {
        if (hub.deleting != null) return
        val whose = AssistHub.whose
        hub = hub.copy(deleting = prep.id, problem = null)
        scope.launch {
            try {
                data.delete(prep.id)
                AssistHub.disarm(prep.id)
                hub = hub.copy(comingUp = hub.comingUp?.filterNot { it.id == prep.id })
                Toast.makeText(context, res.getString(R.string.ca_session_deleted), Toast.LENGTH_SHORT).show()
                runCatching { data.preps(null) }.getOrNull()?.let { list ->
                    AssistHub.rearm(list.mapNotNull(PrepRules::armWindow), whose)
                    hub = hub.copy(comingUp = PrepRules.comingUp(list).take(COMING_UP))
                }
            } catch (e: kotlinx.coroutines.CancellationException) {
                throw e
            } catch (e: Exception) {
                hub = hub.copy(problem = PrepSession.fallback(res, e))
            } finally {
                hub = hub.copy(deleting = null)
            }
        }
    }

    /** "Help on every call automatically": kept on this phone at once (turned back when it can't be kept). */
    override fun everyCall(on: Boolean) {
        val graph = graphOf(context) ?: return
        hub = hub.copy(everyCall = on)
        scope.launch {
            val kept = runCatching { graph.settings.update { it.copy(assistEveryCall = on) } }.isSuccess
            if (!kept) hub = hub.copy(everyCall = !on)
        }
    }

    // ---- pages ------------------------------------------------------------------------------------------------------

    private fun openPage(kind: CallKind, prep: Prep?) {
        closePage()
        val child = CoroutineScope(scope.coroutineContext + SupervisorJob(scope.coroutineContext.job))
        pageScope = child
        val session = PrepSession(
            kind,
            prep,
            data,
            child,
            res,
            prefs,
            VoiceNote(VoiceNote.dir(context), MediaRecorderRecorder(context)),
            plan,
            tiersOn,
            profileName,
            planName = ::planName
        )
        start = StartUi()
        page = AssistantPage.PrepOpen(session)
        session.open()
    }

    private fun closePage() {
        when (val p = page) {
            is AssistantPage.PrepOpen -> p.session.close()

            is AssistantPage.PracticeOpen -> {
                p.controller.release()
                p.from?.close()
            }

            AssistantPage.SetupCheck, null -> Unit
        }
        pageScope?.cancel()
        pageScope = null
        page = null
    }

    /** Back to the hub (its lists read again). */
    override fun back() {
        closePage()
        start = StartUi()
        refresh()
    }

    private val session: PrepSession? get() = (page as? AssistantPage.PrepOpen)?.session

    /** A prep page and its box that waits for a file or a photo; [prepId]: null while nothing of it is on the server. */
    private class Place(val kind: CallKind, val prepId: String?, val section: String)

    private fun place(): Place? {
        returning?.let { return it }
        val open = session?.page?.value ?: return null
        return Place(open.kind, open.prep?.id, pendingSection ?: return null)
    }

    /** After a rebuild: the page left behind the picker, the camera or its question opens again, then takes its answer. */
    internal suspend fun comeBack() {
        val place = returning ?: return
        var opened: PrepSession? = null
        try {
            val prep = place.prepId?.let { data.prep(it) }
            // Another page opened from the hub meanwhile stays, and never gets this one's photo.
            if (page == null) {
                openPage(place.kind, prep)
                opened = session
            }
        } catch (e: CancellationException) {
            throw e
        } catch (_: Exception) {
            hub = hub.copy(problem = res.getString(R.string.ca_open_failed))
        }
        returning = null
        // It didn't open: a later answer has no box either.
        if (opened == null) pendingSection = null
        val answers = afterReturn.toList()
        afterReturn.clear()
        answers.forEach { it(opened) }
    }

    /** Runs [then] on the page an answer is for: the one open, or the one being opened again. */
    private fun onPage(then: (PrepSession?) -> Unit) {
        if (returning == null) then(session) else afterReturn += then
    }

    // ---- starting ---------------------------------------------------------------------------------------------------

    /** Start on the prep page: the call recording now gets it at once; otherwise the prep waits for the call. */
    override fun start(endOther: Boolean) {
        val s = session ?: return
        if (start.starting) return
        lastAsk = { start(endOther = true) }
        if (!AssistHub.onCall.value) {
            start = StartUi()
            s.armForCall()
            return
        }
        start = StartUi(starting = true)
        scope.launch {
            // A prep the server never had: made first, but a slow answer never holds the start (it goes on being made).
            val making = scope.async { runCatching { s.ensure().id }.getOrNull() }
            val id = withTimeoutOrNull(PREP_WAIT_MS) { making.await() }
            val page = s.page.value
            val mode = page.tier?.mode ?: page.prep?.mode
            val result = startOnCall(id, mode, endOther)
            started(result, onHub = false)
        }
    }

    override fun replace() {
        start = start.copy(busy = false)
        hub = hub.copy(busy = false)
        lastAsk?.invoke()
    }

    /** A start's outcome: the card shows (or the start screen, to allow it); otherwise why not. */
    private fun started(result: AssistHub.Start, onHub: Boolean) {
        val problem = AssistantWords.startProblem(res, result)
        val busy = result is AssistHub.Start.Busy
        if (onHub) {
            hub = hub.copy(problem = problem, busy = busy)
            if (busy) lastAsk = { helpNow(endOther = true) }
        } else {
            start = StartUi(problem = problem, busy = busy)
        }
        if (result is AssistHub.Start.Started) {
            if (!onHub) back()
            if (android.provider.Settings.canDrawOverlays(context)) {
                com.echoledger.mobile.overlay.AssistCardWindow.show(context, result.assist)
            } else {
                onOpen(LiveEntry.LiveAssist)
            }
        }
    }

    private suspend fun startOnCall(prepId: String?, mode: String?, endOther: Boolean): AssistHub.Start {
        val graph = graphOf(context) ?: return AssistHub.Start.Failed(Problems.SIGN_IN)
        val api = graph.api() ?: return AssistHub.Start.Failed(Problems.SIGN_IN)
        val settings = graph.settings.current()
        // With no prep of its own, the one armed for this call is used: after a restart its arm is read again first.
        if (prepId == null) AssistHub.rearmFromServer(api)
        return AssistHub.start(
            api,
            settings.relayPins,
            graph.scope,
            prepId = prepId,
            mode = mode,
            endOther = endOther,
            remembered = AssistChoice.of(settings.assistHintLevel, settings.assistThinking),
            cardV2 = UiFlags.cardV2(settings.uiFlags),
            onChosen = { choice ->
                graph.scope.launch {
                    graph.settings.update { it.copy(assistHintLevel = choice.hintLevel?.wire, assistThinking = choice.thinking?.wire) }
                }
            },
            answerLanguage = prefs.answerLanguage.wire.takeIf { it != AnswerLanguage.English.wire }
        )
    }

    // ---- practice ---------------------------------------------------------------------------------------------------

    /**
     * Practice first, Practice this ([question]: its place among the questions with words), Start practice: a practice
     * on this prep (the microphone is asked for first).
     */
    override fun practise(question: Int?) {
        val s = session ?: return
        practise(s, endOther = false, question?.let { PracticeFrom(question = it) })
    }

    private fun practise(from: PrepSession, endOther: Boolean, at: PracticeFrom? = null) {
        if (start.starting) return
        withMicrophone {
            lastAsk = { practise(from, endOther = true, at) }
            start = StartUi(starting = true)
            scope.launch {
                val page = from.page.value
                val prep = page.prep
                val result = startPractice(prep?.id, page.level, endOther, at)
                when (result) {
                    is AssistHub.Start.Started -> {
                        start = StartUi()
                        // The page was left (or the tab closed) while it started: the session ends, nothing listens.
                        if ((this@AssistantHost.page as? AssistantPage.PrepOpen)?.session !== from || pageScope?.isActive != true) {
                            result.assist.end()
                            return@launch
                        }
                        val graph = graphOf(context)
                        val api = graph?.api()
                        if (api == null) {
                            result.assist.end()
                            start = StartUi(problem = res.getString(R.string.v2_vm_sign_in_first))
                            return@launch
                        }
                        // The opening line only from the beginning (Practice this and Practice these again start at a question).
                        val opening = prep?.build?.result?.opening?.takeIf { at == null && !page.kind.interview && it.isNotBlank() }
                        val chosen = at?.questions?.takeIf { it.isNotEmpty() }?.let(PrepContext::practiceQuestions)
                        val controller = PracticeController(
                            context,
                            api,
                            result.assist,
                            opening,
                            chosen?.let { PracticeController.preparedAnswers(it) } ?: PracticeController.preparedAnswers(prep),
                            languageHelp = AssistHub.practiceLanguageHelp(prep?.languageHelp),
                            limit = chosen?.size
                        )
                        this@AssistantHost.page = AssistantPage.PracticeOpen(controller, from, prep?.id)
                        controller.start()
                    }

                    else -> start = StartUi(problem = practiceProblem(result), busy = result is AssistHub.Start.Busy)
                }
            }
        }
    }

    private suspend fun startPractice(prepId: String?, level: PracticeLevel, endOther: Boolean, from: PracticeFrom?): AssistHub.Start {
        val graph = graphOf(context) ?: return AssistHub.Start.Failed(Problems.SIGN_IN)
        val api = graph.api() ?: return AssistHub.Start.Failed(Problems.SIGN_IN)
        val settings = graph.settings.current()
        return AssistHub.startPractice(
            api,
            settings.relayPins,
            graph.scope,
            prepId,
            level.wire,
            uiLanguage,
            recordingNow = RecordingService.isRecording,
            endOther = endOther,
            from = from
        )
    }

    /** A practice that didn't start, in practice's own words (never the call's or the recording's). */
    private fun practiceProblem(result: AssistHub.Start): String? = when (result) {
        is AssistHub.Start.Failed -> if (result.words ==
            AssistHub.NOT_STARTED
        ) {
            res.getString(R.string.ca_pr_failed)
        } else {
            AssistantWords.own(res, result.words)
        }

        is AssistHub.Start.Refused -> AssistantWords.own(res, result.words)

        else -> AssistantWords.startProblem(res, result)
    }

    /** What the practice page's buttons do. */
    fun practiceActions(open: AssistantPage.PracticeOpen): PracticeActions = object : PracticeActions {
        private val c get() = open.controller

        override fun next() = c.next()
        override fun done() = c.done()
        override fun retry() = c.retry()
        override fun urduFirst() = c.urduFirst()
        override fun inEnglish() = c.inEnglish()
        override fun hintMore() = c.hintMore()
        override fun explain() = c.explain()
        override fun repeat() = c.repeat()
        override fun setSlower(on: Boolean) = c.setSlower(on)
        override fun end() = c.end()

        override fun again(questions: List<PracticeQuestion>?) {
            c.release()
            val from = open.from
            if (from != null) {
                page = AssistantPage.PrepOpen(from)
                practise(from, endOther = false, questions?.takeIf { it.isNotEmpty() }?.let { PracticeFrom(questions = it) })
            } else {
                back()
            }
        }

        override fun startCall() {
            c.release()
            val from = open.from ?: return back()
            page = AssistantPage.PrepOpen(from)
            start(endOther = false)
        }

        override fun close() {
            c.release()
            val from = open.from
            if (from != null) page = AssistantPage.PrepOpen(from) else back()
        }
    }

    // ---- the boxes' files, photos and voice notes -------------------------------------------------------------------

    /** What a box's buttons do on this phone. */
    val box: BoxActions = object : BoxActions {
        override suspend fun text(section: String, text: String): Boolean = session?.addText(section, text) ?: false

        override fun attach(section: String, how: AttachHow) {
            val s = session ?: return
            s.filesFull(section)?.let { return s.error(section, it) }
            pendingSection = section
            when (how) {
                AttachHow.File -> pickFiles?.invoke()
                AttachHow.Photo -> pickPhoto?.invoke()
                AttachHow.Camera -> takePhoto?.invoke(Attachments.cameraFile(context))
            }
        }

        override fun saved(section: String, cv: LibraryFile) {
            session?.addSaved(section, cv)
        }

        override suspend fun edit(item: PrepItem, text: String): Boolean = session?.edit(item, text) ?: false

        override fun move(item: PrepItem, section: String) {
            session?.move(item, section)
        }

        override fun remove(item: PrepItem) {
            session?.remove(item)
        }

        override fun voiceStart(section: String): Boolean {
            val s = session ?: return false
            if (!micAllowed()) {
                askMicrophone?.invoke()
                return false
            }
            s.startVoice(section)
            return s.page.value.recording != null
        }

        override fun voiceSend() {
            session?.sendVoice()
        }

        override fun voiceCancel() {
            session?.cancelVoice()
        }

        override fun level(): Float = session?.level() ?: 0f
    }

    /** A quick question answered by voice: its words only, for its field (the server keeps nothing). */
    override fun speak(key: String) {
        val s = session ?: return
        if (s.page.value.recording != null || s.page.value.hearing != null) return
        withMicrophone(quick = key) { s.startVoice(if (s.page.value.kind.interview) "extra" else "notes", quick = key) }
    }

    /**
     * Files picked for the box asked (none: the person came back without): copied one after another, each checked against
     * the limits, then sent.
     */
    internal fun filesPicked(uris: List<Uri>) {
        val section = pendingSection ?: return
        pendingSection = null
        if (uris.isNotEmpty()) onPage { s -> if (s != null) send(s, section, uris) }
    }

    private fun send(s: PrepSession, section: String, uris: List<Uri>) {
        scope.launch {
            for (uri in uris) {
                val copy = withContext(Dispatchers.IO) { Attachments.copy(context, uri, s.maxBytes(photo = isPhoto(uri))) }
                when (copy) {
                    is Attachments.Copy.Ready -> if (!s.sendFile(section, copy.attachment)) return@launch
                    Attachments.Copy.WrongType -> return@launch s.error(section, res.getString(R.string.ca_err_file_type))
                    Attachments.Copy.TooLarge -> return@launch s.error(section, tooLarge(s, isPhoto(uri)))
                    Attachments.Copy.Unreadable -> return@launch s.error(section, res.getString(R.string.ca_err_file_unreadable))
                }
            }
        }
    }

    private fun isPhoto(uri: Uri): Boolean = context.contentResolver.getType(uri)?.startsWith("image/") == true

    private fun tooLarge(s: PrepSession, photo: Boolean): String = if (photo) {
        res.getString(R.string.ca_err_photo_too_large)
    } else {
        s.limits?.fileMb?.let { res.getString(R.string.ca_err_file_too_large, it.toInt()) }
            ?: res.getString(R.string.ca_err_file_too_large_plain)
    }

    /** The camera's photo: sent as a photo, its file deleted afterwards. With none, the box says why ([PhotoAnswer.words]). */
    internal fun photoAnswered(file: File, answer: PhotoAnswer) {
        val section = pendingSection
        pendingSection = null
        onPage { s ->
            when {
                s == null || section == null -> file.delete()

                answer == PhotoAnswer.Taken && file.length() > 0L ->
                    s.addFile(section, Attachment(file, res.getString(R.string.ca_photo) + ".jpg", "image/jpeg"))

                else -> {
                    file.delete()
                    s.error(section, answer.words(res, res.getString(R.string.ca_attach_camera)))
                }
            }
        }
    }

    // ---- the microphone, the time, the consent line -----------------------------------------------------------------

    private fun micAllowed() =
        ContextCompat.checkSelfPermission(context, Manifest.permission.RECORD_AUDIO) == PackageManager.PERMISSION_GRANTED

    /** Runs [then] once the microphone is allowed ([quick]: the quick question it answers by speaking, not a voice note). */
    private fun withMicrophone(quick: String? = null, then: () -> Unit) {
        if (micAllowed()) return then()
        afterMicrophone = then
        afterMicrophoneQuick = quick
        askMicrophone?.invoke()
    }

    internal fun microphoneAnswered(granted: Boolean) {
        val then = afterMicrophone
        afterMicrophone = null
        if (granted) {
            then?.invoke()
        } else {
            val s = session
            val quick = afterMicrophoneQuick
            when {
                s == null -> Unit
                quick != null -> s.quickRefused(quick, res.getString(R.string.ca_quick_no_mic))
                else -> s.error(PrepSession.RESULT, res.getString(R.string.ca_voice_no_mic))
            }
        }
    }

    override fun pickTime() {
        val s = session ?: return
        val at = Calendar.getInstance().apply { s.page.value.atMs?.let { timeInMillis = it } }
        pickDateAndTime(context, at) { s.setAt(it) }
    }

    override fun copyConsent() {
        val words = res.getString(R.string.v2_assist_consent)
        (context.getSystemService(Context.CLIPBOARD_SERVICE) as? ClipboardManager)?.setPrimaryClip(ClipData.newPlainText(words, words))
        Toast.makeText(context, res.getString(R.string.ca_copied), Toast.LENGTH_SHORT).show()
    }

    private fun planName(key: String): String = graphOf(context)?.liveSettings?.value?.plan?.offers?.firstOrNull { it.key == key }?.name
        ?: key.replaceFirstChar { it.uppercase() }

    /**
     * The app went to the background (or the screen locked): a practice ends, so nothing keeps listening, a voice note
     * being recorded is dropped (its file too), so no silence is sent, and Check my setup closes (its microphone too).
     */
    fun stopped() {
        when (val p = page) {
            is AssistantPage.PracticeOpen -> p.controller.end(PracticeEnd.Person)
            is AssistantPage.PrepOpen -> p.session.cancelVoice()
            AssistantPage.SetupCheck -> closePage()
            null -> Unit
        }
    }

    /** The tab left: everything open lets go (a note still recording is dropped, a practice ends). */
    fun dispose() {
        closePage()
    }

    companion object {
        /** Coming up lists this many. */
        const val COMING_UP = 20

        /** How long Start waits for a prep the server is still making: nothing was put in it yet, so none is missed. */
        private const val PREP_WAIT_MS = 10_000L

        internal fun graphOf(context: Context) =
            (context.applicationContext as? EchoLedgerApp)?.let { app -> runCatching { app.graph }.getOrNull() }

        /**
         * Keeps the page's place while a picker, the camera or its question is over it: Android may close and rebuild what is
         * behind them. The host [make] gives after that opens the page again ([comeBack]). Nothing is kept at other times.
         */
        internal fun saver(make: () -> AssistantHost) = Saver<AssistantHost, ArrayList<String>>(
            save = { host -> host.place()?.let { arrayListOf(it.kind.name, it.prepId.orEmpty(), it.section) } },
            restore = { (kind, prepId, section) ->
                make().apply {
                    returning = Place(CallKind.valueOf(kind), prepId.ifEmpty { null }, section)
                    pendingSection = section
                }
            }
        )
    }
}

/**
 * The system's date picker, then its time picker, from [at] and not before now; [onPick] gets the moment chosen. Both
 * drop taps that come through another app's window.
 */
internal fun pickDateAndTime(context: Context, at: Calendar, onPick: (Long) -> Unit) {
    DatePickerDialog(context, { _, y, m, d ->
        TimePickerDialog(context, { _, h, min ->
            val chosen = Calendar.getInstance().apply {
                set(y, m, d, h, min, 0)
                set(Calendar.MILLISECOND, 0)
            }
            onPick(chosen.timeInMillis)
        }, at.get(Calendar.HOUR_OF_DAY), at.get(Calendar.MINUTE), android.text.format.DateFormat.is24HourFormat(context))
            .showRefusingObscuredTouches()
    }, at.get(Calendar.YEAR), at.get(Calendar.MONTH), at.get(Calendar.DAY_OF_MONTH)).apply {
        datePicker.minDate = System.currentTimeMillis() - 60_000
    }.showRefusingObscuredTouches()
}

/**
 * The Assistant page's host for the tab, with what it asks of the activity: the file and photo pickers, the camera,
 * the microphone's permission. A page that Android closed behind one of them opens again first; else left over copies
 * and voice notes of a page that closed mid-send are deleted. [data]: the server, unless a test gives its own.
 */
@Composable
fun rememberAssistantHost(onOpen: (LiveEntry) -> Unit, data: GetReady? = null): AssistantHost {
    val context = LocalContext.current
    val scope = rememberCoroutineScope()
    val tiers = AssistantFlags.tiers()
    val locale = ConfigurationCompat.getLocales(LocalConfiguration.current)[0]
    val make = { if (data == null) AssistantHost(context, scope, onOpen) else AssistantHost(context, scope, onOpen, data) }
    val host = rememberSaveable(context, saver = AssistantHost.saver(make), init = make)
    host.tiersOn = tiers
    host.uiLanguage = if (locale?.language == "ur") "ur" else "en"
    val files = rememberLauncherForActivityResult(ActivityResultContracts.OpenMultipleDocuments()) { host.filesPicked(it) }
    val photo = rememberLauncherForActivityResult(ActivityResultContracts.PickVisualMedia()) { host.filesPicked(listOfNotNull(it)) }
    val mic = rememberLauncherForActivityResult(ActivityResultContracts.RequestPermission()) { host.microphoneAnswered(it) }
    host.pickFiles = { runCatching { files.launch(Attachments.TYPES.toTypedArray()) } }
    host.pickPhoto = { runCatching { photo.launch(PickVisualMediaRequest(ActivityResultContracts.PickVisualMedia.ImageOnly)) } }
    host.takePhoto = rememberPhotoCamera(host::photoAnswered)
    host.askMicrophone = { mic.launch(Manifest.permission.RECORD_AUDIO) }
    LaunchedEffect(host) {
        host.comeBack()
        withContext(Dispatchers.IO) {
            if (host.page == null) {
                VoiceNote.sweep(VoiceNote.dir(context))
                Attachments.sweep(context)
            }
        }
        host.refresh()
    }
    LifecycleEventEffect(Lifecycle.Event.ON_STOP) { host.stopped() }
    DisposableEffect(host) { onDispose { host.dispose() } }
    return host
}

/** The page over the tab: a prep, or a practice. */
@Composable
fun AssistantPageView(host: AssistantHost, page: AssistantPage, modifier: Modifier = Modifier) {
    when (page) {
        is AssistantPage.PrepOpen -> {
            val state by page.session.page.collectAsState()
            val onCall by AssistHub.onCall.collectAsState()
            PrepScreen(
                state,
                page.session,
                host.box,
                host,
                modifier,
                onCall = onCall,
                start = host.start,
                projects = host.projects
            )
        }

        is AssistantPage.PracticeOpen -> {
            val ui by page.controller.ui.collectAsState()
            val slower by page.controller.slower.collectAsState()
            val features by page.controller.assist.features.collectAsState()
            PracticeScreen(
                ui,
                remember(page) { host.practiceActions(page) },
                modifier,
                connected = features != null,
                slower = slower,
                opening = page.controller.openingText,
                canStartCall = page.from != null && page.from.page.value.kind != CallKind.Practice,
                languageHelp = page.controller.languageHelp,
                againQuestions = page.controller::againQuestions
            )
        }

        AssistantPage.SetupCheck -> {
            val context = androidx.compose.ui.platform.LocalContext.current
            val graph = remember(context) { AssistantHost.graphOf(context) }
            val helper = graph?.helper?.state?.collectAsState()?.value
            val live by RecordingService.live.collectAsState()
            SetupCheckScreen(
                capture = com.echoledger.mobile.assist.CallCapture.of(
                    com.echoledger.mobile.BuildConfig.CAPTURE_HELPER,
                    android.os.Build.VERSION.SDK_INT,
                    helper?.connected == true
                ),
                recording = live.active,
                onBack = host::closeCheck,
                onOpenSetup = { com.echoledger.mobile.ui.v2.assist.openCaptureSetup(context) },
                modifier = modifier
            )
        }
    }
}

/**
 * Whether "Get help on this call" is what the assistant's button does now (pure): a call is recorded ([AssistHub.onCall])
 * and no assistant is on it, the start screen's own case for starting on the call
 * ([com.echoledger.mobile.ui.v2.assist.V2AssistStart]).
 */
fun helpsOnCall(onCall: Boolean, active: Any?): Boolean = onCall && active == null

/** [helpsOnCall] now, followed as the recording and the session change: the hub's, the Record sheet's and the Live tab's one condition. */
@Composable
fun helpOnCallOffered(): Boolean {
    val onCall by AssistHub.onCall.collectAsState()
    val active by AssistHub.active.collectAsState()
    return helpsOnCall(onCall, active)
}

/** For the tab's hub: the recording under way and its time, while no assistant is on it ([helpOnCallOffered]). */
@Composable
fun onCallLine(): String? {
    val offered = helpOnCallOffered()
    val live by RecordingService.live.collectAsState()
    if (!offered) return null
    val time = PrepRules.clock(live.elapsedMs / 1000)
    return androidx.compose.ui.res.stringResource(R.string.ca_on_call) + " · " + time
}
